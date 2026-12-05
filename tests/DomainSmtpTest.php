<?php

class DomainSmtpTest extends \PHPUnit\Framework\TestCase
{
    public function testDomainAdminCanChangeSmtpForAllManagedMailboxes(): void
    {
        $config = Config::getInstance()->getAll();
        $session = $_SESSION ?? [];
        $managed = 'smtp-managed.example';
        $other = 'smtp-other.example';
        $admin = 'smtp-domain-owner';
        $first = 'first@' . $managed;
        Config::write('smtp_active_flag', 'YES');
        Config::write('logging', 'YES');
        Config::write('mailbox_postedit_script', '');
        $_SESSION['sessid']['roles'] = ['admin'];

        try {
            foreach ([$managed, $other] as $domain) {
                db_insert('domain', ['domain' => $domain, 'description' => '', 'transport' => 'virtual']);
                foreach (['first', 'second'] as $name) {
                    db_insert('mailbox', [
                        'username' => $name . '@' . $domain,
                        'local_part' => $name,
                        'domain' => $domain,
                        'password' => 'unused',
                        'name' => '',
                        'maildir' => 'test-maildir/',
                        'active' => $name === 'first',
                        'smtp_active' => true,
                    ]);
                    db_insert('alias', ['address' => $name . '@' . $domain, 'goto' => $name . '@' . $domain, 'domain' => $domain]);
                }
            }
            db_insert('domain_admins', ['username' => $admin, 'domain' => $managed, 'active' => true], ['created'], true);

            $batch = new class () extends MailboxHandler {
                public static function attemptGeneralActivationEdit(string $admin, string $id): array
                {
                    return self::bulkEditField(
                        [$id],
                        'active',
                        '0',
                        static fn () => new MailboxHandler(0, $admin),
                        static fn (array $record): bool => true
                    );
                }
            };
            self::assertSame(
                ['changed' => [], 'failed' => [$first], 'warnings' => []],
                $batch::attemptGeneralActivationEdit($admin, $first)
            );

            $handler = new DomainHandler(0, $admin);
            self::assertTrue($handler->init($managed));
            self::assertSame(2, (int)$handler->result()['smtp_status']);
            self::assertSame(
                ['changed' => 2, 'failed' => [], 'warnings' => [], 'auditFailed' => false],
                MailboxHandler::updateDomainSmtp($admin, $managed, false)
            );
            self::assertTrue($handler->init($managed));
            self::assertSame(0, (int)$handler->result()['smtp_status']);

            db_update('mailbox', 'username', $first, ['smtp_active' => true]);
            self::assertTrue($handler->init($managed));
            self::assertSame(1, (int)$handler->result()['smtp_status']);
            self::assertSame(
                ['changed' => 1, 'failed' => [], 'warnings' => [], 'auditFailed' => false],
                MailboxHandler::updateDomainSmtp($admin, $managed, true)
            );
            self::assertSame(
                ['changed' => 0, 'failed' => [], 'warnings' => [], 'auditFailed' => false],
                MailboxHandler::updateDomainSmtp($admin, $managed, true)
            );
            self::assertTrue($handler->init($managed));
            self::assertSame(2, (int)$handler->result()['smtp_status']);

            $table = table_by_key('mailbox');
            $active = db_query_one(
                "SELECT count(*) AS active_count FROM $table WHERE domain = :domain AND active = :active",
                ['domain' => $managed, 'active' => db_get_boolean(true)]
            );
            self::assertSame(1, (int)$active['active_count']);

            $logTable = table_by_key('log');
            $entries = db_query_all(
                "SELECT action, data FROM $logTable WHERE domain = :domain
                 AND action IN (:disable, :enable, :mailbox) ORDER BY action",
                ['domain' => $managed, 'disable' => 'disable_domain_smtp', 'enable' => 'enable_domain_smtp', 'mailbox' => 'edit_mailbox']
            );
            self::assertSame([
                ['action' => 'disable_domain_smtp', 'data' => '2/2'],
                ['action' => 'enable_domain_smtp', 'data' => '1/2: second@' . $managed],
            ], $entries);

            for ($index = 0; $index < 11; $index++) {
                $name = 'bulk-' . $index;
                db_insert('mailbox', [
                    'username' => $name . '@' . $managed,
                    'local_part' => $name,
                    'domain' => $managed,
                    'password' => 'unused',
                    'name' => '',
                    'maildir' => 'test-maildir/',
                    'smtp_active' => false,
                ]);
                db_insert('alias', ['address' => $name . '@' . $managed, 'goto' => $name . '@' . $managed, 'domain' => $managed]);
            }
            self::assertSame(
                ['changed' => 11, 'failed' => [], 'warnings' => [], 'auditFailed' => false],
                MailboxHandler::updateDomainSmtp($admin, $managed, true)
            );
            $largeEntry = db_query_one(
                "SELECT data FROM $logTable WHERE domain = :domain AND action = :action ORDER BY id DESC LIMIT 1",
                ['domain' => $managed, 'action' => 'enable_domain_smtp']
            );
            self::assertSame('11/13', $largeEntry['data']);

            $translations = Config::read_array('__LANG');
            Config::write('__LANG', array_diff_key($translations, ['pViewlog_action_disable_domain_smtp' => true]));
            try {
                $result = MailboxHandler::updateDomainSmtp($admin, $managed, false);
                self::assertSame(13, $result['changed']);
                self::assertTrue($result['auditFailed']);
            } finally {
                Config::write('__LANG', $translations);
            }
            self::assertTrue($handler->init($managed));
            self::assertSame(0, (int)$handler->result()['smtp_status']);

            db_execute(
                "UPDATE $table SET smtp_active = :enabled WHERE domain = :domain AND username <> :mailbox",
                ['enabled' => db_get_boolean(true), 'domain' => $managed, 'mailbox' => $first],
                true
            );
            Config::write('mailbox_postedit_script', '/bin/false');
            self::assertSame(
                ['changed' => 1, 'failed' => [], 'warnings' => [$first], 'auditFailed' => false],
                MailboxHandler::updateDomainSmtp($admin, $managed, true)
            );
            self::assertTrue($handler->init($managed));
            self::assertSame(13, (int)$handler->result()['smtp_status']);

            $orphan = 'missing-alias@' . $managed;
            db_insert('mailbox', [
                'username' => $orphan,
                'local_part' => 'missing-alias',
                'domain' => $managed,
                'password' => 'unused',
                'name' => '',
                'maildir' => 'test-maildir/',
                'smtp_active' => false,
            ]);
            self::assertSame(
                ['changed' => 0, 'failed' => [$orphan], 'warnings' => [], 'auditFailed' => false],
                MailboxHandler::updateDomainSmtp($admin, $managed, true)
            );
            self::assertTrue($handler->init($managed));
            self::assertSame(13, (int)$handler->result()['smtp_status']);

            try {
                MailboxHandler::updateDomainSmtp($admin, $other, false);
                self::fail('The administrator must not change an unmanaged domain.');
            } catch (\InvalidArgumentException) {
                $unchanged = db_query_one(
                    "SELECT count(*) AS enabled FROM $table WHERE domain = :domain AND smtp_active = :enabled",
                    ['domain' => $other, 'enabled' => db_get_boolean(true)]
                );
                self::assertSame(2, (int)$unchanged['enabled']);
            }
        } finally {
            foreach ([$managed, $other] as $domain) {
                db_delete('log', 'domain', $domain);
                db_delete('alias', 'domain', $domain);
                db_delete('mailbox', 'domain', $domain);
                db_delete('domain_admins', 'domain', $domain);
                db_delete('domain', 'domain', $domain);
            }
            Config::getInstance()->setAll($config);
            $_SESSION = $session;
        }
    }
}
