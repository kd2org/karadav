<?php
declare(strict_types=1);

namespace KD2\WebDAV;

/**
 * KD2/WebDAV/WOPI
 * This class implements a basic WOPI server on top of a WebDAV storage.
 * It allows to edit documents with Collabora, OnlyOffice, MS Office Online etc.
 *
 * Note that OnlyOffice is not enabling WOPI by default:
 * docker run -i -t -p 9980:80 --network=host -e WOPI_ENABLED=true onlyoffice/documentserver
 *
 * @author BohwaZ
 * @license GNU AGPL v3
 * @see https://api.onlyoffice.com/editors/wopi/
 * @see https://github.com/CollaboraOnline/collabora-online-sdk-examples/tree/master/webapp/php
 * @see https://interoperability.blob.core.windows.net/files/MS-WOPI/[MS-WOPI].pdf
 * @see https://learn.microsoft.com/en-us/microsoft-365/cloud-storage-partner-program/rest/concepts#access-token
 * @see https://learn.microsoft.com/en-us/microsoft-365/cloud-storage-partner-program/online/wopi-requirements
 * @see https://dzone.com/articles/implementing-wopi-protocol-for-office-integration
 * @see https://sdk.collaboraonline.com/docs/advanced_integration.html
 *
 * ## How this WOPI class interacts with the WebDAV server?
 *
 * 1. The local application will render a HTML page including an iframe
 * calling the editing server WOPI URL (see getEditorHTML).
 *
 * 2. The iframe will be loaded by a POST request to the editing server WOPI URL.
 * This request includes a token and a token TTL, as well as the local WOPI URL
 * (WOPISrc parameter in iframe URL).
 *
 * The security of this token is left to the local application.
 *
 * 3. The editing server will then make a request to the local WOPI URL (WOPISrc),
 * usually something like https://example.org/wopi/files/XXX, where XXX is the file
 * unique identifier.
 *
 * Note: this identifier should not be the file number, or this would allow an attacker
 * to enumerate local files. Instead use a unique string, eg. UUID.
 * It should also not be the local file URI, unless this is signed and verified in the token.
 *
 * 4. This request will be handled by this class, intercepting the request before
 * the WebDAV server routing. This class will then call the **verifyWopiToken**
 * method of the WebDAV storage class:
 *
 *  $props = $this->storage->verifyWopiToken($id, $auth_token);
 *
 * This method:
 * - MUST verify that the file ID matches an existing file,
 * - MUST verify the authenticity of the passed token,
 * and then either return NULL if something fails,
 * or return an array of properties (see ::PROP_* constants).
 *
 * These two properties MUST be returned (others are optional):
 * PROP_FILE_URI: this is the local file URI, as if requested using WebDAV (eg. documents/text.odt)
 *  This must be properly URL-encoded!
 * PROP_READ_ONLY: this MUST be a boolean, TRUE if the file cannot be modified, or FALSE if it can.
 *
 * 5. This class will then see if the editing server requested for file informations,
 * fetching file contents, or saving file contents. For the last two cases, this class
 * will call the WebDAV server http_get() and http_put() methods, which will in turn
 * call the Storage class.
 */
class WOPI
{
	/**
	 * Reusing WebDAV server convention of using a XML namespace
	 * for properties, even though we are not doing XML here
	 */
	const NS = 'https://interoperability.blob.core.windows.net/files/MS-WOPI/';
	const PROP_FILE_URI = self::NS . ':file-uri';
	const PROP_WOPI_URL = self::NS . ':wopi-url';
	const PROP_TOKEN = self::NS . ':token';
	const PROP_TOKEN_TTL = self::NS . ':token-ttl';
	const PROP_READ_ONLY = self::NS . ':ReadOnly';
	const PROP_RENAME = self::NS . ':UserCanRename';
	const PROP_WRITE_RELATIVE = self::NS . ':UserCanWriteRelative';
	const PROP_USER_NAME = self::NS . ':UserFriendlyName';
	const PROP_USER_ID = self::NS . ':UserId';
	const PROP_USER_AVATAR = self::NS . ':UserExtraInfo-Avatar';
	const PROP_OWNER_ID = self::NS . ':OwnerId';
	const PROP_POSTMESSAGE_ORIGIN = self::NS . ':PostMessageOrigin';
	const PROP_LAST_MODIFIED = 'DAV::getlastmodified';

