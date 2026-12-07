<?php

/**
 * Postfix Admin
 *
 * LICENSE
 * This source file is subject to the GPL license that is bundled with
 * this package in the file LICENSE.TXT.
 *
 * Further details on the project are available at https://github.com/postfixadmin/postfixadmin
 *
 * @version $Id$
 * @license GNU GPL v2 or later.
 *
 * File: password-recover.php
 * Used by users and admins to recover their forgotten login password.
 * Template File: password-recover.tpl
 *
 * Template Variables:
 *
 * none
 *
 * Form POST \ GET Variables:
 *
 * fUsername
 */

final class PasswordRecoverPage
{
    private static function sendCodebyEmail($to, $username, $code)
    {
        try {
            $url = getPasswordRecoverySiteUrl() . 'password-change.php?username=' . urlencode($username) . '&code=' . $code;
        } catch (RuntimeException $e) {
            error_log(__FILE__ . ' - ' . $e->getMessage());
            return false;
        }

        return smtp_mail(
            to: $to,
            from: smtp_get_admin_email(false),
            subject_or_data: Config::Lang('pPassword_welcome'),
            body: Config::lang_f('pPassword_recovery_email_body', $url));
    }

    private static function sendCodebySMS($to, $username, $code)
    {
        $text = Config::lang_f('pPassword_recovery_sms_body', $code);

        $function = Config::read('sms_send_function');
        if ($function && is_callable($function)) {
            $result = $function($to, $text);
            return $result !== false;
        }
        return false;
    }

    public static function run(string $context): void
    {
        $smarty = PFASmarty::getInstance();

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

            $table = $context === 'admin' ? 'admin' : 'mailbox';
            $login = new Login($table);

            $token = $login->generatePasswordRecoveryCode($username);

            if ($token !== false) {
                $table = table_by_key($context === 'users' ? 'mailbox' : 'admin');
                $row = db_query_one("SELECT * FROM $table WHERE username= :username", array('username' => $username));

                // $row must exist unless there's a race condition?

                $email_other = isset($row['email_other']) ? trim($row['email_other']) : null;
                $phone = isset($row['phone']) ? trim($row['phone']) : null;

                if ($email_other) {
                    self::sendCodebyEmail($email_other, $username, $token);
                } elseif ($phone) {
                    self::sendCodebySMS($phone, $username, $token);
                } else {
                    error_log(__FILE__ . " - No mechanism configured for password-recovery.");
                }

            }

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
}

/* vim: set expandtab softtabstop=4 tabstop=4 shiftwidth=4: */
