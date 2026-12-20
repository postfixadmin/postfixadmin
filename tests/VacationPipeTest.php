<?php

declare(strict_types=1);

namespace PostfixAdmin\Tests;

use PostfixAdmin\VirtualVacation\VacationPipe;
use Symfony\Component\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__) . '/scripts/vacation.php';

final class VacationPipeTest extends TestCase
{
    private string $dir;

    private string $service;

    private string $limit = '1';

    private string $fallback = '50';

    protected function setUp(): void
    {
        if (! function_exists('posix_geteuid')) {
            self::markTestSkipped('Unix accounts required');
        }
        $this->dir = sys_get_temp_dir().'/vacation-pipe-'.bin2hex(random_bytes(8));
        mkdir($this->dir, 0755);
        $name = posix_geteuid() ? posix_getpwuid(posix_geteuid())['name'] : 'nobody';
        $this->service = 'vacation unix - n n - - pipe flags=Rq user='.$name.' argv='.PHP_BINARY.' '.$this->dir.'/vacation.php -f ${sender} -- ${recipient}';
        file_put_contents($this->dir.'/vacation.php', '#!'.PHP_BINARY."\n<?php exit(99);");
        touch($this->dir.'/config.local.php');
        chmod($this->dir.'/vacation.php', 0755);
        chmod($this->dir.'/config.local.php', 0644);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            (new Filesystem())->remove($this->dir);
        }
    }

    private function pipe(): VacationPipe
    {
        return new VacationPipe(fn ($args) => match ($args[2]) {
            'vacation/unix' => $this->service,
            'vacation_destination_recipient_limit' => $this->limit,
            'default_destination_recipient_limit' => $this->fallback,
            'mail_owner' => 'postfix',
        });
    }

    public function test_postconf_reads_a_temporary_master_and_main(): void
    {
        if (! is_executable('/usr/sbin/postconf')) {
            self::markTestSkipped('Postfix required');
        }
        file_put_contents($this->dir.'/master.cf', str_replace(' flags=', "\n  flags=", $this->service)."\n");
        file_put_contents($this->dir.'/main.cf', "vacation_destination_recipient_limit = 1\n");
        $pipe = new VacationPipe(function ($args) {
            $proc = new Process(['/usr/sbin/postconf', '-c', $this->dir, ...array_slice($args, 1)]);

            return trim($proc->mustRun()->getOutput());
        });
        self::assertStringContainsString($this->dir.'/vacation.php', $pipe->service(null, $this->dir)['detail']);
        self::assertSame('vacation_destination_recipient_limit = 1', $pipe->recipientLimit());
    }

    public function test_fix_creates_one_service_and_preserves_other_entries(): void
    {
        if (! is_executable('/usr/sbin/postconf') || (posix_geteuid() === 0 && ! is_executable('/usr/bin/setpriv'))) {
            self::markTestSkipped('Postfix and service user verification required');
        }
        mkdir($this->dir.'/scripts', 0755);
        rename($this->dir.'/vacation.php', $this->dir.'/scripts/vacation.php');
        $master = $this->dir.'/master.cf';
        $smtp = "smtp inet n - n - - smtpd\n";
        file_put_contents($master, $smtp);
        file_put_contents($this->dir.'/main.cf', "vacation_destination_recipient_limit = 1\n");
        $pipe = new VacationPipe(function ($args) {
            $proc = new Process(['/usr/sbin/postconf', '-c', $this->dir, ...array_slice($args, 1)]);

            return trim($proc->mustRun()->getOutput());
        });
        $name = posix_geteuid() ? posix_getpwuid(posix_geteuid())['name'] : 'nobody';
        try {
            $pipe->service(null, $this->dir, true, 'root');
            self::fail('Root pipe accepted');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('non-root', $error->getMessage());
        }
        self::assertSame($smtp, file_get_contents($master));
        $result = $pipe->service(null, $this->dir, true, $name);
        self::assertStringContainsString('Created and verified', $result['detail']);
        $after = file_get_contents($master);
        self::assertStringStartsWith($smtp."vacation  unix  -       n       n       -       -       pipe flags=Rq\n        user=", $after);
        self::assertStringNotContainsString('--postfixadmin-root', $after);
        file_put_contents($this->dir.'/main.cf', "default_destination_recipient_limit = 50\nvacation_destination_recipient_limit = 50\n");
        self::assertStringContainsString('Updated main.cf', $pipe->recipientLimit(true));
        self::assertSame('vacation_destination_recipient_limit = 1', $pipe->recipientLimit(true));
        self::assertStringContainsString('default_destination_recipient_limit = 50', file_get_contents($this->dir.'/main.cf'));
        self::assertStringContainsString('-f ${sender} -- ${recipient}', preg_replace('/\s+/', ' ', $after));
        $compact = str_replace('vacation  unix  -       n       n       -       -       pipe', 'vacation unix - n n - - pipe', $after);
        file_put_contents($master, $compact);
        $pipe->service(null, $this->dir);
        self::assertSame($compact, file_get_contents($master));
        $pipe->service(null, $this->dir, true, $name);
        self::assertSame($after, file_get_contents($master));
        $pipe->service(null, $this->dir, true, $name);
        self::assertSame($after, file_get_contents($master));
    }

    private function migratingPipe(bool $rejectWrite = false): VacationPipe
    {
        if (posix_geteuid() === 0 && ! is_executable('/usr/bin/setpriv')) {
            self::markTestSkipped('Service account verification required');
        }
        mkdir($this->dir.'/scripts', 0755);
        copy($this->dir.'/vacation.php', $this->dir.'/scripts/vacation.php');
        chmod($this->dir.'/scripts/vacation.php', 0755);

        return new VacationPipe(function ($args) use ($rejectWrite) {
            if ($args[2] === 'mail_owner') {
                return 'postfix';
            }
            if (str_starts_with($args[2], 'vacation/unix=')) {
                $this->service = substr($args[2], strlen('vacation/unix='));
                if ($rejectWrite && str_contains($this->service, '/scripts/')) {
                    throw new RuntimeException('Test write failure');
                }

                return '';
            }

            return $this->service;
        });
    }

    public function test_shortens_generated_service_but_keeps_a_custom_ini(): void
    {
        $pipe = $this->migratingPipe();
        $ini = $this->dir.'/custom.ini';
        file_put_contents($ini, "[postfixadmin]\nroot = \"$this->dir\"\n");
        $this->service = str_replace('/vacation.php -f ', "/scripts/vacation.php --config $ini --postfixadmin-root $this->dir -f ", $this->service);
        $plan = $pipe->migration($ini, $this->dir);
        self::assertNotNull($plan);
        self::assertNull($plan['fingerprint']);
        $pipe->migrate($plan, $ini, $this->dir);
        self::assertStringContainsString("--config $ini -f ", $this->service);
        self::assertStringNotContainsString('--postfixadmin-root', $this->service);
        self::assertNull($pipe->migration($ini, $this->dir));
    }

    public function test_migrate_removed_project_path_without_recreating_the_directory(): void
    {
        $pipe = $this->migratingPipe();
        $this->service = str_replace('/vacation.php', '/VIRTUAL_VACATION/vacation.php', $this->service);
        $plan = $pipe->migration(null, $this->dir);
        self::assertNotNull($plan);
        self::assertNull($plan['fingerprint']);
        $pipe->migrate($plan, null, $this->dir);
        self::assertStringContainsString($this->dir.'/scripts/vacation.php', $this->service);
        self::assertDirectoryDoesNotExist($this->dir.'/VIRTUAL_VACATION');
    }

    public function test_migrate_removed_additions_path_without_recreating_the_directory(): void
    {
        $pipe = $this->migratingPipe();
        $this->service = str_replace('/vacation.php', '/ADDITIONS/VIRTUAL_VACATION/vacation.php', $this->service);
        $plan = $pipe->migration(null, $this->dir);
        self::assertNotNull($plan);
        self::assertNull($plan['fingerprint']);
        $pipe->migrate($plan, null, $this->dir);
        self::assertStringContainsString($this->dir.'/scripts/vacation.php', $this->service);
        self::assertDirectoryDoesNotExist($this->dir.'/ADDITIONS');
    }

    public function testDirectPerlCommandIsReplacedEvenWhenTheOldFileIsGone(): void
    {
        $pipe = $this->migratingPipe();
        $old = $this->dir.'/vacation.pl';
        $this->service = str_replace(PHP_BINARY.' '.$this->dir.'/vacation.php', $old, $this->service);
        $plan = $pipe->migration(null, $this->dir);
        self::assertNotNull($plan);
        self::assertNull($plan['fingerprint']);
        $pipe->migrate($plan, null, $this->dir);
        self::assertStringNotContainsString('vacation.pl', $this->service);
        self::assertStringContainsString('/scripts/vacation.php', $this->service);
        self::assertFileDoesNotExist($old);
        self::assertNull($pipe->migration(null, $this->dir));
    }

    public function test_perl_migration_only_changes_the_pipe_command(): void
    {
        $pipe = $this->migratingPipe();
        $perl = $this->dir.'/vacation.pl';
        file_put_contents($perl, 'original Perl file');
        $this->service = str_replace(PHP_BINARY.' '.$this->dir.'/vacation.php', '/usr/bin/perl '.$perl, $this->service);
        $original = $this->service;
        $plan = $pipe->migration(null, $this->dir);
        self::assertNull($plan['fingerprint']);
        self::assertSame($original, $this->service);
        $pipe->migrate($plan, null, $this->dir);
        self::assertStringContainsString('argv='.(realpath('/usr/bin/php') === realpath(PHP_BINARY) ? '/usr/bin/php' : PHP_BINARY).' '.$this->dir.'/scripts/vacation.php', $this->service);
        self::assertFalse(is_link($perl));
        self::assertFileDoesNotExist($perl.'.pre-pfa');
        self::assertSame('original Perl file', file_get_contents($perl));
        self::assertNull($pipe->migration(null, $this->dir));
    }

    public function test_php_migration_removes_only_the_confirmed_copy_and_is_idempotent(): void
    {
        $pipe = $this->migratingPipe();
        $old = $this->dir.'/vacation.php';
        $plan = $pipe->migration(null, $this->dir);
        self::assertFalse(is_link($old));
        $pipe->migrate($plan, null, $this->dir);
        self::assertFileDoesNotExist($old);
        self::assertFalse(is_link($old));
        self::assertFileDoesNotExist($old.'.pre-pfa');
        self::assertFileExists($this->dir.'/scripts/vacation.php');
        self::assertNull($pipe->migration(null, $this->dir));
    }

    public function test_php_migration_never_overwrites_a_backup_or_a_changed_source(): void
    {
        $pipe = $this->migratingPipe();
        $old = $this->dir.'/vacation.php';
        $entry = $this->service;
        $plan = $pipe->migration(null, $this->dir);
        file_put_contents($old.'.pre-pfa', 'previous backup');
        file_put_contents($old, 'changed script');
        try {
            $pipe->migrate($plan, null, $this->dir);
            self::fail('Unexpected migration');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('changed after confirmation', $error->getMessage());
        }
        self::assertSame($entry, $this->service);
        self::assertSame('changed script', file_get_contents($old));
        $pipe->migrate($pipe->migration(null, $this->dir), null, $this->dir);
        self::assertSame('previous backup', file_get_contents($old.'.pre-pfa'));
    }

    public function test_old_link_is_unlinked_without_deleting_the_project_launcher(): void
    {
        $pipe = $this->migratingPipe();
        $old = $this->dir.'/vacation.php';
        unlink($old);
        symlink($this->dir.'/scripts/vacation.php', $old);
        $pipe->migrate($pipe->migration(null, $this->dir), null, $this->dir);
        self::assertFalse(is_link($old));
        self::assertFileExists($this->dir.'/scripts/vacation.php');
    }

    public function test_migration_failure_restores_the_script_and_service(): void
    {
        $pipe = $this->migratingPipe(true);
        $before = $this->service;
        $old = $this->dir.'/vacation.php';
        $contents = file_get_contents($old);
        try {
            $pipe->migrate($pipe->migration(null, $this->dir), null, $this->dir);
            self::fail('Expected failure');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Test write failure', $error->getMessage());
        }
        self::assertSame($before, $this->service);
        self::assertFalse(is_link($old));
        self::assertSame($contents, file_get_contents($old));
    }

    public function test_direct_script_and_explicit_ini(): void
    {
        $ini = $this->dir.'/vacation.ini';
        touch($ini);
        chmod($ini, 0644);
        $this->service = str_replace([PHP_BINARY.' ', ' -f ${sender} -- ${recipient}'], ['', ' --config='.$ini.' -f $sender -- $recipient'], $this->service);
        self::assertStringContainsString('vacation.php', $this->pipe()->service($ini, $this->dir)['detail']);
        chmod($this->dir.'/vacation.php', 0644);
        clearstatcache();
        if (posix_geteuid() === 0 && ! is_executable('/usr/bin/setpriv')) {
            self::assertNotNull($this->pipe()->service($ini, $this->dir)['warning']);

            return;
        }
        $this->expectExceptionMessage('permission check');
        $this->pipe()->service($ini, $this->dir);
    }

    public function test_rejects_invalid_service_user_paths_and_arguments(): void
    {
        $original = $this->service;
        foreach ([
            ['', 'Define vacation unix'],
            [str_replace(' pipe ', ' smtp ', $original), 'use pipe'],
            [preg_replace('/user=\S+/', 'user=root', $original), 'non-root'],
            [str_replace('vacation.php', 'missing.php', $original), 'absolute path'],
            [str_replace(PHP_BINARY, '/missing/php', $original), 'PHP CLI'],
            [str_replace(' -- ', ' ', $original), 'End pipe'],
            [str_replace(' -f ', ' -t yes -f ', $original), 'Unsupported'],
            [str_replace(' -f ', ' --config /missing.ini -f ', $original), 'differs'],
        ] as [$entry,$expected]) {
            $this->service = $entry;
            try {
                $this->pipe()->service(null, $this->dir);
                self::fail('Invalid pipe accepted');
            } catch (RuntimeException $error) {
                self::assertStringContainsString($expected, $error->getMessage());
            }
        }
    }

    public function test_only_single_recipient_delivery_is_accepted(): void
    {
        $this->limit = '';
        $this->fallback = '1';
        self::assertSame('default_destination_recipient_limit = 1', $this->pipe()->recipientLimit());
        $this->limit = '2';
        $this->expectExceptionMessage('Set vacation_destination_recipient_limit = 1');
        $this->pipe()->recipientLimit();
    }
}
