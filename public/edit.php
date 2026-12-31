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
 * File: edit.php
 * This file implements the handling of edit forms.
 * The form layout is retrieved from the *Handler classes, which also do
 * the actual work of verifying and storing the values.
 *
 * GET parameters:
 *      table   what to edit (*Handler)
 *      edit    item to edit (if net given: a new item will be created)
 *      additional parameters will be accepted if specified in *Handler->webformConfig()[prefill] when creating a new item
 */

require_once('common.php');

$smarty = PFASmarty::getInstance();

$username = authentication_get_username(); # enforce login

$table = safepost('table', safeget('table'));

if (empty($table)) {
    throw new \InvalidArgumentException("Invalid table name given!");
}

$handlerclass = ucfirst($table) . 'Handler';

if (!preg_match('/^[a-z]+$/', $table) || !file_exists(dirname(__FILE__) . "/../model/$handlerclass.php")) { # validate $table
    throw new \InvalidArgumentException("Invalid table name given!");
}

$error = 0;
$values = [];
$edit = safepost('edit', safeget('edit'));
$new = 0;
if ($edit == "") {
    $new = 1;
}

$is_admin = authentication_has_role('admin');

$handler = new $handlerclass($new, $username, $is_admin);
$formconf = $handler->webformConfig();

if ($is_admin) {
    authentication_require_role($formconf['required_role']);
} else {
    if (empty($formconf['user_hardcoded_field'])) {
        throw new \InvalidArgumentException($handlerclass . ' is not available for users');
    }
}

if (!empty($formconf['disable_edit_form'])) {
    throw new \InvalidArgumentException($handlerclass . ' can not be edited via edit.php');
}

$allow_new_alias_source = $handler instanceof AliasdomainHandler && $handler->canCreateSource();
$smarty->assign('allow_new_alias_source', $allow_new_alias_source);
$smarty->assign('create_alias_source', false);
$smarty->assign('new_alias_source', '');
if ($new == 0 || $formconf['early_init']) {
    if (!$handler->init($edit)) {
        if (count($handler->errormsg) == 0) {
            # should never happen and indicates a bug in $handler->init()
            flash_error($handlerclass . "->init() failed, but didn't set any error message");
        }
        flash_error($handler->errormsg);
        header("Location: " . $formconf['listview']);
        exit;
    }
}

$form_fields = $handler->getStruct();
$id_field = $handler->getId_field();
$allow_domain_alias_handoff = $handler instanceof DomainHandler && $new
    && authentication_has_role('global-admin') && Config::bool('alias_domain')
    && !empty($form_fields['domain']['editable']) && !empty($form_fields['domain']['display_in_form']);
$smarty->assign('allow_domain_alias_handoff', $allow_domain_alias_handoff);

if ($_SERVER['REQUEST_METHOD'] == "GET") {
    if ($allow_new_alias_source && safeget('from_domain') === '1' && isset($_SESSION['aliasdomain_source_handoff'])) {
        $smarty->assign('create_alias_source', true);
        $smarty->assign('new_alias_source', $_SESSION['aliasdomain_source_handoff']);
        unset($_SESSION['aliasdomain_source_handoff']);
    }

    if ($new) { # new - prefill fields from URL parameters if allowed in $formconf['prefill']
        if (isset($formconf['prefill'])) {
            foreach ($formconf['prefill'] as $field) {
                $prefillvalue = safeget($field, safesession("prefill:$table:$field"));
                if ($prefillvalue != '') {
                    $form_fields[$field]['default'] = $prefillvalue;
                    $handler->prefill($field, $prefillvalue);
                }
            }
        }
        $form_fields = $handler->getStruct(); # refresh $form_fields - a prefill field might have changed something
    } else { # edit mode - read values from database
        if (!$handler->view()) {
            flash_error($handler->errormsg);
            header("Location: " . $formconf['listview']);
            exit;
        } else {
            $values = $handler->result;
            $values[$id_field] = $edit;
        }
    }
}