	// Custom WOPI date format, as Collabora doesn't support anything else
	// **also the date has to be UTC**
	// https://learn.microsoft.com/en-us/microsoft-365/cloud-storage-partner-program/rest/files/checkfileinfo/checkfileinfo-other
	// Collabora only parsed correctly if the Z is present when there are microseconds
	const DATE_ISO8601 = 'Y-m-d\TH:i:s.u\Z';

	protected AbstractStorage $storage;
	protected Server $server;

	/**
	 * Set the local Storage object
	 */
	public function setStorage(AbstractStorage $storage): void
	{
		if (!method_exists($storage, 'verifyWopiToken')) {
			throw new \LogicException('Storage class does not implement verifyWopiToken method');
		}

		$this->storage = $storage;
	}

	/**
	 * Set the local WebDAV server object
	 */
	public function setServer(Server $server): void
	{
		$this->storage = $server->getStorage();
		$this->server = $server;
	}

	/**
	 * Return auth token, either from POST, URL query string, or from Authorization header
	 */
	public function getAuthToken(): string
	{
		// HTTP_AUTHORIZATION might be missing in some installs
		$header = apache_request_headers()['Authorization'] ?? '';

		if ($header && 0 === stripos($header, 'Bearer ')) {
			return trim(substr($header, strlen('Bearer ')));
		}
		elseif (!empty($_REQUEST['access_token'])) {
			return trim($_REQUEST['access_token']);
		}
		else {
			throw new Exception('No access_token was provided', 401);
		}
	}

