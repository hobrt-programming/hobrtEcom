<?php
defined('BASEPATH') or exit('No direct script access allowed');
/**
 * @author hobrt.me
 * @file Hb_updater.php
 * @package hobrtEcom
 *
 * Updates the store's files from the latest GitHub release, from the admin
 * (admin > Update), without downloading the ZIP and replacing folders by
 * hand, which is how stores lose their uploads.
 *
 * Rules:
 * - Nothing is ever deleted. Only the files of the release are written.
 * - The store's own files are never written: uploads, images, reviews and
 *   logo (only a file the release adds and the store doesn't have yet),
 *   config/local.php, config/secrets.php, logs, cache and backups.
 * - Files the merchant changed (theme files edited in the template editor,
 *   .htaccess, application/config) keep their changes when the release
 *   doesn't change them. When the release changes one too, prepare() lists
 *   it and the merchant chooses: keep theirs (the default) or take the new
 *   one. That needs the list of the installed files with their sha256
 *   (application/release.json); a store installed before it can't tell an
 *   edited file from an old one, so every one of these files that differs
 *   is listed.
 * - The ZIP is checked against the sha256 GitHub gives, and every file to
 *   write is checked for write access before the first one is written.
 * - Every replaced file goes into a backup ZIP first (application/backups,
 *   not reachable by URL). If writing fails halfway, the backup is put back
 *   at once; any backup can also be restored later from the admin.
 *
 * The database update (Hb_migrator) runs afterwards, in a new request, so it
 * is the new code that runs it.
 */
class Hb_updater
{
	const REPO = 'hobrt-programming/hobrtEcom';

	const KEEP_BACKUPS = 3;

	/** the largest release ZIP accepted */
	const MAX_ZIP = 157286400;

	/** written only when missing: the store's uploads live there */
	const DATA_DIRS = array('uploads/', 'images/', 'reviews/', 'logo/');

	/** never written */
	const PRIVATE_PATHS = array('application/config/local.php', 'application/config/secrets.php', 'application/logs/', 'application/cache/', 'application/backups/', 'application/release.json');

	/** kept when the merchant changed them */
	const OWN_PATHS = array('themes/front/', '.htaccess', 'application/config/');

	protected $root;

	protected $backups;

	public function __construct()
	{
		$this->root = rtrim(FCPATH, '/') . '/';
		$this->backups = APPPATH . 'backups/';
	}

	/*
	| -------------------------------------------------------------------
	| State
	| -------------------------------------------------------------------
	*/

	/** The installed release: [version, files => [path => sha256]] (empty before the first update) */
	public function installed()
	{
		$r = is_file(APPPATH . 'release.json') ? json_decode((string) file_get_contents(APPPATH . 'release.json'), TRUE) : NULL;
		return array('version' => (string) ($r['version'] ?? ''), 'files' => is_array($r['files'] ?? NULL) ? $r['files'] : array());
	}

	/** Why this store can't update itself, '' when it can */
	public function blocked()
	{
		if (is_dir($this->root . '.git'))
			return 'This store is a git checkout: update it with git pull.';
		if (!class_exists('ZipArchive'))
			return 'The PHP zip extension is missing (ask your host to enable it).';
		if (!function_exists('curl_init'))
			return 'The PHP curl extension is missing (ask your host to enable it).';
		return '';
	}

	/**
	 * The latest release on GitHub: [version, date, notes, url, size, sha256].
	 * Cached for 12 hours in hb_meta (the admin header shows when one is out).
	 */
	public function latest($fresh = FALSE)
	{
		$CI = &get_instance();
		$row = $CI->db->select('v')->where('k', 'update_check')->get('hb_meta')->row();
		$cached = $row ? json_decode((string) $row->v, TRUE) : NULL;
		if (!$fresh && is_array($cached) && ($cached['checked'] ?? 0) > time() - 43200)
			return $cached;

		list($code, $body) = $this->http('https://api.github.com/repos/' . self::REPO . '/releases/latest', array('Accept: application/vnd.github+json'));
		$r = json_decode((string) $body, TRUE);
		if ($code !== 200 || !is_array($r)) {
			// the admin header asks again in 12 hours, not on every page
			$CI->db->replace('hb_meta', array('k' => 'update_check', 'v' => json_encode(array('version' => '', 'checked' => time()))));
			throw new RuntimeException("GitHub did not answer (HTTP $code). Try again in a few minutes.");
		}

		$asset = NULL;
		foreach ($r['assets'] ?? array() as $a)
			if (preg_match('/^hobrtEcom-.*\.zip$/', (string) ($a['name'] ?? '')))
				$asset = $a;
		if (!$asset)
			throw new RuntimeException('The latest release has no hobrtEcom ZIP.');

		$latest = array(
			'version' => (string) $r['tag_name'],
			'date' => substr((string) ($r['published_at'] ?? ''), 0, 10),
			'notes' => mb_substr((string) ($r['body'] ?? ''), 0, 4000),
			'url' => (string) $asset['browser_download_url'],
			'size' => (int) $asset['size'],
			'sha256' => preg_match('/^sha256:([0-9a-f]{64})$/', (string) ($asset['digest'] ?? ''), $m) ? $m[1] : '',
			'checked' => time(),
		);
		$CI->db->replace('hb_meta', array('k' => 'update_check', 'v' => json_encode($latest, JSON_UNESCAPED_UNICODE)));
		return $latest;
	}

