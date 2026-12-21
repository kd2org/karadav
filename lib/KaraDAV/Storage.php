<?php declare(strict_types=1);

namespace KaraDAV;

use KD2\WebDAV\AbstractStorage;
use KD2\WebDAV\TrashInterface;
use KD2\WebDAV\WOPI;
use KD2\WebDAV\Exception as WebDAV_Exception;
use stdClass;

class Storage extends AbstractStorage implements TrashInterface
{
	protected User $user;
	protected NextCloud $nextcloud;
	protected array $properties = [];
	protected ?string $permissions = null;
	protected ?stdClass $quota = null;
	protected ?string $root;
	protected ?stdClass $share = null;

	const THUMBNAIL_SIZES = [150, 500, 1200];

	/**
	 * These file names will be ignored when doing a PUT
	 * as they are garbage, coming from some OS
	 */
	const PUT_IGNORE_PATTERN = '!^~(?:lock\.|^\._)|^(?:\.DS_Store|Thumbs\.db|desktop\.ini)$!';

	const FORBIDDEN_CHARACTERS = [
		"\0", // NUL
		'/', // slash
		'\\', // anti-slash
		// invalid characters in Windows
		'\\', ':', '*', '?', '"', '<', '>', '|',
	];

	public function __construct(NextCloud $nextcloud)
	{
		$this->nextcloud = $nextcloud;
	}

	protected function getQuota(bool $in_bytes = false): stdClass
	{
		$this->quota ??= $this->user->quota();
		$quota = $this->quota;

		if ($in_bytes) {
			$quota = clone $quota;

			foreach ($quota as &$value) {
				$value = $value ? strval($value) . '000000' : $value;
			}
			unset($value);
		}

		return $quota;
	}

	public function setUser(User $user): void
	{
		$this->user = $user;
		$this->ensureDirectoryExists($user->path);
		$this->root = realpath($user->path) . '/';
	}

	public function setShare(stdClass $share): bool
	{
		$user = (new Users)->getById($share->user);

		if (!$user) {
			return false;
		}

		$this->setUser($user);
		$this->share = $share;

		$root = $this->getFilePathFromId($share->file);

		// Share is a directory: make sure we restrict to the directory
		if ($this->isDir($root)) {
			$root .= '/';
		}
		// Single file: don't allow to access anything else
		else {
			$path = '';
		}

		$this->setRoot($root, null, $share->permissions);

		return true;
	}

	public function setRoot(string $path, ?int $max_quota = null, ?string $permissions = null): void
	{
		$this->root = realpath($this->user->path) . '/' . $path;

		// Custom quota (eg. for shared directories)
		if (null !== $max_quota) {
			$this->quota->total = $max_quota;
			$this->quota->used = Storage::getDirectorySize($this->root);
			$this->quota->free = min(0, $max_quota - $this->quota->used);
		}

		if (null !== $permissions) {
			$this->permissions = $permissions;
		}
	}

	public function getUserURL(): string
	{
		return $this->user->dav_url;
	}

	protected function isPathValid(string $path): bool
	{
		if (null === $this->root) {
			throw new \LogicException('User root path not set');
		}

		// Normalize separators
		$path = preg_replace('!/{2,}!', '/', $path);
		$path = str_replace('\\', '/', $path);

		// Protect against path traversal
		// we want to allow /path/to/file..ext but not /path/../../../etc/passwd
		if (preg_match('!(?:^|/)\.\.(?:$|/)!', $path)) {
			return false;
		}

		// Restrict path to root if root is not a directory
		if (!str_ends_with($this->root, '/')
			&& $path !== $this->root) {
			return false;
		}
		// make sure we stay in users root
		elseif (!str_starts_with($path, $this->root)) {
			return false;
		}

		$path = realpath($path);

		// make sure the path doesn't exist, or is not some sort of path traversal using a symlink
		if ($path
			&& $path . '/' !== $this->root
			&& 0 !== strpos($path, $this->root)) {
			return false;
		}

		return true;
	}

	public function validatePath(string $path): void
	{
		if (!$this->isPathValid($path)) {
			throw new WebDAV_Exception('Invalid path', 403);
		}
	}

	protected function validateFileName(string $name)
	{
		if (strlen($name) > 250) {
			throw new WebDAV_Exception('File name is too long: ' . $name, 400);
		}

		if (strlen($name) < 1) {
			throw new WebDAV_Exception('File name is too short', 400);
		}

		foreach (self::FORBIDDEN_CHARACTERS as $char) {
			if (strpos($name, $char) !== false) {
				throw new WebDAV_Exception('Forbidden character in filename: ' . $char, 400);
			}
		}
	}

	protected function ensureDirectoryExists(string $path): void
	{
		if (!file_exists($path)) {
			@mkdir($path, @fileperms(DATA_ROOT) ?: 0770, true);
		}
	}

	protected function ensureTrashExists(): void
	{
		$this->ensureDirectoryExists($this->root . '.trash/info');
		$this->ensureDirectoryExists($this->root . '.trash/files');
	}

	public function getLock(string $uri, ?string $token = null): ?string
	{
		// It is important to check also for a lock on parent directory as we support depth=1
		$sql = 'SELECT scope FROM locks WHERE user = ? AND (uri = ? OR uri = ?)';
		$params = [$this->user->id, $uri, dirname($uri)];

		if ($token) {
			$sql .= ' AND token = ?';
			$params[] = $token;
		}

		$sql .= ' LIMIT 1';

		return DB::getInstance()->firstColumn($sql, ...$params);
	}

