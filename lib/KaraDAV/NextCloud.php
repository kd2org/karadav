<?php declare(strict_types=1);

namespace KaraDAV;

use KD2\WebDAV\NextCloud as WebDAV_NextCloud;
use KD2\WebDAV\NextCloud\SharesInterface;

use KD2\WebDAV\Exception as WebDAV_Exception;
use KD2\Graphics\SVG\Avatar;
use KD2\Graphics\Image;

use DateTimeInterface;

class NextCloud extends WebDAV_NextCloud implements SharesInterface
{
	protected Users $users;
	protected ?User $user;
	protected string $temporary_chunks_path;

	public function __construct(Users $users)
	{
		$this->users = $users;
		$this->temporary_chunks_path =  sprintf(STORAGE_PATH, '_chunks');
		$this->setRootURL(WWW_URL);

		// KaraDAV users are allowed to try iOS clients if they wish
		// @see https://github.com/kd2org/karadav/issues/22
		$this->block_ios_clients = BLOCK_IOS_APPS;

		$this->theme = [
			'name'                 => 'KaraDAV',
			'url'                  => 'https://fossil.kd2.org/karadav/',
			'slogan'               => 'lighter than NextCloud',
			'color'                => '#6f918a',
			'color-text'           => '#ffffff',
			'color-element'        => '#6f918a',
			'color-element-bright' => '#6f918a',
			'color-element-dark'   => '#6f918a',
			'logo'                 => '',
			'background'           => '#d3dddb',
			'background-text'      => '#000000',
			'background-plain'     => false,
			'background-default'   => false,
			'logoheader'           => $this->root_url . '/logo.svg',
			'favicon'              => $this->root_url . '/logo.svg',
		];
	}

	public function auth(?string $login, ?string $password): bool
	{
		$user = $this->users->login($login, $password);

		if (!$user) {
			// Try app session
			$user = $this->users->appSessionLogin($login, $password);
		}

		if (!$user) {
			return false;
		}

		$this->user = $user;
		$this->storage->setUser($user);

		return true;
	}

	public function getUserName(): ?string
	{
		return $this->users->current()->login ?? null;
	}

	public function setUserName(string $login): bool
	{
		$ok = $this->users->setCurrent($login);

		if ($ok) {
			$this->user = $this->users->current();
			$this->storage->setUser($this->user);
		}

		return $ok;
	}

	public function getUserQuota(): array
	{
		$quota = (array) $this->user->quota();
		// Add bytes to quota values as this is what nextcloud is expecting
		$quota = array_map(fn($v) => $v ? strval($v) . '000000' : $v, $quota);
		return $quota;
	}

	public function generateToken(): string
	{
		return sha1(random_bytes(16));
	}

	public function validateToken(string $token): ?array
	{
		$session = $this->users->appSessionValidateToken($token);

		if (!$session) {
			return null;
		}

		return ['login' => $session->user->login, 'password' => $session->password];
	}

	public function getLoginURL(?string $token): string
	{
		if ($token) {
			return sprintf('%slogin.php?nc=%s', WWW_URL, $token);
		}
		else {
			return sprintf('%slogin.php?nc=redirect', WWW_URL);
		}
	}

	public function getDirectDownloadSecret(string $uri, string $login): string
	{
		$user = $this->users->get($login);

		if (!$user) {
			throw new WebDAV_Exception('No user with that name', 401);
		}

		return WebDAV::hmac([$uri, $user->login, $user->password]);
	}

	protected function cleanChunks(): void
	{
		$expire = time() - 36*3600;
		$list = glob($this->temporary_chunks_path . '/*/*');

		if (empty($list)) {
			return;
		}

		foreach ($list as $dir) {
			$dir_list = glob($dir . '/*');

			if (!$dir_list) {
				if (@filemtime($dir) < $expire) {
					Storage::deleteDirectory($dir);
				}

				continue;
			}

			$first_file = current($dir_list);

			if (filemtime($first_file) < $expire) {
				Storage::deleteDirectory($dir);
			}
		}
	}

	public function storeChunk(string $login, string $name, string $part, $pointer): void
	{
		$this->cleanChunks();

		$path = $this->temporary_chunks_path . '/' . $login . '/' . $name;
		@mkdir($path, 0777, true);

		$file_path = $path . '/' . $part;
		$out = fopen($file_path, 'wb');
		$quota = $this->user->quota();
		$size = Storage::getDirectorySize($path);

		while (!feof($pointer)) {
			$data = fread($pointer, 8192);
			$size = Storage::addNumbersSafe($size, strlen($data));

			if (Storage::compareQuotaSafe($quota->free, $size)) {
				$this->deleteChunks($login, $name);
				throw new WebDAV_Exception('Your quota does not allow for the upload of this file', 403);
			}

			fwrite($out, $data);
		}

		fclose($out);
		fclose($pointer);
	}

	public function listChunks(string $login, string $name): array
	{
		$path = $this->temporary_chunks_path . '/' . $login . '/' . $name;
		$list = glob($path . '/*');

		if (!$list) {
			return [];
		}

		$list = array_map(fn($a) => str_replace($path . '/', '', $a), $list);
		return $list;
	}