	/**
	 * Route a WOPI request, returns FALSE if the current URI is not a WOPI URI
	 */
	public function route(?string $uri = null): bool
	{
		if (null === $uri) {
			$uri = $_SERVER['REQUEST_URI'] ?? '/';
		}

		$uri = trim($uri, '/');

		if (0 !== strpos($uri, 'wopi/files/')) {
			return false;
		}

		$method = $_SERVER['REQUEST_METHOD'];
		$this->server->log('WOPI: <= %s %s', $method, $uri);

		$uri = substr($uri, strlen('wopi/files/'));

		$return = null;

		try {
			$auth_token = $this->getAuthToken();

			$id = rawurldecode(strtok($uri, '/') ?: '');
			$action = trim(strtok('') ?: '', '/');

			$props = $this->storage->verifyWopiToken($id, $auth_token);

			if (!$props) {
				throw new Exception('Invalid file ID or invalid token', 404);
			}

			if (!isset($props[self::PROP_FILE_URI], $props[self::PROP_READ_ONLY])) {
				throw new \LogicException('Storage::verifyWopiToken method didn\'t return an array, or the array is missing file URI and read only properties');
			}

			$uri = $props[self::PROP_FILE_URI];
			$uri = rawurldecode($uri);

			$override = $_SERVER['HTTP_X_WOPI_OVERRIDE'] ?? null;

			$this->server->log('WOPI: Found doc_uri: %s', $uri);

			// GetFile
			if ($action === 'contents'
				&& $method === 'GET') {
				$this->server->log('WOPI: <= GetFile');
				$this->server->http_get($uri);
			}
			// PutFile
			elseif ($action === 'contents'
				&& $method === 'POST') {
				$this->server->log('WOPI: <= PutFile (Content-Length: %d)', $_SERVER['CONTENT_LENGTH'] ?? null);

				// Make sure we can't overwrite a read-only file
				if ($props[self::PROP_READ_ONLY]) {
					throw new Exception('This file is read-only', 403);
				}

				$lastmodified = $props[self::PROP_LAST_MODIFIED];
				$collabora_timestamp = $this->server->getHeader('X-COOL-WOPI-Timestamp');

				// Collabora doesn't use WOPI lock/unlock
				// See https://sdk.collaboraonline.com/docs/How_to_integrate.html#further-differences-to-wopi
				if ($collabora_timestamp && $lastmodified && ($lastmodified instanceof \DateTimeInterface)) {
					// Format should be UTC ISO8601, but we never know
					$date = new \DateTime($collabora_timestamp, new \DateTimeZone('UTC'));
					$lastmodified->setTimeZone(new \DateTimeZone('UTC'));

					if ($date->format('YmdHis') != $lastmodified->format('YmdHis')) {
						$this->server->log('WOPI: => 409 (Conflict, file was modified: client = %s, server = %s)',
							$date->format('Y-m-d H:i:s'),
							$lastmodified->format('Y-m-d H:i:s'));
						http_response_code(409);
						header('Content-Type: application/json', true);

						echo json_encode([
							'COOLStatusCode' => 1010,
							'LastModifiedTime' => $lastmodified->format(self::DATE_ISO8601),
						]);

						return true;
					}
				}

				$this->server->http_put($uri);

				// In WOPI, HTTP response code 201/204 is not accepted, only 200
				// or Collabora will fail saving
				http_response_code(200);

				// Useful for Collabora
				if ($lastmodified) {
					// Update last-modified time
					$lastmodified = $this->storage->propfind($uri, ['DAV::getlastmodified'], 0)[self::PROP_LAST_MODIFIED] ?? null;

					if ($lastmodified && $lastmodified instanceof \DateTime) {
						// Format should always be UTC
						$lastmodified->setTimeZone(new \DateTimeZone('UTC'));
						$return = ['LastModifiedTime' => $lastmodified->format(self::DATE_ISO8601)];
					}
				}
			}
			// RenameFile
			elseif (!$action
				&& $method === 'POST'
				&& $override === 'RENAME_FILE') {
				$name = $_SERVER['HTTP_X_WOPI_REQUESTEDNAME'] ?? '';
				$name = self::utf7_decode($name);

				$this->server->log('WOPI: <= RenameFile (requested name: %s)', $name);

				// Check if we are allowed to rename file
				if (empty($props[self::PROP_RENAME])) {
					throw new Exception('Rename is not allowed', 403);
				}
				// Just a sanity check (/u is to make sure the string is valid UTF-8)
				elseif (preg_match('/\.\.|\/|\\\\|^\./u', $name)) {
					throw new Exception('Invalid file name', 400);
				}

				// Append extension to filename
				$old = rawurldecode(basename($uri));
				$extension = substr($old, strrpos($old, '.') + 1);
				$destination = trim(rawurldecode(dirname($uri)), '/');

				if ($destination === '.') {
					$destination = '';
				}
				else {
					$destination .= '/';
				}

				$destination .= $name . '.' . $extension;

				$this->storage->move($uri, $destination);

				$return = ['Name' => basename($destination)];
			}
			// PutRelativeFile
			// This is almost the same as RenameFile, but slightly different as well
			elseif (!$action
				&& $method === 'POST'
				&& $override === 'PUT_RELATIVE') {
				$name = $_SERVER['HTTP_X_WOPI_RELATIVETARGET'] ?? ($_SERVER['HTTP_X_WOPI_SUGGESTEDTARGET'] ?? '');
				$name = self::utf7_decode($name);

				$this->server->log('WOPI: <= PutRelativeFile (suggested target: %s)', $name);

				// Check if we are allowed to rename file
				if (empty($props[self::PROP_WRITE_RELATIVE])) {
					throw new Exception('PutRelativeFile is not allowed', 403);
				}
				// Just a sanity check (/u is to make sure the string is valid UTF-8)
				elseif (preg_match('/\.\.|\/|\\\\|^\./u', $name)) {
					throw new Exception('Invalid file name', 400);
				}

				// Append extension to filename
				$destination = trim(rawurldecode(dirname($uri)), '/');

				if ($destination === '.') {
					$destination = '';
				}
				else {
					$destination .= '/';
				}

				$destination .= $name;

				$this->server->http_put($destination);

				// In WOPI, HTTP response code 201/204 is not accepted, only 200
				// or Collabora will fail saving
				http_response_code(200);

				$props = $this->storage->propfind($destination, [self::PROP_WOPI_URL, self::PROP_TOKEN_TTL, self::PROP_TOKEN], 0);

				if (!$props || count($props) !== 3) {
					throw new \LogicException('No WOPI properties provided for newly created file');
				}

				$url = $props[self::PROP_WOPI_URL];
				$url .= '?' . http_build_query([
					'access_token' => $props[self::PROP_TOKEN],
					'access_token_ttl' => $props[self::PROP_TOKEN_TTL],
				]);

				$return = [
					'Name' => basename($destination),
					'Url'  => $url,
				];
			}
			// CheckFileInfo
			elseif (!$action
				&& !$override
				&& $method === 'GET') {
				$this->server->log('WOPI: <= CheckFileInfo');
				$return = $this->getInfo($uri, $props);
			}
			else {
				throw new Exception('Invalid URI', 404);
			}
		}
		catch (Exception $e) {
			$this->server->log('WOPI: => Error %d: %s', $e->getCode(), $e->getMessage());
			http_response_code($e->getCode());
			$return = ['error' => $e->getMessage()];
		}

		if ($return) {
			header('Content-Type: application/json', true);
			$return = json_encode($return, JSON_PRETTY_PRINT);
			echo $return;

			$this->server->log("WOPI: => %d\n%s",
				http_response_code(),
				$return
			);
		}

		return true;
	}

