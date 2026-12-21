<?php

require_once 'common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}
$username = authentication_get_username();
authentication_require_role('admin');
CsrfToken::assertValid(safepost('CSRF_Token'));
$id = safepost('id');
$handler = new FetchmailHandler(0, $username);
if (!ctype_digit($id) || !$handler->validationEnabled() || !$handler->init($id)) {
    http_response_code(403);
    exit;
}
$status = $handler->validateConnection();
if ($status === null) {
    http_response_code(403);
    exit;
}
require_once dirname(__DIR__) . '/model/Fetchmail/Runner.php';
$message = Config::lang(\PostfixAdmin\Fetchmail\validationLabel($status));
if ($status === 'ok') {
    flash_info($message);
} else {
    flash_error($message);
}
header('Location: list.php?table=fetchmail', true, 303);
