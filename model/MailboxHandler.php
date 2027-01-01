<?php

# $Id$

/**
 * Simple class to represent a user.
 */
class MailboxHandler extends PFAHandler
{
    public array $taskNames = ['Help', 'Add', 'Update', 'Delete', 'View', 'Scheme', 'Resetmfa'];

    protected string $db_table = 'mailbox';
    protected string $id_field = 'username';
    protected ?string $domain_field = 'domain';
    protected array $searchfields = ['username'];
    protected string $quota_error = 'pEdit_mailbox_quota_text_error';

    /**
     * Read the virtual mailbox list within the administrator's domain scope.
     * A null search selects the current domain. A search spans all managed domains.
     *
     * @return array{rows: array, pages: array, show_mfa: bool}
     */
    public function getOverview(string $domain, ?string $search, int $offset): array
    {
        if ($this->admin_username === '' || !in_array($domain, $this->allowed_domains, true)) {
            throw new InvalidArgumentException(Config::lang('invalid_parameter'));
        }

        $table_mailbox = table_by_key($this->db_table);
        $table_alias = table_by_key('alias');
        $table_domain = table_by_key('domain');
        $display_mailbox_aliases = Config::bool('alias_control_admin');
        $sql_select = "SELECT $table_mailbox.username, $table_mailbox.name, $table_mailbox.quota, $table_mailbox.modified, $table_mailbox.active, "
            . "CASE WHEN $table_mailbox.totp_secret IS NOT NULL AND $table_mailbox.totp_secret <> '' THEN 1 ELSE 0 END AS mfa ";
        if (Config::bool('smtp_active_flag')) {
            $sql_select .= ", $table_mailbox.smtp_active ";
        }
        $sql_from = " FROM $table_mailbox ";
        $sql_join = "";
        $sql_where = " WHERE ";
        $sql_order = " ORDER BY $table_mailbox.username ";
        $configured_page_size = Config::read('page_size');
        $page_size = is_numeric($configured_page_size) ? (int)$configured_page_size : 0;
        $sql_limit = " LIMIT $page_size OFFSET $offset";
        $sql_params = [];

        if ($search === null) {
            $sql_where .= " $table_mailbox.domain= :domain ";
            $sql_params['domain'] = $domain;
        } else {
            $sql_where .= db_in_clause("$table_mailbox.domain", $this->allowed_domains, $sql_params) . " ";
            $sql_where .= " AND ( $table_mailbox.username LIKE :searchterm OR $table_mailbox.name LIKE :searchterm ";
            $sql_params['searchterm'] = "%$search%";

            if ($display_mailbox_aliases) {
                $sql_where .= " OR $table_alias.goto LIKE :searchterm ";
            }
            $sql_where .= " ) ";
        }
        if ($display_mailbox_aliases) {
            $sql_select .= ", $table_alias.goto ";
            $sql_join .= " LEFT JOIN $table_alias ON $table_mailbox.username=$table_alias.address ";
        }

        if (Config::bool('password_expiration')) {
            $sql_select .= ", $table_mailbox.password_expiry as password_expiration, $table_domain.password_expiry as domain_password_expiration ";
            $sql_join .= " LEFT JOIN $table_domain ON $table_mailbox.domain=$table_domain.domain ";
        }

        if (Config::bool('vacation_control_admin')) {
            $table_vacation = table_by_key('vacation');
            $sql_select .= ", $table_vacation.active AS v_active ";
            $sql_join .= " LEFT JOIN $table_vacation ON $table_mailbox.username=$table_vacation.email ";
        }

        if (Config::bool('used_quotas') && Config::bool('new_quota_table')) {
            $table_quota2 = table_by_key('quota2');
            $sql_select .= ", $table_quota2.bytes as current ";
            $sql_join .= " LEFT JOIN $table_quota2 ON $table_mailbox.username=$table_quota2.username ";
        }

        if (Config::bool('used_quotas') && (!Config::bool('new_quota_table'))) {
            $table_quota = table_by_key('quota');
            $sql_select .= ", $table_quota.current ";
            $sql_join .= " LEFT JOIN $table_quota ON $table_mailbox.username=$table_quota.username ";
            $sql_where .= " AND ( $table_quota.path='quota/storage' OR  $table_quota.path IS NULL ) ";
        }

        // Check the complete authorized result set, before pagination.
        $show_mailbox_mfa = (bool)db_query_one("SELECT 1 $sql_from $sql_join $sql_where AND $table_mailbox.totp_secret IS NOT NULL AND $table_mailbox.totp_secret <> '' LIMIT 1", $sql_params);

        $mailbox_pagebrowser_query = "$sql_from\n$sql_join\n$sql_where\n$sql_order";

        $query = "$sql_select\n$mailbox_pagebrowser_query\n$sql_limit";

        $result = db_query_all($query, $sql_params);

        return [
            'rows' => $result,
            'pages' => create_page_browser("$table_mailbox.username", $mailbox_pagebrowser_query, $sql_params),
            'show_mfa' => $show_mailbox_mfa,
        ];
    }

