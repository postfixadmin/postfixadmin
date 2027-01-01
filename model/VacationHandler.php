<?php

# $Id$

class VacationHandler extends PFAHandler
{
    protected string $db_table = 'vacation';
    protected string $id_field = 'email';
    protected ?string $domain_field = 'domain';

    public function init(string $id): bool
    {
        throw new \Exception('VacationHandler is not yet ready to be used with *Handler methods');
    }

    /**
     * @return void
     */
    protected function initStruct()
    {
        $this->struct = array(
            # field name                allow       display in...   type    $PALANG label                     $PALANG description                 default / options / ...
            #                           editing?    form    list
            'email'            => self::pacol($this->new, 1,      1,      'text', 'pLogin_username'               , ''                                , ''),
            'domain'           => self::pacol(1,          0,      0,      'text', ''                              , ''                                , ''),
            'subject'          => self::pacol(1,          1,      0,      'text', 'pUsersVacation_subject'        , ''                                , ''),
            'body'             => self::pacol(1,          1,      0,      'text', 'pUsersVacation_body'           , ''                                , ''),
            'activefrom'       => self::pacol(1,          1,      1,      'text', 'pUsersVacation_activefrom'     , ''                                , ''),
            'activeuntil'      => self::pacol(1,          1,      1,      'text', 'pUsersVacation_activeuntil'    , ''                                , ''),
            'active'           => self::pacol(1,          1,      1,      'bool', 'active'                        , ''                                 , 1),
            'created'          => self::pacol(0,          0,      1,      'ts',   'created'                       , ''),
            'modified'         => self::pacol(0,          0,      1,      'ts',   'last_modified'                 , ''),
            # TODO: add virtual 'notified' column and allow to display who received a vacation response?
        );

        if (! db_pgsql()) {
            $this->struct['cache'] = self::pacol(0,       0,      0,      'text', ''                              , ''                                , '');  # leftover from 2.2
        }
    }

    /**
     * @return void
     */
    protected function initMsg()
    {
        $this->msg['error_already_exists'] = 'pCreate_mailbox_username_text_error1'; # TODO: better error message
        $this->msg['error_does_not_exist'] = 'pCreate_mailbox_username_text_error1'; # TODO: better error message
        $this->msg['confirm_delete'] = 'confirm_delete_vacation'; # unused?

        if ($this->new) {
            $this->msg['logname'] = 'edit_vacation';
            $this->msg['store_error'] = 'pVacation_result_error';
            $this->msg['successmessage'] = 'pVacation_result_removed'; # TODO: or pVacation_result_added - depends on 'active'... -> we probably need a new message
        } else {
            $this->msg['logname'] = 'edit_vacation';
            $this->msg['store_error'] = 'pVacation_result_error';
            $this->msg['successmessage'] = 'pVacation_result_removed'; # TODO: or pVacation_result_added - depends on 'active'... -> we probably need a new message
        }
    }

    /**
     * @return array
     */
    public function webformConfig()
    {
        return array(
            # $PALANG labels
            'formtitle_create' => 'pUsersVacation_welcome',
            'formtitle_edit' => 'pUsersVacation_welcome',
            'create_button' => 'save',

            # various settings
            'required_role' => 'admin',
            'listview' => 'list-virtual.php',
            'early_init' => 1, # 0 for create-domain
        );
    }

    protected function validate_new_id()
    {
        # vacation can only be enabled if a mailbox with this name exists
        if ($this->is_admin) {
            $handler = new MailboxHandler(0, $this->admin_username);
            if ($handler->init($this->id)) {
                return true;
            }
        } else {
            if ($this->id == $this->username) {
                return true;
            }
        }

        # still here? This means the mailbox doesn't exist or the admin/user doesn't have permissions to view it
        $this->errormsg[] = Config::Lang('invalid_parameter');
        return false;
    }

    /**
     * @return bool
     */
    public function delete()
    {
        $this->errormsg[] = '*** deletion not implemented yet ***';
        return false; # XXX function aborts here! XXX
    }




    /**
     * @var string
     */
    protected $username;

    /**
     * @param string $username
     */
    public function __construct($username)
    {
        $this->username = $username;
        $this->id = $username;
    }

    /** @return array{expired:int, skipped:int, failed:int} */
    public static function expireDue(bool $dryRun): array
    {
        $table = table_by_key('vacation');
        $due = 'active = :active AND activeuntil <= CURRENT_TIMESTAMP';
        $rows = db_query_all("SELECT email FROM $table WHERE $due ORDER BY email", ['active' => true]);
        $counts = ['expired' => 0, 'skipped' => 0, 'failed' => 0];
        if ($dryRun) {
            $counts['expired'] = count($rows);
            return $counts;
        }

        $db = db_connect();
        if ($db->inTransaction()) {
            throw new LogicException('Expiration requires its own transaction.');
        }
        // SQLite rejects a stale read transaction when it tries to write.
        $lock = db_sqlite() ? '' : ' FOR UPDATE';
        foreach ($rows as $row) {
            $db->beginTransaction();
            try {
                $email = $row['email'];
                $current = db_query_one("SELECT email FROM $table WHERE email = :email AND $due$lock", ['email' => $email, 'active' => true]);
                if ($current !== null && !(new self($email))->remove(true)) {
                    throw new RuntimeException('Could not deactivate vacation.');
                }
                $db->commit();
                $counts[$current === null ? 'skipped' : 'expired']++;
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $counts['failed']++;
            }
        }
        return $counts;
    }

