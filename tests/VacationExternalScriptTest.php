<?php

declare(strict_types=1);

namespace PostfixAdmin\Tests;

use Symfony\Component\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__) . '/VIRTUAL_VACATION/vacation.php';

final class VacationExternalScriptTest extends TestCase
{
    public function test_copied_script_resolves_configured_installation(): void
    {
        $files = new Filesystem();
        $dir = sys_get_temp_dir().'/vacation-'.bin2hex(random_bytes(8));
        $root = $dir.'/project';
        $source = dirname(__DIR__);
        try {
            $files->mkdir($dir.'/opt/postfixadmin', 0700);
            $files->mkdir($root.'/model/Vacation', 0700);
            copy($source.'/scripts/vacation.php', $dir.'/opt/postfixadmin/vacation.php');
            file_put_contents($root.'/config.inc.php', "<?php \$CONF = ['vacation_domain' => 'autoreply.example.org'];");
            touch($root.'/config.local.php');
            file_put_contents($root.'/model/Vacation/PostfixCommand.php', <<<'PHP'
<?php
namespace PostfixAdmin\VirtualVacation;
final class PostfixCommand {
    public static function run(array $command): string { return $command[1] === '-M' ? '' : '1'; }
}
PHP);
            copy($source.'/model/Vacation/VacationPipe.php', $root.'/model/Vacation/VacationPipe.php');
            file_put_contents($root.'/model/Vacation/VacationTransportMap.php', <<<'PHP'
<?php
namespace PostfixAdmin\VirtualVacation;
final class VacationTransportMap {
    public function check(...$arguments): string { return 'fixture map loaded'; }
}
PHP);
            $run = function (string ...$args) use ($dir): string {
                $proc = new Process([PHP_BINARY, 'vacation.php', ...$args], $dir.'/opt/postfixadmin');
                $proc->run();
                $output = $proc->getOutput().$proc->getErrorOutput();
                self::assertStringNotContainsString('Fatal error', $output);
                self::assertStringNotContainsString('PHP Warning', $output);

                return $output;
            };
            $run('--version');
            $ini = $dir.'/vacation.ini';
            $iniText = "[postfixadmin]\nroot = \"$root\"\n";
            file_put_contents($ini, $iniText);
            $rootAccess = function_exists('posix_geteuid') && posix_geteuid() === 0;
            self::assertStringContainsString($rootAccess ? 'fixture map loaded' : '--fix requires root', $run('--fix', '--config', $ini));
            self::assertSame($iniText, file_get_contents($ini));
            $tail = "[logging]\r\nsyslog = true\r\n; keep this comment\r\n";
            $legacy = $iniText."[reply_intervals]\r\nday = 1\r\n; once = 0\r\n".$tail;
            file_put_contents($ini, $legacy);
            chmod($ini, 0640);
            $check = $run('--check', '--config', $ini);
            self::assertStringContainsString('Obsolete [reply_intervals]', $check);
            self::assertStringContainsString('Run --fix', $check);
            self::assertSame($legacy, file_get_contents($ini));
            if ($rootAccess) {
                self::assertStringContainsString('Removed obsolete [reply_intervals]', $run('--fix', '--config', $ini));
                self::assertSame($iniText.$tail, file_get_contents($ini));
                clearstatcache(true, $ini);
                self::assertSame(0640, fileperms($ini) & 0777);
                self::assertStringNotContainsString('Reply intervals', $run('--fix', '--config', $ini));
                self::assertSame($iniText.$tail, file_get_contents($ini));
                file_put_contents($ini, $iniText."[vacation]\ndomain = old.example.org\n".$tail);
                self::assertStringContainsString('Run --fix', $run('--check', '--config', $ini));
                self::assertStringContainsString('Updated vacation.ini domain', $run('--fix', '--config', $ini));
                self::assertSame($iniText."[vacation]\ndomain = \"autoreply.example.org\"\n".$tail, file_get_contents($ini));
            } else {
                self::assertStringContainsString('sudo', $run('--fix', '--config', $ini));
                self::assertSame($legacy, file_get_contents($ini));
            }
            self::assertStringContainsString('fixture map loaded', $check);
            self::assertMatchesRegularExpression('/Vacation pipe\s+FAILED/', $check);
            self::assertMatchesRegularExpression('/Recipient limit\s+NOT TESTED/', $check);
            file_put_contents($ini, "[postfixadmin]\nroot = \"$dir/missing\"\n[reply_intervals]\nonce = 0\n");
            self::assertStringContainsString('fixture map loaded', $run('--check', '--config', $ini, '--postfixadmin-root', $root));
            self::assertMatchesRegularExpression('/PostfixAdmin config\s+FAILED/', $run('--check', '--config', $ini));
            // A copied expiration job only needs the project root, even with a broken INI.
            file_put_contents($dir.'/opt/postfixadmin/vacation.ini', "[invalid\n");
            $expire = new Process([PHP_BINARY, 'vacation.php', '--expire', '--dry-run'], $dir.'/opt/postfixadmin', ['POSTFIXADMIN_ROOT' => $root]);
            self::assertSame(78, $expire->run());
            self::assertStringContainsString('Expiration requires a PostfixAdmin installation', $expire->getErrorOutput());
        } finally {
            $files->remove($dir);
        }
    }
}