    # init $this->struct, $this->db_table and $this->id_field
    protected function initStruct()
    {
        $passwordReset = (int)(Config::bool('forgotten_user_password_reset') && !Config::read('mailbox_postpassword_script'));
        $smtpActiveFlag = (int)(Config::bool('smtp_active_flag'));
        $reset_by_sms = 0;
        if ($passwordReset && Config::read_string('sms_send_function')) {
            $reset_by_sms = 1;
        }
        $editPw = 1;
        if (!$this->new && Config::read('mailbox_postpassword_script')) {
            $editPw = 0;
        }

        $this->struct = array(

            # field name                allow       display in...   type    $PALANG label                     $PALANG description                 default / options / ...
            #                           editing?    form    list
            'username' => self::pacol($this->new, 1, 1, 'mail', 'pEdit_mailbox_username', '', ''),
            'local_part' => self::pacol($this->new, 0, 0, 'text', 'pEdit_mailbox_username', '', '',
                /*options*/ array('legal_chars' => Config::read('username_legal_chars'), 'legal_char_warning' => Config::lang('pLegal_char_warning'))
            ),
            'domain' => self::pacol($this->new, 0, 1, 'enum', 'domain', '', '',
                /*options*/ $this->allowed_domains),
            # TODO: maildir: display in list is needed to include maildir in SQL result (for post_edit hook)
            # TODO:          (not a perfect solution, but works for now - maybe we need a separate "include in SELECT query" field?)
            'maildir' => self::pacol($this->new, 0, 1, 'text', '', '', ''),
            'password' => self::pacol($editPw, $editPw, 0, 'pass', 'password', 'pCreate_mailbox_password_text', ''),
            'password2' => self::pacol($editPw, $editPw, 0, 'pass', 'password_again', '', '',
                /*options*/ array(),
                /*not_in_db*/ 0,
                /*dont_write_to_db*/ 1,
                /*select*/ 'password as password2'
            ),
            'name' => self::pacol(1, 1, 1, 'text', 'name', 'pCreate_mailbox_name_text', ''),
            'quota' => self::pacol(1, 1, 1, 'int', 'pEdit_mailbox_quota', 'pEdit_mailbox_quota_text', ''), # in MB
            # read_from_db_postprocess() also sets 'quotabytes' for use in init()
            # TODO: read used quota from quota/quota2 table
            'active' => self::pacol(1, 1, 1, 'bool', 'active', '', 1),
            'smtp_active' => self::pacol($smtpActiveFlag, $smtpActiveFlag, 0, 'bool', 'smtp_active', '', 1),
            'welcome_mail' => self::pacol($this->new, $this->new, 0, 'bool', 'pCreate_mailbox_mail', '', 1,
                /*options*/ array(),
                /*not_in_db*/ 1),
            'phone' => self::pacol(1, $reset_by_sms, 0, 'text', 'pCreate_mailbox_phone', 'pCreate_mailbox_phone_desc', ''),
            'email_other' => self::pacol(1, $passwordReset, 0, 'mail', 'pCreate_mailbox_email', 'pCreate_mailbox_email_desc', ''),
            'token' => self::pacol(1, 0, 0, 'text', '', ''),
            'token_validity' => self::pacol(1, 0, 0, 'ts', '', '', date("Y-m-d H:i:s", time())),
            'created' => self::pacol(0, 0, 1, 'ts', 'created', ''),
            'modified' => self::pacol(0, 0, 1, 'ts', 'last_modified', ''),
            'password_expiry' => self::pacol(0, 0, (int)Config::bool('password_expiration'), 'ts', 'password_expiration', ''),
            # TODO: add virtual 'notified' column and allow to display who received a vacation response?
        );

        # Compute status in the account query without exposing the secret or querying each row.
        if (Config::bool('totp') && !$this->new) {
            $this->struct['totp_action'] = self::pacol(
                0, 1, 0, 'totp', 'pUsersMenu_totp', '', false,
                array(),
                /*not_in_db*/ 0,
                /*dont_write_to_db*/ 1,
                /*select*/ "CASE WHEN active = '" . db_get_boolean(true) . "' AND totp_secret IS NOT NULL " .
                    "AND LENGTH(totp_secret) > 0 AND NOT (LENGTH(totp_secret) = 1 AND totp_secret = '0') " .
                    "THEN 1 ELSE 0 END AS totp_action"
            );
        }

        if (count($this->struct['domain']['options']) > 0) {
            $this->prefill('domain', $this->struct['domain']['options'][0]);
        }
    }

