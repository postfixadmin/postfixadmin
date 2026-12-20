<?php

declare(strict_types=1);

namespace PostfixAdmin\Tests;

use PostfixAdmin\VirtualVacation\VacationTransportMap;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__) . '/VIRTUAL_VACATION/vacation.php';

final class VacationTransportMapTest extends TestCase
{
    private string $path;

    private PDO $db;

    private const DOMAIN = 'autoreply.example.org';

    private const RELAY = "query = SELECT CONCAT('relay:[',target_domain,']') FROM p_alias_domain WHERE alias_domain='%s' AND active='1'";

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'vacation-map-');
        $this->db = new PDO('sqlite::memory:');
        $this->db->exec('CREATE TABLE p_alias_domain(alias_domain TEXT PRIMARY KEY, target_domain TEXT, active INTEGER, created TEXT, modified TEXT)');
        $this->db->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        file_put_contents($this->path, "hosts = localhost\n".self::RELAY."\n");
    }

    protected function tearDown(): void
    {
        unlink($this->path);
        if (is_file($this->path.'.db')) {
            unlink($this->path.'.db');
        }
    }

    private function sql(bool $fix, bool $fail = false, ?string $legacy = null, bool $failMigration = false, ?string $directory = null): string
    {
        $map = new VacationTransportMap(function ($command) use ($fail, $legacy, $failMigration, $directory) {
            if ($command[0] === 'postconf') {
                if (end($command) === 'config_directory') {
                    return $directory ?? $this->path.'.unused';
                }

                return ($legacy ? 'hash:'.$legacy.', ' : '').'proxy:mysql:'.$this->path;
            }
            if (($legacy && end($command) === 'hash:'.$legacy) || ($directory && end($command) === 'texthash:'.$directory.'/transport')) {
                $command[0] = '/usr/sbin/postmap';
                $process = new Process($command);
                $status = $process->run();
                if ($status === 1 && $command[1] === '-q') {
                    return $failMigration ? 'vacation:' : null;
                }
                self::assertSame(0, $status, $process->getErrorOutput());

                return trim($process->getOutput());
            }
            self::assertSame(['postmap', '-q', self::DOMAIN, 'mysql:'.$this->path], $command);
            preg_match('/^query = (.*)$/m', file_get_contents($this->path), $match);
            $result = $this->db->query(str_replace('%s', self::DOMAIN, $match[1]))->fetchColumn();

            return $fail ? null : ($result ?: null);
        });

        return $map->check(self::DOMAIN, $fix, fn () => $this->db, 'p_alias_domain', 'p_alias');
    }

    public function test_domain_migration_preserves_forwarding_and_checks_new_route_first(): void
    {
        $this->db->exec("CREATE TABLE p_alias(address TEXT, goto TEXT, modified TEXT);
            INSERT INTO p_alias VALUES('a@example.org','forward@example.org,a#example.org@old.example.org,a@example.org',NULL);
            INSERT INTO p_alias_domain VALUES('old.example.org','vacation',1,NULL,NULL),('unrelated.example.org','relay.example.org',1,NULL,NULL)");
        foreach ([[false, false], [true, true]] as [$fix, $failedLookup]) {
            try {
                $this->sql($fix, $failedLookup);
                self::fail('Expected migration to stop');
            } catch (RuntimeException $e) {
                self::assertStringContainsString($fix ? 'lookup failed' : 'Run --fix', $e->getMessage());
            }
            self::assertStringContainsString('@old.example.org', $this->db->query('SELECT goto FROM p_alias')->fetchColumn());
        }
        self::assertStringContainsString('1 mailbox aliases updated', $this->sql(true));
        self::assertSame('forward@example.org,a#example.org@'.self::DOMAIN.',a@example.org', $this->db->query('SELECT goto FROM p_alias')->fetchColumn());
        self::assertSame(2, $this->db->query('SELECT COUNT(*) FROM p_alias_domain')->fetchColumn());
        self::assertStringNotContainsString('Replaced', $this->sql(true));
    }

    public function test_sql_check_repair_and_second_run(): void
    {
        $before = file_get_contents($this->path);
        try {
            $this->sql(false);
            self::fail('Missing mapping accepted');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('missing', $error->getMessage());
        }
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM p_alias_domain')->fetchColumn());
        self::assertSame($before, file_get_contents($this->path));
        self::assertStringContainsString('created', $this->sql(true));
        $after = file_get_contents($this->path);
        self::assertStringStartsWith("hosts = localhost\n# ".self::RELAY."\nquery = SELECT CASE", $after);
        self::assertStringContainsString('vacation:', $this->sql(false));
        $this->db->exec('UPDATE p_alias_domain SET active=0');
        self::assertStringContainsString('reactivated', $this->sql(true));
        self::assertSame($after, file_get_contents($this->path));
    }

    public function test_failed_lookup_restores_query(): void
    {
        $before = file_get_contents($this->path);
        try {
            $this->sql(true, true);
            self::fail('Unexpected success');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Restored', $error->getMessage());
            self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM p_alias_domain')->fetchColumn());
        }
        self::assertSame($before, file_get_contents($this->path));
    }

    public function test_custom_query_is_preserved_and_reactivation_reversed(): void
    {
        $this->db->exec("INSERT INTO p_alias_domain VALUES ('autoreply.example.org','vacation',0,NULL,NULL)");
        $custom = "query = SELECT 'other:'";
        file_put_contents($this->path, $custom);
        try {
            $this->sql(true);
            self::fail('Unexpected success');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Custom query', $error->getMessage());
        }
        self::assertSame($custom, file_get_contents($this->path));
        self::assertSame(0, $this->db->query('SELECT active FROM p_alias_domain')->fetchColumn());
    }

    public function test_conflicting_target_is_preserved(): void
    {
        $this->db->exec("INSERT INTO p_alias_domain VALUES ('autoreply.example.org','example.org',1,NULL,NULL)");
        $this->expectExceptionMessage('different alias target');
        $this->sql(true);
    }

    public function test_static_only_is_never_accepted_or_modified(): void
    {
        $original = "autoreply.example.org vacation:\n";
        file_put_contents($this->path, $original);
        $map = new VacationTransportMap(transportMaps: 'hash:'.$this->path);
        foreach ([false, true] as $fix) {
            try {
                $map->check(self::DOMAIN, $fix, fn () => self::fail(), 'alias_domain');
                self::fail('Static-only routing accepted');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('mysql:', $error->getMessage());
            }
            self::assertSame($original, file_get_contents($this->path));
        }
    }

    public function test_mysql_migration_with_local_hash_and_rollback(): void
    {
        if (! is_executable('/usr/sbin/postmap')) {
            self::markTestSkipped('Local Postfix required');
        }
        $legacy = tempnam(sys_get_temp_dir(), 'vacation-hash-');
        $original = "example.org relay:[other]\nautoreply.example.org vacation:\n";
        $sql = file_get_contents($this->path);
        try {
            file_put_contents($legacy, $original);
            (new Process(['/usr/sbin/postmap', 'hash:'.$legacy]))->mustRun();
            try {
                $this->sql(true, legacy: $legacy, failMigration: true);
                self::fail('Stale index accepted');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('Migration verification failed', $error->getMessage());
            }
            self::assertSame($original, file_get_contents($legacy));
            self::assertSame($sql, file_get_contents($this->path));
            self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM p_alias_domain')->fetchColumn());
            $this->sql(true);
            try {
                $this->sql(false, legacy: $legacy);
                self::fail('Legacy route accepted');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('still contains', $error->getMessage());
            }
            self::assertSame($original, file_get_contents($legacy));
            self::assertStringContainsString('removed legacy', $this->sql(true, legacy: $legacy));
            self::assertStringContainsString('vacation:', $this->sql(false, legacy: $legacy));
            $this->sql(true, legacy: $legacy);
            self::assertSame("example.org relay:[other]\n", file_get_contents($legacy));
            self::assertSame('relay:[other]', trim((new Process(['/usr/sbin/postmap', '-q', 'example.org', 'hash:'.$legacy]))->mustRun()->getOutput()));
        } finally {
            unlink($legacy);
            if (is_file($legacy.'.db')) {
                unlink($legacy.'.db');
            }
        }
    }

    public function test_migrates_unlisted_transport_file_to_mysql(): void
    {
        if (! is_executable('/usr/sbin/postmap')) {
            self::markTestSkipped('Local Postfix required');
        }
        $directory = $this->path.'.postfix';
        mkdir($directory, 0700);
        $file = $directory.'/transport';
        try {
            file_put_contents($file, "# keep\n".self::DOMAIN." vacation:\nexample.org smtp:\n");
            self::assertStringContainsString('removed legacy', $this->sql(true, directory: $directory));
            self::assertSame("# keep\nexample.org smtp:\n", file_get_contents($file));
            self::assertSame('vacation', $this->db->query('SELECT target_domain FROM p_alias_domain')->fetchColumn());
            self::assertStringContainsString('vacation:', $this->sql(false, directory: $directory));
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }
}
