<?php

# $Id$

/**
 * Handler for fetchmail jobs
 */
class FetchmailHandler extends PFAHandler
{
    protected string $db_table = 'fetchmail';
    protected string $id_field = 'id';
    protected ?string $domain_field = 'domain';
    protected string $order_by = 'domain, mailbox';


    protected function initStruct()
    {
        $src_auth_options = array('password','kerberos_v5','kerberos','kerberos_v4','gssapi','cram-md5','otp','ntlm','msn','ssh','any');
        $src_protocol_options = array('POP3','IMAP','POP2','ETRN','AUTO');

        $extra = Config::intbool('fetchmail_extra_options');
        if ($this->validationEnabled()) {
            require_once dirname(__DIR__) . '/ADDITIONS/fetchmail.php';
        }

        $this->struct = array(
            # field name                allow       display in...   type    $PALANG label                     $PALANG description                 default / options / ...
            #                           editing?    form    list
            'id'               => self::pacol(0,          0,      1,      'num' , ''                              , ''                                , '', array(), 0,  1),
            'domain'           => self::pacol(0,          0,      1,      'text', ''                              , ''),
            'mailbox'          => self::pacol(1,          1,      1,      'enum', 'pFetchmail_field_mailbox'      , 'pFetchmail_desc_mailbox'), # mailbox list
            'src_server'       => self::pacol(1,          1,      1,      'text', 'pFetchmail_field_src_server'   , 'pFetchmail_desc_src_server'),
            'src_port'         => self::pacol(1,          1,      1,      'num',  'pFetchmail_field_src_port'     , 'pFetchmail_desc_src_port'        , 0),
            'src_auth'         => self::pacol(1,          1,      1,      'enum', 'pFetchmail_field_src_auth'     , 'pFetchmail_desc_src_auth'        , '', $src_auth_options),
            'src_user'         => self::pacol(1,          1,      1,      'text', 'pFetchmail_field_src_user'     , 'pFetchmail_desc_src_user'),
            'src_password'     => self::pacol(1,          1,      0,      'b64p', 'pFetchmail_field_src_password' , 'pFetchmail_desc_src_password'),
            'src_folder'       => self::pacol(1,          1,      1,      'text', 'pFetchmail_field_src_folder'   , 'pFetchmail_desc_src_folder'),
            'poll_time'        => self::pacol(1,          1,      1,      'num' , 'pFetchmail_field_poll_time'    , 'pFetchmail_desc_poll_time'       , 10),
            'fetchall'         => self::pacol(1,          1,      1,      'bool', 'pFetchmail_field_fetchall'     , 'pFetchmail_desc_fetchall'),
            'keep'             => self::pacol(1,          1,      1,      'bool', 'pFetchmail_field_keep'         , 'pFetchmail_desc_keep'),
            'protocol'         => self::pacol(1,          1,      1,      'enum', 'pFetchmail_field_protocol'     , 'pFetchmail_desc_protocol'        , '', $src_protocol_options),
            'usessl'           => self::pacol(1,          1,      1,      'bool', 'pFetchmail_field_usessl'       , 'pFetchmail_desc_usessl'),
            'sslcertck'        => self::pacol(1,          1,      1,      'bool', 'pFetchmail_field_sslcertck'    , ''),
            'sslcertpath'      => self::pacol($extra,     $extra, $extra, 'text', 'pFetchmail_field_sslcertpath'  , ''),
            'sslfingerprint'   => self::pacol($extra,     $extra, $extra, 'text', 'pFetchmail_field_sslfingerprint',''),
            'extra_options'    => self::pacol($extra,     $extra, $extra, 'text', 'pFetchmail_field_extra_options', 'pFetchmail_desc_extra_options'),
            'mda'              => self::pacol($extra,     $extra, $extra, 'text', 'pFetchmail_field_mda'          , 'pFetchmail_desc_mda'),
            'date'             => self::pacol(0,          0,      1,      'text', 'pFetchmail_field_date'         , 'pFetchmail_desc_date'            , '2000-01-01'),
            'returned_text'    => self::pacol(0,          0,      1,      'text', 'pFetchmail_field_returned_text', 'pFetchmail_desc_returned_text'),
            'active'           => self::pacol(1,          1,      1,      'bool', 'active'                        , ''                                , 1),
            'created'          => self::pacol(0,          0,      0,      'ts',   'created'                       , ''),
            'modified'         => self::pacol(0,          0,      1,      'ts',   'last_modified'                 , ''),
        );

        if ($this->validationEnabled()) {
            $this->struct['validation_state'] = self::pacol(0, 0, 1, 'text', '', '');
            $this->struct['active']['default'] = 0;
        }

        # get list of mailboxes (for currently logged in user)
        $handler = new MailboxHandler(0, $this->admin_username);
        $handler->getList('1=1');
        $this->struct['mailbox']['options'] = array_keys($handler->result);
    }

    protected function initMsg()
    {
        $this->msg['error_already_exists'] = 'fetchmail_already_exists';
        $this->msg['error_does_not_exist'] = 'fetchmail_does_not_exist';
        $this->msg['confirm_delete'] = 'confirm_delete_fetchmail';

        if ($this->new) {
            $this->msg['logname'] = 'create_fetchmail';
            $this->msg['store_error'] = 'pFetchmail_database_save_error';
            $this->msg['successmessage'] = 'pFetchmail_database_save_success';
        } else {
            $this->msg['logname'] = 'edit_fetchmail';
            $this->msg['store_error'] = 'pFetchmail_database_save_error';
            $this->msg['successmessage'] = 'pFetchmail_database_save_success';
        }
    }

