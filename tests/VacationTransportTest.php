<?php

declare(strict_types=1);

namespace PostfixAdmin\Tests;

use PostfixAdmin\Model\Vacation\VacationMessageInspector;
use PostfixAdmin\Model\Vacation\VacationRepository;
use PostfixAdmin\Model\Vacation\VacationTransport;
use Symfony\Component\Filesystem\Filesystem;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__) . '/scripts/vacation.php';

final class VacationTransportTest extends TestCase
{
    private const CONFIG = ['vacation_domain' => 'reply.example.org'];

    private const SENDER = 'sender@example.net';

    private const TARGET = 'user#example.org@reply.example.org';

    private const HEADERS = ['from' => self::SENDER, 'to' => 'user@example.org', 'subject' => 'Hello', 'message-id' => '<test@example.net>'];

    private function database(string $path = ':memory:'): PDO
    {
        $db = new PDO('sqlite:'.$path);
        $db->exec("CREATE TABLE vacation (email TEXT, subject TEXT, body TEXT, activefrom TEXT, activeuntil TEXT, interval_time INTEGER, active INTEGER);
            INSERT INTO vacation VALUES ('user@example.org', 'Away', 'Back soon', '2000-01-01', '2099-01-01', 86400, 1);
            CREATE TABLE mailbox (username TEXT, name TEXT);
            CREATE TABLE vacation_notification (on_vacation TEXT, notified TEXT, notified_at TEXT DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(on_vacation, notified))");

        return $db;
    }

    public function test_automatic_messages_never_open_the_database(): void
    {
        $incoming = (new VacationMessageInspector())->inspectHeaders(self::HEADERS + ['auto-submitted' => 'auto-replied'], self::SENDER, self::TARGET, self::CONFIG);
        self::assertFalse($incoming->eligible);
        $transport = new VacationTransport(fn () => self::fail('Unexpected database access'));
        $transport->process($incoming, self::CONFIG, fn () => self::fail('Unexpected reply'), fn () => null);
    }

    public function test_reply_preserves_utf8_and_dates_over_seven_bit_smtp(): void
    {
        $db = $this->database();
        $text = str_repeat("Citt\u{00e0} = ma\u{00f1}ana \u{65e5}\u{1f600} ", 8);
        $db->prepare('UPDATE vacation SET body = ?')->execute([$text."\n.<%From_Date>\r<%Until_Date>"]);
        $incoming = (new VacationMessageInspector())->inspectHeaders(self::HEADERS, self::SENDER, self::TARGET, self::CONFIG);
        $transport = new VacationTransport(fn () => new VacationRepository($db, [], 'sqlite'));
        $reply = null;
        $transport->process($incoming, self::CONFIG, function ($from, $to, $message) use (&$reply) {
            $reply = $message;
        }, fn () => null);

        self::assertNotNull($reply);
        [$headers, $body] = explode("\r\n\r\n", $reply, 2);
        self::assertStringContainsString('Content-Type: text/plain; charset=UTF-8', $headers);
        self::assertStringContainsString('Content-Transfer-Encoding: quoted-printable', $headers);
        self::assertDoesNotMatchRegularExpression('/[^\x00-\x7F]/', $body);
        self::assertLessThanOrEqual(76, max(array_map('strlen', explode("\r\n", $body))));
        self::assertSame($text."\r\n.2000-01-01\r\n2099-01-01\r\n", quoted_printable_decode($body));
    }

    public function test_failure_releases_claim_and_success_suppresses_duplicates(): void
    {
        $incoming = (new VacationMessageInspector())->inspectHeaders(self::HEADERS, self::SENDER, self::TARGET, self::CONFIG);
        self::assertTrue($incoming->eligible, $incoming->reason);
        self::assertSame('user@example.org', $incoming->envelopeRecipient);
        $db = $this->database();
        $transport = new VacationTransport(fn () => new VacationRepository($db, [], 'sqlite'));
        $log = fn () => null;
        try {
            $transport->process($incoming, self::CONFIG, fn () => throw new RuntimeException('SMTP failed'), $log);
            self::fail('Expected delivery exception');
        } catch (RuntimeException $error) {
            self::assertSame('SMTP failed', $error->getMessage());
        }
        self::assertSame(0, $db->query('SELECT COUNT(*) FROM vacation_notification')->fetchColumn());
        $transport->process($incoming, self::CONFIG, function ($from, $to, $message) {
            self::assertSame('user@example.org', $from);
            self::assertSame(self::SENDER, $to);
            self::assertStringContainsString('Auto-Submitted: auto-replied', $message);
            self::assertStringContainsString('Back soon', $message);
        }, $log);
        $transport->process($incoming, self::CONFIG, fn () => self::fail('Duplicate delivery'), $log);
        self::assertSame(1, $db->query('SELECT COUNT(*) FROM vacation_notification')->fetchColumn());
    }

    public function test_external_and_project_scripts_load_the_same_services_without_sending_mail(): void
    {
        if (! extension_loaded('mailparse')) {
            self::markTestSkipped('MIME stream inspection requires mailparse');
        }
        $source = dirname(__DIR__);
        $files = new Filesystem();
        $dir = sys_get_temp_dir().'/pfa-reply-'.bin2hex(random_bytes(8));
        try {
            $files->mkdir($dir, 0700);
            $files->mirror($source.'/model/Vacation', $dir.'/model/Vacation');
            copy($source.'/scripts/vacation.php', $dir.'/vacation.php');
            $db = $this->database($dir.'/test.db');
            $config = self::CONFIG + ['vacation_config' => $dir.'/vacation.ini', 'database_type' => 'sqlite', 'database_name' => $dir.'/test.db'];
            file_put_contents($dir.'/config.inc.php', '<?php $CONF = '.var_export($config, true).';');
            touch($dir.'/config.local.php');
            file_put_contents($dir.'/vacation.ini', "[postfixadmin]\nroot = \"$dir\"\n");
            $this->writeIsolatedLauncher($dir);
            foreach ([$dir.'/vacation.php', $source.'/scripts/vacation.php', $dir.'/isolated.php'] as $script) {
                if ($script === $dir.'/isolated.php') {
                    unlink($dir.'/vacation.ini');
                    $options = [];
                } else {
                    $options = ['--config', $dir.'/vacation.ini'];
                }
                $db->exec('DELETE FROM vacation_notification');
                $process = new Process([PHP_BINARY, $script, ...$options, '-t', 'yes', '-f', self::SENDER, '--', self::TARGET], $dir, ['POSTFIXADMIN_ROOT' => false]);
                $process->setInput("From: sender@example.net\r\nTo: user@example.org\r\nMessage-ID: <test@example.net>\r\nSubject: Hello\r\n\r\nHello\r\n");
                self::assertSame(0, $process->run(), $process->getErrorOutput());
                self::assertStringContainsString('Back soon', $process->getOutput());
                self::assertSame(1, $db->query('SELECT COUNT(*) FROM vacation_notification')->fetchColumn());
            }
        } finally {
            $files->remove($dir);
        }
    }

    private function writeIsolatedLauncher(string $dir): void
    {
        // Keep the host's /etc configuration out of these cases.
        file_put_contents($dir.'/isolated.php', <<<'PHP'
<?php
require __DIR__.'/vacation.php';
$cli = new PostfixAdmin\VirtualVacation\VacationCli(projectRoot: __DIR__, configPaths: []);
exit($cli->run($argv));
PHP);
    }

    public function test_optional_ini_precedence_and_explicit_missing_file(): void
    {
        $dir = sys_get_temp_dir().'/pfa-config-'.bin2hex(random_bytes(8));
        $files = new Filesystem();
        try {
            $files->mkdir($dir, 0700);
            copy(dirname(__DIR__).'/scripts/vacation.php', $dir.'/vacation.php');
            $this->writeIsolatedLauncher($dir);
            touch($dir.'/config.local.php');
            $config = self::CONFIG + ['vacation_config' => $dir.'/custom.ini'];
            file_put_contents($dir.'/config.inc.php', '<?php $CONF = '.var_export($config, true).';');
            $run = function (string ...$args) use ($dir): Process {
                $process = new Process([PHP_BINARY, $dir.'/isolated.php', ...$args], $dir, ['POSTFIXADMIN_ROOT' => false]);
                $process->run();

                return $process;
            };
            $result = $run('--show-config-path');
            self::assertSame(0, $result->getExitCode(), $result->getErrorOutput());
            self::assertStringContainsString('Using PostfixAdmin defaults', $result->getOutput());
            $ini = "[postfixadmin]\nroot = \"$dir\"\n[smtp]\nserver = localhost\n";
            file_put_contents($dir.'/custom.ini', $ini);
            self::assertSame($dir.'/custom.ini', trim($run('--show-config-path')->getOutput()));
            file_put_contents($dir.'/override.ini', $ini);
            self::assertSame($dir.'/override.ini', trim($run('--show-config-path', '--config', $dir.'/override.ini')->getOutput()));
            $missing = $run('--check', '--config', $dir.'/missing.ini');
            self::assertSame(78, $missing->getExitCode());
            self::assertStringContainsString('missing.ini', $missing->getErrorOutput());
        } finally {
            $files->remove($dir);
        }
    }
}