	public function deleteChunks(string $login, string $name): void
	{
		$path = $this->temporary_chunks_path . '/' . $login . '/' . $name;
		Storage::deleteDirectory($path);
	}

	public function assembleChunks(string $login, string $name, string $target, ?int $mtime): array
	{
		$uri = $target;
		$target = $this->users->current()->path . $target;

		$this->storage->validatePath($target);

		$parent = dirname($target);

		if (!is_dir($parent)) {
			throw new WebDAV_Exception('Target parent directory does not exist', 409);
		}

		$path = $this->temporary_chunks_path . '/' . $login . '/' . $name;
		$exists = file_exists($target);

		if ($exists && is_dir($target)) {
			throw new WebDAV_Exception('Target exists and is a directory', 409);
		}

		$out = fopen($target, 'wb');
		$list = glob($path . '/*') ?: [];

		// Make sure chunks are ordered "naturally": 1, 2, 3, 10, 11, and no 1, 10, 11, 2, 3…
		natcasesort($list);

		foreach ($list as $file) {
			$in = fopen($file, 'rb');

			while (!feof($in)) {
				fwrite($out, fread($in, 8192));
			}

			fclose($in);
		}

		fclose($out);
		$this->deleteChunks($login, $name);

		if ($mtime) {
			touch($target, $mtime);
		}

		$this->storage->createFileCache($uri);

		return [
			'created' => !$exists,
			'etag'    => $this->storage->get_file_property($uri, 'DAV::getetag', 0),
		];
	}

	protected function nc_avatar(string $uri): void
	{
		header('Content-Type: image/svg+xml; charset=utf-8');
		echo Avatar::beam($_SERVER['REQUEST_URI'] ?? '', ['colors' => ['#009', '#ccf', '#9cf']]);
	}

	/**
	 * File preview, new version, requires a file ID
	 */
	protected function nc_preview_v2(string $uri): void
	{
		$id = $_GET['fileId'] ?? null;
		$w = $_GET['x'] ?? null;
		$h = $_GET['y'] ?? null;

		if (!ENABLE_THUMBNAILS_OK || !$id) {
			http_response_code(404);
			return;
		}

		$this->requireAuth();
		$uri = $this->storage->getFilePathFromId((int)$id);

		if (!$uri) {
			http_response_code(404);
			return;
		}

		$this->serveThumbnail($uri, $w, $h, false, true);
	}

	public function serveThumbnail(string $uri, int $width, int $height, bool $crop = false, bool $preview = false): void
	{
		if (!ENABLE_THUMBNAILS_OK
			|| !preg_match('/\.(?:jpe?g|gif|png|webp)$/', $uri)) {
			http_response_code(404);
			return;
		}

		$uri = preg_replace(self::WEBDAV_BASE_REGEXP, '', $uri);

		if (!$this->storage->exists($uri)) {
			throw new WebDAV_Exception('Not found', 404);
		}

		if ($crop || $width < 300 || $height < 300) {
			$size = 150;
		}
		elseif ($width <= 600 || $height <= 600) {
			$size = 500;
		}
		else {
			$size = 1200;
		}

		$id = $this->storage->getFileId($uri);

		if (!$id) {
			throw new WebDAV_Exception('Not found', 404);
		}

		$cache_path = $this->storage->getThumbnailCachePath($id, $size);

		if (!file_exists($cache_path)) {
			$this->server->log('NC Creating thumbnail (%d): %s', $size, basename($cache_path));
			try {
				$i = new Image;
				$i->openFromBlob($this->storage->fetch($uri));

				if ($size === 150) {
					$i->cropResize($size);
				}
				else {
					$i->resize($size);
				}

				$perms = @fileperms(dirname(dirname(dirname($cache_path)))) ?: 0777;
				@mkdir(dirname($cache_path), $perms, true);
				$i->save($cache_path, 'webp');
				unset($i);
			}
			catch (\UnexpectedValueException $e) {
				throw new WebDAV_Exception('Not an image', 404);
			}
		}
		else {
			$this->server->log('NC Cached thumbnail (%d)', $size);
		}

		header('Content-Type: image/webp');
		readfile($cache_path);
	}

	public function createShareLink(string $uri, array $permissions, ?DateTimeInterface $expiry, ?string $password): string
	{
		$this->requireAuth();

		$id = $this->storage->getFileId($uri);

		if (!$id) {
			if (!$this->storage->exists($uri)) {
				throw new WebDAV_Exception('Unknown file path', 404);
			}

			$path = $uri;
		}

		$hash = base64_encode(random_bytes(15));
		$hash = preg_replace('/[^\w]/i', '', $hash);
		$db = DB::getInstance();

		$db->run('INSERT INTO shares (hash, file, path, user, permissions, expiry, password) VALUES (?, ?, ?, ?, ?, ?, ?);',
			$hash,
			$id,
			$id ?? $uri,
			$this->user->id,
			implode('', $permissions),
			$expiry ? $expiry->getTimestamp() : null,
			$password ? password_hash($password, PASSWORD_DEFAULT) : null
		);

		return WWW_URL . 's/' . $hash;
	}
}