	public function lock(string $uri, string $token, string $scope): void
	{
		DB::getInstance()->run('REPLACE INTO locks VALUES (?, ?, ?, ?, datetime(\'now\', \'+5 minutes\'));', $this->user->id, $uri, $token, $scope);
	}

	public function unlock(string $uri, string $token): void
	{
		DB::getInstance()->run('DELETE FROM locks WHERE user = ? AND uri = ? AND token = ?;', $this->user->id, $uri, $token);
	}

	public function list(string $uri, ?array $properties): iterable
	{
		$path = $this->root . $uri;
		$this->validatePath($path);

		if (!$this->hasPermission(NextCloud::PERM_READ)) {
			throw new WebDAV_Exception('You don\'t have the permission to do this', 403);
		}

		// propfind on single file
		if (is_file($path)) {
			return [$uri];
		}

		$dir = dir($path);
		$files = [];
		$dirs = [];

		while ($file = $dir->read()) {
			if ($file === '.' || $file === '..') {
				continue;
			}

			// Don't expose trash folder, as it is managed by KaraDAV
			if ($file === '.trash' && $uri === '') {
				continue;
			}

			if (is_dir($path . DIRECTORY_SEPARATOR . $file)) {
				$dirs[] = $file;
			}
			else {
				$files[] = $file;
			}
		}

		natcasesort($dirs);
		natcasesort($files);

		$files = array_flip(array_merge($dirs, $files));
		$files = array_map(fn($a) => null, $files);
		return $files;
	}

	public function get(string $uri): ?array
	{
		$path = $this->root . $uri;
		$this->validatePath($path);

		if (!file_exists($path)) {
			return null;
		}

		if (!is_readable($path)) {
			throw new WebDAV_Exception('You don\'t have the right to read this file', 403);
		}

		if (!$this->hasPermission(NextCloud::PERM_READ)) {
			throw new WebDAV_Exception('You don\'t have the permission to do this', 403);
		}

		// Recommended: Use X-SendFile to make things more efficient
		// see https://tn123.org/mod_xsendfile/
		// or https://www.nginx.com/resources/wiki/start/topics/examples/xsendfile/
		if (ENABLE_XSENDFILE) {
			header('X-SendFile: ' . $path);
			return ['stop' => true];
		}

		return ['path' => $path];
	}

	public function fetch(string $uri): ?string
	{
		$path = $this->root . $uri;
		$this->validatePath($path);

		if (!file_exists($path)) {
			return null;
		}

		if (!is_readable($path)) {
			throw new WebDAV_Exception('You don\'t have the right to read this file', 403);
		}

		return file_get_contents($path);
	}

	public function exists(string $uri): bool
	{
		$path = $this->root . $uri;
		$this->validatePath($path);
		return file_exists($path);
	}

	public function isDir(string $uri): bool
	{
		$path = $this->root . $uri;
		$this->validatePath($path);
		return is_dir($path);
	}

	protected function getRecursiveFileProperty(string $uri, string $prop): null|int|string
	{
		if ($prop === 'size') {
			$col = 'SUM(size)';
		}
		elseif ($prop === 'modified') {
			$col = 'MAX(modified)';
		}
		else {
			throw new \InvalidArgumentException('Unknown property: ' . $prop);
		}

		$db = DB::getInstance();
		$params = [];

		if ($uri === '') {
			// Shortcut
			if ($prop === 'size') {
				return $this->getQuota(true)->used;
			}

			$sql = sprintf('SELECT %s FROM files WHERE user = ?;', $col);
		}
		else {
			$sql = sprintf('SELECT %s FROM files WHERE user = ? AND path LIKE ? ESCAPE \'\\\';', $col);
			$params[] = $db->getPathLikeExpression($uri);
		}

		return $db->firstColumn($sql, $this->user->id, ...$params);
	}

