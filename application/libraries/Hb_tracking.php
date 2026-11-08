<?php
defined('BASEPATH') or exit('No direct script access allowed');
/**
 * @author hobrt.me
 * @file Hb_tracking.php
 * @package hobrtEcom
 *
 * Ad tracking, in the browser and from the server (admin > Tracking):
 *
 *   Facebook  pixel (fbq)          + Conversions API
 *   TikTok    pixel (ttq)          + Events API
 *   Google    Tag Manager / GA4    + GA4 Measurement Protocol (purchases)
 *
 * Controllers call event() for ViewContent, AddToCart, InitiateCheckout and
 * Purchase. The browser part is printed by head() (the themes call
 * tracking_head() in <head>), the server part is sent after the visitor has
 * the page (shutdown). Both carry the same event id, so Facebook and TikTok
 * count the event once; GA4 counts a purchase once by its transaction id,
 * which is why only purchases go to GA4 from the server.
 *
 * A server event also reaches the ad platform when the browser pixel is
 * blocked (ad blockers, iOS), and it carries the customer's phone (hashed)
 * for better matching. Facebook and TikTok need an access token per pixel;
 * a pixel without one stays browser only.
 */
class Hb_tracking
{
	const FB_API = 'https://graph.facebook.com/v24.0/';
	const TT_API = 'https://business-api.tiktok.com/open_api/v1.3/event/track/';
	const GA_API = 'https://www.google-analytics.com/mp/collect';

	/** our event name => Facebook, TikTok, GA4 */
	const NAMES = array(
		'ViewContent' => array('ViewContent', 'ViewContent', 'view_item'),
		'AddToCart' => array('AddToCart', 'AddToCart', 'add_to_cart'),
		'InitiateCheckout' => array('InitiateCheckout', 'InitiateCheckout', 'begin_checkout'),
		'Purchase' => array('Purchase', 'CompletePayment', 'purchase'),
	);

	/** visitors that are robots: no server events for them (a real order is always sent) */
	const BOTS = '/bot|crawl|spider|slurp|facebookexternalhit|headless|lighthouse|pingdom|preview|curl|wget|python|scrapy/i';

	/** @var CI_Controller */
	protected $CI;

	protected $config;

	/** Facebook pixel ids of this page (a landing page can have its own) */
	protected $fb_ids;

	/** events printed by head() */
	protected $browser = array();

	/** requests sent at shutdown */
	protected $outbox = array();

	public function __construct()
	{
		$this->CI = &get_instance();
		$this->config = self::load();
		$this->fb_ids = array_column($this->config['fb'], 'id');
		$this->click_ids();
	}

	/*
	| -------------------------------------------------------------------
	| Settings (hb_meta "tracking", pixel ids also in settings.fbpixel and
	| settings.tiktok_pixel for older themes)
	| -------------------------------------------------------------------
	*/

	public static function defaults()
	{
		return array(
			'fb' => array(), 'fb_test' => '',
			'tt' => array(), 'tt_test' => '',
			'gtm' => '', 'ga4' => '', 'ga4_secret' => '',
			'country' => 'MA', 'phone_code' => '212',
		);
	}

	public static function load()
	{
		$CI = &get_instance();
		$row = $CI->db->select('v')->where('k', 'tracking')->get('hb_meta')->row();
		$saved = $row ? json_decode((string) $row->v, TRUE) : NULL;
		if (is_array($saved))
			return array_merge(self::defaults(), $saved);

		// before this page existed: the ids typed in admin > settings
		$c = self::defaults();
		foreach (array('fb' => 'fbpixel', 'tt' => 'tiktok_pixel') as $k => $column)
			foreach (preg_split('/[\s,\/]+/', (string) setting($column), -1, PREG_SPLIT_NO_EMPTY) as $id)
				$c[$k][] = array('id' => $id, 'token' => '');
		return $c;
	}

