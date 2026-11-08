<?php
defined('BASEPATH') or exit('No direct script access allowed');
/**
 * @author hobrt.me
 * @file Hb_mcp.php
 * @package hobrtEcom
 *
 * The store's MCP server (Model Context Protocol). AI agents such as Claude
 * Code, Codex or Cursor connect to /mcp with a key made in admin > AI agents
 * and manage the store with the tools below: products, categories,
 * collections, orders, landing pages, coupons, pages and reviews.
 *
 * Controller Mcp does the HTTP part and checks the key; this class answers
 * the JSON-RPC messages. A key is read-only or full access: tools that change
 * something are refused to a read-only key. What the agent writes is cleaned
 * like the admin forms expect it (no scripts in the HTML), and images are
 * only downloaded from public addresses.
 */
class Hb_mcp
{
	/** protocol versions this server speaks, newest first */
	const PROTOCOLS = array('2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05');

	/** largest image the agent can send or have downloaded */
	const MAX_IMAGE = 15728640;

	/** tags kept in descriptions and pages (the admin editors make the same ones) */
	const HTML_TAGS = '<p><br><h1><h2><h3><h4><h5><h6><strong><b><em><i><u><s><small><sub><sup><mark><ul><ol><li><blockquote><hr><span><div><section><article><figure><figcaption><table><thead><tbody><tfoot><tr><th><td><img><a><font><center>';

	/** tags removed with everything inside them */
	const DROP_TAGS = 'script|style|iframe|frame|frameset|object|embed|applet|template|form|svg|math|noscript|textarea|select|button';

	/** @var CI_Controller */
	protected $CI;

	/** the key may change the store */
	protected $write = FALSE;

	public function __construct()
	{
		$this->CI = &get_instance();
		$this->CI->load->helper('text');
		load_admin_lang();
	}

	/*
	| -------------------------------------------------------------------
	| JSON-RPC
	| -------------------------------------------------------------------
	*/

	/**
	 * Answers one JSON-RPC message.
	 *
	 * @param mixed $msg   the decoded message
	 * @param bool  $write the key has full access
	 * @return array|null the response, NULL for notifications and responses
	 */
	public function handle($msg, $write)
	{
		$this->write = (bool) $write;

		if (!is_array($msg) || ($msg['jsonrpc'] ?? '') !== '2.0')
			return $this->error(NULL, -32600, 'Invalid request');

		// the client answering us (we never ask anything) or telling us something
		if (!isset($msg['method']))
			return NULL;

		$id = $msg['id'] ?? NULL;
		$notification = !array_key_exists('id', $msg);
		$params = isset($msg['params']) && is_array($msg['params']) ? $msg['params'] : array();

		switch ((string) $msg['method']) {
			case 'initialize':
				$result = $this->initialize($params);
				break;
			case 'ping':
				$result = new stdClass();
				break;
			case 'tools/list':
				$result = array('tools' => $this->tool_list());
				break;
			case 'tools/call':
				$name = (string) ($params['name'] ?? '');
				if (!isset($this->tools()[$name]))
					return $this->error($id, -32602, "Unknown tool: $name");
				$result = $this->call($name, isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : array());
				break;
			default:
				return $notification ? NULL : $this->error($id, -32601, 'Method not found: ' . $msg['method']);
		}

		return $notification ? NULL : array('jsonrpc' => '2.0', 'id' => $id, 'result' => $result);
	}

	public function error($id, $code, $message)
	{
		return array('jsonrpc' => '2.0', 'id' => $id, 'error' => array('code' => $code, 'message' => $message));
	}

	protected function initialize(array $params)
	{
		$asked = (string) ($params['protocolVersion'] ?? '');

		return array(
			'protocolVersion' => in_array($asked, self::PROTOCOLS, TRUE) ? $asked : self::PROTOCOLS[0],
			'capabilities' => array('tools' => array('listChanged' => FALSE)),
			'serverInfo' => array('name' => 'hobrtEcom', 'title' => (string) setting('title') . ' (hobrtEcom)', 'version' => '1.0.0'),
			'instructions' => $this->instructions(),
		);
	}

	/** What the agent should know before using the tools */
	protected function instructions()
	{
		return "You manage the online store \"" . setting('title') . "\" (" . base_url() . "), built with hobrtEcom: a cash-on-delivery store."
			. "\nStore language: " . (setting('store_lng') === 'arabic' ? 'Arabic' : 'English') . ". Currency: " . setting('currency') . ". Write product texts in the store language unless asked otherwise."
			. "\nStart with store_info: it gives the categories, the order statuses and what this key may do."
			. ($this->write ? '' : "\nThis key is READ-ONLY: tools that change the store will be refused.")
			. "\nImages: pass public image URLs, data: URLs (base64), or file names returned by upload_image. For a local file, read it and send it as a data: URL to upload_image."
			. "\nNever invent prices, stock, guarantees or customer reviews: ask the merchant when a fact is missing."
			. "\nDeleting is permanent: confirm with the merchant before using a delete_* tool.";
	}

