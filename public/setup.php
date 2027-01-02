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
 * File: setup.php
 * Used to help ensure a server is setup appropriately during installation/setup.
 * Template File: setup.tpl
 */

require_once('common.php');

$configSetupPassword = Config::read_string('setup_password');

$errors = [];

$configSetupDone = false;
$authenticated = false;
$old_setup_password = false;


if (strlen($configSetupPassword) == 73 && strpos($configSetupPassword, ':') == 32) {
    $old_setup_password = true;
} elseif ($configSetupPassword != 'changeme' && $configSetupPassword != '') {
    $configSetupDone = true;

    $pass = safepost('setup_password', 'invalid');

    if ($pass != 'invalid') {
        if (password_verify(safepost('setup_password', 'invalid'), $configSetupPassword)) {
            $authenticated = true;
        } else {
            error_log("PostfixAdmin setup login failed (ip_address: {$_SERVER['REMOTE_ADDR']})");
            $errors['setup_login_password'] = "Password verification failed.";
        }
    }
}

// "generate setup password" form
$setup_password_hash = '';
$setup_password_form_error = false;

if (!$authenticated && !$configSetupDone && safepost('form') === "setuppw") {
    if (safepost('setup_password', 'abc') != safepost('setup_password2')) {
        $errors['setup_password'] = "The two passwords differ!";
        $setup_password_form_error = true;
    } else {
        $msgs = validate_password(safepost('setup_password'));

        if (empty($msgs)) {
            // form has been submitted; both fields filled in, so generate a new setup password.
            $setup_password_hash = password_hash(safepost('setup_password'), PASSWORD_DEFAULT);
        } else {
            $setup_password_form_error = true;
            $errors['setup_password'] = implode(', ', $msgs);
        }
    }
}

$check = do_software_environment_check();

// Database connection + schema upgrade
$php_error_log = (string)ini_get('error_log');
$db_connected = false;
$db_update_output = null;
$db_update_failed = false;
$db_update_exception = '';

try {
    $db_connected = (bool)db_connect();
} catch (\Exception $e) {
    error_log("Couldn't perform PostfixAdmin database update - failed to connect to db? " . $e->getMessage() . " Trace: " . $e->getTraceAsString());
}

if ($db_connected) {
    try {
        ob_start();
        $ret = require_once(dirname(__FILE__) . '/upgrade.php');
        $output = ob_get_clean();
        if ($ret) {
            $db_update_output = $output;
        }
    } catch (\Exception $e) {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        $db_update_failed = true;
        $db_update_exception = $e->getMessage();
        error_log("Couldn't perform PostfixAdmin database update via upgrade.php - " . $e->getMessage() . " Trace: " . $e->getTraceAsString());
    }
}

// Database integrity check
$integrity_checked = false;
$integrity_failed = false;
$integrity_problems = [];

if ($authenticated && safepost('submit') === 'check_integrity') {
    $integrity_checked = true;
    try {
        $integrity_problems = array_values(array_filter(
            (new DatabaseIntegrityChecker())->check(),
            fn(array $result): bool => $result['orphan_count'] > 0
        ));
    } catch (\Exception $e) {
        $integrity_failed = true;
        error_log("Couldn't perform PostfixAdmin database integrity check - " . $e->getMessage() . " Trace: " . $e->getTraceAsString());
    }
}

// Create superadmin + list existing superadmins
$setup_message = '';
$admin_created = false;
$admin_create_failed = false;
$admins = [];

if ($authenticated && $db_connected) {
    if (safepost("submit") === "createadmin") {
        // XXX need to ensure domains table includes an 'ALL' entry.
        $table_domain = table_by_key('domain');
        $rows = db_query_all("SELECT * FROM $table_domain WHERE domain = 'ALL'");
        if (empty($rows)) {
            // all other fields should default through the schema.
            db_insert('domain', array('domain' => 'ALL', 'description' => '', 'transport' => ''));
        }

        $values = array(
            'username' => safepost('username'),
            'password' => safepost('password'),
            'password2' => safepost('password2'),
            'superadmin' => 1,
            'domains' => array(),
            'active' => 1,
        );

        list($error, $setup_message, $errors) = create_admin($values);

        if ($error == 1) {
            error_log("failed to add admin - " . json_encode([$error, $setup_message, $errors]));
            $admin_create_failed = true;
        } else {
            $admin_created = true;
        }
    }

    $table_admin = table_by_key('admin');
    $admins = db_query_all("SELECT * FROM $table_admin WHERE superadmin = :admin AND active = :active", ['admin' => true, 'active' => true]);
}