    public function init(string $id): bool
    {
        if (!parent::init($id)) {
            return false;
        }

        if ($this->new) {
            $currentquota = 0;
        } else {
            $currentquota = $this->result['quotabytes']; # parent::init called ->view()
        }

        $this->updateMaxquota($this->domain, $currentquota);

        return true; # still here? good.
    }

    protected function domain_from_id()
    {
        list(/*NULL*/, $domain) = explode('@', $this->id);
        return $domain;
    }

    /**
     * show max allowed quota in quota field description
     * @param string - domain
     * @param int - current quota
     */
    protected function updateMaxquota($domain, $currentquota)
    {
        if ($domain == '') {
            return false;
        }

        $maxquota = $this->allowed_quota($domain, $currentquota);

        if ($maxquota == 0) {
            $this->struct['quota']['desc'] = Config::lang('mb_max_unlimited');
        } elseif ($maxquota < 0) {
            $this->struct['quota']['desc'] = Config::lang('mb_max_disabled');
        } else {
            $this->struct['quota']['desc'] = Config::lang_f('mb_max', "" . $maxquota);
        }
    }

    protected function initMsg()
    {
        $this->msg['error_already_exists'] = 'email_address_already_exists';
        $this->msg['error_does_not_exist'] = 'pCreate_mailbox_username_text_error1';
        $this->msg['confirm_delete'] = 'confirm_delete_mailbox';

        if ($this->new) {
            $this->msg['logname'] = 'create_mailbox';
            $this->msg['store_error'] = 'pCreate_mailbox_result_error';
            $this->msg['successmessage'] = 'pCreate_mailbox_result_success';
        } else {
            $this->msg['logname'] = 'edit_mailbox';
            $this->msg['store_error'] = 'mailbox_update_failed';
            $this->msg['successmessage'] = 'mailbox_updated';
        }
    }

    public function webformConfig()
    {
        if ($this->new) { # the webform will display a local_part field + domain dropdown on $new
            $this->struct['username']['display_in_form'] = 0;
            $this->struct['local_part']['display_in_form'] = 1;
            $this->struct['domain']['display_in_form'] = 1;
        }

        return array(
            # $PALANG labels
            'formtitle_create' => 'pCreate_mailbox_welcome',
            'formtitle_edit' => 'pEdit_mailbox_welcome',
            'create_button' => 'add_mailbox',

            # various settings
            'required_role' => 'admin',
            'listview' => 'list-virtual.php',
            'early_init' => 0,
            'prefill' => array('domain'),
        );
    }


