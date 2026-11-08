<?php
defined('BASEPATH') or exit('No direct script access allowed');
/**
 * @author hobrt.me
 * @file Mcp.php
 * @package hobrtEcom
 * @link hobrt.me
 *
 * The store's MCP server at /mcp (Streamable HTTP transport, stateless):
 * AI agents POST JSON-RPC messages with "Authorization: Bearer <key>", the
 * key made in admin > AI agents. The tools are in libraries/Hb_mcp.php.
 *
 * No server-sent events: every answer is one JSON response, and GET (the
 * optional stream for messages from the server) is 405 as the spec allows.
 **/
class Mcp extends CI_Controller
{
	public function index()
	{
		// agents run outside the browser; this is for web tools like the MCP Inspector (keys, not cookies)
		header('Access-Control-Allow-Origin: *');
		header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept, Mcp-Protocol-Version, Mcp-Session-Id, X-Hobrt-Key');
		header('Access-Control-Allow-Methods: POST, GET, DELETE, OPTIONS');
		header('Access-Control-Expose-Headers: WWW-Authenticate');

		$method = $this->input->method(TRUE);
		if ($method === 'OPTIONS')
			return $this->output->set_status_header(204);
		if ($method !== 'POST') {
			header('Allow: POST, OPTIONS');
			return $this->output->set_status_header(405)->set_content_type('text/plain', 'utf-8')
				->set_output("This is the MCP server of " . setting('title') . ".\nConnect an AI agent (Claude Code, Codex, Cursor...) with a key from the store admin: AI agents.\n");
		}

		$key = $this->key();
		if (!$key) {
			header('WWW-Authenticate: Bearer realm="hobrtEcom"');
			return $this->send(401, array('jsonrpc' => '2.0', 'id' => NULL, 'error' => array('code' => -32001, 'message' => 'Missing or wrong key. Make one in the store admin: AI agents, and send it as "Authorization: Bearer <key>".')));
		}

		$body = (string) file_get_contents('php://input');
		$msg = json_decode($body, TRUE);
		if (!is_array($msg)) {
			$why = $body === '' && (int) $this->input->server('CONTENT_LENGTH') > 0 ? 'Request too large for the server (post_max_size)' : 'Parse error';
			return $this->send(400, array('jsonrpc' => '2.0', 'id' => NULL, 'error' => array('code' => -32700, 'message' => $why)));
		}

		@set_time_limit(120);
		$this->load->library('hb_mcp');

		// one message, or a batch of them (protocol 2025-03-26)
		$batch = $msg && array_keys($msg) === range(0, count($msg) - 1);
		$out = array();
		foreach ($batch ? $msg : array($msg) as $m) {
			try {
				$r = $this->hb_mcp->handle($m, $key->access === 'write');
			} catch (Throwable $e) {
				log_message('error', 'mcp: ' . $e->getMessage() . ' ' . $e->getFile() . ':' . $e->getLine());
				$r = $this->hb_mcp->error(is_array($m) ? ($m['id'] ?? NULL) : NULL, -32603, 'Server error: ' . $e->getMessage());
			}
			if ($r !== NULL)
				$out[] = $r;
		}

		// only notifications or responses: accepted, nothing to answer
		if (!$out)
			return $this->output->set_status_header(202);

		return $this->send(200, $batch ? $out : $out[0]);
	}

	/** The key row of the request, or NULL */
	private function key()
	{
		$auth = (string) ($this->input->server('HTTP_AUTHORIZATION') ?: $this->input->server('REDIRECT_HTTP_AUTHORIZATION'));
		if ($auth === '' && function_exists('getallheaders')) {
			foreach (getallheaders() as $name => $value)
				if (strcasecmp($name, 'Authorization') === 0)
					$auth = (string) $value;
		}
		// some shared hosts drop the Authorization header before PHP sees it
		$token = preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $auth, $m) ? $m[1] : trim((string) $this->input->server('HTTP_X_HOBRT_KEY'));
		if ($token === '' || strlen($token) > 200)
			return NULL;

		// the table arrives with database version 7 (admin > upgrade)
		// (not db->table_exists(): with a PDO dsn CodeIgniter doesn't know the database name)
		$migrator = db_migrator();
		if (!$migrator || $migrator->current_version() < 7)
			return NULL;

		$key = $this->db->select('k.*')->from('mcp_tokens k')->join('admins a', 'a.id = k.admin')
			->where('k.token', hash('sha256', $token))->limit(1)->get()->row();
		if (!$key)
			return NULL;

		if ($key->last_used < time() - 60)
			$this->db->update('mcp_tokens', array('last_used' => time()), array('id' => $key->id));
		return $key;
	}

	private function send($status, $data)
	{
		$this->output->set_status_header($status)->set_content_type('application/json', 'utf-8')
			->set_output(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
	}
}