$smarty = PFASmarty::getInstance();
$smarty->assign('errors', $errors);
$smarty->assign('insecure_connection', !isset($_SERVER['HTTPS']));
$smarty->assign('setup_password_configured', $configSetupDone);
$smarty->assign('authenticated', $authenticated);
$smarty->assign('old_setup_password', $old_setup_password);
$smarty->assign('setup_password_hash', $setup_password_hash);
$smarty->assign('setup_password_form_error', $setup_password_form_error);
$smarty->assign('check', $check);
$smarty->assign('php_error_log', $php_error_log);
$smarty->assign('db_connected', $db_connected);
$smarty->assign('db_update_output', $db_update_output);
$smarty->assign('db_update_failed', $db_update_failed);
$smarty->assign('db_update_exception', $db_update_exception);
$smarty->assign('integrity_checked', $integrity_checked);
$smarty->assign('integrity_failed', $integrity_failed);
$smarty->assign('integrity_problems', $integrity_problems);
$smarty->assign('admins', $admins);
$smarty->assign('setup_message', $setup_message);
$smarty->assign('admin_created', $admin_created);
$smarty->assign('admin_create_failed', $admin_create_failed);
$smarty->display('setup.tpl');

function create_admin($values)
{
    define('POSTFIXADMIN_SETUP', 1); # avoids instant redirect to login.php after creating the admin

    $handler = new AdminHandler(1, 'setup.php');

    if (!$handler->init($values['username'])) {
        return [1, "", $handler->errormsg];
    }

    if (!$handler->set($values)) {
        return [1, "", $handler->errormsg];
    }

    if (!$handler->save()) {
        return [1, "", $handler->errormsg];
    }

    return [0, $handler->infomsg['success'], array()];
}

/**
 * @return array like: ['info' => string[], 'warn' => string[], 'error' => string[] ]
 */