	/** The release is newer than the installed one (an unknown installed version is older) */
	public function is_newer($version)
	{
		$installed = $this->installed()['version'];
		return $installed === '' || version_compare(ltrim($version, 'v'), ltrim($installed, 'v'), '>');
	}

	/*
	| -------------------------------------------------------------------
	| Update
	| -------------------------------------------------------------------
	*/

	/**
	 * Downloads the release (kept for update()) and lists the files that may
	 * have the merchant's changes and that the release changes too.
	 * @return array [path => TRUE (edited) or NULL (can't tell: no release.json)]
	 */
	public function prepare(array $release)
	{
		if ($why = $this->blocked())
			throw new RuntimeException($why);
		@set_time_limit(900);

		$zip = $this->open_release($release);
		$plan = $this->plan($zip, $this->installed()['files']);
		$zip->close();
		return $plan['conflicts'];
	}

	/**
	 * Writes the files of the release.
	 * @param array $replace files listed by prepare() to replace anyway; the others keep the merchant's version
	 * @return array report: from, to, added, replaced, unchanged, kept (paths), replaced_own (paths), backup
	 */
	public function update(array $release, array $replace = array())
	{
		if ($why = $this->blocked())
			throw new RuntimeException($why);
		@set_time_limit(900);
		ignore_user_abort(TRUE);

		$file = $this->zip_file($release);
		try {
			$zip = $this->open_release($release);

			$installed = $this->installed();
			$plan = $this->plan($zip, $installed['files'], $replace);
			$this->check_writable(array_merge($plan['write'], array('application/release.json' => NULL)));

			$backup = $plan['write'] ? $this->backup($plan['write'], $installed['version'], $release['version']) : NULL;
			try {
				foreach ($plan['write'] as $path => $index)
					$this->put($path, $zip->getFromIndex($index));
				$this->put('application/release.json', json_encode(array('version' => $release['version'], 'files' => $plan['hashes']), JSON_UNESCAPED_SLASHES));
			} catch (Throwable $e) {
				// put the replaced files back so the store keeps working
				if ($backup)
					$this->restore(basename($backup));
				throw new RuntimeException('The update stopped (' . $e->getMessage() . ') and the previous files were put back.');
			}
			$zip->close();
		} finally {
			@unlink($file);
		}

		$this->prune();
		if (function_exists('opcache_reset'))
			@opcache_reset();

		return array(
			'from' => $installed['version'],
			'to' => $release['version'],
			'added' => count($plan['added']),
			'replaced' => count($plan['write']) - count($plan['added']),
			'unchanged' => $plan['unchanged'],
			'kept' => $plan['kept'],
			'replaced_own' => $plan['replaced_own'],
			'backup' => $backup ? basename($backup) : '',
		);
	}

	/** The release ZIP, downloaded once (prepare, then update) and checked */
	protected function open_release(array $release)
	{
		$file = $this->zip_file($release);
		if (!is_file($file) || ($release['sha256'] && !hash_equals($release['sha256'], hash_file('sha256', $file))))
			$this->download($release, $file);

		$zip = new ZipArchive();
		if ($zip->open($file) !== TRUE)
			throw new RuntimeException('The downloaded ZIP could not be opened.');
		return $zip;
	}

	protected function zip_file(array $release)
	{
		return APPPATH . 'cache/hb_update-' . preg_replace('/[^\w.-]/', '', $release['version']) . '.zip';
	}