	/**
	 * Saves the admin form; an empty token field keeps the saved token.
	 * @return array the saved settings
	 */
	public static function save(array $post)
	{
		$old = self::load();
		$c = self::defaults();

		foreach (array('fb' => '/^\d{5,20}$/', 'tt' => '/^[A-Z0-9]{10,30}$/') as $k => $pattern) {
			$tokens = array_column($old[$k], 'token', 'id');
			foreach ((array) ($post[$k] ?? array()) as $row) {
				$id = trim((string) ($row['id'] ?? ''));
				if ($k === 'tt')
					$id = strtoupper($id);
				if (!preg_match($pattern, $id))
					continue;
				$token = trim((string) ($row['token'] ?? ''));
				if (!empty($row['forget']))
					$token = '';
				elseif ($token === '')
					$token = (string) ($tokens[$id] ?? '');
				$c[$k][$id] = array('id' => $id, 'token' => mb_substr($token, 0, 600));
			}
			$c[$k] = array_values($c[$k]);
		}

		$clean = function ($v, $pattern) {
			$v = trim((string) $v);
			return preg_match($pattern, $v) ? $v : '';
		};
		$c['fb_test'] = $clean($post['fb_test'] ?? '', '/^[A-Za-z0-9]{1,40}$/');
		$c['tt_test'] = $clean($post['tt_test'] ?? '', '/^[A-Za-z0-9]{1,40}$/');
		$c['gtm'] = strtoupper($clean($post['gtm'] ?? '', '/^GTM-[A-Za-z0-9]{4,12}$/i'));
		$c['ga4'] = strtoupper($clean($post['ga4'] ?? '', '/^G-[A-Za-z0-9]{4,15}$/i'));
		$secret = trim((string) ($post['ga4_secret'] ?? ''));
		$c['ga4_secret'] = !empty($post['ga4_secret_forget']) ? '' : ($secret !== '' ? mb_substr($secret, 0, 100) : $old['ga4_secret']);
		$c['country'] = strtoupper($clean($post['country'] ?? '', '/^[A-Za-z]{2}$/')) ?: 'MA';
		$c['phone_code'] = $clean($post['phone_code'] ?? '', '/^\d{1,4}$/') ?: '212';

		$CI = &get_instance();
		$CI->db->replace('hb_meta', array('k' => 'tracking', 'v' => json_encode($c, JSON_UNESCAPED_UNICODE)));
		$CI->db->update('settings', array(
			'fbpixel' => implode("\n", array_column($c['fb'], 'id')),
			'tiktok_pixel' => implode("\n", array_column($c['tt'], 'id')),
		));
		return $c;
	}

	public function settings()
	{
		return $this->config;
	}

	/** A landing page with its own Facebook pixels: only those, on the page and from the server */
	public function use_fb_pixels(array $ids)
	{
		$ids = array_values(array_filter(array_map('trim', $ids), function ($id) {
			return preg_match('/^\d{5,20}$/', $id);
		}));
		if ($ids)
			$this->fb_ids = $ids;
	}

	/*
	| -------------------------------------------------------------------
	| Events
	| -------------------------------------------------------------------
	*/