	public function get_file_property(string $uri, string $name, int $depth)
	{
		$target = $this->root . $uri;

		switch ($name) {
			case 'DAV::getcontentlength':
				return is_dir($target) ? null : self::getFileSize($target);
			case 'DAV::getcontenttype':
				// ownCloud app crashes if mimetype is provided for a directory
				// https://github.com/owncloud/android/issues/3768
				return is_dir($target) ? null : @mime_content_type($target);
			case 'DAV::resourcetype':
				return is_dir($target) ? 'collection' : '';
			case 'DAV::getlastmodified':
				if (!$uri && $depth == 0 && is_dir($target)) {
					$mtime = $this->getRecursiveFileProperty($uri, 'modified');
				}
				else {
					$mtime = null;
				}

				if (!$mtime && file_exists($target)) {
					$mtime = @filemtime($target);
				}

				if (!$mtime) {
					return null;
				}

				return new \DateTime('@' . $mtime);
			case 'DAV::displayname':
				return basename($target);
			case 'DAV::ishidden':
				return basename($target)[0] == '.';
			case 'DAV::getetag':
				if (is_dir($target)) {
					$hash = $this->getRecursiveFileProperty($uri, 'modified')
						. $this->getRecursiveFileProperty($uri, 'size');
				}
				else {
					$hash = filemtime($target) . filesize($target);
				}

				// Use inode instead of path: inode stays stable across rename/move
				return md5($hash . fileinode($target));
			case 'DAV::lastaccessed':
				return new \DateTime('@' . fileatime($target));
			case 'DAV::creationdate':
				return new \DateTime('@' . filectime($target));
			case WebDAV::PROP_DIGEST_MD5:
				if (!is_file($target) || is_dir($target) || !is_readable($target)) {
					return null;
				}

				return md5_file($target);
			// NextCloud stuff
			case NextCloud::PROP_OC_CHECKSUMS:
				// We are not returning OC checksums as this could slow directory listings
				return null;
			case NextCloud::PROP_NC_HAS_PREVIEW:
				if (ENABLE_THUMBNAILS_OK
					&& preg_match('!\.(?:webp|jpe?g|gif|png)$!i', $uri)) {
					return 'true';
				}

				return 'false';
			case NextCloud::PROP_NC_IS_ENCRYPTED:
				return 'false';
			case NextCloud::PROP_OC_SHARETYPES:
				return WebDAV::EMPTY_PROP_VALUE;
			case NextCloud::PROP_OC_DOWNLOADURL:
				return is_dir($target) ? null : $this->nextcloud->getDirectDownloadURL($uri, $this->user->login);
			case NextCloud::PROP_NC_RICH_WORKSPACE:
				if (!is_dir($target)) {
					return '';
				}

				$files = ['README.md', 'Readme.md', 'readme.md'];

				foreach ($files as $f) {
					if (file_exists($target . '/' . $f)) {
						return file_get_contents($target . '/' . $f);
					}
				}

				return '';
			case NextCloud::PROP_OC_ID:
				$id = $this->getFileId($uri);
				if (!$id) {
					return null;
				}
				// ID = fileid (padded with zeros to be at least 8 characters long) + instanceid
				$id = str_pad((string)$id, 8, '0', STR_PAD_LEFT) . 'oc' . substr(sha1(WWW_URL), 0, 10);
				return $id;
			case NextCloud::PROP_OC_FILEID:
				return $this->getFileId($uri);
			case NextCloud::PROP_OC_PERMISSIONS:
				$permissions = [];

				if (is_writeable($target)) {
					$permissions = [
						NextCloud::PERM_WRITE,
						NextCloud::PERM_DELETE,
						NextCloud::PERM_RENAME,
						NextCloud::PERM_MOVE,
						NextCloud::PERM_CREATE_FILES_DIRS
					];
				}

				if (is_readable($target)) {
					$permissions[] = NextCloud::PERM_READ;
					$permissions[] = NextCloud::PERM_SHARE;
				}

				// Restrict permissions (eg. for shares)
				if (null !== $this->permissions) {
					foreach ($permissions as $i => $permission) {
						if (!str_contains($this->permissions, $permission)) {
							unset($permissions[$i]);
						}
					}
				}

				// Chekc if file is shared, but only if we can share
				if (in_array(NextCloud::PERM_SHARE, $permissions, true)) {
					$id = $this->getFileId($uri);
					$is_shared = DB::getInstance()->firstColumn(
						'SELECT 1 FROM shares WHERE file = ? AND user = ? LIMIT 1;',
						$id,
						$this->user->id
					);

					if ($is_shared) {
						$permissions[] = NextCloud::PERM_SHARED;
					}
				}

				return implode('', $permissions);
			case NextCloud::PROP_NC_TRASHBIN_FILENAME:
				if (0 !== strpos($uri, '.trash/')) {
					return null;
				}

				return basename($uri);
			case NextCloud::PROP_NC_TRASHBIN_DELETION_TIME:
				if (0 !== strpos($uri, '.trash/')) {
					return null;
				}

				return $this->getTrashInfo(basename($uri))['DeletionDate'] ?? null;
			case NextCloud::PROP_NC_TRASHBIN_ORIGINAL_LOCATION:
				if (0 !== strpos($uri, '.trash/')) {
					return null;
				}

				return $this->getTrashInfo(basename($uri))['Path'] ?? null;
			case 'DAV::quota-available-bytes':
				return $this->getQuota(true)->free;
			case 'DAV::quota-used-bytes':
				return $this->getQuota(true)->used;
			case NextCloud::PROP_OC_SIZE:
				if (is_dir($target)) {
					return $this->getRecursiveFileProperty($uri, 'size') ?? 0;
				}
				else {
					return self::getFileSize($target);
				}
			case WOPI::PROP_FILE_URI:
			case WOPI::PROP_TOKEN:
			case WOPI::PROP_TOKEN_TTL:
				throw new \LogicException('These properties should not be handled here');
			default:
				break;
		}

		if (in_array($name, NextCloud::NC_PROPERTIES, true)
			|| in_array($name, WebDAV::BASIC_PROPERTIES, true)
			|| in_array($name, WebDAV::EXTENDED_PROPERTIES, true)) {
			return null;
		}

		return $this->getResourceProperties($uri)->get($name);
	}

	public function propfind(string $uri, ?array $properties, int $depth): ?array
	{
		$target = $this->root . $uri;
		$this->validatePath($target);

		if (!file_exists($target)) {
			return null;
		}

		if (null === $properties) {
			$extended_props = [
				'DAV::getetag',
				NextCloud::PROP_OC_ID,
				NextCloud::PROP_OC_FILEID,
				NextCloud::PROP_OC_PERMISSIONS,
			];

			$properties = array_merge(WebDAV::BASIC_PROPERTIES, $extended_props);
		}

		$out = [];

		// Generate a new token for WOPI, and provide also TTL
		if (in_array(WOPI::PROP_TOKEN, $properties, true)
			|| in_array(WOPI::PROP_WOPI_URL, $properties, true)) {
			$out = $this->createWopiToken($uri);

			foreach ($out as $key => $v) {
				$found = array_search($key, $properties, true);

				if ($found !== false) {
					unset($properties[$found]);
				}
			}
		}
		// Make sure resourcetype is always included, even if not requested,
		// this ensures directory URLs are correct
		// see https://github.com/kd2org/karadav/pull/91
		elseif (!in_array('DAV::resourcetype', $properties)) {
			$properties[] = 'DAV::resourcetype';
		}

		foreach ($properties as $name) {
			$v = $this->get_file_property($uri, $name, $depth);

			if (null !== $v) {
				$out[$name] = $v;
			}
		}

		return $out;
	}

