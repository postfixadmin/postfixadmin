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

try {
    $result = MailboxHandler::updateDomainSmtp($username, safepost('domain'), $enabled === '1');
    flash_info(Config::lang_f('smtp_domain_updated', (string)$result['changed']));
    if ($result['failed'] !== []) {
        flash_error(Config::lang_f('smtp_domain_failed', implode(', ', $result['failed'])));
    }
    if ($result['warnings'] !== []) {
        flash_error(Config::lang_f('smtp_domain_warnings', implode(', ', $result['warnings'])));
    }
    if ($result['auditFailed']) {
        flash_error(Config::lang('smtp_domain_audit_failed'));
    }
} catch (InvalidArgumentException $exception) {
    http_response_code(403);
    exit;
} catch (LogicException $exception) {
    http_response_code(409);
    exit;
}

header('Location: list.php?table=domain', true, 303);