    /**
     * Removes the autoreply alias etc for this user; namely, if they're away we remove their vacation alias and
     * set the vacation table record to false.
     * @return boolean true on success.
     */
    public function remove(bool $strict = false)
    {
        if (!$this->updateAlias(0)) {
            return false;
        }

        // tidy up vacation table.
        $vacation_data = array(
            'active' => false,
        );

        $updated = db_update('vacation', 'email', $this->username, $vacation_data, ['modified'], $strict);
        if ($strict && $updated !== 1) {
            return false;
        }

        $this->removeVacationNotifications($strict);

        # TODO db_log() call (maybe except if called from set_away?)
        /* crap error handling; oh for exceptions... */
        return true;
    }

    private function removeVacationNotifications(bool $strict = false)
    {
        $table = table_by_key('vacation_notification');
        db_execute("DELETE FROM $table WHERE on_vacation = ?", [$this->username], $strict);
    }

    /**
     * @return boolean true indicates this server supports vacation messages, and users are able to change their own.
     */
    public function vacation_supported()
    {
        return Config::bool('vacation') && Config::bool('vacation_control');
    }

    /**
     * @return boolean true if on vacation, otherwise false
     * Why do we bother storing true/false in the vacation table if the alias dictates it anyway?
     */
    public function check_vacation()
    {
        $handler = new AliasHandler();

        if (!$handler->init($this->id)) {
            # print_r($handler->errormsg); # TODO: error handling
            return false;
        }

        if (!$handler->view()) {
            # print_r($handler->errormsg); # TODO: error handling
            return false;
        }

        $result = $handler->result();

        if ($result['on_vacation']) {
            return true;
        }
        return false;
    }

    /**
     * Retrieve information on someone who is on vacation
     * @return array|boolean stored information on vacation - array(subject - string, message - string, active - boolean, activeFrom - date, activeUntil - date)
     * will return false if no existing data
     */
    public function get_details()
    {
        $table_vacation = table_by_key('vacation');

        $sql = "SELECT * FROM $table_vacation WHERE email = :username";
        $result = db_query_all($sql, array('username' => $this->username));
        if (sizeof($result) != 1) {
            return false;
        }

        $row = $result[0];

        if (!is_array($row)) {
            return false;
        }

        # TODO: only return true and store the db result array in $this->whatever for consistency with the other classes
        return array(
            'subject' => isset($row['subject']) ? $row['subject'] : null,
            'body' => isset($row['body']) ? $row['body'] : null,
            'active' => (bool) $row['active'],
            'interval_time' => isset($row['interval_time']) ? $row['interval_time'] : null,
            'activeFrom' => isset($row['activefrom']) ? $row['activefrom'] : null,
            'activeUntil' => isset($row['activeuntil']) ? $row['activeuntil'] : null
        );
    }

    /**
     * @param string $subject
     * @param string $body
     * @param int $interval_time
     */
    public function set_away(string $subject, string $body, int $interval_time, \DateTimeInterface $activeFrom, \DateTimeInterface $activeUntil): bool
    {
        $this->removeVacationNotifications(); // clean out any notifications that might already have been sent.

        list(/*NULL*/, $domain) = explode('@', $this->username);

        $vacation_data = [
            'email' => $this->username,
            'domain' => $domain,
            'subject' => $subject,
            'body' => $body,
            'interval_time' => $interval_time,
            'active' => true,
            // MySQL 8.x supports a timezone (Y-m-d H:i:sP), but MariaDB doesn't seem to? I'm sure PostgreSQL will.
            'activefrom' => $activeFrom->format('Y-m-d H:i:s'),
            'activeuntil' => $activeUntil->format('Y-m-d H:i:s'),
        ];

        if (!db_pgsql()) {
            $vacation_data['cache'] = '';  # leftover from 2.2
        }

        // is there an entry in the vacaton table for the user, or do we need to insert?
        $table_vacation = table_by_key('vacation');
        $result = db_query_one("SELECT * FROM $table_vacation WHERE email = ?", array($this->username));
        if (!empty($result)) {
            $ret = db_update('vacation', 'email', $this->username, $vacation_data);
        } else {
            $ret = db_insert('vacation', $vacation_data);
        }


        # Can't easily wrap in a transaction, as there could be a hook script being run?
        # TODO wrap whole function in db_begin / db_commit (or rollback)?

        $this->updateAlias(1);

        return $ret == 1;
    }

    /**
     * add/remove the vacation alias
     * @param int $vacationActive
     * @return bool
     */
    protected function updateAlias($vacationActive)
    {
        $handler = new AliasHandler();

        if (!$handler->init($this->id)) {
            error_log("failed to initialise AliashHandler for {$this->id} : " . json_encode($handler->errormsg));
            # print_r($handler->errormsg); # TODO: error handling
            return false;
        }

        $values = array(
            'on_vacation' => $vacationActive,
        );

        if (!$handler->set($values)) {
            error_log("Failed to set vacation with values " . json_encode($values) . " - error: " . json_encode($handler->errormsg)); # TODO: error handling
            return false;
        }

        # TODO: supress logging in AliasHandler if called from VacationHandler (VacationHandler should log itsself)

        if (!$handler->save()) {
            error_log("Failed to save vacation record with values " . json_Encode($values) . " - error : " . json_encode($handler->errormsg)); # TODO: error handling
            return false;
        }

        # still here? then everything worked
        return true;
    }
}
/* vim: set expandtab softtabstop=4 tabstop=4 shiftwidth=4: */
