<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PostfixAdmin\Fetchmail\Rules;

require_once dirname(__DIR__) . '/model/Fetchmail/Runner.php';

final class FetchmailPhpRunnerTest extends TestCase
{
    public function testCliDelegatesToRunnerAndPropagatesExitStatus(): void
    {
        $script = dirname(__DIR__) . '/scripts/fetchmail.php';
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertTrue(is_executable($script));
        }
        foreach (['--help' => 0, '--invalid' => 1] as $option => $expected) {
            $process = proc_open([PHP_BINARY, $script, $option], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, sys_get_temp_dir());
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            self::assertSame($expected, proc_close($process));
            self::assertStringContainsString($expected === 0 ? 'Usage:' : 'Invalid arguments', $output);
        }
    }

    public function testFetchmailCreatesPrivateRuntimeDirectoryAndPreservesExistingPermissions(): void
    {
        $dir = sys_get_temp_dir() . '/pfa-run-' . bin2hex(random_bytes(12));
        try {
            \PostfixAdmin\Fetchmail\ensureRunDirectory($dir);
            self::assertSame(0700, fileperms($dir) & 0777);
            chmod($dir, 0750);
            \PostfixAdmin\Fetchmail\ensureRunDirectory($dir);
            clearstatcache(true, $dir);
            self::assertSame(0750, fileperms($dir) & 0777);
            $this->expectException(\RuntimeException::class);
            \PostfixAdmin\Fetchmail\ensureRunDirectory('relative/path');
        } finally {
            rmdir($dir);
        }
    }

    public function testConnectionOptionsEscapeQuotesForFetchmail(): void
    {
        self::assertSame('"-fixture\x22a\x5cb&$z"', \PostfixAdmin\Fetchmail\quoteValue('-fixture"a\b&$z'));
        self::assertSame('app_password:3', \PostfixAdmin\Fetchmail\classifyValidationFailure(3, 'Application-specific password required'));
        self::assertSame('dns:11', \PostfixAdmin\Fetchmail\classifyValidationFailure(11, ''));
    }

    public function testValidationAndPollingConfigurationEnforceTheSameRulePolicy(): void
    {
        $rule = [
            'protocol' => 'IMAP', 'src_server' => 'IMAP.example.test', 'src_port' => '993',
            'mailbox' => 'local@example.test', 'src_user' => 'remote', 'src_password' => base64_encode('fixture'),
            'mda' => 'dovecot', 'src_folder' => '', 'keep' => false, 'fetchall' => false, 'usessl' => true,
            'sslcertck' => true, 'sslcertpath' => '', 'sslfingerprint' => '', 'extra_options' => '',
        ];
        $settings = ['allowed_endpoints' => 'pop.example.test:995, IMAP.example.test:993', 'dovecot_deliver' => '/bin/true']
            + \PostfixAdmin\Fetchmail\DEFAULTS;

        // The executable is a local stand-in. These checks do not use the network.
        self::assertSame('ok', \PostfixAdmin\Fetchmail\checkConnection($rule, '/bin/true', $settings['allowed_endpoints']));
        $config = \PostfixAdmin\Fetchmail\fetchmailConfig($rule, $settings, 'fixture');
        self::assertStringContainsString('poll "imap.example.test" with proto IMAP service 993', $config);
        self::assertStringContainsString(" mda \"'/bin/true' -d 'local@example.test'\"", $config);

        foreach ([
            [['src_server' => 'other.example.test'], $settings['allowed_endpoints']],
            [['src_port' => '995'], $settings['allowed_endpoints']],
            [['src_port' => '0'], $settings['allowed_endpoints']],
            [['extra_options' => 'keep'], $settings['allowed_endpoints']],
            [['mda' => 'custom-delivery'], $settings['allowed_endpoints']],
            [[], ''],
        ] as [$changes, $endpoints]) {
            $blocked = $changes + $rule;
            self::assertSame('unsupported', \PostfixAdmin\Fetchmail\checkConnection($blocked, '/bin/true', $endpoints));
            try {
                \PostfixAdmin\Fetchmail\fetchmailConfig($blocked, ['allowed_endpoints' => $endpoints] + $settings, 'fixture');
                self::fail('Polling must reject the same rule before starting Fetchmail');
            } catch (RuntimeException $exception) {
                self::assertSame('Fetchmail destination or execution options are not authorized', $exception->getMessage());
            }
        }
    }

    public function testValidationPolicySelectsOnlyDueActiveValidatedRules(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite is required');
        }
        $path = tempnam(sys_get_temp_dir(), 'fetchmail-test-');
        self::assertNotFalse($path);
        try {
            $database = new PDO('sqlite:' . $path);
            $database->exec('CREATE TABLE fetchmail (id INTEGER PRIMARY KEY, mailbox, src_server, src_user, src_password,
                src_folder, fetchall, keep, protocol, mda, extra_options, usessl, sslcertck, sslcertpath,
                sslfingerprint, src_port, returned_text, active INTEGER, date TEXT, poll_time INTEGER, validation_state TEXT)');
            $database->exec("INSERT INTO fetchmail (id, active, date, poll_time, validation_state) VALUES
                (1, 1, '2000-01-01', 10, 'ok:fixture'),
                (2, 1, '2000-01-01', 10, 'pending:fixture'),
                (3, 0, '2000-01-01', 10, 'ok:fixture'),
                (4, 1, datetime('now'), 10, 'ok:fixture')");
            $settings = ['db_type' => 'SQLite', 'db_name' => $path, 'require_validation' => 'YES'] + \PostfixAdmin\Fetchmail\DEFAULTS;
            $rules = new Rules($settings);
            self::assertSame([1], array_column($rules->due(), 'id'));
            self::assertSame([], $rules->due(id: 2));
            $rules->recordAttempt(1, 'Fetchmail exit status 3', 3, 'ok:fixture');
            $row = $database->query('SELECT active, validation_state FROM fetchmail WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
            self::assertSame(0, $row['active']);
            self::assertStringStartsWith('auth:', $row['validation_state']);

            $database->exec("UPDATE fetchmail SET mailbox = 'local@example.test', src_server = 'imap.example.test',
                src_user = 'remote', src_password = 'Zml4dHVyZQ==', src_folder = '', fetchall = 0, keep = 1,
                protocol = 'IMAP', mda = '', extra_options = '', usessl = 1, sslcertck = 1, src_port = 993,
                date = '2000-01-01', validation_state = 'ok:fixture', active = 1 WHERE id IN (1, 2)");
            $database->exec("UPDATE fetchmail SET src_port = 995 WHERE id = 2");
            $runDir = $path . '.run';
            self::assertTrue(mkdir($runDir, 0700));
            try {
                $pollSettings = [
                    'run_dir' => $runDir, 'fetchmail_binary' => '/bin/true', 'allowed_endpoints' => 'imap.example.test:993',
                ] + $settings;
                self::assertSame(1, \PostfixAdmin\Fetchmail\run($pollSettings));
                self::assertNotSame('2000-01-01', $database->query('SELECT date FROM fetchmail WHERE id = 1')->fetchColumn());
                self::assertSame('2000-01-01', $database->query('SELECT date FROM fetchmail WHERE id = 2')->fetchColumn());
            } finally {
                unlink($runDir . '/fetchmail-php.lock');
                rmdir($runDir);
            }
        } finally {
            unlink($path);
        }
    }

    public function testListEscapesAttemptOutputAndOnlyValidatedStatusIsInteractive(): void
    {
        $smarty = new \Smarty\Smarty();
        $smarty->setTemplateDir(dirname(__DIR__) . '/templates');
        $smarty->setCompileDir(sys_get_temp_dir());
        $smarty->setConfigDir(dirname(__DIR__) . '/configs');
        $smarty->configLoad('menu.conf');
        $smarty->setEscapeHtml(true);
        $smarty->registerPlugin('function', 'CSRF_Token', static fn (): string => 'test-token');
        $CONF = ['admin_name' => 'Test administrator'];
        require dirname(__DIR__) . '/languages/en.lang';
        $fields = array_fill_keys(['mailbox', 'src_user', 'src_server', 'active', 'returned_text'], [
            'display_in_list' => 1, 'label' => 'Field', 'type' => 'text',
        ]);
        $row = [
            'id' => 1, 'mailbox' => 'local@example.test', 'src_user' => 'remote@example.test',
            'src_server' => 'imap.example.test', '_active' => $PALANG['YES'], '_can_edit' => true, '_can_delete' => true,
            'returned_text' => "First line\n<fixture>", '_validation_passed' => true,
        ];
        $smarty->assign([
            'struct' => $fields, 'PALANG' => $PALANG, 'id_field' => 'id', 'items' => [$row],
            'fetchmail_validation_enabled' => 'YES', 'msg' => ['confirm_delete' => 'confirm_delete_fetchmail'],
        ]);
        $html = $smarty->fetch('_fetchmail-list.tpl');
        self::assertStringContainsString('aria-label="Disable"', $html);
        self::assertStringContainsString('action="validate-fetchmail.php"', $html);
        self::assertStringContainsString('colspan="5"', $html);
        self::assertLessThan(strpos($html, '<tr class="collapse"'), strpos($html, 'bi-trash'));
        self::assertStringContainsString('&lt;fixture&gt;', $html);
        self::assertStringNotContainsString('<fixture>', $html);

        self::assertStringContainsString('name="delete" value="1"', $html);
        self::assertStringContainsString(
            'data-confirm="Do you really want to delete the fetchmail job local@example.test?'
            . "\nRemote account: remote@example.test\nServer: imap.example.test" . '"',
            $html
        );

        $fields['src_server']['display_in_list'] = 0;
        $smarty->assign('struct', $fields);
        $row['src_user'] = 'a"&b';
        $row['_validation_passed'] = false;
        $row['_validation_label'] = 'Pending validation';
        $smarty->assign('items', [$row]);
        $html = $smarty->fetch('_fetchmail-list.tpl');
        self::assertStringContainsString('Remote account: a&quot;&amp;b"', $html);
        self::assertStringNotContainsString('imap.example.test', $html);
        self::assertStringContainsString('Pending validation', $html);
        self::assertStringNotContainsString('action="editactive.php"', $html);
    }
}