	protected function utf7_decode(string $str)
	{
		// Name is UTF-7 encoded, because… why not? Microsoft sucks.
		if (function_exists('mb_convert_encoding')) {
			return @mb_convert_encoding($str, 'UTF-8', 'UTF-7');
		}
		elseif (function_exists('iconv')) {
			return @iconv('UTF-7', 'UTF-8//IGNORE', $str);
		}
		else {
			throw new Exception('Cannot decode UTF-7 to UTF-8', 500);
		}
	}

	/**
	 * Output file informations in JSON
	 */
	protected function getInfo(string $uri, array $props): array
	{
		$modified = null;
		$size = $props['DAV::getcontentlength'] ?? null;
		$readonly = (bool) $props[self::PROP_READ_ONLY];
		$can_rename = !$readonly && (bool) $props[self::PROP_RENAME];
		$can_create = !$readonly && (bool) $props[self::PROP_WRITE_RELATIVE];

		if (isset($props[self::PROP_LAST_MODIFIED])
			&& $props[self::PROP_LAST_MODIFIED] instanceof \DateTimeInterface) {
			$modified = $props[self::PROP_LAST_MODIFIED];
			$modified->setTimezone(new \DateTimeZone('UTC'));
			$modified = $modified->format(self::DATE_ISO8601);
		}

		$user_id = $props[self::PROP_USER_ID] ?? 0;

		$data = [
			'BaseFileName'            => basename($uri),
			'UserFriendlyName'        => $props[self::PROP_USER_NAME] ?? 'User',
			'OwnerId'                 => $props[self::PROP_OWNER_ID] ?? $user_id,
			'UserId'                  => $user_id,
			'Version'                 => $props['DAV::getetag'] ?? md5($uri . $size . $modified),
			'ReadOnly'                => $readonly,
			'UserCanWrite'            => !$readonly,
			'SupportsLinkAccess'      => false,
			'SupportsRename'          => $can_rename,
			'UserCanRename'           => $can_rename,
			'UserCanNotWriteRelative' => !$can_create,
			'DisableCopy'             => false, // this disables copy to the clipboard, not making a copy of a document
			'DisableAISettings'       => true, // WTF is this
			'EnableRemoteAIContent'   => false, // WTF is this
			'IsAdminUser'             => false,
			'IsAnonymousUser'         => isset($props[self::PROP_USER_ID]) ? false : true,
		];

		// Allow for PostMessage API
		// See https://sdk.collaboraonline.com/docs/advanced_integration.html?highlight=postmessageorigin
		if (isset($props[self::PROP_POSTMESSAGE_ORIGIN])) {
			$data['PostMessageOrigin'] = $props[self::PROP_POSTMESSAGE_ORIGIN];
		}

		if (isset($props[self::PROP_USER_AVATAR])) {
			$data['UserExtraInfo'] = ['avatar' => $props[self::PROP_USER_AVATAR]];
		}

		if (isset($size)) {
			$data['Size'] = $size;
		}

		if ($modified) {
			$data['LastModifiedTime'] = $modified;
		}

		http_response_code(200);
		return $data;
	}