if ($_SERVER['REQUEST_METHOD'] == "POST") {
    CsrfToken::assertValid(safepost('CSRF_Token'));

    # Reset TOTP secret (mailbox/admin edit by Admin)
    if (safepost('reset_totp') === '1') {
        if (!$is_admin) {
            http_response_code(403);
            exit(Config::lang('invalid_parameter'));
        }

        if (Config::bool('totp') && !$new && ($table === 'mailbox' || $table === 'admin')) {

            if (!$handler->init($edit)) {
                flash_error($handler->errormsg);
                header("Location: " . $formconf['listview']);
                exit;
            }

            try {
                $totp = new TotpPf($table, new Login($table));
                $totp->removeTotpFromUser($edit);
                flash_info(Config::lang_f('pTOTP_reset_success', $edit));
            } catch (Exception $e) {
                error_log("TOTP reset failed for $table/$edit: " . $e->getMessage());
                flash_error(Config::lang_f('pTOTP_reset_failed', $edit) . $e->getMessage());
            }

            header("Location: edit.php?table=" . urlencode($table) . "&edit=" . urlencode($edit));
            exit;
        }
    }

    $inp_values = [];

    if (isset($_POST['value']) && is_array($_POST['value'])) {
        $inp_values = $_POST['value'];
    }

    if ($handler instanceof DomainHandler && $new && safepost('domain_as_alias') === '1') {
        if (!$allow_domain_alias_handoff) {
            http_response_code(403);
            exit(Config::lang('invalid_parameter'));
        }

        $domain = $inp_values['domain'] ?? '';
        $_SESSION['aliasdomain_source_handoff'] = is_string($domain) ? $domain : '';
        header('Location: edit.php?table=aliasdomain&from_domain=1', true, 303);
        exit;
    }

    foreach ($form_fields as $key => $field) {
        if ($field['editable'] && $field['display_in_form']) {
            if (!isset($inp_values[$key])) {
                $inp_values[$key] = '';
            }

            if ($field['type'] == 'bool' && $inp_values[$key] == '') {
                $values[$key] = 0; # isset() for unchecked checkboxes is always false
            } elseif ($field['type'] == 'txtl') {
                $values[$key] = $inp_values[$key];
                $values[$key] = preg_replace('/\\\r\\\n/', ',', $values[$key]);
                $values[$key] = preg_replace('/\r\n/', ',', $values[$key]);
                $values[$key] = preg_replace('/,[\s]+/i', ',', $values[$key]);
                $values[$key] = preg_replace('/[\s]+,/i', ',', $values[$key]);
                $values[$key] = preg_replace('/,,*/', ',', $values[$key]);
                $values[$key] = preg_replace('/,*$|^,*/', '', $values[$key]);
                if ($values[$key] == '') {
                    $values[$key] = array();
                } else {
                    $values[$key] = explode(",", $values[$key]);
                }
            } else {
                $values[$key] = $inp_values[$key];
            }
        }
    }

    if (isset($formconf['hardcoded_edit']) && $formconf['hardcoded_edit']) {
        $values[$id_field] = $form_fields[$id_field]['default'];
    } elseif ($new == 0) {
        $values[$id_field] = $edit;
    }

    if ($new && ($form_fields[$id_field]['display_in_form'] == 0)) {
        if ($form_fields[$id_field]['editable'] == 1) { # address split to localpart and domain?
            $values[$id_field] = $handler->mergeId($values);
        } else { # probably auto_increment
            $values[$id_field] = '';
        }
    }

    if ($handler instanceof AliasdomainHandler && $new) {
        if (safepost('create_alias_source') === '1' && $handler->enableNewSource()) {
            $values[$id_field] = safepost('new_alias_source');
            $smarty->assign('create_alias_source', true);
            $smarty->assign('new_alias_source', $values[$id_field]);
        } elseif (!is_string($values[$id_field] ?? null)) {
            $values[$id_field] = '';
        }
    }

    if (!$handler->init($values[$id_field])) {
        $error = 1;
    }

    if (!$handler->set($values)) {
        $error = 1;
    }

    $form_fields = $handler->getStruct(); # refresh $form_fields - set() might have changed something

    if ($error != 1) {
        if ($handler->save()) {
            flash_info($handler->infomsg);

            if (count($handler->errormsg)) { # might happen if domain_postcreation fails
                flash_error($handler->errormsg);
            }

            # remember prefill values for next usage of the form
            if (isset($formconf['prefill'])) {
                foreach ($formconf['prefill'] as $field) {
                    if (isset($values[$field])) {
                        $_SESSION["prefill:$table:$field"] = $values[$field];
                    }
                }
            }

            if ($formconf['listview'] == 'list-virtual.php') {
                $bits = [];
                $bits['domain'] = $_SESSION['list-virtual:domain'] ?? null;
                $bits['limit'] = $_SESSION['list-virtual:limit'] ?? null;
                header("Location: " . $formconf['listview'] . '?' . http_build_query(array_filter($bits)));
                exit(0);
            }

            header("Location: " . $formconf['listview']);
            exit;
        }
    }
}

if ($error != 1 && $new) { # no error and not in edit mode - reset fields to default for new item
    $values = array();
    foreach ($form_fields as $key => $_) {
        $values[$key] = $form_fields[$key]['default'];
    }
}

$errormsg = $handler->errormsg;
$fielderror = array();

foreach ($form_fields as $key => $_) {
    if ($form_fields[$key]['display_in_form']) {
        if (isset($errormsg[$key])) {
            $fielderror[$key] = $errormsg[$key];
            unset($errormsg[$key]);
        } else {
            $fielderror[$key] = '';
        }
        // Output is auto-escaped by Smarty
        if (isset($values[$key])) {
            $smarty->assign("value_$key", $values[$key]);
        } else {
            $smarty->assign("value_$key", $form_fields[$key]['default']);
        }
    }
}

if (count($errormsg)) {
    flash_error($errormsg);
} # display the remaining error messages (not related to a field) with flash_error

if ($new) {
    $smarty->assign('mode', 'create');
    $smarty->assign('formtitle', Config::lang($formconf['formtitle_create']));
    $smarty->assign('submitbutton', Config::lang($formconf['create_button']));
} else {
    $smarty->assign('mode', 'edit');
    $smarty->assign('formtitle', Config::lang($formconf['formtitle_edit']));
    $smarty->assign('submitbutton', Config::lang('save'));
}

$smarty->assign('cancel_url', $formconf['listview']);

$smarty->assign('struct', $form_fields);
$smarty->assign('fielderror', $fielderror);
$smarty->assign('table', $table);
$smarty->assign('smarty_template', 'editform');
$smarty->display('index.tpl');

/* vim: set expandtab softtabstop=4 tabstop=4 shiftwidth=4: */
