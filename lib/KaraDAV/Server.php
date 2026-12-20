<?php declare(strict_types=1);

namespace KaraDAV;

use KD2\WebDAV\WOPI;

class Server
{
	public Users $users;
	public WebDAV $dav;
	public NextCloud $nc;
	public Storage $storage;

	public function __construct()
	{
		$users = new Users;
		$this->users = new Users;
		$this->dav = new WebDAV;
		$this->nc = new NextCloud($this->users);

		$this->storage = new Storage($this->nc);
		$this->dav->setStorage($this->storage);
	}

	public function route(string $uri, string $relative_uri): bool
	{
		$method = $_SERVER['REQUEST_METHOD'] ?? null;

		// Always say YES to OPTIONS
		if ($method == 'OPTIONS') {
			$this->dav->http_options();
			return true;
		}

		if (WOPI_DISCOVERY_URL) {
			$wopi = new WOPI;
			$wopi->setServer($this->dav);

			if ($wopi->route($relative_uri)) {
				return true;
			}
		}

		$this->nc->setServer($this->dav);

		// Route sharing link
		if (str_starts_with($uri, '/s/')) {
			$this->routeShare(substr($uri, 3));
			return true;
		}

		if ($r = $this->nc->route($relative_uri)) {
			// NextCloud route already replied something, stop here
			return true;
		}

		// If NextCloud layer didn't return anything
		// it means we fall back to the default WebDAV server
		// available on the root path. We need to handle a
		// classic login/password auth here.

		$base = rtrim(parse_url(WWW_URL, PHP_URL_PATH), '/');

		if (0 !== strpos($uri, $base . '/files/')) {
			return false;
		}

		$user = $this->users->login($_SERVER['PHP_AUTH_USER'] ?? null, $_SERVER['PHP_AUTH_PW'] ?? null);

		if (!$user) {
			http_response_code(401);
			header('WWW-Authenticate: Basic realm="Please login"');
			return true;
		}

		$this->storage->setUser($user);
		$this->dav->setBaseURI($base . '/files/' . $user->login . '/');

		return $this->dav->route($uri);
	}

	protected function routeShare(string $uri): bool
	{
		$hash = strtok($uri, '/');
		$path = strtok('') ?: '';

		$db = DB::getInstance();
		$share = $db->first('SELECT * FROM shares WHERE hash = ?;', $hash);

		// Expire share
		if (isset($share->expiry)
			&& $share->expiry < time()) {
			$db->run('DELETE FROM shares WHERE id = ?;', $share->id);
			$share = null;
		}

		if (!$share) {
			http_response_code(404);
			return true;
		}

		if ($share->password
			&& !password_verify($_SERVER['PHP_AUTH_PW'] ?? '', $share->password)) {
			http_response_code(401);
			header('WWW-Authenticate: Basic realm="Please provide a password (login is not required)"');
			return true;
		}

		if ($this->storage->setShare($share)) {
			// This might fail if the user has been deleted
			http_response_code(404);
			return true;
		}

		$root = $this->storage->getFilePathFromId($share->file);

		// Share is a directory: make sure we restrict to the directory
		if ($this->storage->isDir($root)) {
			$root .= '/';
		}
		// Single file: don't allow to access anything else
		else {
			$path = '';
		}

		$this->storage->setRoot($root, null, $share->permissions);

		$this->dav->setBaseURI('/s/' . $hash . '/');

		if (str_starts_with($path, '__thumb__/')
			&& preg_match('!^__thumb__/(\d+)/(.*)$!', $path, $match)) {
			$size = (int) $match[1];
			$this->nc->serveThumbnail(rawurldecode($match[2]), $size, $size, true);
			return true;
		}

		return $this->dav->route('/s/' . $uri);
	}
}