	/** Runs a tool; problems with the arguments come back as a tool error the model can read and fix */
	protected function call($name, array $args)
	{
		$tool = $this->tools()[$name];

		if (empty($tool['read']) && !$this->write)
			return $this->tool_error('This key is read-only. Ask the store owner for a full access key (admin > AI agents).');

		try {
			$out = $this->{'tool_' . $name}($args);
		} catch (InvalidArgumentException $e) {
			return $this->tool_error($e->getMessage());
		} catch (Throwable $e) {
			log_message('error', "mcp $name: " . $e->getMessage() . ' ' . $e->getFile() . ':' . $e->getLine());
			return $this->tool_error('Server error: ' . $e->getMessage());
		}

		return array(
			'content' => array(array('type' => 'text', 'text' => json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT))),
			'structuredContent' => $out,
			'isError' => FALSE,
		);
	}

	protected function tool_error($message)
	{
		return array('content' => array(array('type' => 'text', 'text' => $message)), 'isError' => TRUE);
	}

	/*
	| -------------------------------------------------------------------
	| Tools
	| -------------------------------------------------------------------
	| name => description, input properties, required, read (only reads),
	| destructive. The handler is tool_<name>().
	*/

	public function tool_list()
	{
		$list = array();
		foreach ($this->tools() as $name => $t) {
			$schema = array('type' => 'object', 'properties' => $t['props'] ?: new stdClass());
			if (!empty($t['required']))
				$schema['required'] = $t['required'];

			$list[] = array(
				'name' => $name,
				'title' => $t['title'],
				'description' => $t['description'],
				'inputSchema' => $schema,
				'annotations' => array(
					'title' => $t['title'],
					'readOnlyHint' => !empty($t['read']),
					'destructiveHint' => !empty($t['destructive']),
					'idempotentHint' => !empty($t['read']) || !empty($t['destructive']),
					'openWorldHint' => FALSE,
				),
			);
		}
		return $list;
	}

	protected function tools()
	{
		static $tools = NULL;
		if ($tools !== NULL)
			return $tools;

		$id = array('type' => 'integer', 'minimum' => 1);
		$text = array('type' => 'string');
		$number = array('type' => 'number', 'minimum' => 0);
		$bool = array('type' => 'boolean');
		$paging = array(
			'limit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'How many to return (default 20)'),
			'offset' => array('type' => 'integer', 'minimum' => 0, 'description' => 'How many to skip, for the next page'),
		);
		$image_list = array('type' => 'array', 'items' => $text, 'description' => 'Each one a public image URL, a data: URL (base64) or a file name from upload_image. The first is the main image.');
		$image_one = $text + array('description' => 'A public image URL, a data: URL (base64) or a file name from upload_image. Empty string removes it.');
		$html = $text + array('description' => 'HTML (paragraphs, headings, lists, bold, images, links). Scripts, styles blocks and event attributes are removed.');

		$product = array(
			'title' => $text + array('description' => 'Product name'),
			'price' => $number + array('description' => 'Price before discount, in the store currency'),
			'discount' => array('type' => 'integer', 'minimum' => 0, 'maximum' => 99, 'description' => 'Discount percent: the store shows price minus this percent, with the old price crossed out'),
			'shipping' => $number + array('description' => 'Shipping cost added to the order (0 for free shipping)'),
			'category_id' => array('type' => 'integer', 'minimum' => 0, 'description' => 'Category id from list_categories (0 for none)'),
			'featured' => $bool + array('description' => 'Shown in the featured products on the home page'),
			'description' => $html + array('description' => 'Product page description. ' . $html['description']),
			'seo_description' => $text + array('description' => 'Meta description for Google, max 155 characters, plain text'),
			'options' => array('type' => 'array', 'description' => 'What the customer chooses before ordering, e.g. Size: S, M, L', 'items' => array(
				'type' => 'object',
				'properties' => array('name' => $text + array('description' => 'e.g. Size, Color'), 'choices' => array('type' => 'array', 'items' => $text)),
				'required' => array('name', 'choices'),
			)),
			'images' => $image_list,
		);

		$landing = array(
			'title' => $text + array('description' => 'Offer title (also the page address)'),
			'product_id' => $id + array('description' => 'The product the page sells (its orders are for this product)'),
			'price' => $number + array('description' => 'Offer price for one piece'),
			'old_price' => $number + array('description' => 'Price before the offer, shown crossed out (0 for none)'),
			'price2' => $number + array('description' => 'Total price for 2 pieces (0 to not offer it)'),
			'price3' => $number + array('description' => 'Total price for 3 pieces, plus one free (0 to not offer it)'),
			'header_color' => $text + array('description' => 'Background of the header and buttons, #rrggbb'),
			'btn_color' => $text + array('description' => 'Text color on the header and buttons, #rrggbb'),
			'facebook_pixels' => array('type' => 'array', 'items' => $text, 'description' => 'Facebook pixel ids for this page only (digits)'),
			'content' => $text + array('description' => 'The page as HTML blocks. {{btn}} becomes the "Order now" button. Blocks (classes kept, nothing else): '
				. '<section class="lp-hero"><h2>headline</h2><p class="lp-sub">promise</p><img class="lp-img" src="IMAGE URL"><p>{{btn}}</p></section>, '
				. '<div class="lp-badges"><span class="lp-badge"><i class="fas fa-truck"></i> fact</span>...</div>, '
				. '<section class="lp-problem"><h3>..</h3><p>..</p></section>, '
				. '<div class="lp-benefits"><div class="lp-benefit"><i class="fas fa-bolt"></i><h4>..</h4><p>..</p></div>...</div>, '
				. '<div class="lp-highlight">offer</div>, <section class="lp-steps"><h3>..</h3><ol><li>..</li></ol></section>, '
				. '<div class="lp-guarantee"><i class="fas fa-shield-alt"></i><p>..</p></div>, '
				. '<section class="lp-faq"><h3>..</h3><h4>question</h4><p>answer</p></section>, <section class="lp-cta"><h3>..</h3><p>{{btn}}</p></section>. '
				. 'Icons: Font Awesome 5 (fas fa-...). Upload images first with upload_image and use their url. No fake countdowns or stock limits.'),
			'reviews' => array('type' => 'array', 'description' => 'ONLY real customer reviews the merchant gave you, never invented ones: shoppers read them as real.', 'items' => array(
				'type' => 'object',
				'properties' => array('name' => $text, 'city' => $text, 'text' => $text, 'image' => $image_one),
				'required' => array('text'),
			)),
		);

		$category = array(
			'title' => $text,
			'image' => $image_one,
			'position' => array('type' => 'integer', 'description' => 'Order in the menus, smallest first'),
		);

		$collection = array(
			'title' => $text,
			'description' => $text,
			'image' => $image_one,
			'product_ids' => array('type' => 'array', 'items' => $id, 'description' => 'The products in the collection, in this order'),
			'show_on_home' => $bool + array('description' => 'Shown as a section of the home page'),
			'position' => array('type' => 'integer', 'description' => 'Order on the home page, smallest first'),
		);

		$coupon = array(
			'code' => $text + array('description' => 'What the customer types at checkout'),
			'percent' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Discount percent'),
			'expires' => $text + array('description' => 'Last day it works, YYYY-MM-DD'),
		);

		$page = array(
			'title' => $text,
			'content' => $html,
			'in_header' => $bool + array('description' => 'Link in the header menu'),
			'in_footer' => $bool + array('description' => 'Link in the footer'),
			'position' => array('type' => 'integer', 'description' => 'Order of the links, smallest first'),
		);

		$statuses = array();
		foreach (status() as $code => $label)
			$statuses[] = "$code = $label";
		$status = array('type' => 'integer', 'enum' => array_keys(status()), 'description' => 'Order status: ' . implode(', ', $statuses));

		$crud = function ($one, $many, $props, $required, $what) use ($id, $paging) {
			return array(
				"list_$many" => array('title' => "List $many", 'description' => "All the store's $many.", 'props' => array(), 'read' => TRUE),
				"create_$one" => array('title' => "Create $one", 'description' => "Adds a $one. $what", 'props' => $props, 'required' => $required),
				"update_$one" => array('title' => "Update $one", 'description' => "Changes a $one: only the fields you give change.", 'props' => array('id' => $id) + $props, 'required' => array('id')),
				"delete_$one" => array('title' => "Delete $one", 'description' => "Deletes a $one for good. Confirm with the merchant first.", 'props' => array('id' => $id), 'required' => array('id'), 'destructive' => TRUE),
			);
		};

		$tools = array(
			'store_info' => array('title' => 'Store info', 'read' => TRUE, 'props' => array(),
				'description' => 'The store: name, address, language, currency, categories, order statuses, counts, and whether this key can make changes. Call it first.'),
			'sales_summary' => array('title' => 'Sales summary', 'read' => TRUE,
				'description' => 'Orders and sales between two dates: count and amount per status, delivered revenue, and orders per day.',
				'props' => array('from' => $text + array('description' => 'YYYY-MM-DD (default: 30 days ago)'), 'to' => $text + array('description' => 'YYYY-MM-DD (default: today)'))),

			'list_products' => array('title' => 'List products', 'read' => TRUE, 'description' => 'Products, newest first, with search and category filter.',
				'props' => array('search' => $text + array('description' => 'Words in the product name'), 'category_id' => $id) + $paging),
			'get_product' => array('title' => 'Get product', 'read' => TRUE, 'description' => 'Everything about one product.', 'props' => array('id' => $id), 'required' => array('id')),
			'create_product' => array('title' => 'Create product', 'description' => 'Adds a product to the store. Returns it with its page address.', 'props' => $product, 'required' => array('title', 'price')),
			'update_product' => array('title' => 'Update product', 'description' => 'Changes a product: only the fields you give change. "images" replaces the whole gallery, "add_images" adds to it.',
				'props' => array('id' => $id) + $product + array('add_images' => $image_list), 'required' => array('id')),
			'delete_product' => array('title' => 'Delete product', 'destructive' => TRUE, 'description' => 'Deletes a product for good. Confirm with the merchant first.', 'props' => array('id' => $id), 'required' => array('id')),
			'upload_image' => array('title' => 'Upload image', 'description' => 'Stores an image in the store and returns its file name and url, to use in products, landing pages or pages. Send a public URL or a data: URL (base64, e.g. data:image/jpeg;base64,...). JPG, PNG, GIF or WEBP up to 15 MB.',
				'props' => array('image' => $text + array('description' => 'Public image URL or data: URL')), 'required' => array('image')),

			'list_orders' => array('title' => 'List orders', 'read' => TRUE, 'description' => 'Orders, newest first. Filter by status, dates, or search the customer name, phone or order id.',
				'props' => array('status' => $status, 'search' => $text, 'from' => $text + array('description' => 'YYYY-MM-DD'), 'to' => $text + array('description' => 'YYYY-MM-DD')) + $paging),
			'get_order' => array('title' => 'Get order', 'read' => TRUE, 'description' => 'One order with the customer, address, products and options.', 'props' => array('id' => $id), 'required' => array('id')),
			'update_order' => array('title' => 'Update order', 'description' => 'Changes the status of an order and/or its note. On a status change the customer gets the SMS of that status when SMS is set up (admin > Hbsms).',
				'props' => array('id' => $id, 'status' => $status, 'note' => $text + array('description' => 'Private note for the team'), 'send_sms' => $bool + array('description' => 'Default true')), 'required' => array('id')),

			'list_landing_pages' => array('title' => 'List landing pages', 'read' => TRUE, 'description' => 'The one-product sales pages (opened from ads).', 'props' => array()),
			'get_landing_page' => array('title' => 'Get landing page', 'read' => TRUE, 'description' => 'One landing page with its content and reviews.', 'props' => array('id' => $id), 'required' => array('id')),
			'create_landing_page' => array('title' => 'Create landing page', 'description' => 'Adds a one-product sales page (cash on delivery, made for phones). Returns its address to put in ads.', 'props' => $landing, 'required' => array('title', 'product_id', 'price', 'content')),
			'update_landing_page' => array('title' => 'Update landing page', 'description' => 'Changes a landing page: only the fields you give change ("reviews" replaces all of them).', 'props' => array('id' => $id) + $landing, 'required' => array('id')),
			'delete_landing_page' => array('title' => 'Delete landing page', 'destructive' => TRUE, 'description' => 'Deletes a landing page for good. Confirm with the merchant first.', 'props' => array('id' => $id), 'required' => array('id')),

			'list_reviews' => array('title' => 'List reviews', 'read' => TRUE, 'description' => 'Product reviews written by customers on the store, newest first.',
				'props' => array('product_id' => $id, 'pending' => $bool + array('description' => 'Only the ones waiting for approval')) + $paging),
			'moderate_review' => array('title' => 'Approve or delete review', 'description' => 'Publishes a waiting customer review, or deletes it.',
				'props' => array('id' => $id, 'action' => array('type' => 'string', 'enum' => array('approve', 'delete'))), 'required' => array('id', 'action'), 'destructive' => TRUE),
		)
			+ $crud('category', 'categories', $category, array('title'), 'Products are put in it with category_id.')
			+ $crud('collection', 'collections', $collection, array('title'), 'A hand-picked group of products, e.g. Best sellers.')
			+ $crud('coupon', 'coupons', $coupon, array('code', 'percent', 'expires'), 'A discount code for checkout.')
			+ $crud('page', 'pages', $page, array('title', 'content'), 'An information page, e.g. About us, Return policy, Delivery.');

		$tools['list_pages']['description'] = 'The information pages (without their content: use get_page).';
		$tools['get_page'] = array('title' => 'Get page', 'read' => TRUE, 'description' => 'One information page with its content.', 'props' => array('id' => $id), 'required' => array('id'));

		return $tools;
	}

	/*
	| -------------------------------------------------------------------
	| Store
	| -------------------------------------------------------------------
	*/

	protected function tool_store_info(array $a)
	{
		$statuses = array();
		foreach (status() as $code => $label)
			$statuses[] = array('code' => $code, 'label' => $label);

		return array(
			'name' => (string) setting('title'),
			'url' => base_url(),
			'language' => (string) setting('store_lng'),
			'currency' => (string) setting('currency'),
			'currency_arabic' => (string) setting('currency_ar'),
			'theme' => (string) setting('theme'),
			'access' => $this->write ? 'full' : 'read-only',
			'order_statuses' => $statuses,
			'categories' => $this->tool_list_categories(array())['categories'],
			'counts' => array(
				'products' => $this->CI->db->count_all('products'),
				'orders' => $this->CI->db->count_all('orders'),
				'orders_waiting_confirmation' => $this->CI->db->where('status', 1)->count_all_results('orders'),
				'landing_pages' => $this->CI->db->count_all('landing_pages'),
				'reviews_waiting_approval' => $this->CI->db->where('ac', 0)->count_all_results('reviews'),
			),
		);
	}

	protected function tool_sales_summary(array $a)
	{
		$from = $this->date($a, 'from') ?: date('Y-m-d', strtotime('-30 days'));
		$to = $this->date($a, 'to') ?: date('Y-m-d');
		$start = strtotime("$from 00:00:00");
		$end = strtotime("$to 23:59:59");
		if ($start > $end)
			throw new InvalidArgumentException('"from" is after "to".');

		$by = array();
		$total = 0;
		foreach ($this->CI->db->query('SELECT status, COUNT(id) AS n, SUM(totalPrice) AS amount FROM orders WHERE date BETWEEN ? AND ? GROUP BY status', array($start, $end))->result() as $r) {
			$by[] = array('status' => (int) $r->status, 'label' => $this->status_label($r->status), 'orders' => (int) $r->n, 'amount' => round((float) $r->amount, 2));
			$total += (int) $r->n;
		}

		$days = array();
		foreach ($this->CI->db->query('SELECT DATE(FROM_UNIXTIME(date)) AS d, COUNT(id) AS n FROM orders WHERE date BETWEEN ? AND ? GROUP BY d ORDER BY d', array($start, $end))->result() as $r)
			$days[] = array('date' => $r->d, 'orders' => (int) $r->n);

		$delivered = 0;
		foreach ($by as $s)
			if ($s['status'] === 5)
				$delivered = $s['amount'];

		return array('from' => $from, 'to' => $to, 'currency' => (string) setting('currency'), 'orders' => $total, 'delivered_revenue' => $delivered, 'by_status' => $by, 'per_day' => $days);
	}

	/*
	| -------------------------------------------------------------------
	| Products
	| -------------------------------------------------------------------
	*/

	protected function tool_list_products(array $a)
	{
		$db = $this->CI->db;
		$search = $this->str($a, 'search', 200);
		$cat = $this->int($a, 'category_id');

		$filter = function () use ($db, $search, $cat) {
			$db->from('products');
			if ($search !== NULL && $search !== '')
				$db->like('title', $search);
			if ($cat)
				$db->where('cat', $cat);
		};

		$filter();
		$total = $db->count_all_results();
		list($limit, $offset) = $this->paging($a);
		$filter();
		$rows = $db->order_by('id', 'DESC')->limit($limit, $offset)->get()->result();

		$cats = $this->category_names();
		$out = array();
		foreach ($rows as $p) {
			$out[] = array(
				'id' => (int) $p->id,
				'title' => (string) $p->title,
				'price' => (float) $p->price,
				'discount' => (int) $p->discount,
				'category' => $cats[(int) $p->cat] ?? NULL,
				'featured' => (bool) $p->featured,
				'image' => $this->first_image_url($p->images),
				'url' => base_url('product/' . $p->slug),
			);
		}

		return array('total' => $total, 'offset' => $offset, 'products' => $out);
	}

	protected function tool_get_product(array $a)
	{
		return $this->product_out($this->find('products', $this->int($a, 'id', TRUE), 'Product'));
	}

	protected function tool_create_product(array $a)
	{
		$row = $this->product_in($a, TRUE);
		$row['slug'] = $this->slug('products', $row['title']);
		$this->CI->db->insert('products', $row);
		return array('created' => TRUE) + $this->product_out($this->find('products', $this->CI->db->insert_id(), 'Product'));
	}

	protected function tool_update_product(array $a)
	{
		$p = $this->find('products', $this->int($a, 'id', TRUE), 'Product');
		$row = $this->product_in($a, FALSE);

		if (array_key_exists('add_images', $a)) {
			$have = isset($row['images']) ? $row['images'] : (string) $p->images;
			$more = $this->images($a, 'add_images');
			$row['images'] = implode(',', array_filter(array_merge(explode(',', $have), explode(',', $more))));
		}
		if (isset($row['title']) && $row['title'] !== $p->title)
			$row['slug'] = $this->slug('products', $row['title'], (int) $p->id);

		if ($row)
			$this->CI->db->update('products', $row, array('id' => $p->id));
		return array('updated' => $this->names($row, array('descr' => 'description', 'description' => 'seo_description', 'cat' => 'category_id', 'variants' => 'options'))) + $this->product_out($this->find('products', $p->id, 'Product'));
	}

	protected function tool_delete_product(array $a)
	{
		$p = $this->find('products', $this->int($a, 'id', TRUE), 'Product');
		$this->CI->db->delete('products', array('id' => $p->id));
		return array('deleted' => (int) $p->id, 'title' => (string) $p->title);
	}

	protected function product_in(array $a, $create)
	{
		$row = array();
		if (($v = $this->str($a, 'title', 300, $create)) !== NULL)
			$row['title'] = $this->required($v, 'title');
		if (($v = $this->num($a, 'price', $create)) !== NULL)
			$row['price'] = $v;
		if (($v = $this->int($a, 'discount')) !== NULL)
			$row['discount'] = $this->between($v, 0, 99, 'discount');
		if (($v = $this->num($a, 'shipping')) !== NULL)
			$row['shipping'] = $v;
		if (($v = $this->int($a, 'category_id')) !== NULL) {
			if ($v && !$this->CI->m_p->findOneById('cats', $v))
				throw new InvalidArgumentException("There is no category $v. See list_categories.");
			$row['cat'] = $v;
		}
		if (($v = $this->bool($a, 'featured')) !== NULL)
			$row['featured'] = $v ? 1 : 0;
		if (array_key_exists('description', $a))
			$row['descr'] = $this->html($this->str($a, 'description', 100000));
		if (($v = $this->str($a, 'seo_description', 300)) !== NULL)
			$row['description'] = $this->plain($v);
		if (array_key_exists('options', $a))
			$row['variants'] = json_encode($this->options($a['options']), JSON_UNESCAPED_UNICODE);
		if (array_key_exists('images', $a))
			$row['images'] = $this->images($a, 'images');

		if ($create)
			$row += array('variants' => '[]', 'images' => '', 'descr' => '', 'description' => '', 'info' => '');
		return $row;
	}

	/** [{name, choices}] as the store keeps them: [{tp, info: "a, b"}] */
	protected function options($v)
	{
		if (!is_array($v))
			throw new InvalidArgumentException('"options" must be a list of {name, choices}.');

		$out = array();
		foreach (array_slice($v, 0, 20) as $o) {
			$name = is_array($o) ? $this->plain((string) ($o['name'] ?? '')) : '';
			$choices = is_array($o) ? ($o['choices'] ?? array()) : array();
			if (is_string($choices))
				$choices = explode(',', $choices);
			// a comma separates the choices in the store, so it can't be inside one
			$choices = array_values(array_filter(array_map(function ($c) {
				return is_scalar($c) ? mb_substr($this->plain(str_replace(',', ' ', (string) $c)), 0, 60) : '';
			}, (array) $choices), 'strlen'));
			if ($name === '' || !$choices)
				throw new InvalidArgumentException('Each option needs a name and at least one choice.');
			$out[] = array('tp' => mb_substr($name, 0, 100), 'info' => implode(', ', $choices));
		}
		return $out;
	}

	protected function product_out($p)
	{
		$cats = $this->category_names();
		$options = array();
		foreach (json_decode((string) $p->variants, TRUE) ?: array() as $v) {
			if (isset($v['tp']))
				$options[] = array('name' => (string) $v['tp'], 'choices' => array_values(array_filter(array_map('trim', explode(',', (string) ($v['info'] ?? ''))), 'strlen')));
		}

		return array(
			'id' => (int) $p->id,
			'title' => (string) $p->title,
			'url' => base_url('product/' . $p->slug),
			'price' => (float) $p->price,
			'discount' => (int) $p->discount,
			'price_after_discount' => round($p->price - $p->price * $p->discount / 100, 2),
			'shipping' => (float) $p->shipping,
			'category' => $cats[(int) $p->cat] ?? NULL,
			'featured' => (bool) $p->featured,
			'description' => (string) $p->descr,
			'seo_description' => (string) $p->description,
			'options' => $options,
			'images' => $this->image_list($p->images),
			'rating' => array('average' => (float) $p->review, 'count' => (int) $p->nbr_review),
			'created' => (string) $p->date,
		);
	}

	protected function tool_upload_image(array $a)
	{
		$file = $this->image($this->required($this->str($a, 'image', self::MAX_IMAGE * 2, TRUE), 'image'), 'uploads');
		return array('file' => $file, 'url' => base_url('uploads/' . $file));
	}

	/*
	| -------------------------------------------------------------------
	| Categories, collections, coupons, pages
	| -------------------------------------------------------------------
	*/

	protected function tool_list_categories(array $a)
	{
		$counts = array();
		foreach ($this->CI->db->query('SELECT cat, COUNT(id) AS n FROM products GROUP BY cat')->result() as $r)
			$counts[(int) $r->cat] = (int) $r->n;

		$out = array();
		foreach ($this->CI->db->order_by('position', 'ASC')->get('cats')->result() as $c)
			$out[] = array('id' => (int) $c->id, 'title' => (string) $c->title, 'url' => base_url('category/' . $c->slug), 'image' => $c->img ? base_url('images/' . $c->img) : NULL, 'position' => (int) $c->position, 'products' => $counts[(int) $c->id] ?? 0);
		return array('categories' => $out);
	}

	protected function tool_create_category(array $a)
	{
		return $this->save_simple('cats', NULL, $this->category_in($a, TRUE), 'Category', 'list_categories');
	}

	protected function tool_update_category(array $a)
	{
		return $this->save_simple('cats', $this->int($a, 'id', TRUE), $this->category_in($a, FALSE), 'Category', 'list_categories');
	}

	protected function tool_delete_category(array $a)
	{
		$c = $this->find('cats', $this->int($a, 'id', TRUE), 'Category');
		$this->CI->db->delete('cats', array('id' => $c->id));
		$this->CI->db->update('products', array('cat' => 0), array('cat' => $c->id));
		return array('deleted' => (int) $c->id, 'title' => (string) $c->title, 'note' => 'Its products now have no category.');
	}

	protected function category_in(array $a, $create)
	{
		$row = array();
		if (($v = $this->str($a, 'title', 200, $create)) !== NULL)
			$row['title'] = $this->required($this->plain($v), 'title');
		if (array_key_exists('image', $a))
			$row['img'] = $this->square_image($this->str($a, 'image', self::MAX_IMAGE * 2));
		if (($v = $this->int($a, 'position')) !== NULL)
			$row['position'] = $v;
		return $row;
	}

	protected function tool_list_collections(array $a)
	{
		$out = array();
		foreach ($this->CI->db->order_by('position', 'ASC')->get('collections')->result() as $c)
			$out[] = array('id' => (int) $c->id, 'title' => (string) $c->title, 'description' => (string) $c->description, 'url' => base_url('collection/' . $c->slug),
				'image' => $c->image ? base_url('images/' . $c->image) : NULL, 'product_ids' => array_map('intval', array_filter(explode(',', (string) $c->products))),
				'show_on_home' => (bool) $c->visible_home, 'position' => (int) $c->position);
		return array('collections' => $out);
	}

	protected function tool_create_collection(array $a)
	{
		return $this->save_simple('collections', NULL, $this->collection_in($a, TRUE), 'Collection', 'list_collections');
	}

	protected function tool_update_collection(array $a)
	{
		return $this->save_simple('collections', $this->int($a, 'id', TRUE), $this->collection_in($a, FALSE), 'Collection', 'list_collections');
	}

	protected function tool_delete_collection(array $a)
	{
		return $this->delete_simple('collections', $a, 'Collection');
	}

	protected function collection_in(array $a, $create)
	{
		$row = array();
		if (($v = $this->str($a, 'title', 300, $create)) !== NULL)
			$row['title'] = $this->required($this->plain($v), 'title');
		if (($v = $this->str($a, 'description', 5000)) !== NULL)
			$row['description'] = $this->plain($v);
		if (array_key_exists('image', $a))
			$row['image'] = $this->square_image($this->str($a, 'image', self::MAX_IMAGE * 2));
		if (array_key_exists('product_ids', $a))
			$row['products'] = implode(',', $this->product_ids($a['product_ids']));
		if (($v = $this->bool($a, 'show_on_home')) !== NULL)
			$row['visible_home'] = $v ? 1 : 0;
		if (($v = $this->int($a, 'position')) !== NULL)
			$row['position'] = $v;
		return $row;
	}

	protected function product_ids($v)
	{
		if (!is_array($v))
			throw new InvalidArgumentException('"product_ids" must be a list of product ids.');
		$ids = array_values(array_unique(array_filter(array_map('intval', $v))));
		if ($ids) {
			$found = array_map('intval', array_column($this->CI->db->select('id')->where_in('id', $ids)->get('products')->result_array(), 'id'));
			if ($missing = array_diff($ids, $found))
				throw new InvalidArgumentException('Unknown product ids: ' . implode(', ', $missing));
		}
		return $ids;
	}

	protected function tool_list_coupons(array $a)
	{
		$out = array();
		foreach ($this->CI->db->order_by('id', 'DESC')->get('discounts')->result() as $c)
			$out[] = $this->coupon_out($c);
		return array('coupons' => $out);
	}

	protected function coupon_out($c)
	{
		return array('id' => (int) $c->id, 'code' => (string) $c->coupon, 'percent' => (int) $c->num, 'expires' => (string) $c->date, 'active' => (string) $c->date >= date('Y-m-d'));
	}

	protected function tool_create_coupon(array $a)
	{
		return $this->save_coupon(NULL, $a, TRUE);
	}

	protected function tool_update_coupon(array $a)
	{
		return $this->save_coupon($this->find('discounts', $this->int($a, 'id', TRUE), 'Coupon'), $a, FALSE);
	}

	protected function save_coupon($c, array $a, $create)
	{
		$row = array();
		if (($v = $this->str($a, 'code', 100, $create)) !== NULL) {
			$v = $this->required(preg_replace('/\s+/', '', $this->plain($v)), 'code');
			$same = $this->CI->db->where('coupon', $v)->where('id !=', $c ? $c->id : 0)->count_all_results('discounts');
			if ($same)
				throw new InvalidArgumentException("The code $v already exists.");
			$row['coupon'] = $v;
		}
		if (($v = $this->int($a, 'percent', $create)) !== NULL)
			$row['num'] = $this->between($v, 1, 100, 'percent');
		if (($v = $this->date($a, 'expires', $create)) !== NULL)
			$row['date'] = $v;

		if ($c) {
			if ($row)
				$this->CI->db->update('discounts', $row, array('id' => $c->id));
			return array('updated' => $this->names($row, array('coupon' => 'code', 'num' => 'percent', 'date' => 'expires'))) + $this->coupon_out($this->find('discounts', $c->id, 'Coupon'));
		}
		$this->CI->db->insert('discounts', $row);
		return array('created' => TRUE) + $this->coupon_out($this->find('discounts', $this->CI->db->insert_id(), 'Coupon'));
	}

	protected function tool_delete_coupon(array $a)
	{
		return $this->delete_simple('discounts', $a, 'Coupon', 'coupon');
	}

	protected function tool_list_pages(array $a)
	{
		$out = array();
		foreach ($this->CI->db->order_by('position', 'ASC')->get('pages')->result() as $p)
			$out[] = array_diff_key($this->page_out($p), array('content' => 1));
		return array('pages' => $out);
	}

	protected function tool_get_page(array $a)
	{
		return $this->page_out($this->find('pages', $this->int($a, 'id', TRUE), 'Page'));
	}

	protected function page_out($p)
	{
		return array('id' => (int) $p->id, 'title' => (string) $p->title, 'url' => base_url('page/' . $p->slug), 'content' => (string) $p->content,
			'in_header' => (bool) $p->header, 'in_footer' => (bool) $p->footer, 'position' => (int) $p->position);
	}

	protected function tool_create_page(array $a)
	{
		$row = $this->page_in($a, TRUE);
		$row['slug'] = $this->slug('pages', $row['title']);
		$this->CI->db->insert('pages', $row);
		return array('created' => TRUE) + $this->page_out($this->find('pages', $this->CI->db->insert_id(), 'Page'));
	}

	protected function tool_update_page(array $a)
	{
		$p = $this->find('pages', $this->int($a, 'id', TRUE), 'Page');
		$row = $this->page_in($a, FALSE);
		if ($row)
			$this->CI->db->update('pages', $row, array('id' => $p->id));
		return array('updated' => $this->names($row, array('header' => 'in_header', 'footer' => 'in_footer'))) + $this->page_out($this->find('pages', $p->id, 'Page'));
	}

	protected function tool_delete_page(array $a)
	{
		return $this->delete_simple('pages', $a, 'Page');
	}

	protected function page_in(array $a, $create)
	{
		$row = array();
		if (($v = $this->str($a, 'title', 300, $create)) !== NULL)
			$row['title'] = $this->required($this->plain($v), 'title');
		if (($v = $this->str($a, 'content', 200000, $create)) !== NULL)
			$row['content'] = $this->html($v);
		foreach (array('in_header' => 'header', 'in_footer' => 'footer') as $k => $col)
			if (($v = $this->bool($a, $k)) !== NULL)
				$row[$col] = $v ? 1 : 0;
		if (($v = $this->int($a, 'position')) !== NULL)
			$row['position'] = $v;
		return $row;
	}

	/** Insert or update a row of a table whose list tool returns everything */
	protected function save_simple($table, $id, array $row, $what, $list)
	{
		$created = !$id;
		if ($id) {
			$this->find($table, $id, $what);
			if ($row)
				$this->CI->db->update($table, $row, array('id' => $id));
		} else {
			$row['slug'] = $this->slug($table, $row['title']);
			$this->CI->db->insert($table, $row);
			$id = $this->CI->db->insert_id();
		}

		$key = substr($list, 5);
		foreach ($this->{'tool_' . $list}(array())[$key] as $item)
			if ($item['id'] === (int) $id)
				return ($created ? array('created' => TRUE) : array('updated' => $this->names($row, array('img' => 'image', 'products' => 'product_ids', 'visible_home' => 'show_on_home')))) + $item;
		throw new RuntimeException("$what $id was not saved.");
	}

	protected function delete_simple($table, array $a, $what, $title = 'title')
	{
		$row = $this->find($table, $this->int($a, 'id', TRUE), $what);
		$this->CI->db->delete($table, array('id' => $row->id));
		return array('deleted' => (int) $row->id, 'title' => (string) $row->$title);
	}

	/*
	| -------------------------------------------------------------------
	| Orders
	| -------------------------------------------------------------------
	*/

	protected function tool_list_orders(array $a)
	{
		$db = $this->CI->db;
		$status = $this->int($a, 'status');
		$search = trim((string) $this->str($a, 'search', 100));
		$from = $this->date($a, 'from');
		$to = $this->date($a, 'to');

		$filter = function () use ($db, $status, $search, $from, $to) {
			$db->from('orders');
			if ($status !== NULL)
				$db->where('status', $status);
			if ($from)
				$db->where('date >=', strtotime("$from 00:00:00"));
			if ($to)
				$db->where('date <=', strtotime("$to 23:59:59"));
			if ($search !== '') {
				$db->group_start()->like('name', $search)->or_like('tele', $search);
				if (ctype_digit($search))
					$db->or_where('id', (int) $search);
				$db->group_end();
			}
		};

		$filter();
		$total = $db->count_all_results();
		list($limit, $offset) = $this->paging($a);
		$filter();
		$rows = $db->order_by('id', 'DESC')->limit($limit, $offset)->get()->result();

		$out = array();
		foreach ($rows as $o) {
			$items = array();
			foreach ($this->order_products($o) as $p)
				$items[] = $p['qty'] . ' x ' . $p['title'];
			$out[] = array(
				'id' => (int) $o->id,
				'date' => date('Y-m-d H:i', (int) $o->date),
				'customer' => (string) $o->name,
				'phone' => (string) $o->tele,
				'city' => (string) $o->city,
				'total' => (float) $o->totalPrice,
				'status' => (int) $o->status,
				'status_label' => $this->status_label($o->status),
				'products' => implode(', ', $items),
			);
		}

		return array('total' => $total, 'offset' => $offset, 'currency' => (string) setting('currency'), 'orders' => $out);
	}

	protected function tool_get_order(array $a)
	{
		return $this->order_out($this->find('orders', $this->int($a, 'id', TRUE), 'Order'));
	}

	protected function tool_update_order(array $a)
	{
		$o = $this->find('orders', $this->int($a, 'id', TRUE), 'Order');
		$row = array();

		$status = $this->int($a, 'status');
		if ($status !== NULL) {
			if (!array_key_exists($status, status()))
				throw new InvalidArgumentException("Unknown status $status. See store_info.");
			$row['status'] = $status;
		}
		if (($v = $this->str($a, 'note', 5000)) !== NULL)
			$row['note'] = $this->plain($v, TRUE);
		if (!$row)
			throw new InvalidArgumentException('Give a status and/or a note.');

		$this->CI->db->update('orders', $row, array('id' => $o->id));

		// same as admin > order details and the app: the customer gets the status SMS
		$sms = FALSE;
		if ($status !== NULL && (int) $o->status !== $status && $this->bool($a, 'send_sms') !== FALSE) {
			send_sms($o->id);
			$sms = TRUE;
		}

		return array('updated' => array_keys($row), 'sms_sent_if_set_up' => $sms) + $this->order_out($this->find('orders', $o->id, 'Order'));
	}

	protected function order_out($o)
	{
		return array(
			'id' => (int) $o->id,
			'date' => date('Y-m-d H:i', (int) $o->date),
			'status' => (int) $o->status,
			'status_label' => $this->status_label($o->status),
			'customer' => array('name' => (string) $o->name, 'phone' => (string) $o->tele, 'city' => (string) $o->city, 'address' => (string) $o->address),
			'products' => $this->order_products($o),
			'coupon' => (string) $o->coupon,
			'shipping' => (float) $o->shipping,
			'total' => (float) $o->totalPrice,
			'currency' => (string) setting('currency'),
			'note' => (string) $o->note,
		);
	}

	/** The products of an order: [{id, title, qty, options}] */
	protected function order_products($o)
	{
		$out = array();
		foreach (json_decode((string) $o->products, TRUE) ?: array() as $p) {
			if (!is_array($p) || !isset($p['id']))
				continue;
			$product = $this->CI->m_p->findOneById('products', (int) $p['id']);
			$options = array();
			foreach (json_decode((string) ($p['options'] ?? ''), TRUE) ?: array() as $k => $v) {
				// option names are stored as hex(base64(name))
				$name = ctype_xdigit((string) $k) && strlen($k) % 2 === 0 ? base64_decode(hex2bin($k)) : $k;
				$options[] = array('option' => (string) $name, 'value' => is_scalar($v) ? (string) $v : json_encode($v));
			}
			$out[] = array('id' => (int) $p['id'], 'title' => $product ? (string) $product->title : '(deleted product)', 'qty' => (int) ($p['q'] ?? 1), 'options' => $options);
		}
		return $out;
	}

	protected function status_label($code)
	{
		$label = status((int) $code);
		return is_array($label) ? (string) $code : $label;
	}

	/*
	| -------------------------------------------------------------------
	| Landing pages
	| -------------------------------------------------------------------
	*/

	protected function tool_list_landing_pages(array $a)
	{
		$out = array();
		foreach ($this->CI->db->order_by('id', 'DESC')->get('landing_pages')->result() as $l)
			$out[] = array('id' => (int) $l->id, 'title' => (string) $l->title, 'url' => base_url('l/' . $l->slug), 'product_id' => (int) $l->product_id, 'price' => (float) $l->price);
		return array('landing_pages' => $out);
	}

	protected function tool_get_landing_page(array $a)
	{
		return $this->landing_out($this->find('landing_pages', $this->int($a, 'id', TRUE), 'Landing page'));
	}

	protected function tool_create_landing_page(array $a)
	{
		$row = $this->landing_in($a, TRUE);
		$row['slug'] = $this->slug('landing_pages', $row['title']);
		$this->CI->db->insert('landing_pages', $row);
		return array('created' => TRUE) + $this->landing_out($this->find('landing_pages', $this->CI->db->insert_id(), 'Landing page'));
	}

	protected function tool_update_landing_page(array $a)
	{
		$l = $this->find('landing_pages', $this->int($a, 'id', TRUE), 'Landing page');
		$row = $this->landing_in($a, FALSE);
		if ($row)
			$this->CI->db->update('landing_pages', $row, array('id' => $l->id));
		return array('updated' => $this->names($row, array('pixel' => 'facebook_pixels'))) + $this->landing_out($this->find('landing_pages', $l->id, 'Landing page'));
	}

	protected function tool_delete_landing_page(array $a)
	{
		return $this->delete_simple('landing_pages', $a, 'Landing page');
	}

	protected function landing_in(array $a, $create)
	{
		$row = array();
		if (($v = $this->str($a, 'title', 300, $create)) !== NULL)
			$row['title'] = $this->required($this->plain($v), 'title');
		if (($v = $this->int($a, 'product_id', $create)) !== NULL)
			$row['product_id'] = (int) $this->find('products', $v, 'Product')->id;
		foreach (array('price', 'old_price', 'price2', 'price3') as $k)
			if (($v = $this->num($a, $k, $create && $k === 'price')) !== NULL)
				$row[$k] = $v;
		foreach (array('header_color', 'btn_color') as $k) {
			if (($v = $this->str($a, $k, 20)) !== NULL) {
				if ($v !== '' && !preg_match('/^#[0-9a-f]{6}$/i', $v))
					throw new InvalidArgumentException("\"$k\" must be a color like #1a73e8.");
				$row[$k] = strtolower($v);
			}
		}
		if (array_key_exists('facebook_pixels', $a)) {
			// the page writes them into its JavaScript: digits only
			$ids = array();
			foreach ((array) $a['facebook_pixels'] as $p) {
				if (!is_scalar($p) || !preg_match('/^\d{5,20}$/', trim((string) $p)))
					throw new InvalidArgumentException('A Facebook pixel id is only digits.');
				$ids[] = trim((string) $p);
			}
			$row['pixel'] = implode('/', $ids);
		}
		if (($v = $this->str($a, 'content', 200000, $create)) !== NULL)
			$row['content'] = $this->html($v);
		if (array_key_exists('reviews', $a)) {
			if (!is_array($a['reviews']))
				throw new InvalidArgumentException('"reviews" must be a list.');
			$reviews = array();
			foreach (array_slice($a['reviews'], 0, 50) as $r) {
				$r = is_array($r) ? $r : array();
				$review = array(
					'image' => !empty($r['image']) && is_string($r['image']) ? $this->image($r['image'], 'uploads') : '',
					'name' => mb_substr($this->plain((string) ($r['name'] ?? '')), 0, 60),
					'text' => mb_substr($this->plain((string) ($r['text'] ?? '')), 0, 1000),
					'city' => mb_substr($this->plain((string) ($r['city'] ?? '')), 0, 60),
				);
				if ($review['text'] !== '' || $review['name'] !== '')
					$reviews[] = $review;
			}
			$row['reviews'] = json_encode($reviews, JSON_UNESCAPED_UNICODE);
		}
		if ($create)
			$row += array('reviews' => '[]', 'pixel' => '');
		return $row;
	}

	protected function landing_out($l)
	{
		$reviews = array();
		foreach (json_decode((string) $l->reviews, TRUE) ?: array() as $r)
			$reviews[] = array('name' => (string) ($r['name'] ?? ''), 'city' => (string) ($r['city'] ?? ''), 'text' => (string) ($r['text'] ?? ''), 'image' => !empty($r['image']) ? base_url('uploads/' . $r['image']) : NULL);

		return array(
			'id' => (int) $l->id,
			'title' => (string) $l->title,
			'url' => base_url('l/' . $l->slug),
			'product_id' => (int) $l->product_id,
			'price' => (float) $l->price,
			'old_price' => (float) $l->old_price,
			'price2' => (float) $l->price2,
			'price3' => (float) $l->price3,
			'header_color' => (string) $l->header_color,
			'btn_color' => (string) $l->btn_color,
			'facebook_pixels' => array_values(array_filter(array_map('trim', explode('/', (string) $l->pixel)), 'strlen')),
			'content' => (string) $l->content,
			'reviews' => $reviews,
		);
	}

	/*
	| -------------------------------------------------------------------
	| Reviews
	| -------------------------------------------------------------------
	*/

	protected function tool_list_reviews(array $a)
	{
		$db = $this->CI->db;
		$product = $this->int($a, 'product_id');
		$pending = $this->bool($a, 'pending');

		$filter = function () use ($db, $product, $pending) {
			$db->from('reviews');
			if ($product)
				$db->where('product_id', $product);
			if ($pending)
				$db->where('ac', 0);
		};

		$filter();
		$total = $db->count_all_results();
		list($limit, $offset) = $this->paging($a);
		$filter();

		$out = array();
		foreach ($db->order_by('date', 'DESC')->limit($limit, $offset)->get()->result() as $r)
			$out[] = array('id' => (int) $r->id, 'product_id' => (int) $r->product_id, 'name' => (string) $r->name, 'rating' => (int) $r->rating,
				'comment' => (string) $r->comment, 'date' => (string) $r->date, 'approved' => (bool) $r->ac);
		return array('total' => $total, 'offset' => $offset, 'reviews' => $out);
	}

	protected function tool_moderate_review(array $a)
	{
		$r = $this->find('reviews', $this->int($a, 'id', TRUE), 'Review');
		$action = $this->str($a, 'action', 10, TRUE);

		if ($action === 'approve') {
			$this->CI->db->update('reviews', array('ac' => 1), array('id' => $r->id));
			return array('approved' => (int) $r->id);
		}
		if ($action === 'delete') {
			$this->CI->db->delete('reviews', array('id' => $r->id));
			return array('deleted' => (int) $r->id);
		}
		throw new InvalidArgumentException('"action" is approve or delete.');
	}

	/*
	| -------------------------------------------------------------------
	| Images
	| -------------------------------------------------------------------
	*/

	/** A list of image inputs as the comma separated file names of products.images */
	protected function images(array $a, $key)
	{
		$v = $a[$key];
		if (is_string($v))
			$v = $v === '' ? array() : array($v);
		if (!is_array($v))
			throw new InvalidArgumentException("\"$key\" must be a list of images.");
		if (count($v) > 20)
			throw new InvalidArgumentException('At most 20 images.');

		$files = array();
		foreach ($v as $one)
			$files[] = $this->image(is_string($one) ? $one : '', 'uploads');
		return implode(',', $files);
	}

	/**
	 * Stores one image input in uploads/ (or images/) and returns its file name.
	 * An existing file name, or this store's own address of it, is kept as it is.
	 */
	protected function image($v, $folder)
	{
		$v = trim((string) $v);
		if ($v === '')
			throw new InvalidArgumentException('An image is empty.');

		$own = rtrim(base_url($folder), '/') . '/';
		if (strpos($v, $own) === 0)
			$v = substr($v, strlen($own));
		if (preg_match('/^[a-zA-Z0-9_-]+\.(jpe?g|png|gif|webp)$/i', $v)) {
			if (!is_file(FCPATH . $folder . '/' . $v))
				throw new InvalidArgumentException("There is no image $v in the store. Upload it with upload_image.");
			return $v;
		}

		if (preg_match('#^data:image/[a-z+.-]+;base64,#i', $v)) {
			$bytes = base64_decode(substr($v, strpos($v, ',') + 1), TRUE);
		} elseif (preg_match('#^https?://#i', $v)) {
			$bytes = $this->download($v);
		} else {
			// plain base64 without the data: prefix
			$bytes = base64_decode($v, TRUE);
			if ($bytes === FALSE || strlen($bytes) < 100)
				throw new InvalidArgumentException('An image must be a URL, a data: URL or a file name from upload_image.');
		}

		if ($bytes === FALSE || $bytes === '')
			throw new InvalidArgumentException('The image could not be read.');
		if (strlen($bytes) > self::MAX_IMAGE)
			throw new InvalidArgumentException('The image is larger than 15 MB.');

		return $folder === 'uploads' ? $this->save_upload($bytes) : $this->save_square($bytes);
	}

	/** Category and collection images: 400x400 webp in images/, like the admin forms */
	protected function square_image($v)
	{
		return trim((string) $v) === '' ? '' : $this->image($v, 'images');
	}

	protected function decode_image($bytes)
	{
		$size = @getimagesizefromstring($bytes);
		if (!$size || !in_array($size[2], array(IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP), TRUE))
			throw new InvalidArgumentException('The image must be a JPG, PNG, GIF or WEBP.');
		// GD needs about 5 bytes per pixel: refuse what would run out of memory
		if ($size[0] * $size[1] > 36000000)
			throw new InvalidArgumentException('The image is too large (more than 6000 x 6000 pixels).');

		$im = @imagecreatefromstring($bytes);
		if (!$im)
			throw new InvalidArgumentException('The image could not be read.');

		// transparent parts become white
		$out = imagecreatetruecolor(imagesx($im), imagesy($im));
		imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
		imagecopy($out, $im, 0, 0, 0, 0, imagesx($im), imagesy($im));
		return $out;
	}

	/** A product image: JPG in uploads/ with the sizes the themes use */
	protected function save_upload($bytes)
	{
		$im = $this->decode_image($bytes);
		$name = bin2hex(random_bytes(16)) . '.jpg';
		$path = FCPATH . 'uploads/' . $name;
		if (!imagejpeg($im, $path, 90))
			throw new RuntimeException('The image could not be saved: the uploads folder must be writable.');
		make_image_sizes($path);
		return $name;
	}

	protected function save_square($bytes)
	{
		$im = $this->decode_image($bytes);
		$base = bin2hex(random_bytes(16));
		$path = FCPATH . 'images/' . $base . '.jpg';
		if (!imagejpeg($im, $path, 90))
			throw new RuntimeException('The image could not be saved: the images folder must be writable.');
		$this->CI->image_l->load($path)->resize(400, 400)->save_pa('', '', TRUE);
		@unlink($path);
		return $base . '.webp';
	}

	/**
	 * Downloads an image from a public address. Addresses of the server's own
	 * network (localhost, 10.x, 192.168.x, cloud metadata...) are refused, on
	 * every redirect too.
	 */
	protected function download($url)
	{
		for ($hop = 0; $hop < 4; $hop++) {
			$parts = parse_url($url);
			$host = $parts['host'] ?? '';
			$scheme = strtolower($parts['scheme'] ?? '');
			if (!in_array($scheme, array('http', 'https'), TRUE) || $host === '')
				throw new InvalidArgumentException("Not an image address: $url");

			$ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
			if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))
				throw new InvalidArgumentException("The image address $host is not public.");
			$port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

			$bytes = '';
			$ch = curl_init($url);
			curl_setopt_array($ch, array(
				CURLOPT_RETURNTRANSFER => FALSE,
				CURLOPT_FOLLOWLOCATION => FALSE,
				CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
				// connect to the address that was checked, not a second DNS answer
				CURLOPT_RESOLVE => array("$host:$port:$ip"),
				CURLOPT_CONNECTTIMEOUT => 10,
				CURLOPT_TIMEOUT => 30,
				CURLOPT_USERAGENT => 'hobrtEcom-MCP/1.0',
				CURLOPT_HEADER => FALSE,
				CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$bytes) {
					$bytes .= $chunk;
					return strlen($bytes) > self::MAX_IMAGE ? 0 : strlen($chunk);
				},
			));
			curl_exec($ch);
			$code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
			$next = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
			$error = curl_error($ch);
			curl_close($ch);

			if (strlen($bytes) > self::MAX_IMAGE)
				throw new InvalidArgumentException('The image is larger than 15 MB.');
			if ($code >= 300 && $code < 400 && $next !== '') {
				$url = $next;
				continue;
			}
			if ($code !== 200)
				throw new InvalidArgumentException("The image could not be downloaded ($url: " . ($error ?: "HTTP $code") . ').');
			return $bytes;
		}
		throw new InvalidArgumentException("Too many redirects for $url");
	}

	protected function image_list($images)
	{
		$out = array();
		foreach (array_filter(explode(',', (string) $images)) as $f)
			$out[] = array('file' => $f, 'url' => base_url('uploads/' . $f));
		return $out;
	}

	protected function first_image_url($images)
	{
		$list = $this->image_list($images);
		return $list ? $list[0]['url'] : NULL;
	}

	/*
	| -------------------------------------------------------------------
	| Arguments
	| -------------------------------------------------------------------
	*/

	/** A string argument, NULL when it was not given */
	protected function str(array $a, $k, $max, $required = FALSE)
	{
		if (!array_key_exists($k, $a) || $a[$k] === NULL) {
			if ($required)
				throw new InvalidArgumentException("\"$k\" is required.");
			return NULL;
		}
		if (!is_scalar($a[$k]))
			throw new InvalidArgumentException("\"$k\" must be text.");
		$v = trim((string) $a[$k]);
		if (mb_strlen($v) > $max)
			throw new InvalidArgumentException("\"$k\" is longer than $max characters.");
		return $v;
	}

	protected function int(array $a, $k, $required = FALSE)
	{
		if (!array_key_exists($k, $a) || $a[$k] === NULL || $a[$k] === '') {
			if ($required)
				throw new InvalidArgumentException("\"$k\" is required.");
			return NULL;
		}
		$v = filter_var($a[$k], FILTER_VALIDATE_INT);
		if ($v === FALSE)
			throw new InvalidArgumentException("\"$k\" must be a whole number.");
		return $v;
	}

	protected function num(array $a, $k, $required = FALSE)
	{
		if (!array_key_exists($k, $a) || $a[$k] === NULL || $a[$k] === '') {
			if ($required)
				throw new InvalidArgumentException("\"$k\" is required.");
			return NULL;
		}
		$v = is_string($a[$k]) ? str_replace(',', '.', trim($a[$k])) : $a[$k];
		if (!is_numeric($v) || $v < 0)
			throw new InvalidArgumentException("\"$k\" must be a number of 0 or more.");
		return round((float) $v, 2);
	}

	protected function bool(array $a, $k)
	{
		if (!array_key_exists($k, $a) || $a[$k] === NULL)
			return NULL;
		$v = filter_var($a[$k], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
		if ($v === NULL)
			throw new InvalidArgumentException("\"$k\" must be true or false.");
		return $v;
	}

	/** YYYY-MM-DD, NULL when not given */
	protected function date(array $a, $k, $required = FALSE)
	{
		$v = $this->str($a, $k, 10, $required);
		if ($v === NULL || $v === '')
			return $required ? $this->required($v, $k) : NULL;
		$d = DateTime::createFromFormat('!Y-m-d', $v);
		if (!$d || $d->format('Y-m-d') !== $v)
			throw new InvalidArgumentException("\"$k\" must be a date like 2026-12-31.");
		return $v;
	}

	protected function paging(array $a)
	{
		return array($this->between($this->int($a, 'limit') ?? 20, 1, 100, 'limit'), max(0, (int) $this->int($a, 'offset')));
	}

	protected function between($v, $min, $max, $k)
	{
		if ($v < $min || $v > $max)
			throw new InvalidArgumentException("\"$k\" must be between $min and $max.");
		return $v;
	}

	protected function required($v, $k)
	{
		if ($v === NULL || $v === '')
			throw new InvalidArgumentException("\"$k\" can not be empty.");
		return $v;
	}

	/** Plain text: no tags, one line unless $lines */
	protected function plain($v, $lines = FALSE)
	{
		$v = strip_tags((string) $v);
		return trim($lines ? preg_replace('/[ \t]+/u', ' ', $v) : preg_replace('/\s+/u', ' ', $v));
	}

	/**
	 * HTML the store shows as it is: the usual text tags, without scripts,
	 * event attributes (onclick...) or javascript: addresses.
	 */
	protected function html($v)
	{
		$v = (string) $v;
		$v = preg_replace('#<(' . self::DROP_TAGS . ')\b[^>]*>.*?</\1\s*>#is', '', $v);
		$v = preg_replace('#<(' . self::DROP_TAGS . ')\b[^>]*>#i', '', $v);
		$v = strip_tags($v, self::HTML_TAGS);

		return trim(preg_replace_callback('#<([a-z][a-z0-9]*)\b([^>]*)>#i', function ($m) {
			$keep = '';
			preg_match_all('#([a-z][a-z0-9_-]*)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', $m[2], $attrs, PREG_SET_ORDER);
			foreach ($attrs as $at) {
				$name = strtolower($at[1]);
				$value = trim($at[2], '"\'');
				if (!in_array($name, array('class', 'href', 'src', 'alt', 'title', 'target', 'rel', 'style', 'width', 'height', 'colspan', 'rowspan', 'dir', 'align', 'color', 'size', 'face'), TRUE))
					continue;
				$decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
				if (in_array($name, array('href', 'src'), TRUE) && preg_match('#^\s*(javascript|vbscript|data):#i', preg_replace('/[\x00-\x20]+/', '', $decoded)))
					continue;
				if ($name === 'style' && preg_match('#expression\s*\(|javascript:|url\s*\(#i', $decoded))
					continue;
				$keep .= ' ' . $name . '="' . htmlspecialchars($decoded, ENT_QUOTES, 'UTF-8') . '"';
			}
			$self = substr(rtrim($m[2]), -1) === '/' ? ' /' : '';
			return '<' . strtolower($m[1]) . $keep . $self . '>';
		}, $v));
	}

	/*
	| -------------------------------------------------------------------
	| Rows
	| -------------------------------------------------------------------
	*/

	protected function find($table, $id, $what)
	{
		$row = $id ? $this->CI->m_p->findOneById($table, (int) $id) : NULL;
		if (!$row)
			throw new InvalidArgumentException("$what $id was not found.");
		return $row;
	}

	/** A unique address name from the title (the row's own one doesn't count) */
	protected function slug($table, $title, $except = 0)
	{
		$base = trim(url_title(convert_accented_characters((string) $title), '-', TRUE), '-');
		if ($base === '')
			$base = rtrim($table === 'cats' ? 'category' : $table, 's');
		$slug = $base;
		for ($i = 2; $this->CI->db->where('slug', $slug)->where('id !=', (int) $except)->count_all_results($table); $i++)
			$slug = "$base-$i";
		return $slug;
	}

	/** The changed columns under the names the tools use */
	protected function names(array $row, array $map)
	{
		return array_values(array_map(function ($col) use ($map) {
			return $map[$col] ?? $col;
		}, array_keys(array_diff_key($row, array('slug' => 1)))));
	}

	/** id => {id, title} */
	protected function category_names()
	{
		static $cats = NULL;
		if ($cats === NULL) {
			$cats = array();
			foreach ($this->CI->db->select('id, title')->get('cats')->result() as $c)
				$cats[(int) $c->id] = array('id' => (int) $c->id, 'title' => (string) $c->title);
		}
		return $cats;
	}
}
