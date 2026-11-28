<?php

require_once 'common.php';

$username = authentication_get_username();
authentication_require_role('admin');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}

CsrfToken::assertValid(safepost('CSRF_Token'));
$enabled = safepost('enabled');
if ($enabled !== '0' && $enabled !== '1') {
    http_response_code(400);
    exit;
}

$handler = new DomainHandler(0, $username);
try {
    $count = $handler->updateMailboxSmtp(safepost('domain'), $enabled === '1');
    flash_info(Config::lang_f('smtp_domain_updated', (string)$count));
} catch (InvalidArgumentException $exception) {
    http_response_code(403);
    exit;
} catch (LogicException $exception) {
    http_response_code(409);
    exit;
}

header('Location: list.php?table=domain', true, 303);