    protected function validate_new_id()
    {
        if ($this->id == '') {
            $this->errormsg[$this->id_field] = Config::lang('pCreate_mailbox_username_text_error1');
            return false;
        }

        $email_check = check_email($this->id);
        if ($email_check != '') {
            $this->errormsg[$this->id_field] = $email_check;
            return false;
        }

        list(/*NULL*/, $domain) = explode('@', $this->id);

        if (!$this->create_allowed($domain)) {
            $this->errormsg[] = Config::lang('pCreate_mailbox_username_text_error3');
            return false;
        }

        # check if an alias with this name already exists - if yes, don't allow to create the mailbox
        $handler = new AliasHandler(1);
        $handler->calledBy('MailboxHandler'); # make sure mailbox creation still works if the alias limit for the domain is hit

        if (!$handler->init($this->id)) {
            # TODO: keep original error message from AliasHandler
            $this->errormsg[] = Config::lang('email_address_already_exists');
            return false;
        }

        return true; # still here? good!
    }

    /**
     * check number of existing mailboxes for this domain - is one more allowed?
     */
    private function create_allowed($domain)
    {
        $limit = get_domain_properties($domain);

        if ($limit['mailboxes'] == 0) {
            return true;
        } # unlimited
        if ($limit['mailboxes'] < 0) {
            return false;
        } # disabled
        if ($limit['mailbox_count'] >= $limit['mailboxes']) {
            return false;
        }
        return true;
    }

    /**
     * merge local_part and domain to address
     * called by edit.php (if id_field is editable and hidden in editform) _before_ ->init
     */
    public function mergeId($values)
    {
        if ($this->struct['local_part']['display_in_form'] == 1 && $this->struct['domain']['display_in_form']) { # webform mode - combine to 'address' field
            return $values['local_part'] . '@' . $values['domain'];
        } else {
            return $values[$this->id_field];
        }
    }


    protected function read_from_db_postprocess($db_result)
    {
        $password_expiration_policies = array();
        $password_expiration_never_label = Config::lang('password_expiration_never');

        foreach ($db_result as $key => $row) {
            if (isset($row['quota']) && is_numeric($row['quota']) && $row['quota'] > -1) { # quota could be disabled in $struct
                $db_result[$key]['quotabytes'] = $row['quota'];
                $db_result[$key]['quota'] = divide_quota((int)$row['quota']); # convert quota to MB
            } else {
                $db_result[$key]['quotabytes'] = -1;
                $db_result[$key]['quota'] = -1;
            }

            if (Config::bool('password_expiration') && isset($row['password_expiry'], $row['domain'])) {
                $domain = (string)$row['domain'];
                if (!array_key_exists($domain, $password_expiration_policies)) {
                    $password_expiration_policies[$domain] = get_password_expiration_value($domain);
                }

                $raw_expiry = $row['_password_expiry'] ?? $row['password_expiry'];
                if (mailbox_password_expiration_is_never(
                    $raw_expiry,
                    $password_expiration_policies[$domain]
                )) {
                    $db_result[$key]['password_expiry'] = $password_expiration_never_label;
                }
            }
            if (isset($row['totp_action'])) {
                $db_result[$key]['totp_action'] = (bool)$row['totp_action'];
            }

        }

        return $db_result;

    }