	/**
	 * One event, for the browser and the server.
	 *
	 * @param string $name ViewContent, AddToCart, InitiateCheckout or Purchase
	 * @param array  $d    items => [[id, title, price, qty]], value, order_id,
	 *                     customer => [name, phone, city], url
	 * @param bool   $browser FALSE when no page follows (a redirect, an AJAX answer)
	 * @return array the event as hbTrack() takes it (for a later page or an AJAX answer)
	 */
	public function event($name, array $d, $browser = TRUE)
	{
		$names = self::NAMES[$name];
		$id = isset($d['order_id']) ? 'order_' . (int) $d['order_id'] : substr(strtolower($name), 0, 4) . '_' . bin2hex(random_bytes(8));
		$items = array_values($d['items'] ?? array());
		$value = round((float) ($d['value'] ?? array_sum(array_map(function ($i) {
			return $i['price'] * $i['qty'];
		}, $items))), 2);
		$currency = (string) setting('currency');

		$e = array(
			'id' => $id,
			'fb' => array($names[0], array_filter(array(
				'currency' => $currency,
				'value' => $value,
				'content_type' => 'product',
				'content_ids' => array_map('strval', array_column($items, 'id')),
				'contents' => array_map(function ($i) {
					return array('id' => (string) $i['id'], 'quantity' => (int) $i['qty'], 'item_price' => (float) $i['price']);
				}, $items),
				'num_items' => array_sum(array_column($items, 'qty')),
				'order_id' => isset($d['order_id']) ? (string) $d['order_id'] : NULL,
			), function ($v) {
				return $v !== NULL;
			})),
			'tt' => array($names[1], array(
				'currency' => $currency,
				'value' => $value,
				'content_type' => 'product',
				'contents' => array_map(function ($i) {
					return array('content_id' => (string) $i['id'], 'content_name' => (string) $i['title'], 'quantity' => (int) $i['qty'], 'price' => (float) $i['price']);
				}, $items),
			)),
			'ga' => array($names[2], array_filter(array(
				'transaction_id' => isset($d['order_id']) ? (string) $d['order_id'] : NULL,
				'currency' => $currency,
				'value' => $value,
				'items' => array_map(function ($i) {
					return array('item_id' => (string) $i['id'], 'item_name' => (string) $i['title'], 'price' => (float) $i['price'], 'quantity' => (int) $i['qty']);
				}, $items),
			), function ($v) {
				return $v !== NULL;
			})),
		);

		if ($browser)
			$this->browser[] = $e;

		$robot = preg_match(self::BOTS, (string) $this->CI->input->user_agent()) || (string) $this->CI->input->user_agent() === '';
		if ($name === 'Purchase' || !$robot)
			$this->server($name, $e, $d);

		return $e;
	}

	/** The browser part of an event sent earlier from the server (thanks page): same id, so it is counted once */
	public function browser_event(array $e)
	{
		$this->browser[] = $e;
	}

	/** The server requests of one event */
	protected function server($name, array $e, array $d)
	{
		$c = $this->config;
		$now = time();
		$url = (string) ($d['url'] ?? current_url());
		$ip = $this->CI->input->ip_address();
		$ua = (string) $this->CI->input->user_agent();
		$customer = $d['customer'] ?? array();

		$phone = $this->phone($customer['phone'] ?? '');
		$hash = function ($v) {
			$v = mb_strtolower(trim((string) $v), 'UTF-8');
			return $v === '' ? NULL : hash('sha256', $v);
		};
		$names = preg_split('/\s+/u', trim((string) ($customer['name'] ?? '')), 2);

		// Facebook: one request per pixel that has a token
		$tokens = array_column($c['fb'], 'token', 'id');
		$user = array_filter(array(
			'client_ip_address' => $ip,
			'client_user_agent' => $ua,
			'fbp' => $this->cookie('_fbp'),
			'fbc' => $this->cookie('_fbc'),
			'ph' => $phone ? array(hash('sha256', $phone)) : NULL,
			'external_id' => $phone ? array(hash('sha256', $phone)) : NULL,
			'fn' => $names[0] !== '' ? array($hash($names[0])) : NULL,
			'ln' => isset($names[1]) ? array($hash($names[1])) : NULL,
			'ct' => !empty($customer['city']) ? array($hash(preg_replace('/\s+/u', '', (string) $customer['city']))) : NULL,
			'country' => $phone ? array($hash($c['country'])) : NULL,
		));
		foreach ($this->fb_ids as $pixel) {
			if (empty($tokens[$pixel]))
				continue;
			$this->outbox[] = array('fb', $name, self::FB_API . $pixel . '/events?access_token=' . rawurlencode($tokens[$pixel]), array(), array_filter(array(
				'data' => array(array(
					'event_name' => $e['fb'][0],
					'event_time' => $now,
					'event_id' => $e['id'],
					'action_source' => 'website',
					'event_source_url' => $url,
					'user_data' => $user,
					'custom_data' => $e['fb'][1],
				)),
				'test_event_code' => $c['fb_test'] ?: NULL,
			)));
		}

		// TikTok: one request per pixel that has a token
		foreach ($c['tt'] as $pixel) {
			if ($pixel['token'] === '')
				continue;
			$this->outbox[] = array('tt', $name, self::TT_API, array('Access-Token: ' . $pixel['token']), array_filter(array(
				'event_source' => 'web',
				'event_source_id' => $pixel['id'],
				'test_event_code' => $c['tt_test'] ?: NULL,
				'data' => array(array(
					'event' => $e['tt'][0],
					'event_time' => $now,
					'event_id' => $e['id'],
					'user' => array_filter(array(
						'phone' => $phone ? hash('sha256', '+' . $phone) : NULL,
						'external_id' => $phone ? hash('sha256', $phone) : NULL,
						'ttclid' => $this->CI->input->get('ttclid') ?: $this->cookie('ttclid'),
						'ttp' => $this->cookie('_ttp'),
						'ip' => $ip,
						'user_agent' => $ua,
					)),
					'properties' => $e['tt'][1],
					'page' => array('url' => $url, 'referrer' => (string) $this->CI->input->server('HTTP_REFERER')),
				)),
			)));
		}

		// GA4: purchases only (counted once by transaction id with the browser tag)
		if ($name === 'Purchase' && $c['ga4'] && $c['ga4_secret']) {
			$this->outbox[] = array('ga', $name, self::GA_API . '?measurement_id=' . rawurlencode($c['ga4']) . '&api_secret=' . rawurlencode($c['ga4_secret']), array(), array_filter(array(
				'client_id' => $this->ga_client_id(),
				'user_data' => $phone ? array('sha256_phone_number' => array(hash('sha256', '+' . $phone))) : NULL,
				'events' => array(array('name' => 'purchase', 'params' => $e['ga'][1] + array('engagement_time_msec' => 1))),
			)));
		}

		if ($this->outbox)
			$this->send_later();
	}