	public function put(string $uri, $pointer, ?string $hash_algo = null, ?string $hash = null): bool
	{
		if (preg_match(self::PUT_IGNORE_PATTERN, basename($uri))) {
			return false;
		}

		$target = $this->root;

		// if root is a file (eg. single shared file), then uri is not relevant
		if (!is_file($this->root)) {
			$this->validateFileName(basename($uri));
			$target .= $uri;
		}

		$this->validatePath($target);

		$parent = dirname($target);

		if (is_dir($target)) {
			throw new WebDAV_Exception('Target is a directory', 409);
		}

		$this->ensureDirectoryExists($parent);

		$new = !file_exists($target);

		if ((!$new && !is_writeable($target)) || ($new && !is_writeable($parent))) {
			throw new WebDAV_Exception('You don\'t have the rights to write to this file', 403);
		}

		if (!$new && !$this->hasPermission(NextCloud::PERM_WRITE)) {
			throw new WebDAV_Exception('You don\'t have the permission to do this', 403);
		}
		elseif ($new && !$this->hasPermission(NextCloud::PERM_CREATE)) {
			throw new WebDAV_Exception('You don\'t have the permission to do this', 403);
		}

		$delete = false;
		$size = 0;
		$quota = $this->getQuota();

		if ($quota->free <= 0) {
			throw new WebDAV_Exception('Your quota is exhausted', 507);
		}

		$tmp_dir = sprintf(STORAGE_PATH, '_tmp');

		if (!file_exists($tmp_dir)) {
			@mkdir($tmp_dir, 0777, true);
		}

		if (!is_writeable($tmp_dir)) {
			throw new \RuntimeException('Cannot write to temporary storage path: ' . $tmp_dir);
		}

		$tmp_file = $tmp_dir . sha1($target);
		$out = fopen($tmp_file, 'w');

		while (!feof($pointer)) {
			$bytes = fread($pointer, 8192);
			$size = self::addNumbersSafe($size, strlen($bytes));

			if (self::compareQuotaSafe($quota->free, $size)) {
				$delete = true;
				break;
			}

			fwrite($out, $bytes);
		}

		fclose($out);
		fclose($pointer);

		if ($delete) {
			@unlink($tmp_file);
			throw new WebDAV_Exception('Your quota is exhausted', 507);
		}
		elseif ($hash && $hash_algo == 'MD5' && md5_file($tmp_file) != $hash) {
			@unlink($tmp_file);
			throw new WebDAV_Exception('The data sent does not match the supplied MD5 hash', 400);
		}
		elseif ($hash && $hash_algo == 'SHA1' && sha1_file($tmp_file) != $hash) {
			@unlink($tmp_file);
			throw new WebDAV_Exception('The data sent does not match the supplied SHA1 hash', 400);
		}
		else {
			rename($tmp_file, $target);
		}

		$this->createFileCache($uri);
		$id = $this->getFileId($uri);

		// Remove cached thumbnails when image changes
		foreach (self::THUMBNAIL_SIZES as $size) {
			@unlink($this->getThumbnailCachePath($id, $size));
		}

		return $new;
	}

	public function createFileCache(string $uri): void
	{
		$target = $this->root . $uri;
		$this->validatePath($target);

		if (!file_exists($target)) {
			return;
		}

		$size = filesize($target);
		$time = filemtime($target);

		DB::getInstance()->run(
			'INSERT INTO files (user, path, size, modified) VALUES (?, ?, ?, ?)
				ON CONFLICT DO UPDATE SET size = ?, modified = ?;',
			$this->user->id,
			$uri,
			$size,
			$time,
			$size,
			$time
		);
	}

	public function delete(string $uri): void
	{
		$target = $this->root;

		// if root is a file (eg. single shared file), then uri is not relevant
		if (!is_file($this->root)) {
			$this->validateFileName(basename($uri));
			$target .= $uri;
		}

		$this->validatePath($target);

		if (!file_exists($target)) {
			throw new WebDAV_Exception('Target does not exist', 404);
		}

		if (!$this->hasPermission(NextCloud::PERM_DELETE)) {
			throw new WebDAV_Exception('You don\'t have the permission to do this', 403);
		}

		// Move to trash
		if (DEFAULT_TRASHBIN_DELAY > 0 && 0 !== strpos($uri, '.trash')) {
			$this->moveToTrash($uri);
			return;
		}

		if (is_dir($target)) {
			self::deleteDirectory($target);
		}
		else {
			@unlink($target);
		}

		$db = DB::getInstance();
		$params = [$this->user->id, $uri, $db->getPathLikeExpression($uri)];
		$sql = 'SELECT id FROM files WHERE user = ? AND (path = ? OR path LIKE ? ESCAPE \'\\\')';

		// Delete all thumbnails from cache
		foreach ($db->iterate($sql, ...$params) as $file) {
			foreach (self::THUMBNAIL_SIZES as $size) {
				@unlink($this->getThumbnailCachePath($file->id, $size));
			}
		}

		// Delete all files from DB
		$db->begin();
		$db->run('DELETE FROM files WHERE user = ? AND (path = ? OR path LIKE ? ESCAPE \'\\\');',
			...$params);
		$this->getResourceProperties($uri)->clear();
		$db->commit();
	}