    public function webformConfig()
    {
        return array(
            # $PALANG labels
            'formtitle_create' => 'pMenu_fetchmail',
            'formtitle_edit' => 'pMenu_fetchmail',
            'create_button' => 'pFetchmail_new_entry',

            # various settings
            'required_role' => 'admin',
            'listview' => 'list.php?table=fetchmail',
            'early_init' => 0,
            'prefill'       => array('mailbox'),
        );
    }


    protected function setmore(array $values)
    {
        $enabled = $this->validationEnabled();
        $current = $this->new ? [] : ($this->connectionRow() ?? []);
        if ($enabled || !empty($current['validation_state'])) {
            require_once dirname(__DIR__) . '/ADDITIONS/fetchmail.php';
            $connection = $this->values;
            if (isset($connection['src_password'])) {
                $connection['src_password'] = base64_encode((string) $connection['src_password']);
            }
            if ($this->new || \PostfixAdmin\Fetchmail\connectionChanged($current, $connection)) {
                if (!$enabled) {
                    $this->struct['validation_state'] = self::pacol(0, 0, 0, 'text', '', '');
                }
                $this->values['validation_state'] = \PostfixAdmin\Fetchmail\pendingValidation();
                if ($enabled) {
                    $this->values['active'] = 0;
                }
            } elseif ($enabled && !empty($this->values['active']) && !str_starts_with($current['validation_state'] ?? '', 'ok:')) {
                $this->errormsg['active'] = Config::lang('pFetchmail_validation_pending');
            }
        }

        # set domain based on the target mailbox
        if ($this->new || isset($values['mailbox'])) {
            list(/*NULL*/, $domain) = explode('@', $values['mailbox']);
            $this->values['domain'] = $domain;
            $this->domain = $domain;
        }
    }

    public function validationEnabled(): bool
    {
        return Config::bool('fetchmail_validation_enabled');
    }

    private function connectionRow(): ?array
    {
        $table = table_by_key('fetchmail');

        return db_query_one("SELECT * FROM $table WHERE id = :id", ['id' => $this->id]);
    }

    public function validateConnection(): ?string
    {
        if (!$this->validationEnabled() || !$this->can_edit || !$this->view()) {
            return null;
        }
        $row = $this->connectionRow();
        if ($row === null || $row['domain'] !== ($this->result['domain'] ?? null)) {
            return null;
        }
        $status = \PostfixAdmin\Fetchmail\checkConnection(
            $row,
            Config::read_string('fetchmail_binary'),
            Config::read_string('fetchmail_allowed_endpoints'),
        );
        $table = table_by_key('fetchmail');
        $values = [
            'id' => $this->id,
            'domain' => $row['domain'],
            'original' => $row['validation_state'],
            'next' => $status . ':' . bin2hex(random_bytes(16)),
        ];
        $assignment = $status === 'ok' ? ', active = TRUE' : ', active = FALSE';
        $result = db_query("UPDATE $table SET validation_state = :next$assignment WHERE id = :id AND domain = :domain AND validation_state = :original", $values);

        return $result['result']->rowCount() === 1 ? $status : 'pending';
    }

    protected function validate_new_id()
    {
        # auto_increment - any non-empty ID is an error
        if ($this->id != '') {
            $this->errormsg[$this->id_field] = 'auto_increment value, you must pass an empty string!';
            return false;
        }

        return true;
    }



    /**
     *  @return boolean
     */
    public function delete()
    {
        if (! $this->view()) {
            $this->errormsg[] = Config::lang($this->msg['error_does_not_exist']);
            return false;
        }

        db_delete($this->db_table, $this->id_field, $this->id);

        db_log($this->id, 'delete_fetchmail', $this->result['id']);
        $this->infomsg[] = Config::Lang_f('pDelete_delete_success', $this->result['src_user'] . ' -> ' . $this->result['mailbox']);

        return true;
    }


    /**
     * validate src_server - must be non-empty and survive check_domain()
     */
    protected function _validate_src_server($field, $val)
    {
        if ($val == '') {
            $msg = Config::Lang('pFetchmail_server_missing');
        } else {
            $msg = check_domain($val);
        }

        if ($msg == '') {
            return true;
        } else {
            $this->errormsg[$field] = $msg;
            return false;
        }
    }

    /**
     * validate src_user and src_password - must be non-empty
     * (we can't assume anything about valid usernames and passwords on remote
     * servers, so the validation can't be more strict)
     */
    protected function _validate_src_user($field, $val)
    {
        if ($val == '') {
            $this->errormsg[$field] = Config::lang('pFetchmail_user_missing');
            return false;
        }
        return true;
    }

    protected function _validate_src_password($field, $val)
    {
        if ($val == '') {
            $this->errormsg[$field] = Config::lang('pFetchmail_password_missing');
            return false;
        }
        return true;
    }

    /**
     * validate poll interval - must be numeri and > 0
     */
    protected function _validate_poll_time($field, $val)
    {
        # must be > 0
        if ($val < 1) {
            $this->errormsg[$field] = Config::Lang_f('must_be_numeric_bigger_than_null', $field);
            return false;
        }
        return true;
    }

    public function domain_from_id()
    {
        return '';
    }
}

/* vim: set expandtab softtabstop=4 tabstop=4 shiftwidth=4: */
