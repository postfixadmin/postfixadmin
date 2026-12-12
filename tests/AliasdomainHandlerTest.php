<?php

class AliasdomainHandlerTest extends \PHPUnit\Framework\TestCase
{
    public function testBasic()
    {
        $x = new AliasdomainHandler();

        $list = $x->getList("");

        $this->assertTrue($list);

        $results = $x->result();

        $this->assertEmpty($results);
    }
    public function testNewSourceCommitsWithLinkAndRunsHookAfterCommit(): void
    {
        $this->checkNewSource(false);
    }

    public function testDuplicateLinkRollsBackNewSourceWithoutRunningHook(): void
    {
        $this->checkNewSource(true);
    }

    private function checkNewSource(bool $duplicateLink): void
    {
        $session = $_SESSION ?? [];
        $_SESSION['sessid']['roles'] = ['global-admin'];
        $dnsCheck = Config::read('emailcheck_resolve_domain');
        $postCreate = Config::read('domain_postcreation_script');
        $source = 'alias-source-' . uniqid() . '.example';
        $target = 'alias-target-' . uniqid() . '.example';
        $marker = tempnam(sys_get_temp_dir(), 'pfa-domain-hook');
        self::assertNotFalse($marker);
        Config::write('emailcheck_resolve_domain', 'NO');
        Config::write('domain_postcreation_script', 'echo > ' . escapeshellarg($marker));

        try {
            db_insert('domain', ['domain' => $target, 'description' => '', 'transport' => '', 'active' => true, 'backupmx' => false], ['created', 'modified'], true);

            $handler = new AliasdomainHandler(1);
            self::assertTrue($handler->enableNewSource());
            self::assertTrue($handler->init(strtoupper($source)), implode(', ', $handler->errormsg));
            self::assertTrue($handler->set([
                'target_domain' => $target,
                'description' => 'Example alias',
                'active' => 0,
            ]), implode(', ', $handler->errormsg));

            if ($duplicateLink) {
                // Simulate another writer winning the unique key after validation.
                db_insert('alias_domain', ['alias_domain' => $source, 'target_domain' => $target, 'description' => ''], ['created', 'modified'], true);
            }

            self::assertSame(!$duplicateLink, $handler->save());
            $domain = db_query_one('SELECT * FROM ' . table_by_key('domain') . ' WHERE domain = :domain', ['domain' => $source]);
            $link = db_query_one('SELECT * FROM ' . table_by_key('alias_domain') . ' WHERE alias_domain = :domain', ['domain' => $source]);

            if ($duplicateLink) {
                self::assertNull($domain);
                self::assertSame('', file_get_contents($marker));
                self::assertSame('', $link['description']);
            } else {
                self::assertSame($source, $domain['domain']);
                self::assertSame((int)Config::read('mailboxes'), (int)$domain['mailboxes']);
                self::assertSame($target, $link['target_domain']);
                self::assertSame('Example alias', $link['description']);
                self::assertFalse((bool)$link['active']);
                self::assertSame([], db_query_all('SELECT address FROM ' . table_by_key('alias') . ' WHERE domain = :domain', ['domain' => $source]));
                self::assertSame($source . PHP_EOL, file_get_contents($marker));
            }
            self::assertFalse(db_connect()->inTransaction());
        } finally {
            db_delete('alias_domain', 'alias_domain', $source);
            db_delete('log', 'domain', $source);
            db_delete('domain', 'domain', $source);
            db_delete('domain', 'domain', $target);
            unlink($marker);
            Config::write('emailcheck_resolve_domain', $dnsCheck);
            Config::write('domain_postcreation_script', $postCreate);
            $_SESSION = $session;
        }
    }

    public function testDelegatedAdminCanUseExistingSourcesOnly(): void
    {
        $session = $_SESSION ?? [];
        $_SESSION['sessid']['roles'] = ['admin'];
        $admin = 'alias-admin@example.org';
        $source = 'alias-source-' . uniqid() . '.example';
        $target = 'alias-target-' . uniqid() . '.example';
        $unassigned = 'alias-unassigned-' . uniqid() . '.example';

        try {
            foreach ([$source, $target, $unassigned] as $domain) {
                db_insert('domain', ['domain' => $domain, 'description' => '', 'transport' => '', 'active' => true, 'backupmx' => false], ['created', 'modified'], true);
            }
            foreach ([$source, $target] as $domain) {
                db_insert('domain_admins', ['username' => $admin, 'domain' => $domain, 'active' => true], ['created'], true);
            }

            foreach (['new.example', $unassigned] as $invalid) {
                $handler = new AliasdomainHandler(1, $admin, true);
                self::assertFalse($handler->enableNewSource());
                self::assertTrue($handler->init($invalid));
                self::assertFalse($handler->set(['target_domain' => $target]));
            }

            $handler = new AliasdomainHandler(1, $admin, true);
            self::assertTrue($handler->init($source));
            self::assertFalse($handler->set(['target_domain' => $unassigned]));

            $handler = new AliasdomainHandler(1, $admin, true);
            self::assertTrue($handler->init($source));
            self::assertTrue($handler->set(['target_domain' => $target]));
            self::assertTrue($handler->save());
        } finally {
            db_delete('alias_domain', 'alias_domain', $source);
            db_delete('log', 'domain', $source);
            db_delete('domain_admins', 'username', $admin);
            foreach ([$source, $target, $unassigned] as $domain) {
                db_delete('domain', 'domain', $domain);
            }
            $_SESSION = $session;
        }
    }
}