	/*
	| -------------------------------------------------------------------
	| Browser
	| -------------------------------------------------------------------
	*/

	/** The tags for <head>: Tag Manager, the pixels with PageView, and this page's events */
	public function head()
	{
		$c = $this->config;
		$js = function ($v) {
			return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
		};
		$out = "\n<!-- tracking (admin > Tracking) -->\n<script>window.dataLayer=window.dataLayer||[];";

		$out .= "window.hbTrack=function(e){if(!e)return;"
			. "if(window.fbq&&e.fb)fbq('track',e.fb[0],e.fb[1],{eventID:e.id});"
			. "if(window.ttq&&e.tt)ttq.track(e.tt[0],e.tt[1],{event_id:e.id});"
			. "if(e.ga){dataLayer.push({ecommerce:null});dataLayer.push({event:e.ga[0],event_id:e.id,ecommerce:e.ga[1]});}};"
			// add to cart answers carry their event (every theme adds with jQuery)
			. "document.addEventListener('DOMContentLoaded',function(){if(window.jQuery)jQuery(document).ajaxSuccess(function(ev,xhr,s){"
			. "if(!/ajax\\/addToCart/i.test(s.url||''))return;try{hbTrack(JSON.parse(xhr.responseText).track);}catch(x){}});});</script>\n";

		if ($c['gtm'])
			$out .= "<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer'," . $js($c['gtm']) . ");</script>\n";
		elseif ($c['ga4'])
			$out .= '<script async src="https://www.googletagmanager.com/gtag/js?id=' . rawurlencode($c['ga4']) . '"></script>'
				. "<script>function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config'," . $js($c['ga4']) . ");</script>\n";

		if ($this->fb_ids) {
			$out .= "<script>!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');";
			foreach ($this->fb_ids as $id)
				$out .= "fbq('init'," . $js($id) . ");";
			$out .= "fbq('track','PageView');</script>\n";
		}

		if ($c['tt']) {
			$out .= "<script>!function(w,d,t){w.TiktokAnalyticsObject=t;var ttq=w[t]=w[t]||[];ttq.methods=['page','track','identify','instances','debug','on','off','once','ready','alias','group','enableCookie','disableCookie','holdConsent','revokeConsent','grantConsent'],ttq.setAndDefer=function(t,e){t[e]=function(){t.push([e].concat(Array.prototype.slice.call(arguments,0)))}};for(var i=0;i<ttq.methods.length;i++)ttq.setAndDefer(ttq,ttq.methods[i]);ttq.instance=function(t){for(var e=ttq._i[t]||[],n=0;n<ttq.methods.length;n++)ttq.setAndDefer(e,ttq.methods[n]);return e},ttq.load=function(e,n){var r='https://analytics.tiktok.com/i18n/pixel/events.js';ttq._i=ttq._i||{},ttq._i[e]=[],ttq._i[e]._u=r,ttq._t=ttq._t||{},ttq._t[e]=+new Date,ttq._o=ttq._o||{},ttq._o[e]=n||{};var o=d.createElement('script');o.type='text/javascript',o.async=!0,o.src=r+'?sdkid='+e+'&lib='+t;var a=d.getElementsByTagName('script')[0];a.parentNode.insertBefore(o,a)};";
			foreach ($c['tt'] as $p)
				$out .= 'ttq.load(' . $js($p['id']) . ');';
			$out .= "ttq.page();}(window,document,'ttq');</script>\n";
		}

		if ($this->browser) {
			$out .= '<script>';
			foreach ($this->browser as $e)
				$out .= 'hbTrack(' . $js($e) . ');';
			$out .= "</script>\n";
			$this->browser = array();
		}

		return $out;
	}

