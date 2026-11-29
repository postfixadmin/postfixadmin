<?php

# $Id$

/**
 * Handlers User level alias actions - e.g. add alias, get aliases, update etc.
 */
class DomainHandler extends PFAHandler
{
    protected string $db_table = 'domain';
    protected string $id_field = 'domain';
    protected ?string $domain_field = 'domain';

    protected function _validate_password_expiry($field, $val)
    {
        $value = (string)$val;
        $valid = preg_match('/^(0|[1-9][0-9]*)$/D', $value) === 1
            && (int)$value <= PASSWORD_EXPIRATION_MAX_DAYS;

        if (!$valid) {
            $this->errormsg[$field] = Config::lang_f('invalid_value_given', $field);
        }

        return $valid;
    }

    protected function setmore(array $values)
    {
        if (array_key_exists('password_expiry', $this->values)) {
            $this->values['password_expiry'] = (int)$this->values['password_expiry'];
        }
    }

    protected function validate_new_id()
    {
        $domain_check = check_domain($this->id);

        if ($domain_check != '') {
            $this->errormsg[$this->id_field] = $domain_check;
            return false;
        }

        if (Config::read('vacation_domain') == $this->id) {
            $this->errormsg[$this->id_field] = Config::Lang('domain_conflict_vacation_domain');
            return false;
        }

        # still here? good.
        return true;
    }

