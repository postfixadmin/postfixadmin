<?php

/**
 * @param 'admin'|'users' $context
 */
function renderPasswordChange(string $context): void
{
    if (!in_array($context, ['admin', 'users'])) {
        throw new \InvalidArgumentException("context must be admin or users");
    }

    $smarty = PFASmarty::getInstance();

    $tCode = null;
    $tUsername = null;

    if ($context === 'admin' && !Config::read('forgotten_admin_password_reset')) {
        throw new \InvalidArgumentException('Password change is disabled by configuration option: forgotten_admin_password_reset or mailbox_postpassword_script');
    }

    if ($context === 'users' && (!Config::read('forgotten_user_password_reset') || Config::read('mailbox_postpassword_script'))) {
        throw new \InvalidArgumentException('Password change is disabled by configuration option: forgotten_user_password_reset or mailbox_postpassword_script');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $tUsername = safeget('username');
        $tCode = safeget('code');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (safepost('fCancel')) {
            header('Location: main.php');
            exit(0);
        }

        $fPassword = safepost('fPassword');
        $fPassword2 = safepost('fPassword2');

        $tUsername = safepost('fUsername');
        $tCode = trim(safepost('fCode'));

        if (empty($fPassword) or ($fPassword != $fPassword2)) {
            flash_error(Config::lang('pPassword_password_text_error'));
        } else {
            $handler = $context === 'admin' ? new AdminHandler() : new MailboxHandler();
            $totppf = new TotpPf($context === 'admin' ? 'admin' : 'mailbox', new Login($context === 'admin' ? 'admin' : 'mailbox'));

            $result = PasswordChangeAttempt::run($handler, $totppf, $tUsername, $tCode, safepost('fTOTP_code'), $fPassword, $fPassword2);

            foreach ($result['errors'] as $msg) {
                flash_error($msg);
            }

            if ($result['success']) {
                // only reachable once the new password has actually been validated and
                // persisted, and the recovery code invalidated - see security report on
                // init_session() being called too early - https://github.com/postfixadmin/postfixadmin/pull/1165
                init_session($tUsername, $context === 'admin', true);
                flash_info(Config::lang_f('pPassword_result_success', $tUsername));
                header('Location: main.php');
                exit(0);
            }
        }
    }

    $totppf = new TotpPf($context === 'admin' ? 'admin' : 'mailbox', new Login($context === 'admin' ? 'admin' : 'mailbox'));
    $tTotpRequired = $totppf->usesTOTP($tUsername);
    $smarty->assign('tTotpRequired', $tTotpRequired);
    $smarty->assign('language_selector', language_selector());
    $smarty->assign('tUsername', $tUsername);
    $smarty->assign('tCode', $tCode);
    $smarty->assign('smarty_template', 'password-change');
    $smarty->display('index.tpl');
}

/**
 * @param 'admin'|'users' $context
 */
function renderPasswordRecovery(string $context): void
{
    $smarty = PFASmarty::getInstance();

    if (!in_array($context, ['admin', 'users'])) {
        throw new \InvalidArgumentException("context must be admin or users");
    }

    if ($context === 'admin' && !Config::read('forgotten_admin_password_reset') ||
        $context === 'users' && (!Config::read('forgotten_user_password_reset') || Config::read('mailbox_postpassword_script'))) {
        throw new \InvalidArgumentException('Password reset is disabled by configuration option: forgotten_admin_password_reset or mailbox_postpassword_script');
    }

    if ($_SERVER['REQUEST_METHOD'] === "POST") {
        $start_time = microtime(true);

        $username = safepost('fUsername');
        if (empty($username)) {
            throw new \InvalidArgumentException("fUsername field required");
        }

        PasswordRecoveryRequest::send($context, $username);

        // throttle password reset requests to prevent brute force attack
        $elapsed_time = microtime(true) - $start_time;

        // we try to make sure the entire operation takes 2s
        if ($elapsed_time < 2.0) {
            // php 7.4+ should support underscores in numeric literals
            $sleep = (int)((2.0 - $elapsed_time) * 1_000_000.0);
            if ($sleep > 0) {
                usleep($sleep);
            }
        }

        flash_info(Config::Lang('pPassword_recovery_processed'));
    }

    $smarty->assign('language_selector', language_selector());
    $smarty->assign('smarty_template', 'password-recover');
    $smarty->display('index.tpl');
}