	/**
	 * Return list of available editors
	 * @param  string $url WOPI client discovery URL (eg. http://localhost:8080/hosting/discovery for OnlyOffice)
	 * @return array containing a list of extensions and (eventually) a list of mimetypes
	 * that can be handled by the editor server:
	 * ['extensions' => [
	 *   'odt' => ['edit' => 'http://...', 'embedview' => 'http://'],
	 *   'ods' => ...
	 * ], 'mimetypes' => [
	 *   'application/vnd.oasis.opendocument.presentation' => ['edit' => 'http://'...],
	 * ]]
	 */
	static public function discover(string $url): array
	{
		if (function_exists('curl_init')) {
			$c = curl_init($url);
			curl_setopt($c, CURLOPT_RETURNTRANSFER, true);
			$r = curl_exec($c);
			$code = curl_getinfo($c, CURLINFO_HTTP_CODE);

			if ($code != 200) {
				throw new \RuntimeException(sprintf("Discovery URL returned an error: %d\n%s", $code, $r));
			}

			if (PHP_VERSION_ID < 80500) {
				curl_close($c);
			}
		}
		else {
			$r = file_get_contents($url);
			$ok = false;

			if (function_exists('http_get_last_response_headers')) {
				$http_response_header = http_get_last_response_headers();
			}

			foreach ($http_response_header as $h) {
				if (0 === strpos($h, 'HTTP/') && false !== strpos($h, '200')) {
					$ok = true;
					break;
				}
			}

			if (!$ok || empty($r)) {
				throw new \RuntimeException(sprintf("Discovery URL returned an error:\n%s", $r));
			}
		}

		if (false !== strpos($r, '<!DOCTYPE ')) {
			throw new \RuntimeException('Invalid XML returned by discovery');
		}

		$xml = @simplexml_load_string($r);

		if (!is_object($xml)) {
			throw new \RuntimeException('Invalid XML returned by discovery');
		}

		$extensions = [];
		$mimetypes = [];

		foreach ($xml->xpath('/wopi-discovery/net-zone/app') as $app) {
			$name = (string) $app['name'];
			$mime = null;

			if (strpos($name, '/')) {
				$mime = $name;

				if (!isset($mimetypes[$mime])) {
					$mimetypes[$mime] = [];
				}
			}

			foreach ($app->children() as $child) {
				if ($child->getName() != 'action') {
					continue;
				}

				$ext = (string) $child['ext'];
				$action = (string) $child['name'];
				$url = (string) $child['urlsrc'];

				if ($mime) {
					$mimetypes[$mime][$action] = $url;
				}
				else {
					if (!isset($extensions[$ext])) {
						$extensions[$ext] = [];
					}

					$extensions[$ext][$action] = $url;
				}
			}
		}

		unset($xml, $app, $child);

		return compact('extensions', 'mimetypes');
	}

	/**
	 * Return list of available options for editor URL
	 * This is called "Discovery query parameters" by OnlyOffice:
	 * https://api.onlyoffice.com/editors/wopi/discovery#wopi-standart
	 */
	public function getEditorAvailableOptions(string $url): array
	{
		$query = parse_url($url, PHP_URL_QUERY);

		preg_match_all('/<(\w+)=(\w+)&>/i', $query, $match, PREG_SET_ORDER);
		$options = [];

		foreach ($match as $m) {
			$options[$m[1]] = $m[2];
		}

		return $options;
	}

	/**
	 * Set query parameters for editor URL
	 */
	public function setEditorOptions(string $url, array $options = []): string
	{
		$url = parse_url($url);

		// Remove available options from URL
		$url['query'] = preg_replace('/<(\w+)=(\w+)&>/i', '', $url['query'] ?? '');

		// Set options
		parse_str($url['query'], $params);
		$params = array_merge($params, $options);

		$host = $url['host'] . (!empty($url['port']) ? ':' . $url['port'] : '');
		$query = count($params) ? '?' . http_build_query($params) : '';
		$url = sprintf('%s://%s%s%s', $url['scheme'], $host, $url['path'], $query);
		return $url;
	}

	/**
	 * Return an HTML page for the WOPI editor
	 *
	 * WOPI properties (token, token TTL and local WOPI URL) will be discovered
	 * using the storage PROPFIND method.
	 *
	 * This is an quick and dirty method. To have a different way of generating tokens,
	 * use rawEditorHTML instead.
	 */
	public function getEditorHTML(string $editor_url, string $document_uri, string $title = 'Document'): string
	{
		// Trying to find properties from WebDAV propfind
		$props = $this->storage->propfind($document_uri, [self::PROP_TOKEN, self::PROP_TOKEN_TTL, self::PROP_WOPI_URL], 0);

		if (count($props) != 3) {
			throw new Exception('Missing properties for document', 500);
		}

		$src = $props[self::PROP_WOPI_URL] ?? null;
		$token = $props[self::PROP_TOKEN] ?? null;
		$token_ttl = $props[self::PROP_TOKEN_TTL] ?? (time() + 10 * 3600);

		if (!$token) {
			throw new Exception('Access forbidden: no token was created', 403);
		}

		return $this->rawEditorHTML($editor_url, $src, $token, $token_ttl, $title);
	}