    protected function preSave(): bool
    {
        if (isset($this->values['quota']) && $this->values['quota'] != -1 && is_numeric($this->values['quota'])) {
            $multiplier = Config::read_string('quota_multiplier');
            if ($multiplier == 0 || !is_numeric($multiplier)) { // or empty string, or null, or false...
                $multiplier = 1;
            }
            $this->values['quota'] = round(floatval($this->values['quota']) * floatval($multiplier), 2); # convert quota from MB to bytes


        }
        // Avoid trying to store '' in an integer field
        if (isset($this->values['quota']) && $this->values['quota'] === '') {
            $this->values['quota'] = 0;
        }
        $ah = new AliasHandler($this->new, $this->admin_username);

        $ah->calledBy('MailboxHandler');

        if (!$ah->init($this->id)) {
            $arraykeys = array_keys($ah->errormsg);
            $this->errormsg[] = $ah->errormsg[$arraykeys[0]]; # TODO: implement this as PFAHandler->firstErrormsg()
            return false;
        }

        $alias_data = array();

        if (isset($this->values['active'])) { # might not be set in edit mode
            $alias_data['active'] = $this->values['active'];
        }

        if ($this->new) {
            $alias_data['goto'] = array($this->id); # 'goto_mailbox' = 1; # would be technically correct, but setting 'goto' is easier
        }

        if (!$ah->set($alias_data)) {
            $this->errormsg[] = $ah->errormsg[0];
            return false;
        }

        if (!$ah->save()) {
            $this->errormsg[] = $ah->errormsg[0];
            return false;
        }

        if (!empty($this->values['password'])) {
            $domain = $this->domain_from_id();
            $this->values['password_expiry'] = get_mailbox_password_expiry($domain);
        }

        return true;
    }

    protected function setmore(array $values)
    {
        if (array_key_exists('quota', $this->values)) {
            $this->values['quota'] = (int)$this->values['quota'];
        }
    }

    // Could perhaps also use _validate_local_part($new_value) { .... }
    public function set(array $values)
    {
        // See: https://github.com/postfixadmin/postfixadmin/issues/282 - ensure the 'local_part' does not contain an @ sign.
        $ok = true;
        if (isset($values['local_part']) && strpos($values['local_part'], '@')) {
            $this->errormsg['local_part'] = Config::lang('pCreate_mailbox_local_part_error');
            $ok = false;
        }
        return $ok && parent::set($values);
    }

    protected function postSave(): bool
    {
        if ($this->new) {
            if (!$this->mailbox_post_script()) {
                # return false; # TODO: should this be fatal?
            }

            if ($this->values['welcome_mail'] == true) {
                if (!$this->send_welcome_mail()) {
                    # return false; # TODO: should this be fatal?
                }
            }

            if (!$this->create_mailbox_subfolders()) {
                $this->infomsg[] = Config::lang_f('pCreate_mailbox_result_succes_nosubfolders', $this->id);
            }

            if (Config::has('mailbox_postcreation_hook')) {
                $mailbox_postcreation_hook = Config::read('mailbox_postcreation_hook');
                if (!empty($mailbox_postcreation_hook) && is_callable($mailbox_postcreation_hook)) {
                    $mailbox_postcreation_hook($this->id, $this->values);
                }
            }
        } else { # edit mode
            # alias active status is updated in before_store()

            # postedit hook
            # TODO: implement a poststore() function? - would make handling of old and new values much easier...

            $old_mh = new MailboxHandler();

            if (!$old_mh->init($this->id)) {
                $this->errormsg[] = $old_mh->errormsg[0];
            } elseif (!$old_mh->view()) {
                $this->errormsg[] = $old_mh->errormsg[0];
            } else {
                $oldvalues = $old_mh->result();

                $this->values['maildir'] = $oldvalues['maildir'];
                // Submitted quota is already in bytes; stored quota is exposed separately in bytes.
                $this->values['quota'] = $this->values['quota'] ?? $oldvalues['quotabytes'];

                if (!$this->mailbox_post_script()) {
                    # TODO: should this be fatal?
                }
            }
        }
        return true; # even if a hook failed, mark the overall operation as OK
    }