	public function copymove(bool $move, string $uri, string $destination, bool $check_permissions = true): bool
	{
		if (!is_dir($this->root)) {
			throw new WebDAV_Exception('Cannot copy or move when root is not a directory', 400);
		}

		$this->validateFileName(basename($uri));
		$this->validateFileName(basename($destination));

		$source = $this->root . $uri;
		$target = $this->root . $destination;

		$this->validatePath($source);
		$this->validatePath($target);

		$source_parent = dirname($source);
		$parent = dirname($target);

		if (!file_exists($source)) {
			throw new WebDAV_Exception('File not found', 404);
		}

		if ($check_permissions) {
			if ($move) {
				// If source and target directory are the same, this is a rename
				if ($source_parent === $parent && !$this->hasPermission(NextCloud::PERM_RENAME)) {
					throw new WebDAV_Exception('You don\'t have the permission to do this', 403);
				}
				elseif ($source_parent !== $parent && !$this->hasPermission(NextCloud::PERM_MOVE)) {
					throw new WebDAV_Exception('You don\'t have the permission to do this', 403);
				}
			}
			elseif (!$this->hasPermission(NextCloud::PERM_CREATE)) {
				throw new WebDAV_Exception('You don\'t have the permission to do this', 403);
			}
		}

		$overwritten = file_exists($target);

		if (!is_dir($parent)) {
			$this->ensureDirectoryExists($parent);
			// Not sure why this was here, commenting for now
			//throw new WebDAV_Exception('Target parent directory does not exist', 409);
		}

		if (false === $move) {
			$quota = $this->getQuota();

			if (self::compareQuotaSafe($quota->free, self::getFileSize($source))) {
				throw new WebDAV_Exception('Your quota is exhausted', 507);
			}
		}

		if ($overwritten) {
			$this->delete($destination);
		}

		$method = $move ? 'rename' : 'copy';

		if ($method === 'copy' && is_dir($source)) {
			$this->ensureDirectoryExists($target);

			if (!is_dir($target)) {
				throw new WebDAV_Exception('Target directory could not be created', 409);
			}

			foreach ($iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source), \RecursiveIteratorIterator::SELF_FIRST) as $item)
			{
				if ($item->isDir()) {
					@mkdir($target . DIRECTORY_SEPARATOR . $iterator->getSubPathname());
				} else {
					copy($item, $target . DIRECTORY_SEPARATOR . $iterator->getSubPathname());
				}

				touch($target . DIRECTORY_SEPARATOR . $iterator->getSubPathname(), filemtime($item));
			}
		}
		else {
			$method($source, $target);

			if ($method === 'rename') {
				$this->getResourceProperties($uri)->move($destination);
			}
			else {
				touch($target, filemtime($source));
			}
		}

		$db = DB::getInstance();

		if ($move) {
			$sql = 'SELECT id FROM files WHERE user = ? AND (path = ? OR path LIKE ? OR path = ? OR path LIKE ?);';
			$params = [
				$this->user->id,
				$destination,
				$db->getPathLikeExpression($destination),
				$uri,
				$db->getPathLikeExpression($uri)
			];

			// Remove thumbnails
			foreach ($db->iterate($sql, ...$params) as $file) {
				// TODO: rename thumbnails instead of recreating them
				foreach (self::THUMBNAIL_SIZES as $size) {
					@unlink($this->getThumbnailCachePath($file->id, $size));
				}
			}

			if ($overwritten) {
				// Remove overwritten files from cache
				$db->run(
					'DELETE FROM files WHERE user = ? AND (path = ? OR path LIKE ?);',
					$this->user->id,
					$destination,
					$db->getPathLikeExpression($destination)
				);
			}

			// Change renamed paths in cache
			$db->run(
				'UPDATE files SET path = ? WHERE user = ? AND path = ?;',
				$destination,
				$this->user->id,
				$uri
			);

			$db->run(
				'UPDATE files SET path = ? || SUBSTR(path, 1 + ?) WHERE user = ? AND path LIKE ?;',
				$destination,
				strlen($uri),
				$this->user->id,
				$db->getPathLikeExpression($uri)
			);
		}
		else {
			$db->begin();

			// TODO: copy thumbnails when copying image files
			self::indexFiles($this->user, $destination);
			$db->commit();
		}


		return $overwritten;
	}

	static public function indexFiles(User $user, ?string $path): void
	{
		$db = DB::getInstance();

		static $st = null;
		$st ??= $db->prepare('REPLACE INTO files (user, path, size, modified) VALUES (?, ?, ?, ?);');

		$root = $user->path;
		$filter = null;

		if (null !== $path) {
			$root .= $path;
		}

		if (!is_dir($root)) {
			$filter = basename($root);
			$root = dirname($root);
		}

		$root .= '/';

		if (0 !== strpos(realpath($root), realpath($user->path))) {
			throw new \RuntimeException('Invalid path: ' . $root);
		}

		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::UNIX_PATHS)) as $f) {
			if ($f->getFileName() === '..') {
				continue;
			}

			if ($filter !== null
				&& $filter !== $f->getFileName()) {
				continue;
			}

			$path = substr($f->getPathName(), strlen($user->path));

			if ($path === '.') {
				continue;
			}
			elseif ($f->getFileName() === '.') {
				$path = substr($path, 0, -2);
			}

			// Path does not have the leading slash
			$path = ltrim($path, '/');

			$st->bindValue(1, $user->id);
			$st->bindValue(2, $path);
			$st->bindValue(3, $f->isDir() ? 0 : self::getFileSize($f->getRealPath()));
			$st->bindValue(4, $f->getMTime());
			$st->execute();
			$st->clear();
			$st->reset();
		}
	}

	public function copy(string $uri, string $destination): bool
	{
		return $this->copymove(false, $uri, $destination);
	}

	public function move(string $uri, string $destination): bool
	{
		return $this->copymove(true, $uri, $destination);
	}

	public function mkcol(string $uri): void
	{
		$parts = explode('/', $uri);
		$paths = [];
		$path = '';

		foreach ($parts as $part) {
			$this->validateFileName(basename($part));
			$paths[] = $path . $part;
			$path .= $part . '/';
		}

		$quota = $this->getQuota();

		if ($quota->free <= 0) {
			throw new WebDAV_Exception('Your quota is exhausted', 507);
		}

		$target = $this->root . $uri;
		$this->validatePath($target);

		$parent = dirname($target);

		if (!$this->hasPermission(NextCloud::PERM_MKDIR)) {
			throw new WebDAV_Exception('You don\'t have the permission to do this', 403);
		}

		if (file_exists($target)) {
			throw new WebDAV_Exception('There is already a file with that name', 405);
		}

		if (!file_exists($parent) || !is_dir($parent)) {
			throw new WebDAV_Exception('The parent directory does not exist', 409);
		}

		if (!is_writeable($parent)) {
			throw new WebDAV_Exception('You don\'t have the right to create a directory here', 403);
		}

		$db = DB::getInstance();
		$now = time();

		$db->begin();

		foreach ($paths as $path) {
			$db->run('REPLACE INTO files (user, path, size, modified) VALUES (?, ?, 0, ?);',
				$this->user->id, $path, $now);
		}

		$db->commit();

		$this->ensureDirectoryExists($target);
	}

	public function touch(string $uri, \DateTimeInterface $datetime): bool
	{
		$target = $this->root . $uri;
		$this->validatePath($target);

		if (!file_exists($target)) {
			return false;
		}

		if (!is_writeable($target)) {
			throw new WebDAV_Exception('You don\'t have the right to create a directory here', 403);
		}

		$ts = $datetime->getTimestamp();

		DB::getInstance()->run('UPDATE files SET modified = ? WHERE user = ? AND path = ?;',
			$ts, $this->user->id, $uri);

		return touch($target, $ts);
	}

	public function getResourceProperties(string $uri): Properties
	{
		if (!isset($this->properties[$uri])) {
			$this->properties[$uri] = new Properties($this->user->id, $uri);
		}

		return $this->properties[$uri];
	}

	public function proppatch(string $uri, array $properties): array
	{
		if (!$this->hasPermission(NextCloud::PERM_WRITE)) {
			throw new WebDAV_Exception('You don\'t have the permission to do this', 403);
		}

		$db = DB::getInstance();

		$db->begin();

		$out = [];

		foreach ($properties as $name => $prop) {
			if ($prop['action'] == 'set') {
				$this->getResourceProperties($uri)->set($name, $prop['attributes'], $prop['content']);
			}
			else {
				$this->getResourceProperties($uri)->remove($name);
			}

			$out[$name] = 200;
		}

		$db->commit();

		return $out;
	}

	public function getFilePathFromId(int $id): ?string
	{
		return DB::getInstance()->firstColumn('SELECT path FROM files WHERE user = ? AND id = ?;',
			$this->user->id, $id);
	}

	public function getFileId(string $path): ?int
	{
		static $ids = [];

		if (array_key_exists($path, $ids)) {
			return $ids[$path];
		}

		$id = DB::getInstance()->firstColumn('SELECT id FROM files WHERE user = ? AND path = ?;',
			$this->user->id,
			ltrim($path, '/')
		);

		// root path doesn't exist in database, just assign a very large value
		// if you have more than 1 trillion files well… you might miss one
		// Fix from @adamshand: keep the number in 32 bit range for iOS clients
		if (!$id && $path === '') {
			$id = 1000000000;
		}

		if (!$id) {
			$target = $this->root . $path;
			$this->validatePath($target);

			if (file_exists($target)) {
				$this->createFileCache($path);
			}
		}

		$ids[$path] = $id;

		return $id;
	}

	/**
	 * Return file size, bypassing any 32 bits limitation
	 * @return false|int|float
	 */
	static public function getFileSize(string $path)
	{
		if (!file_exists($path)) {
			return false;
		}

		$size = filesize($path);

		// Very simple for 64 bits systems, or for files smaller than 2GB on 32 bits
		if (PHP_INT_SIZE === 8 || $size >= 0) {
			return $size;
		}

		// Use curl to find file size
		$ch = curl_init('file:///' . rawurlencode($path));
		curl_setopt($ch, CURLOPT_NOBODY, true);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_HEADER, true);
		$data = curl_exec($ch);
		@curl_close($ch);

		if ($data !== false
			&& preg_match('/Content-Length: (\d+)/', $data, $matches)) {
			return 0 + $matches[1];
		}

		return false;
	}

	static public function compareQuotaSafe(int|string $max_in_mb, int|string $value_in_bytes): bool
	{
		// Small files and 64 bits systems
		if ($value_in_bytes > $max_in_mb . '000000') {
			return true;
		}

		if (substr((string) $value_in_bytes, 0, -6) > $max_in_mb) {
			return true;
		}

		return false;
	}

	static public function addNumbersSafe(int|string $a, int|string $b): int|string
	{
		if (PHP_INT_SIZE === 8) {
			return $a + $b;
		}
		elseif (function_exists('bcadd')) {
			return bcadd($a, $b, 40);
		}

		$a = (string) $a;
		$b = (string) $b;

		// Remove leading zeros
		$a = ltrim($a, '0');
		$b = ltrim($b, '0');

		// If empty after trimming, treat as zero
		if ($a === '') $a = '0';
		if ($b === '') $b = '0';

		$i = strlen($a) - 1;
		$j = strlen($b) - 1;
		$carry = 0;
		$result = '';

		while ($i >= 0 || $j >= 0 || $carry > 0) {
			$digit_a = ($i >= 0) ? (ord($a[$i]) - 48) : 0;
			$digit_b = ($j >= 0) ? (ord($b[$j]) - 48) : 0;

			$sum = $digit_a + $digit_b + $carry;
			$carry = intdiv($sum, 10);
			$result .= chr(($sum % 10) + 48);

			$i--;
			$j--;
		}

		return strrev($result);
	}

	static public function getDirectorySize(string $path): int|string
	{
		$total = 0;
		$path = rtrim($path, '/');
		$path = realpath($path);

		if (!$path || !file_exists($path)) {
			return 0;
		}

		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $f) {
			$size = self::getFileSize($f->getRealPath());
			$total = self::addNumbersSafe($total, $size);
		}

		return $total;
	}

	static public function deleteDirectory(string $path): void
	{
		$path = rtrim($path, '/');
		$path = realpath($path);

		if ($path === false || !is_dir($path)) {
			return;
		}

		$dir = opendir($path);

		if ($dir === false) {
			return;
		}

		while ($f = readdir($dir)) {
			// Skip dots
			if ($f === '.' || $f === '..') {
				continue;
			}

			$f = $path . DIRECTORY_SEPARATOR . $f;

			if (is_dir($f)) {
				self::deleteDirectory($f);
				@rmdir($f);
			}
			else {
				@unlink($f);
			}
		}

		closedir($dir);

		rmdir($path);
	}

	protected function createWopiToken(string $uri): ?array
	{
		if (false !== strpos($uri, '../')) {
			return null;
		}

		$file_id = $this->getFileId($uri);

		if (!$file_id) {
			return null;
		}

		$ttl = time()+(3600*10);
		$bytes = random_bytes(16);
		$random = substr(sha1($bytes), 0, 10);
		$user_id = $this->user->id;
		$share_hash = $this->share ? $this->share->hash : '';

		// Use the user password as a server secret
		$hmac = WebDAV::hmac(compact('ttl', 'random', 'file_id', 'user_id', 'share_hash'), $this->user->password);
		$data = implode('_', compact('hmac', 'random', 'ttl', 'file_id', 'user_id', 'share_hash'));

		$id = WOPI::base64_encode_url_safe($bytes);
		$url = WWW_URL . 'wopi/files/' . $id;

		return [
			WOPI::PROP_WOPI_URL  => $url,
			WOPI::PROP_TOKEN     => WOPI::base64_encode_url_safe($data),
			WOPI::PROP_TOKEN_TTL => $ttl * 1000,
		];
	}

	public function verifyWopiToken(string $id, string $token): ?array
	{
		$bytes = WOPI::base64_decode_url_safe($id);
		$verify = substr(sha1($bytes), 0, 10);

		$token_decode = WOPI::base64_decode_url_safe($token);

		@list($user_hmac, $random, $ttl, $file_id, $user_id, $share_hash) = explode('_', $token_decode);

		$ttl = (int) $ttl;
		$file_id = (int) $file_id;
		$user_id = (int) $user_id;

		// It's called TTL but it's actually an expiry timestamp
		if ($ttl < time()) {
			throw new \InvalidArgumentException('Token has expired');
			return null;
		}

		// Verify that random hash in token is the same as the identifier
		if (!hash_equals($verify, $random)) {
			throw new \InvalidArgumentException('Token random value does not match');
			return null;
		}

		$user = (new Users)->getById($user_id);

		if (null === $user) {
			throw new \InvalidArgumentException('Token user does not exist');
			return null;
		}

		$hmac = WebDAV::hmac(compact('ttl', 'random', 'file_id', 'user_id', 'share_hash'), $user->password);

		// Verify HMAC
		if (!hash_equals($hmac, $user_hmac)) {
			throw new \InvalidArgumentException('Token HMAC doesn not match');
			return null;
		}

		// This must be done before
		$this->setUser($user);

		$uri = $this->getFilePathFromId($file_id);

		if (null === $uri) {
			throw new \InvalidArgumentException('Token file does not exist: ' . $file_id);
			return null;
		}

		$share = null;

		// Verify share if token comes from a share
		if ($share_hash) {
			$db = DB::getInstance();
			$share = $db->first('SELECT * FROM shares WHERE hash = ? AND user = ?;', $share_hash, $user_id);

			if (!$share) {
				throw new \InvalidArgumentException('Token share does not exist');
				return null;
			}

			if (isset($share->expiry)
				&& $share->expiry < time()) {
				throw new \InvalidArgumentException('Token share has expired');
				return null;
			}

			$this->setShare($share);
		}

		$path = $this->root . $uri;
		$this->validatePath($path);

		if (!file_exists($path)) {
			throw new \InvalidArgumentException('WOPI file does not exist: ' . $path);
			return null;
		}

		if ($share) {
			$can_write = str_contains($share->permissions, NextCloud::PERM_WRITE);
			$can_rename = str_contains($share->permissions, NextCloud::PERM_RENAME);
			$can_create = str_contains($share->permissions, NextCloud::PERM_CREATE);
		}
		else {
			$can_write = is_writeable($path);
			$can_rename = true;
			$can_create = true;
		}

		return [
			WOPI::PROP_FILE_URI       => $uri,
			WOPI::PROP_READ_ONLY      => !$can_write,
			WOPI::PROP_RENAME         => $can_rename,
			WOPI::PROP_WRITE_RELATIVE => $can_create,
			WOPI::PROP_USER_NAME      => $share ? null : $user->login,
			WOPI::PROP_USER_ID        => $share ? null : $user->id,
			WOPI::PROP_USER_AVATAR    => $share ? null : $user->avatar_url,
			WOPI::PROP_LAST_MODIFIED  => $this->get_file_property($uri, WOPI::PROP_LAST_MODIFIED, 0),
		];
	}

	/**
	 * @see https://specifications.freedesktop.org/trash-spec/trashspec-latest.html
	 */
	public function moveToTrash(string $uri): void
	{
		$this->ensureTrashExists();

		$name = basename($uri);

		$target = $this->root . '.trash/info/' . $name . '.trashinfo';
		$this->validatePath($target);

		$info = sprintf("[Trash Info]\nPath=%s\nDeletionDate=%s\n",
			str_replace('%2F', '/', rawurlencode($uri)),
			date(DATE_RFC3339)
		);

		file_put_contents($target, $info);

		$this->copymove(true, $uri, '.trash/files/' . $name, false);
	}

	public function restoreFromTrash(string $uri): void
	{
		$src = $this->root . '.trash/files/' . $uri;
		$this->validatePath($src);

		if (!file_exists($src)) {
			return;
		}

		$info = $this->getTrashInfo($uri);
		$dest = $info['Path'] ?? $uri;
		$this->validatePath($dest);

		if ($info) {
			$this->delete('.trash/info/' . $uri . '.trashinfo');
		}

		$this->copymove(true, '.trash/files/' . $uri, $dest, false);
	}

	public function emptyTrash(): void
	{
		$this->delete('.trash');
		$this->ensureTrashExists();
	}

	public function deleteFromTrash(string $uri): void
	{
		$this->delete('.trash/files/' . $uri);
		$this->delete('.trash/info/' . $uri . '.trashinfo');
	}

	protected function getTrashInfo(string $uri): ?array
	{
		$info_file = $this->root . '.trash/info/' . $uri . '.trashinfo';
		$info = @parse_ini_file($info_file, false, INI_SCANNER_RAW);

		if (!isset($info['Path'], $info['DeletionDate'])) {
			return null;
		}

		$info['Path'] = rawurldecode($info['Path']);
		$info['DeletionDate'] = strtotime($info['DeletionDate']);
		$info['InfoFilePath'] = $info_file;

		if (!$this->isPathValid($info['Path'])) {
			return null;
		}

		return $info;
	}

	public function pruneTrash(int $delete_before_timestamp): int
	{
		$this->ensureTrashExists();

		$info_dir = $this->root . '.trash/info';
		$count = 0;

		foreach (glob($info_dir . '/*.trashinfo') as $file) {
			$name = basename($file);
			$name = str_replace('.trashinfo', '', $name);
			$info = $this->getTrashInfo($name);

			if (!$info) {
				continue;
			}

			if ($info['DeletionDate'] < $delete_before_timestamp) {
				$this->delete('.trash/files/' . $name);
				$this->delete('.trash/info/' . $name . '.trashinfo');
				$count++;
			}
		}

		return $count;
	}

	public function listTrashFiles(): iterable
	{
		$this->pruneTrash(time() - DEFAULT_TRASHBIN_DELAY);

		$this->ensureTrashExists();
		$info_dir = $this->root . '/.trash/info';
		$files_dir = $this->root . '.trash/files';

		foreach (glob($info_dir . '/*.trashinfo') as $file) {
			$name = basename($file);
			$name = str_replace('.trashinfo', '', $name);
			$target = $files_dir . '/' . $name;

			if (!file_exists($target)) {
				@unlink($file);
				continue;
			}

			$info = $this->getTrashInfo($name);

			$is_dir = is_dir($target);
			$size = $is_dir ? self::getDirectorySize($target) : self::getFilesize($target);

			yield $name => [
				NextCloud::PROP_NC_TRASHBIN_FILENAME => $name,
				NextCloud::PROP_NC_TRASHBIN_ORIGINAL_LOCATION => $info['Path'],
				NextCloud::PROP_NC_TRASHBIN_DELETION_TIME => $info['DeletionDate'],
				NextCloud::PROP_OC_SIZE => $size,
				NextCloud::PROP_OC_ID => $this->getFileId($name),
				'DAV::getcontentlength' => $size,
				'DAV::getcontenttype' => $is_dir ? null : @mime_content_type($target),
				'DAV::resourcetype' => $is_dir ? 'collection' : '',
			];
		}
	}

	public function getThumbnailCachePath(int $id, int $size): string
	{
		$hash = sha1($id . $size);
		return sprintf('%s/thumbnails/%.2s/%2$s', CACHE_PATH, $hash);
	}

	protected function hasPermission(string $permission): bool
	{
		return null === $this->permissions || str_contains($this->permissions, $permission);
	}
}
