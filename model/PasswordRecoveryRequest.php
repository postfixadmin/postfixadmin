<?php

final class PasswordRecoveryRequest
{
    /**
     * @param 'admin'|'users' $context
     */
    public static function send(string $context, string $username): void
    {
        $accountType = ($context === 'admin' ? 'admin' : 'mailbox');

        $login = new Login($accountType);

        $token = $login->generatePasswordRecoveryCode($username);

        if ($token === false) {
            error_log("Postfixadmin password recovery - token not generated for mailbox $username; cool down");
            return;
        }

        $table = table_by_key($accountType);
        $row = db_query_one("SELECT * FROM $table WHERE username = :username", ['username' => $username]);

        // $row must exist unless there's a race condition?
        $email_other = isset($row['email_other']) ? trim($row['email_other']) : null;
        $phone = isset($row['phone']) ? trim($row['phone']) : null;

        if ($email_other) {
            self::sendCodebyEmail($email_other, $username, $token, $accountType);
        } elseif ($phone) {
            self::sendCodebySMS($phone, $token);
        } else {
            error_log(__FILE__ . "Postfixadmin password recovery - No mechanism configured for password-recovery for $username (blank email_other and phone)");
        }

    }

    private static function sendCodebyEmail(string $to,
                                            string $username,
                                            #[\SensitiveParameter]
                                            string $code,
                                            string $accountType)
    {
        try {
            $path = $accountType === 'mailbox' ? 'users/password-change.php' : 'password-change.php';
            $url = getPasswordRecoverySiteUrl() . $path . '?username=' . urlencode($username) . '&code=' . $code;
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

    private static function sendCodebySMS($to, $code)
    {
        $text = Config::lang_f('pPassword_recovery_sms_body', $code);

        $function = Config::read('sms_send_function');
        if ($function && is_callable($function)) {
            $result = $function($to, $text);
            return $result !== false;
        }
        return false;
    }
}