    public function delete()
    {
        if (!$this->view()) {
            $this->errormsg[] = Config::Lang('pFetchmail_invalid_mailbox'); # TODO: can users hit this message at all? init() should already fail...
            return false;
        }

        # the correct way would be to delete the alias and fetchmail entries with *Handler before
        # deleting the mailbox, but it's easier and a bit faster to do it on the database level.
        # cleaning up all tables doesn't hurt, even if vacation or displaying the quota is disabled

        db_delete('fetchmail', 'mailbox', $this->id);
        db_delete('vacation', 'email', $this->id);
        db_delete('vacation_notification', 'on_vacation', $this->id); # should be caught by cascade, if PgSQL
        db_delete('quota', 'username', $this->id);
        db_delete('quota2', 'username', $this->id);
        db_delete('alias', 'address', $this->id);
        db_delete($this->db_table, $this->id_field, $this->id); # finally delete the mailbox

        if (!$this->mailbox_postdeletion()) {
            $this->errormsg[] = Config::Lang('mailbox_postdel_failed');
        }

        list(/*NULL*/, $domain) = explode('@', $this->id);
        db_log($domain, 'delete_mailbox', $this->id);
        $this->infomsg[] = Config::Lang_f('pDelete_delete_success', $this->id);
        return true;
    }


    protected function _prefill_domain($field, $val)
    {
        if (in_array($val, $this->struct[$field]['options'])) {
            $this->struct[$field]['default'] = $val;
            $this->updateMaxquota($val, 0);
        }
    }

    protected function _validate_name($field, $value)
    {
        // Accept up to 255 Unicode characters, excluding control characters; reject invalid UTF-8.
        if (!is_string($value) || preg_match('/\A[^\p{Cc}]{0,255}\z/u', $value) !== 1) {
            $this->errormsg[$field] = Config::lang('pUsers_name_invalid');
            return false;
        }
        return true;
    }

    /**
     * check if quota is allowed
     */
    protected function _validate_quota($field, $val)
    {
        if (!$this->check_quota($val)) {
            $this->errormsg[$field] = Config::lang($this->quota_error);
            return false;
        }
        return true;
    }

    /**
     * - compare password / password2 field (error message will be displayed at password2 field)
     * - autogenerate password if enabled in config and $new
     * - display password on $new if enabled in config or autogenerated
     */
    protected function _validate_password($field, $val)
    {
        if (!$this->_validate_password2()) {
            return false;
        }

        if ($this->new && Config::read('generate_password') == 'YES' && $val == '') {
            # auto-generate new password
            unset($this->errormsg[$field]); # remove "password too short" error message
            $val = generate_password();
            $this->values[$field] = $val; # we are doing this "behind the back" of set()
            $this->infomsg[] = Config::Lang('password') . ": $val";
            return false; # to avoid that set() overwrites $this->values[$field]
        } elseif ($this->new && Config::read('show_password') == 'YES') {
            $this->infomsg[] = Config::Lang('password') . ": $val";
        }

        return true; # still here? good.
    }

    /**
     * compare password / password2 field
     * error message will be displayed at the password2 field
     */
    protected function _validate_password2()
    {
        return $this->compare_password_fields('password', 'password2');
    }

    /**
     * on $this->new, set localpart based on address
     */
    protected function _missing_local_part()
    {
        list($local_part, $_) = explode('@', $this->id);
        $this->RAWvalues['local_part'] = $local_part;
    }

    /**
     * on $this->new, set domain based on address
     */
    protected function _missing_domain()
    {
        list($_, $domain) = explode('@', $this->id);
        $this->RAWvalues['domain'] = $domain;
    }

    # TODO: read used quota from quota/quota2 table, then enable _formatted_quota()
    # public function _formatted_quota    ($item) { return $item['used_quota']   . ' / ' . $item['quota']    ; }


    /**
     * calculate maildir path for the mailbox
     */
    protected function _missing_maildir()
    {
        list($local_part, $domain) = explode('@', $this->id);

        $maildir_name_hook = Config::read('maildir_name_hook');

        if ($maildir_name_hook != 'NO' && is_callable($maildir_name_hook)) {
            $maildir = $maildir_name_hook($domain, $this->id);
        } elseif (Config::bool('domain_path')) {
            if (Config::bool('domain_in_mailbox')) {
                $maildir = $domain . "/" . $this->id . "/";
            } else {
                $maildir = $domain . "/" . $local_part . "/";
            }
        } else {
            # If $CONF['domain_path'] is set to NO, $CONF['domain_in_mailbox] is forced to YES.
            # Otherwise user@example.com and user@foo.bar would be mixed up in the same maildir "user/".
            $maildir = $this->id . "/";
        }
        $this->RAWvalues['maildir'] = $maildir;
    }