	/**
	 * What to write: [write => [path => zip index], added, kept, replaced_own,
	 * conflicts => [path => TRUE|NULL], unchanged, hashes]
	 */
	protected function plan(ZipArchive $zip, array $manifest, array $replace = array())
	{
		$plan = array('write' => array(), 'added' => array(), 'kept' => array(), 'replaced_own' => array(), 'conflicts' => array(), 'unchanged' => 0, 'hashes' => array());
		$names = array();

		for ($i = 0; $i < $zip->numFiles; $i++) {
			$path = (string) $zip->getNameIndex($i);
			if (substr($path, -1) === '/')
				continue;
			if ($path === '' || $path[0] === '/' || strpos($path, '\\') !== FALSE || strpos($path, ':') !== FALSE || preg_match('#(^|/)\.\.(/|$)#', $path))
				throw new RuntimeException("The ZIP has a file outside the store ($path): update stopped.");
			$names[$path] = $i;
		}
		if (!isset($names['index.php'], $names['application/libraries/Hb_migrator.php']))
			throw new RuntimeException('This ZIP is not a hobrtEcom release.');

		foreach ($names as $path => $i) {
			if ($this->starts($path, self::PRIVATE_PATHS))
				continue;

			$data = $zip->getFromIndex($i);
			if ($data === FALSE)
				throw new RuntimeException("The ZIP could not be read ($path).");
			$new = hash('sha256', $data);
			$plan['hashes'][$path] = $new;

			$dest = $this->root . $path;
			$exists = is_file($dest);
			if ($this->starts($path, self::DATA_DIRS) && $exists)
				continue;
			$current = $exists ? hash_file('sha256', $dest) : NULL;
			if ($current === $new) {
				$plan['unchanged']++;
				continue;
			}

			if ($exists && $this->starts($path, self::OWN_PATHS)) {
				$was = $manifest[$path] ?? NULL;
				if ($manifest && $current === $was) {
					// not changed by the merchant: take the new version
				} elseif ($manifest && $new === $was) {
					// changed by the merchant, not by this release: their version stays
					$plan['unchanged']++;
					continue;
				} else {
					// changed by both (or no release.json to tell): the merchant chooses
					$plan['conflicts'][$path] = $manifest ? TRUE : NULL;
					if (!in_array($path, $replace, TRUE)) {
						$plan['kept'][] = $path;
						continue;
					}
					$plan['replaced_own'][] = $path;
				}
			}

			$plan['write'][$path] = $i;
			if (!$exists)
				$plan['added'][] = $path;
		}

		ksort($plan['hashes']);
		return $plan;
	}

	/** Every file can be written (and renamed into place) before the first one is */
	protected function check_writable(array $paths)
	{
		$denied = array();
		foreach (array_keys($paths) as $path) {
			$dest = $this->root . $path;
			$dir = dirname($dest);
			while (!is_dir($dir) && $dir !== dirname($dir))
				$dir = dirname($dir);
			if (!is_writable($dir) || (is_file($dest) && !is_writable($dest)))
				$denied[] = $path;
		}
		if ($denied)
			throw new RuntimeException('PHP can not write these files, nothing was changed: ' . implode(', ', array_slice($denied, 0, 15)) . (count($denied) > 15 ? ' (and ' . (count($denied) - 15) . ' more)' : '') . '. Give the web server write access to the store folder, or update by FTP.');
	}