function do_software_environment_check()
{
    $CONF = Config::getInstance()->getAll();

    $warn = [];
    $error = [];
    $info = [];


    //
    // Check for availability functions
    //
    $f_phpversion = function_exists("phpversion");
    $f_apache_get_version = function_exists("apache_get_version");

    $m_pdo = extension_loaded("PDO");
    $m_pdo_mysql = extension_loaded("pdo_mysql");
    $m_pdo_pgsql = extension_loaded('pdo_pgsql');
    $m_pdo_sqlite = extension_loaded("pdo_sqlite");

    $f_session_start = function_exists("session_start");
    $f_preg_match = function_exists("preg_match");
    $f_mb_encode_mimeheader = function_exists("mb_encode_mimeheader");

    $file_local_config = realpath(__DIR__ . "/../config.local.php");

    // Fall back to looking in /etc/postfixadmin for config.local.php (Debian etc)
    // this check might produce a false positive if someone has a legacy PostfixAdmin installation.
    if (!file_exists($file_local_config) && is_dir('/etc/postfixadmin')) {
        if (file_exists('/etc/postfixadmin/config.local.php')) {
            $file_local_config = '/etc/postfixadmin/config.local.php';
        }
    }

    // Check for PHP version
    $phpversion = 'unknown-version';

    if ($f_phpversion) {
        if (version_compare(PHP_VERSION, '7.0.0', '<')) {
            $error[] = "Error: Depends on: PHP v7.0+. You must upgrade.";
        } else {
            $info[] = "PHP version - " . phpversion();
        }
    } else {
        $error[] = "Unable to check for PHP version. (PHP_VERSION not found?)";
    }

    // Check for Apache version
    if ($f_apache_get_version) {
        $info[] = "Webserver - " . apache_get_version();
    }

    if (empty(Config::read_string('site_url'))) {
        $warn[] = "\$CONF['site_url'] is not set, password-recovery via email will not work. ";
    }

    $info[] = "Postfixadmin public url detected as " . getSiteUrl($_SERVER) . " use \$CONF['site_url'] to override";

    $info[] = "Postfixadmin installed at - " . realpath(__DIR__);

    $error_log_file = ini_get('error_log');

    if (file_exists($error_log_file) && is_writable($error_log_file)) {
        $info[] = "PHP Error log (check your php.ini for <code>error_log</code>) is - $error_log_file";
    }

    if (file_exists($error_log_file) && !is_writeable($error_log_file)) {
        $warn[] = "PHP Error log (<code>error_log</code>) is - $error_log_file, but is not writeable. Postfixadmin will be unable to log error(s). <a href='https://www.php.net/manual/en/errorfunc.configuration.php#ini.error-log'>PHP docs on configuring</a>.";
    }


    $templates_c_dir = __DIR__ . '/../templates_c';

    if (is_dir($templates_c_dir) && is_writeable($templates_c_dir)) {
        $info[] = "Smarty templates_c (" . realpath($templates_c_dir) . ") directory exists and is writeable.";
    } else {
        $warn[] = "Warning: Smarty templates directory $templates_c_dir does not exist, or is not writeable. Please create and set permissions to allow PHP to write to it.";
    }

    if (file_exists($file_local_config)) {
        $info[] = "config.local.php file found (" . realpath($file_local_config) . ")";
    } else {
        $warn[] = "Warning: config.local.php - NOT FOUND - It's Recommended to store your own settings in config.local.php instead of editing config.inc.php";
    }

    // Check if there is support for at least 1 database
    if (!($m_pdo && ($m_pdo_mysql || $m_pdo_sqlite || $m_pdo_pgsql))) {
        $error[] = "There is no database (PDO) support in your PHP setup, you MUST install a suitable PHP PDO extension (e.g. pdo_pgsql, pdo_mysql or pdo_sqlite).";
    }

    if (!$m_pdo_mysql && $CONF['database_type'] == 'mysql') {
        $error[] = "Database support - MySQL compatible extension (pdo_mysql) not found";
    }

    if (!$m_pdo_pgsql && $CONF['database_type'] == 'pgsql') {
        $error[] = "Database support - PostgreSQL (pdo_pgsql) extension not found";
    }

    if (!$m_pdo_sqlite && $CONF['database_type'] == 'sqlite') {
        $error[] = "Database support - SQLite (pdo_sqlite) PHP extension not found";
    }

    if (!$m_pdo_mysql && !$m_pdo_sqlite && !$m_pdo_pgsql) {
        $error[] = "No database support available (mysql, sqlite or postgresql)";
    }

    if (empty($CONF['encrypt'])) {
        $error[] = 'Password hashing - <code>$CONF["encrypt"]</code> is empty. Please check your config.inc.php / config.local.php file.';
    } else {
        $info[] = 'Password hashing - <code>$CONF["encrypt"] = ' . $CONF['encrypt'] . "</code>";

        try {
            $output = pacrypt('foobar');
            if ($output == 'foobar') {
                $warn[] = "You appear to be using a cleartext <code>\$CONF['encrypt']</code> setting. This is insecure. You have been warned. Your users deserve better";
            }
            $info[] = 'Password hashing - <code>$CONF["encrypt"]</code> - hash generation OK';
        } catch (\Exception $e) {
            $error[] = "Password Hashing - attempted to use configured encrypt backend (<code>{$CONF['encrypt']}</code>) triggered an error: " . $e->getMessage();

            if (is_writeable($error_log_file)) {
                $err = "Possibly helpful error_log messages - " . htmlspecialchars(
                        implode("",
                            array_slice(file($error_log_file), -4, 3)  // last three lines, might fail miserably if error_log is large.
                        )
                    );

                $error[] = nl2br($err);
            }

            $error[] = "You will have problems logging into PostfixAdmin.";

            if (preg_match('/^dovecot:/', $CONF['encrypt'])) {
                $error[] = "Check out our Dovecot documentation at https://github.com/postfixadmin/postfixadmin/blob/master/DOCUMENTS/DOVECOT.txt, specifically around '3. Permissions'.";
            }
        }
    }

    if (empty($CONF['admin_email'])) {
        $warn[] = 'Admin Email - From address missing. Please add specify an admin_email in your config.inc.php or config.local.php e.g. <code>$CONF["admin_email"] = "Support Person &lt;support@yourdomain.com&gt;";</code>';
    }

    $dsn = 'Could not generate';

    try {
        $dsn = db_connection_string();

        $info[] = "Database connection configured OK (using PDO <code>$dsn</code>)";
        db_connect();
        $info[] = "Database connection - connected OK";
    } catch (Exception $e) {
        $error[] = "Database connection string : " . $dsn;
        $error[] = "Problem connecting to database, check database configuration (\$CONF['database_*'] entries in config.local.php)";
        $error[] = $e->getMessage();
    }


    // Session functions
    if ($f_session_start) {
        $info[] = "Depends on: PHP session support - OK";
    } else {
        $error[] = "Error: Depends on: PHP session support - NOT FOUND. (FreeBSD: portinstall php$phpversion-session ?)";
    }


    // PCRE functions
    if ($f_preg_match) {
        $info[] = "Depends on: PHP pcre support - OK";
    } else {
        $error[] = "Error: Depends on: PHP pcre support - NOT FOUND. (FreeBSD: portinstall php$phpversion-pcre)";
    }

    // Multibyte functions
    if ($f_mb_encode_mimeheader) {
        $info[] = "Depends on: PHP mbstring support - OK";
    } else {
        $error[] = "Error: Depends on: PHP mbstring support - NOT FOUND. (FreeBSD: portinstall php$phpversion-mbstring?)";
    }


    return ['error' => $error, 'warn' => $warn, 'info' => $info];
}