    private function send_welcome_mail()
    {
        $fTo = $this->id;
        $fFrom = smtp_get_admin_email();
        if (empty($fFrom) || $fFrom == 'CLI') {
            $fFrom = $this->id;
        }
        $fSubject = Config::lang('pSendmail_subject_text');
        $fBody = Config::read('welcome_text');

        if (!smtp_mail(to: $fTo, from: $fFrom, subject_or_data: $fSubject, body: $fBody)) {
            $this->errormsg[] = Config::lang_f('pSendmail_result_error', $this->id);
            return false;
        }

        return true;
    }


    /**
     * Check if the user is creating a mailbox within the quota limits of the domain
     *
     * @param int $quota - quota wanted for the mailbox
     * @return boolean - true if requested quota is OK, otherwise false
     * @todo merge with allowed_quota?
     */
    protected function check_quota($quota)
    {
        $this->quota_error = 'pEdit_mailbox_quota_text_error';

        if (!Config::bool('quota')) {
            return true; # enforcing quotas is disabled - just allow it
        }

        $quota = (int)$quota;

        list(/*NULL*/, $domain) = explode('@', $this->id);
        $limit = get_domain_properties($domain);

        if (($limit['maxquota'] < 0) and ($quota < 0)) {
            return true; # maxquota and $quota are both disabled -> OK, no need for more checks
        }

        if (($limit['maxquota'] > 0) and ($quota == 0)) {
            return false; # mailbox with unlimited quota on a domain with maxquota restriction -> not allowed, no more checks needed
        }

        if ($limit['maxquota'] != 0 && $quota > $limit['maxquota']) {
            return false; # mailbox bigger than maxquota restriction (and maxquota != unlimited) -> not allowed, no more checks needed
        }

        if (!Config::bool('domain_quota')) {
            return true; # enforcing domain_quota is disabled - just allow it
        } elseif ($limit['quota'] <= 0) { # TODO: CHECK - 0 (unlimited) is fine, not sure about <= -1 (disabled)...
            $rval = true;
        } elseif ($quota == 0) { # trying to create an unlimited mailbox, but domain quota is set
            $this->quota_error = 'pEdit_mailbox_domain_quota_text_error';
            return false;
        } else {
            $table_mailbox = table_by_key('mailbox');
            $query = "SELECT SUM(quota) as sum FROM $table_mailbox WHERE domain = ? AND username != ?";

            $rows = db_query_all($query, array($domain, $this->id));

            $cur_quota_total = (int)divide_quota($rows[0]['sum']); # convert to MB
            if (($quota + $cur_quota_total) > $limit['quota']) {
                $this->quota_error = 'pEdit_mailbox_domain_quota_text_error';
                $rval = false;
            } else {
                $rval = true;
            }
        }

        return $rval;
    }


    /**
     * Get allowed maximum quota for a mailbox
     *
     * @param string $domain
     * @param int $current_user_quota (in bytes)
     * @return int allowed maximum quota (in MB)
     */
    protected function allowed_quota($domain, $current_user_quota)
    {
        if (!Config::bool('quota')) {
            return 0; # quota disabled means no limits - no need for more checks
        }

        $domain_properties = get_domain_properties($domain);

        $tMaxquota = $domain_properties['maxquota'];

        if (Config::bool('domain_quota') && $domain_properties['quota']) {
            $dquota = $domain_properties['quota'] - $domain_properties['total_quota'] + divide_quota($current_user_quota);
            if ($dquota < $tMaxquota) {
                $tMaxquota = $dquota;
            }

            if ($tMaxquota == 0) {
                $tMaxquota = $dquota;
            }
        }
        return $tMaxquota;
    }


