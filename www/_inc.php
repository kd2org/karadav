<?php

namespace KaraDAV;

use function KD2\_;
use KD2\ErrorManager;
use KD2\Translate;

require_once __DIR__ . '/../init.php';

$users = new Users;
$logged_user = $users->current();

$file = basename($_SERVER['PHP_SELF']);

if (!$logged_user
	&& !in_array($file, ['login.php', 'session.php'])) {
	header(sprintf('Location: %slogin.php', WWW_URL));
	exit;
}

$tpl->assign(compact('logged_user', 'users'));

function form_exec_if($condition, callable $fn, ?string $redirect = null): void
{
    global $tpl;

    if (is_string($condition)) {
        $condition = !empty($_POST[$condition]);
    }

    if (!$condition) {
        return;
    }

    try {
        if (!csrf_check()) {
            throw new UserException(_('Temporary error, please re-submit the form'));
        }

        $fn();

        if ($redirect) {
            header('Location: ' . WWW_URL . $redirect);
            exit;
        }
    }
    catch (UserException|\UnexpectedValueException $e) {
        $tpl->assign('form_error', $e->getMessage());
    }
}

function csrf_check(): bool
{
	if (empty($_POST['_c_'])) {
		return false;
	}

	$verify = strtok($_POST['_c_'], ':');
	$random = base64_decode(strtok(':'));
	$expire = strtok(false);

	if ($expire < time()) {
		return false;
	}

	$action = $_SERVER['REQUEST_URI'];

	$token = hash_hmac('sha256', $expire . $random . $action, STORAGE_PATH . session_id());

	return hash_equals($token, $verify);
}

Translate::setLocale(Translate::getHttpLang());
Translate::setLocale('fr');