	/** Writes one file through a temporary file, so a file is never left half written */
	protected function put($path, $data)
	{
		if ($data === FALSE)
			throw new RuntimeException("could not read $path");
		$dest = $this->root . $path;
		if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0755, TRUE) && !is_dir(dirname($dest)))
			throw new RuntimeException("could not create the folder of $path");

		$tmp = $dest . '.hbtmp' . bin2hex(random_bytes(4));
		if (file_put_contents($tmp, $data) !== strlen($data) || !rename($tmp, $dest)) {
			@unlink($tmp);
			throw new RuntimeException("could not write $path");
		}
		if (function_exists('opcache_invalidate') && substr($path, -4) === '.php')
			@opcache_invalidate($dest, TRUE);
	}

	/*
	| -------------------------------------------------------------------
	| Backups
	| -------------------------------------------------------------------
	*/

	/** A ZIP of the files about to be replaced, with the installed release.json */
	protected function backup(array $write, $from, $to)
	{
		if (!is_dir($this->backups) && !mkdir($this->backups, 0755, TRUE))
			throw new RuntimeException('The backup folder application/backups could not be created: nothing was changed.');
		foreach (array('index.html' => '', '.htaccess' => "Require all denied\n") as $f => $content)
			if (!is_file($this->backups . $f))
				@file_put_contents($this->backups . $f, $content);

		$name = $this->backups . 'update-' . date('Ymd-His') . '-' . preg_replace('/[^\w.-]/', '', $from ?: 'unknown') . '-to-' . preg_replace('/[^\w.-]/', '', $to) . '.zip';
		$zip = new ZipArchive();
		if ($zip->open($name, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== TRUE)
			throw new RuntimeException('The backup could not be created: nothing was changed.');

		$replaced = array();
		foreach (array_keys($write) as $path) {
			if (is_file($this->root . $path)) {
				$zip->addFile($this->root . $path, $path);
				$replaced[] = $path;
			}
		}
		if (is_file(APPPATH . 'release.json'))
			$zip->addFile(APPPATH . 'release.json', 'application/release.json');
		$zip->setArchiveComment(json_encode(array('from' => $from, 'to' => $to, 'date' => date('c'), 'files' => count($replaced), 'release' => is_file(APPPATH . 'release.json'))));

		if (!$zip->close())
			throw new RuntimeException('The backup could not be saved (disk full?): nothing was changed.');
		return $name;
	}

	/** The backups, newest first: [name, date, from, to, files, size] */
	public function backups()
	{
		$out = array();
		foreach (glob($this->backups . 'update-*.zip') ?: array() as $f) {
			$zip = new ZipArchive();
			$info = $zip->open($f) === TRUE ? (json_decode((string) $zip->getArchiveComment(), TRUE) ?: array()) : array();
			$zip->close();
			$out[] = array('name' => basename($f), 'date' => date('Y-m-d H:i', filemtime($f)), 'from' => (string) ($info['from'] ?? ''), 'to' => (string) ($info['to'] ?? ''), 'files' => (int) ($info['files'] ?? 0), 'size' => filesize($f));
		}
		usort($out, function ($a, $b) {
			return strcmp($b['name'], $a['name']);
		});
		return $out;
	}

	/**
	 * Puts back the files of a backup (the files the update added stay: nothing is deleted).
	 * @return int how many files were put back
	 */
	public function restore($name)
	{
		$file = $this->backups . basename((string) $name);
		if (!preg_match('/^update-[\w.-]+\.zip$/', basename((string) $name)) || !is_file($file))
			throw new RuntimeException('This backup does not exist.');

		$zip = new ZipArchive();
		if ($zip->open($file) !== TRUE)
			throw new RuntimeException('The backup could not be opened.');

		$paths = array();
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$path = (string) $zip->getNameIndex($i);
			if (substr($path, -1) === '/' || $path === '' || $path[0] === '/' || preg_match('#(^|/)\.\.(/|$)#', $path))
				continue;
			$paths[$path] = $i;
		}
		$this->check_writable($paths);
		foreach ($paths as $path => $i)
			$this->put($path, $zip->getFromIndex($i));
		// the store had no release list before that update: back to "unknown version"
		$info = json_decode((string) $zip->getArchiveComment(), TRUE);
		if (is_array($info) && isset($info['release']) && !$info['release'])
			@unlink(APPPATH . 'release.json');
		$zip->close();

		if (function_exists('opcache_reset'))
			@opcache_reset();
		return count($paths);
	}

	protected function prune()
	{
		foreach (array_slice($this->backups(), self::KEEP_BACKUPS) as $b)
			@unlink($this->backups . $b['name']);
	}

	/*
	| -------------------------------------------------------------------
	| Download
	| -------------------------------------------------------------------
	*/

	protected function download(array $release, $file)
	{
		if (!preg_match('#^https://github\.com/' . preg_quote(self::REPO, '#') . '/releases/download/#', $release['url']))
			throw new RuntimeException('Unexpected download address.');
		if ($release['size'] > self::MAX_ZIP)
			throw new RuntimeException('The release ZIP is larger than expected.');

		$fp = fopen($file, 'wb');
		if (!$fp)
			throw new RuntimeException('application/cache is not writable: the ZIP can not be downloaded.');
		$ch = curl_init($release['url']);
		curl_setopt_array($ch, array(
			CURLOPT_FILE => $fp,
			CURLOPT_FOLLOWLOCATION => TRUE,
			CURLOPT_MAXREDIRS => 5,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_TIMEOUT => 600,
			CURLOPT_USERAGENT => 'hobrtEcom-updater',
		));
		curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$error = curl_error($ch);
		curl_close($ch);
		fclose($fp);

		if ($code !== 200)
			throw new RuntimeException('The download failed (' . ($error ?: "HTTP $code") . ').');
		if ($release['size'] && filesize($file) !== $release['size'])
			throw new RuntimeException('The download is incomplete. Try again.');
		if ($release['sha256'] && !hash_equals($release['sha256'], hash_file('sha256', $file)))
			throw new RuntimeException('The downloaded ZIP does not match the release checksum: nothing was changed.');
	}

	/** [HTTP code, body] */
	protected function http($url, array $headers = array())
	{
		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => TRUE,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_USERAGENT => 'hobrtEcom-updater',
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT => 10,
		));
		$body = curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		curl_close($ch);
		return array($code, $body);
	}

	protected function starts($path, array $prefixes)
	{
		foreach ($prefixes as $p)
			if ($path === $p || (substr($p, -1) === '/' && strpos($path, $p) === 0))
				return TRUE;
		return FALSE;
	}
}