    /**
     * Called after a mailbox has been created or edited in the DBMS.
     *
     * @return bool success/failure status
     */
    protected function mailbox_post_script()
    {
        if ($this->new) {
            $cmd = Config::read_string('mailbox_postcreation_script');
            $warnmsg = Config::Lang('mailbox_postcreate_failed');
        } else {
            $cmd = Config::read_string('mailbox_postedit_script');
            $warnmsg = Config::Lang('mailbox_postedit_failed');
        }

        if ($this->new) {
            $cmd_pw = Config::read('mailbox_postpassword_script');
            $warnmsg_pw = Config::Lang('mailbox_postpassword_failed');
        }

        if (empty($cmd) && empty($cmd_pw)) {
            return true;
        } # nothing to do

        list(/*NULL*/, $domain) = explode('@', $this->id);
        $quota = $this->values['quota'];

        if (empty($this->id) || empty($domain) || empty($this->values['maildir'])) {
            throw new \InvalidArgumentException('Username, domain and/or maildir parameter must all be set');
        }

        $cmdarg1 = escapeshellarg($this->id);
        $cmdarg2 = escapeshellarg($domain);
        $status = true;

        if (!empty($cmd)) {
            $cmdarg3 = escapeshellarg($this->values['maildir']);
            if ($quota <= 0) {
                $quota = 0;
            } # TODO: check if this is correct behaviour
            $cmdarg4 = escapeshellarg("" . $quota);
            $command = "$cmd $cmdarg1 $cmdarg2 $cmdarg3 $cmdarg4";
            $retval = 0;
            $output = array();
            $firstline = exec($command, $output, $retval);
            if (0 != $retval) {
                error_log("Running $command yielded return value=$retval, first line of output=$firstline");
                $this->errormsg[] = $warnmsg;
                $status = false;
            }
        }

        if (!empty($cmd_pw)) {
            $command = "$cmd_pw $cmdarg1 $cmdarg2 2>&1";
            $stdin = "\0" . $this->values['password'] . "\0";
            $result = Exec::run($command, $stdin);
            if ($result->retval !== 0) {
                $this->errormsg[] = $warnmsg_pw;
                $status = false;
            }
        }

        return $status;
    }

    /**
     * Called after a mailbox has been deleted
     *
     * @return boolean true on success, false on failure
     * also adds a detailed error message to $this->errormsg[]
     */
    protected function mailbox_postdeletion()
    {
        $cmd = Config::read_string('mailbox_postdeletion_script');

        if (empty($cmd)) {
            return true;
        }

        list(/*NULL*/, $domain) = explode('@', $this->id);

        if (empty($this->id) || empty($domain)) {
            $this->errormsg[] = 'Empty username and/or domain parameter in mailbox_postdeletion';
            return false;
        }

        $cmdarg1 = escapeshellarg($this->id);
        $cmdarg2 = escapeshellarg($domain);
        $command = "$cmd $cmdarg1 $cmdarg2";
        $retval = 0;
        $output = array();
        $firstline = exec($command, $output, $retval);
        if (0 != $retval) {
            error_log("Running $command yielded return value=$retval, first line of output=$firstline");
            $this->errormsg[] = 'Problems running mailbox postdeletion script!';
            return false;
        }

        return true;
    }


    /**
     * Effectively deprecated - see linked issues
     * @see https://github.com/postfixadmin/postfixadmin/issues/472
     * @see https://github.com/postfixadmin/postfixadmin/issues/812
     */
    protected function create_mailbox_subfolders()
    {
        // no longer implemented; code relied on deprecated PHP imap extension, output some sort of error message
        // if it looks like the installation used to support it.

        $create_mailbox_subdirs = Config::read('create_mailbox_subdirs');
        if (empty($create_mailbox_subdirs)) {
            return true;
        }

        error_log(__FILE__ . ' WARNING : PostfixAdmin no longer supports the imap folder population via config parameters, see https://github.com/postfixadmin/postfixadmin/issues/812');
        return true;
    }

    #TODO: more self explaining language strings!
}

/* vim: set expandtab softtabstop=4 tabstop=4 shiftwidth=4: */
