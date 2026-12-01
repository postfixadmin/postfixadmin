<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PostfixAdmin\Fetchmail\Rules;

require_once dirname(__DIR__) . '/ADDITIONS/fetchmail-check.php';

final class FetchmailPhpRunnerTest extends TestCase
{
    public function testConnectionOptionsEscapeQuotesForFetchmail(): void
    {
        self::assertSame('"-fixture\x22a\x5cb&$z"', \PostfixAdmin\Fetchmail\quoteValue('-fixture"a\b&$z'));
        self::assertSame('app_password:3', \PostfixAdmin\Fetchmail\classifyValidationFailure(3, 'Application-specific password required'));
        self::assertSame('dns:11', \PostfixAdmin\Fetchmail\classifyValidationFailure(11, ''));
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
            $settings = ['db_type' => 'SQLite', 'db_name' => $path, 'require_validation' => '1'] + \PostfixAdmin\Fetchmail\DEFAULTS;
            $rules = new Rules($settings);
            self::assertSame([1], array_column($rules->due(), 'id'));
            self::assertSame([], $rules->due(id: 2));
            $rules->recordAttempt(1, 'Fetchmail exit status 3', 3, 'ok:fixture');
            $row = $database->query('SELECT active, validation_state FROM fetchmail WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
            self::assertSame(0, $row['active']);
            self::assertStringStartsWith('auth:', $row['validation_state']);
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
            'fetchmail_validation_enabled' => true, 'msg' => ['confirm_delete' => 'confirm_delete_fetchmail'],
        ]);
        $html = $smarty->fetch('_fetchmail-list.tpl');
        self::assertStringContainsString('aria-label="Disable"', $html);
        self::assertStringContainsString('action="validate-fetchmail.php"', $html);
        self::assertStringContainsString('colspan="5"', $html);
        self::assertLessThan(strpos($html, '<tr class="collapse"'), strpos($html, 'bi-trash'));
        self::assertStringContainsString('&lt;fixture&gt;', $html);
        self::assertStringNotContainsString('<fixture>', $html);

        $row['_validation_passed'] = false;
        $row['_validation_label'] = 'Pending validation';
        $smarty->assign('items', [$row]);
        $html = $smarty->fetch('_fetchmail-list.tpl');
        self::assertStringContainsString('Pending validation', $html);
        self::assertStringNotContainsString('action="editactive.php"', $html);
    }
}