    protected function initStruct()
    {
        # TODO: shorter PALANG labels ;-)

        $super = $this->is_superadmin;

        $transp = min($super, Config::intbool('transport'));
        $editquota  = min($super, Config::intbool('quota'));
        $quota  = Config::intbool('quota');
        $edit_dom_q  = min($super, Config::intbool('domain_quota'), $quota);
        $dom_q  = min(Config::intbool('domain_quota'), $quota);
        $pwexp = min($super, Config::intbool('password_expiration'));
        $show_maxquota = $quota;
        $show_pwexp = $pwexp;
        $pwexp_label = 'password_expiration';

        if (Config::bool('domain_list_hide_maxquota')) {
            $show_maxquota = 0;
        }
        if (Config::bool('domain_list_hide_password_expiry')) {
            $show_pwexp = 0;
        }

        $query_used_domainquota = 'round(coalesce(__total_quota/' . intval(Config::read('quota_multiplier')) . ',0))';
        $query_display_domainquota = $query_used_domainquota;
        $mailbox_quota_select = '';
        $mailbox_quota_join = '';
        $mailbox_full_select = ', 0 as __full_mailbox_count';

        if (Config::bool('used_quotas')) {
            $mailbox_table = table_by_key('mailbox');

            if (Config::bool('new_quota_table')) {
                $quota2_table = table_by_key('quota2');
                $mailbox_quota_select = ', sum(coalesce(' . $quota2_table . '.bytes,0)) as __used_quota';
                $mailbox_full_select = ', sum(case when ' . $mailbox_table . '.quota > 0 and (100 * coalesce(' . $quota2_table . '.bytes,0) / ' . $mailbox_table . '.quota) > ' . intval(Config::read('quota_level_high_pct')) . ' then 1 else 0 end) as __full_mailbox_count';
                $mailbox_quota_join = ' left join ' . $quota2_table . ' on ' . $mailbox_table . '.username=' . $quota2_table . '.username';
            } else {
                $quota_table = table_by_key('quota');
                $mailbox_quota_select = ', sum(coalesce(' . $quota_table . '.current,0)) as __used_quota';
                $mailbox_full_select = ', sum(case when ' . $mailbox_table . '.quota > 0 and (100 * coalesce(' . $quota_table . '.current,0) / ' . $mailbox_table . '.quota) > ' . intval(Config::read('quota_level_high_pct')) . ' then 1 else 0 end) as __full_mailbox_count';
                $mailbox_quota_join = ' left join ' . $quota_table . ' on ' . $mailbox_table . '.username=' . $quota_table . '.username'
                    . " and (" . $quota_table . ".path='quota/storage' or " . $quota_table . ".path is null)";
            }

            $query_display_domainquota = 'round(coalesce(__used_quota/' . intval(Config::read('quota_multiplier')) . ',0))';
        }

        $smtpStatus = Config::bool('smtp_active_flag');
        $smtpCount = $smtpStatus ? ', sum(case when smtp_active then 1 else 0 end) as __smtp_enabled_count' : '';

        # NOTE: There are dependencies between alias_count, mailbox_count and total_quota.
        # NOTE: If you disable "display in list" for one of them, the SQL query for the others might break.
        # NOTE: (Disabling all of them shouldn't be a problem.)
        #

        // https://github.com/postfixadmin/postfixadmin/issues/299
        $domain_quota_default = Config::read('domain_quota_default');
        if ($domain_quota_default === null) {
            $domain_quota_default = -1;
        }

        $this->struct = array(
            # field name                allow       display in...   type    $PALANG label                    $PALANG description                 default / options / ...
            #                           editing?    form    list
           'domain'            => self::pacol($this->new, 1,      1,      'text', 'domain'                       , ''                                 ,'', array(), 0, 0, "", "", 'list-virtual.php?domain=%s'),
           'full_mailbox_count' => self::pacol(0,          0,      1,      'vnum', ''                             , ''                                 , '', array(), 0, 0, 'coalesce(__full_mailbox_count,0) as full_mailbox_count'),
           'mfa'               => self::pacol(0, 0, 1, 'vnum', '', '', 0, [], 0, 1,
               'CASE WHEN EXISTS (SELECT 1 FROM ' . table_by_key('mailbox') . ' AS mfa_mailbox'
               . ' WHERE mfa_mailbox.domain = ' . table_by_key('domain') . ".domain AND mfa_mailbox.totp_secret IS NOT NULL AND mfa_mailbox.totp_secret <> '') THEN 1 ELSE 0 END AS mfa"),
           'dns_active'        => self::pacol(0,          0,      1,      'bool', ''                             , ''),
           'dns_checked'       => self::pacol(0,          0,      1,      'ts',   ''                             , '', null),
           'description'       => self::pacol($super,     $super, $super, 'text', 'description'                  , ''),

           # Aliases
           'aliases'           => self::pacol($super,     $super, 0,      'num' , 'aliases'                      , 'pAdminEdit_domain_aliases_text'   , Config::read('aliases')),
           'alias_count'       => self::pacol(0,          0,      1,      'vnum', ''                             , ''                                 , '', array(),
               /*not_in_db*/ 0,
               /*dont_write_to_db*/ 1,
               /*select*/ 'coalesce(__alias_count,0) - coalesce(__mailbox_count,0)  as alias_count',
               /*extrafrom*/ 'left join ( select count(*) as __alias_count, domain as __alias_domain from ' . table_by_key('alias') .
                             ' group by domain) as __alias on domain = __alias_domain'),
            'aliases_quot'     => self::pacol(0,          0,      1,      'quot', 'aliases'                      , ''                                  , 0, array(), 0, 0,  db_quota_text('__alias_count - coalesce(__mailbox_count,0)', 'aliases', 'aliases_quot')),
            '_aliases_quot_percent' => self::pacol(0, 0,      1,      'vnum', ''                   ,''                   , 0, array(), 0, 0, db_quota_percent('__alias_count - coalesce(__mailbox_count,0)', 'aliases', '_aliases_quot_percent')),

            # Mailboxes
           'mailboxes'         => self::pacol($super,     $super, 0,      'num' , 'mailboxes'                    , 'pAdminEdit_domain_aliases_text'   , Config::read('mailboxes')),
           'mailbox_count'     => self::pacol(0,          0,      1,      'vnum', ''                             , ''                                 , '', array(), 0, 1,
               /*select*/ 'coalesce(__mailbox_count,0) as mailbox_count',
               /*extrafrom*/ 'left join ( select count(*) as __mailbox_count, sum(quota) as __total_quota' . $mailbox_quota_select . $mailbox_full_select . $smtpCount . ', domain as __mailbox_domain from ' . table_by_key('mailbox') . $mailbox_quota_join .
                             ' group by domain) as __mailbox on domain = __mailbox_domain'),
            'mailboxes_quot'   => self::pacol(0,          0,      1,       'quot', 'mailboxes'                    , ''                                 , 0, array(), 0, 0,  db_quota_text('__mailbox_count', 'mailboxes', 'mailboxes_quot')),
            '_mailboxes_quot_percent' => self::pacol(0,  0,      1,       'vnum', ''                             , ''                                 , 0, array(), 0, 0,   db_quota_percent('__mailbox_count', 'mailboxes', '_mailboxes_quot_percent')),

           'maxquota'          => self::pacol($editquota,$editquota,$show_maxquota, 'num', 'pAdminEdit_domain_maxquota', 'pAdminEdit_domain_maxquota_text'  , Config::read('maxquota')),

            # Domain quota
            'quota'            => self::pacol($edit_dom_q,$edit_dom_q, 0, 'num',  'pAdminEdit_domain_quota'      , 'pAdminEdit_domain_maxquota_text'  , $domain_quota_default),
            'total_quota'      => self::pacol(0,          0,      1,      'vnum', ''                             , ''                                 , '', array(), 0, 0,  "$query_used_domainquota AS total_quota" /*extrafrom*//* already in mailbox_count */),
            'total_quota_used' => self::pacol(0,          0,      1,      'vnum', ''                             , ''                                 , '', array(), 0, 0,  "$query_display_domainquota AS total_quota_used" /*extrafrom*//* already in mailbox_count */),
            'total_quot'     => self::pacol(0,          0,      $dom_q,  'quot', 'pAdminList_domain_quota'      , ''                                 , 0, array(), 0, 0,  db_quota_text($query_used_domainquota, 'quota', 'total_quot')),
            '_total_quot_percent' => self::pacol(0,      0,      $dom_q,  'vnum', ''                             , ''                                 , 0, array(), 0, 0, db_quota_percent($query_display_domainquota, 'quota', '_total_quot_percent')),

           'transport'         => self::pacol($transp,    $transp,$transp,'enum', 'transport'                    , 'pAdminEdit_domain_transport_text' , Config::read('transport_default')     ,
               /*options*/ Config::read_array('transport_options')),
           'backupmx'          => self::pacol($super,     $super, 1,      'bool', 'pAdminEdit_domain_backupmx'   , ''                                 , 0),
           'active'            => self::pacol($super,     $super, 1,      'bool', 'active'                       , ''                                 , 1),
            'smtp_status' => self::pacol(0, 0, (int)$smtpStatus, 'vnum', '', '', 0, array(), 0, 0,
                $smtpStatus ? 'coalesce(__smtp_enabled_count,0) as smtp_status' : '0 as smtp_status'),
           'default_aliases'   => self::pacol($this->new, $this->new, 0,  'bool', 'pAdminCreate_domain_defaultaliases', ''                            , 1,array(), /*not in db*/ 1),
           'created'           => self::pacol(0,          0,      0,      'ts',   'created'                      , ''),
           'modified'          => self::pacol(0,          0,      $super, 'ts',   'last_modified'                , ''),
           'password_expiry'   => self::pacol($super,     $pwexp, $show_pwexp, 'num',  $pwexp_label              , 'password_expiration_desc'         , 365),
            '_can_edit'        => self::pacol(0,          0,      1,      'int', ''                             , ''                                , 0 ,
                /*options*/ array(),
                /*not_in_db*/ 0,
                /*dont_write_to_db*/ 1,
                /*select*/ $this->is_superadmin . ' as _can_edit'),
            '_can_delete'      => self::pacol(0,          0,      1,      'int', ''                             , ''                                , 0 ,
                /*options*/ array(),
                /*not_in_db*/ 0,
                /*dont_write_to_db*/ 1,
                /*select*/ $this->is_superadmin . ' as _can_delete'),
        );
    }