	/*
	| -------------------------------------------------------------------
	| Sending
	| -------------------------------------------------------------------
	*/

	protected function send_later()
	{
		static $registered = FALSE;
		if ($registered)
			return;
		$registered = TRUE;

		register_shutdown_function(function () {
			// the visitor already has the page (PHP-FPM): the requests don't slow it down
			if (function_exists('fastcgi_finish_request'))
				fastcgi_finish_request();
			$this->send($this->outbox);
			$this->outbox = array();
		});
	}

	/**
	 * Sends requests in parallel, 5 seconds at most.
	 * @return array [platform, event, HTTP code, answer] per request
	 */
	protected function send(array $requests)
	{
		if (!$requests || !function_exists('curl_multi_init'))
			return array();

		$mh = curl_multi_init();
		$handles = array();
		foreach ($requests as $i => $r) {
			$ch = curl_init($r[2]);
			curl_setopt_array($ch, array(
				CURLOPT_POST => TRUE,
				CURLOPT_POSTFIELDS => json_encode($r[4], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
				CURLOPT_HTTPHEADER => array_merge(array('Content-Type: application/json'), $r[3]),
				CURLOPT_RETURNTRANSFER => TRUE,
				CURLOPT_CONNECTTIMEOUT => 3,
				CURLOPT_TIMEOUT => 5,
			));
			curl_multi_add_handle($mh, $ch);
			$handles[$i] = $ch;
		}

		do {
			$status = curl_multi_exec($mh, $running);
			if ($running)
				curl_multi_select($mh, 1);
		} while ($running && $status === CURLM_OK);

		$out = array();
		foreach ($handles as $i => $ch) {
			$code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
			$body = (string) curl_multi_getcontent($ch);
			$error = curl_error($ch);
			curl_multi_remove_handle($mh, $ch);
			curl_close($ch);

			// TikTok answers 200 with a code inside
			$tt = $requests[$i][0] === 'tt' ? json_decode($body, TRUE) : NULL;
			$ok = $code >= 200 && $code < 300 && (!is_array($tt) || (int) ($tt['code'] ?? 0) === 0);
			if (!$ok)
				log_message('error', 'tracking ' . $requests[$i][0] . ' ' . $requests[$i][1] . ': ' . ($error ?: "HTTP $code " . mb_substr($body, 0, 500)));
			$out[] = array('platform' => $requests[$i][0], 'event' => $requests[$i][1], 'ok' => $ok, 'http' => $code, 'answer' => $error ?: mb_substr($body, 0, 1000));
		}
		curl_multi_close($mh);
		return $out;
	}

	/**
	 * Admin > Tracking > Send a test event: a ViewContent (and a GA4 validation)
	 * sent right away, with the answers of the platforms.
	 */
	public function test()
	{
		$this->event('ViewContent', array('items' => array(array('id' => 'test', 'title' => 'Test product', 'price' => 1, 'qty' => 1)), 'url' => base_url()), FALSE);
		$requests = $this->outbox;
		$this->outbox = array();

		$c = $this->config;
		if ($c['ga4'] && $c['ga4_secret'])
			$requests[] = array('ga', 'purchase (validation only)', 'https://www.google-analytics.com/debug/mp/collect?measurement_id=' . rawurlencode($c['ga4']) . '&api_secret=' . rawurlencode($c['ga4_secret']), array(),
				array('client_id' => $this->ga_client_id(), 'events' => array(array('name' => 'purchase', 'params' => array('transaction_id' => 'test', 'currency' => (string) setting('currency'), 'value' => 1)))));

		return $this->send($requests);
	}

	/*
	| -------------------------------------------------------------------
	| Visitor
	| -------------------------------------------------------------------
	*/

	/**
	 * Keeps the ad click ids of the visit (fbclid, ttclid) in first-party
	 * cookies, and gives the visitor a Facebook browser id the pixel reuses.
	 */
	protected function click_ids()
	{
		if (is_cli() || headers_sent())
			return;

		$ms = (int) round(microtime(TRUE) * 1000);
		$fbclid = (string) $this->CI->input->get('fbclid');
		if ($this->fb_ids && preg_match('/^[\w-]{10,500}$/', $fbclid)) {
			$fbc = $this->cookie('_fbc');
			if (!$fbc || substr($fbc, -strlen($fbclid)) !== $fbclid)
				$this->set_cookie('_fbc', "fb.1.$ms.$fbclid", 90);
		}
		if ($this->fb_ids && !$this->cookie('_fbp'))
			$this->set_cookie('_fbp', "fb.1.$ms." . random_int(1000000000, 2147483647), 90);

		$ttclid = (string) $this->CI->input->get('ttclid');
		if ($this->config['tt'] && preg_match('/^[\w-]{10,500}$/', $ttclid))
			$this->set_cookie('ttclid', $ttclid, 30);
	}

	protected function set_cookie($name, $value, $days)
	{
		setcookie($name, $value, array('expires' => time() + $days * 86400, 'path' => '/', 'secure' => is_https(), 'samesite' => 'Lax'));
		$_COOKIE[$name] = $value;
	}

	protected function cookie($name)
	{
		$v = $_COOKIE[$name] ?? '';
		return is_string($v) && $v !== '' && strlen($v) < 600 ? $v : NULL;
	}

	/** The GA4 browser id from the _ga cookie (GA1.1.123.456 -> 123.456), or a new one */
	protected function ga_client_id()
	{
		if (preg_match('/^GA\d\.\d\.(\d+\.\d+)$/', (string) $this->cookie('_ga'), $m))
			return $m[1];
		return random_int(1000000000, 2147483647) . '.' . time();
	}

	/** The phone with the country code, digits only (0661... -> 212661...), '' when it isn't one */
	protected function phone($phone)
	{
		$p = preg_replace('/\D+/', '', (string) $phone);
		if (strpos((string) $phone, '+') === 0 || strpos($p, '00') === 0)
			$p = ltrim($p, '0');
		elseif (strpos($p, '0') === 0)
			$p = $this->config['phone_code'] . substr($p, 1);
		elseif (strpos($p, $this->config['phone_code']) !== 0)
			$p = $this->config['phone_code'] . $p;
		return strlen($p) >= 8 && strlen($p) <= 15 ? $p : '';
	}
}