	public function getEditorFrameHTML(string $editor_url, string $src, string $token, int $token_ttl, array $options = []): string
	{
		// access_token_TTL: A 64-bit integer containing the number of milliseconds since
		// January 1, 1970 UTC and representing the expiration date and time stamp of the access_token.
		// Despite its misleading name, it doesn't represent a time duration for which the access token is valid.
		$token_ttl *= 1000;

		// Append WOPI host URL
		$url = $this->setEditorOptions($editor_url, ['WOPISrc' => $src]);

		$js = '';

		// Collabora specific JS event
		// see https://sdk.collaboraonline.com/docs/postmessage_api.html
		// and also: https://github.com/nextcloud/richdocuments/blob/9857854151e4e07f82bb6dad81f9741d37b9b858/src/view/Office.vue#L547
		if (false !== strpos($editor_url, 'cool.html')) {
			$close_action = 'null';

			$js .= '
			var origin = document.forms[0].action.replace(/^(https?:\/\/[^\/]+)\/.*$/, \'$1\');
			var iframe = document.querySelector(\'iframe\');
			var filename = null;

			function send(id, values)
			{
				iframe.contentWindow.postMessage(JSON.stringify({
					\'MessageId\': id,
					\'SendTime\': Date.now(),
					\'Values\': values ?? {}
				}), origin);
			}

			window.addEventListener(\'message\', event => {
				// Make sure we only trust Collabora events
				if (event.origin !== origin) return;
				if (event.source !== iframe.contentWindow) return;

				var msg = JSON.parse(event.data);
				var id = msg.MessageId;
				var args = msg.Values;

				if (id === \'App_LoadingStatus\' && args.Status === \'Document_Loaded\') {
					send(\'Host_PostmessageReady\');
				}
				else if (id === \'Action_Load_Resp\' && args.success) {
					send(\'Host_PostmessageReady\');
				}
				else if (id === \'UI_SaveAs\') {
					var ext = args.format ?? null;
					var name = \'new_file\' + (ext ?? \'.ext\');
					var save_as_message = navigator.language.match(/\bfr\b/) ? \'Indiquez le nom du nouveau fichier\' : \'Enter new file name\';

					if (new_name = window.prompt(save_as_message, name)) {
						send(\'Action_SaveAs\', {Filename: new_name});
					}
				}
				else if (window.parent) {
					const evt = new CustomEvent(id, { detail: {args, send} });
					window.parent.dispatchEvent(evt);
				}
			});';
		}

		return <<<EOF
		<form target="frame" action="{$url}" method="post">
			<input name="access_token" value="{$token}" type="hidden" />
			<input name="access_token_ttl" value="{$token_ttl}" type="hidden" />
		</form>

		<iframe id="frame" name="frame" allow="clipboard-read *; clipboard-write *;" allowfullscreen="true"></iframe>

		<script type="text/javascript">
		document.forms[0].submit();
		{$js}
		</script>
EOF;
	}

	public function rawEditorHTML(string $editor_url, string $src, string $token, int $token_ttl, string $title = 'Document', array $options = []): string
	{
		$frame = $this->getEditorFrameHTML($editor_url, $src, $token, $token_ttl, $options);

		return <<<EOF
		<!DOCTYPE html>
		<html>
		<head>
			<meta charset="utf-8" />
			<meta http-equiv="X-UA-Compatible" content="IE=edge" />
			<meta name="viewport" content="width=device-width" />
			<title>{$title}</title>
			<style type="text/css">
				body {
					margin: 0;
					padding: 0;
					overflow: hidden;
					-ms-content-zooming: none;
				}
				#frame {
					width: 100%;
					height: 100%;
					position: absolute;
					top: 0;
					left: 0;
					right: 0;
					bottom: 0;
					margin: 0;
					border: none;
					display: block;
				}
			</style>
		</head>

		<body>
			{$frame}
		</body>
		</html>
EOF;
	}

	/**
	 * Returns a base64 string safe for URLs
	 * @param  string $str
	 * @return string
	 */
	static public function base64_encode_url_safe($str)
	{
		return rtrim(strtr(base64_encode($str), '+/', '-_'), '=');
	}

	/**
	 * Decodes a URL safe base64 string
	 * @param  string $str
	 * @return string
	 */
	static public function base64_decode_url_safe($str)
	{
		return base64_decode(str_pad(strtr($str, '-_', '+/'), strlen($str) % 4, '=', STR_PAD_RIGHT));
	}
}