    protected function filterSearchCondition(array $condition): array
    {
        // This aggregate is presentation data, not a portable SQL filter.
        unset($condition['smtp_status']);
        return parent::filterSearchCondition($condition);
    }

    public function updateMailboxSmtp(string $domain, bool $enabled): int
    {
        // The bulk update cannot run per-mailbox post-edit scripts.
        if (!Config::bool('smtp_active_flag') || Config::read_string('mailbox_postedit_script') !== '') {
            throw new LogicException('Bulk SMTP changes are unavailable');
        }

        if (!$this->init($domain)) {
            throw new InvalidArgumentException(Config::lang('invalid_parameter'));
        }

        $table = table_by_key('mailbox');
        $modified = db_sqlite() ? "datetime('now')" : 'now()';
        $where = 'domain = :domain AND smtp_active = :previous';
        $params = ['domain' => $this->id, 'previous' => db_get_boolean(!$enabled)];
        $logging = Config::bool('logging');
        $detailLimit = 10;
        $pdo = db_connect();
        $pdo->beginTransaction();

        try {
            $candidates = [];
            if ($logging) {
                // Protect the detail rows from concurrent mailbox edits until the bulk update completes.
                $lock = db_sqlite() ? '' : ' FOR UPDATE';
                $candidates = db_query_all(
                    "SELECT username FROM $table WHERE $where ORDER BY username LIMIT $detailLimit$lock",
                    $params
                );
            }

            $changed = db_execute(
                "UPDATE $table SET smtp_active = :enabled, modified = $modified WHERE $where",
                $params + ['enabled' => db_get_boolean($enabled)],
                true
            );

            if ($logging && $changed > 0) {
                $total = db_query_one("SELECT COUNT(*) AS total FROM $table WHERE domain = :domain", ['domain' => $this->id]);
                if ($total === null) {
                    throw new RuntimeException('Could not count the domain mailboxes');
                }
                $mailboxes = (int)$total['total'];
                $data = "$changed/$mailboxes";
                if ($changed < $mailboxes && $changed <= $detailLimit) {
                    if (count($candidates) !== $changed) {
                        throw new RuntimeException('The mailbox list changed during the SMTP update');
                    }
                    $data .= ': ' . implode(', ', array_column($candidates, 'username'));
                }

                if (!db_log($this->id, $enabled ? 'enable_domain_smtp' : 'disable_domain_smtp', $data)) {
                    throw new RuntimeException('Could not log the domain SMTP update');
                }
            }

            $pdo->commit();
            return $changed;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** Persist a DNS result only for a domain in this handler's scope. */
    public function updateDnsStatus(string $domain, bool $active): void
    {
        if (!$this->init($domain)) {
            throw new InvalidArgumentException('Domain outside administrator scope');
        }
        db_update('domain', 'domain', $domain, [
            'dns_active' => $active,
            'dns_checked' => date('Y-m-d H:i:s'),
        ], [], true);
    }

    /** Return the saved DNS result for a domain in this handler's scope. */
    public function dnsStatus(string $domain): array
    {
        if (!$this->init($domain)) {
            throw new InvalidArgumentException('Domain outside administrator scope');
        }
        $active = $this->result['dns_active'] ?? null;
        return [
            'dns_active' => $active === null ? null : (int)$active,
            // PFAHandler exposes the unformatted value of timestamp fields with
            // an underscore; the formatted value intentionally contains only a date.
            'dns_checked' => $this->result['_dns_checked'] ?? null,
        ];
    }

    public function countInactiveDns(): int
    {
        if ($this->allowed_domains === []) {
            return 0;
        }
        $params = ['dns_active' => false];
        $scope = db_in_clause('domain', $this->allowed_domains, $params);
        $table = table_by_key('domain');
        $row = db_query_one("SELECT count(*) AS inactive_count FROM $table WHERE dns_active = :dns_active AND $scope", $params);
        return (int)($row['inactive_count'] ?? 0);
    }

    /** Return the oldest saved check only when every domain in scope was checked. */
    public function oldestDnsCheck(): string
    {
        if ($this->allowed_domains === []) {
            return '';
        }
        $params = [];
        $scope = db_in_clause('domain', $this->allowed_domains, $params);
        $table = table_by_key('domain');
        $row = db_query_one(
            "SELECT CASE WHEN count(dns_checked) = count(*) THEN min(dns_checked) ELSE NULL END AS oldest_check FROM $table WHERE $scope",
            $params
        );
        return (string)($row['oldest_check'] ?? '');
    }

    protected function initMsg()
    {
        $this->msg['error_already_exists'] = 'pAdminCreate_domain_domain_text_error';
        $this->msg['error_does_not_exist'] = 'domain_does_not_exist';
        $this->msg['confirm_delete'] = 'confirm_delete_domain';

        if ($this->new) {
            $this->msg['logname'] = 'create_domain';
            $this->msg['store_error'] = 'pAdminCreate_domain_result_error';
            $this->msg['successmessage'] = 'pAdminCreate_domain_result_success';
        } else {
            $this->msg['logname'] = 'edit_domain';
            $this->msg['store_error'] = 'pAdminEdit_domain_result_error';
            $this->msg['successmessage'] = 'domain_updated';
        }
        $this->msg['can_create'] = $this->is_superadmin;
    }

    public function webformConfig()
    {
        return array(
            # $PALANG labels
            'formtitle_create' => 'pAdminCreate_domain_welcome',
            'formtitle_edit' => 'pAdminEdit_domain_welcome',
            'create_button' => 'pAdminCreate_domain_button',

            # various settings
            'required_role' => 'admin',
            'listview' => 'list.php?table=domain',
            'early_init' => 0,
        );
    }


    protected function preSave(): bool
    {
        # TODO: is this function superfluous? _can_edit should already cover this
        if ($this->is_superadmin) {
            return true;
        }
        $this->errormsg[] = Config::Lang_f('edit_not_allowed', $this->id);
        return false;
    }

    /**
     * called by $this->store() after storing $this->values in the database
     * can be used to update additional tables, call scripts etc.
     */
    protected function postSave(): bool
    {
        if ($this->new && $this->values['default_aliases']) {
            foreach (Config::read_array('default_aliases') as $address => $goto) {
                $address = $address . "@" . $this->id;
                # if $goto doesn't contain @, let the alias point to the same domain
                if (!strstr($goto, '@')) {
                    $goto = $goto . "@" . $this->id;
                }
                # TODO: use AliasHandler->add instead of writing directly to the alias table
                $arr = array(
                    'address' => $address,
                    'goto' => $goto,
                    'domain' => $this->id,
                );
                db_insert('alias', $arr);
                # TODO: error checking
            }
        }

        if ($this->new) {
            if (!$this->domain_postcreation()) {
                $this->errormsg[] = Config::lang('domain_postcreate_failed');
            }
        } else {
            if (!$this->domain_postedit()) {
                $this->errormsg[] = Config::lang('domain_postedit_failed');
            }
        }
        return true; # TODO: don't hardcode
    }

    /**
     *  @return bool
     */
    public function delete()
    {
        # TODO: check for _can_delete instead
        if (! $this->is_superadmin) {
            $this->errormsg[] = Config::Lang_f('no_delete_permissions', $this->id);
            return false;
        }

        if (! $this->view()) {
            $this->errormsg[] = Config::Lang('domain_does_not_exist'); # TODO: can users hit this message at all? init() should already fail...
            return false;
        }

        if (Config::bool('alias_domain')) {
            # check if this domain is an alias domain target - if yes, do not allow to delete it
            $handler = new AliasdomainHandler(0, $this->admin_username);
            $handler->getList(array('target_domain' => $this->id));
            $aliasdomains = $handler->result();

            if (count($aliasdomains) > 0) {
                $this->errormsg[] = Config::Lang_f('delete_domain_aliasdomain_target', $this->id);
                return false;
            }
        }

        # the correct way would be to recursively delete mailboxes, aliases, alias_domains, fetchmail entries
        # with *Handler before deleting the domain, but this would be terribly slow on domains with many aliases etc.,
        # so we do it the fast way on the database level
        # cleaning up all tables doesn't hurt, even if vacation or displaying the quota is disabled

        # some tables don't have a domain field, so we need a workaround
        $like_domain_value = '%@' . $this->id;

        db_delete('domain_admins',         'domain',        $this->id);
        db_delete('alias',                 'domain',        $this->id);
        db_delete('mailbox',               'domain',        $this->id);
        db_delete('alias_domain',          'alias_domain',  $this->id);
        db_delete('vacation',              'domain',        $this->id);
        db_delete('vacation_notification', 'on_vacation',   $this->id, "OR on_vacation LIKE ?", [$like_domain_value]);
        db_delete('quota',                 'username',      $this->id, "OR username    LIKE ?", [$like_domain_value]);
        db_delete('quota2',                'username',      $this->id, "OR username    LIKE ?", [$like_domain_value]);
        db_delete('fetchmail',             'mailbox',       $this->id, "OR mailbox     LIKE ?", [$like_domain_value]);
        db_delete('log',                   'domain',        $this->id); # TODO: should we really delete the log?

        # finally delete the domain
        db_delete($this->db_table, $this->id_field, $this->id);

        if (!$this->domain_postdeletion()) {
            $this->errormsg[] = Config::Lang('domain_postdel_failed');
        }

        db_log($this->id, 'delete_domain', $this->id); # TODO delete_domain is not a valid db_log keyword yet
        $this->infomsg[] = Config::Lang_f('pDelete_delete_success', $this->id);
        return true;
    }



    /**
     * get formatted version of fields
     *
     * @param array values of current item
     */
    public function _formatted_aliases($item)
    {
        return $item['alias_count']   . ' / ' . $item['aliases']  ;
    }
    public function _formatted_mailboxes($item)
    {
        return $item['mailbox_count'] . ' / ' . $item['mailboxes'];
    }
    public function _formatted_quota($item)
    {
        return $item['total_quota']   . ' / ' . $item['quota']    ;
    }

    /**
     * Called after a domain has been added
     *
     * @return boolean
     */
    protected function domain_postcreation()
    {
        $script = Config::read_string('domain_postcreation_script');

        if (empty($script)) {
            return true;
        }

        if (empty($this->id)) {
            $this->errormsg[] = 'Empty domain parameter in domain_postcreation';
            return false;
        }

        $cmdarg1 = escapeshellarg($this->id);
        $command = "$script $cmdarg1";
        $retval = 0;
        $output = array();
        $firstline = exec($command, $output, $retval);
        if (0 != $retval) {
            error_log("Running $command yielded return value=$retval, first line of output=$firstline");
            $this->errormsg[] = 'Problems running domain postcreation script!';
            return false;
        }

        return true;
    }

    /**
     * Called after a domain has been edited
     *
     * @return boolean
     */
    protected function domain_postedit()
    {
        $script = Config::read_string('domain_postedit_script');

        if (empty($script)) {
            return true;
        }

        if (empty($this->id)) {
            $this->errormsg[] = 'Empty domain parameter in domain_postedit';
            return false;
        }

        $cmdarg1 = escapeshellarg($this->id);
        $command = "$script $cmdarg1";
        $retval = 0;
        $output = array();
        $firstline = exec($command, $output, $retval);
        if (0 != $retval) {
            error_log("Running $command yielded return value=$retval, first line of output=$firstline");
            $this->errormsg[] = 'Problems running domain postedit script!';
            return false;
        }

        return true;
    }

    /**
     * Called after a domain has been deleted
     *
     * @return boolean
     */
    protected function domain_postdeletion()
    {
        $script = Config::read_string('domain_postdeletion_script');

        if (empty($script)) {
            return true;
        }

        if (empty($this->id)) {
            $this->errormsg[] = 'Empty domain parameter in domain_postdeletion';
            return false;
        }

        $cmdarg1 = escapeshellarg($this->id);
        $command = "$script $cmdarg1";
        $retval = 0;
        $output = array();
        $firstline = exec($command, $output, $retval);
        if (0 != $retval) {
            error_log("Running $command yielded return value=$retval, first line of output=$firstline");
            $this->errormsg[] = 'Problems running domain postdeletion script!';
            return false;
        }

        return true;
    }
}
/* vim: set expandtab softtabstop=4 tabstop=4 shiftwidth=4: */
