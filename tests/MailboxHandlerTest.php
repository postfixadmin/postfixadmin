<?php

class MailboxQuotaTestHandler extends MailboxHandler
{
    public function validateQuota(string $username, int $quota): bool
    {
        $this->id = $username;
        return $this->_validate_quota('quota', $quota);
    }
}

class MailboxHandlerTest extends \PHPUnit\Framework\TestCase
{
    public function tearDown(): void
    {
        db_query('DELETE FROM mailbox');
        db_query('DELETE FROM alias');
        db_query('DELETE FROM domain_admins');
        db_query('DELETE FROM domain');

        parent::tearDown();
    }

    public function setUp(): void
    {
        global $CONF;
        parent::setUp();

        $CONF['quota'] = 'YES';
    }

    public function testBasic()
    {
        $x = new MailboxHandler();

        $list = $x->getList("");

        $this->assertTrue($list);

        $results = $x->result();

        $this->assertEmpty($results);
    }

    public function testOverviewSearchAndPaginationStayWithinManagedDomains(): void
    {
        $admin = 'overview@example.org';
        foreach (['first.example', 'second.example', 'outside.example'] as $domain) {
            self::assertSame(1, db_insert('domain', ['domain' => $domain, 'description' => 'Overview fixture', 'transport' => 'virtual', 'active' => 1]));
            if ($domain !== 'outside.example') {
                self::assertSame(1, db_insert('domain_admins', ['username' => $admin, 'domain' => $domain, 'active' => 1], ['created']));
            }
            db_insert('mailbox', [
                'username' => 'user@' . $domain,
                'password' => 'fixture',
                'name' => 'Overview search',
                'maildir' => $domain . '/user/',
                'local_part' => 'user',
                'domain' => $domain,
                'quota' => 0,
                'active' => 1,
                'totp_secret' => $domain === 'outside.example' ? 'fixture' : null,
            ]);
        }

        $handler = new MailboxHandler(0, $admin);
        $selected = $handler->getOverview('first.example', null, 0);
        self::assertSame(['user@first.example'], array_column($selected['rows'], 'username'));

        $first = $handler->getOverview('first.example', 'Overview search', 0);
        self::assertSame(['user@first.example', 'user@second.example'], array_column($first['rows'], 'username'));
        self::assertFalse($first['show_mfa']);
        self::assertSame([], $first['pages']);
        self::assertArrayNotHasKey('password', $first['rows'][0]);
        self::assertArrayNotHasKey('totp_secret', $first['rows'][0]);

        $second = $handler->getOverview('first.example', 'Overview search', 1);
        self::assertSame(['user@second.example'], array_column($second['rows'], 'username'));

        $this->expectException(InvalidArgumentException::class);
        $handler->getOverview('outside.example', null, 0);
    }

    public function testQuotaValidationDistinguishesMailboxAndDomainLimits()
    {
        Config::write('quota', 'YES');
        Config::write('domain_quota', 'YES');

        db_insert('domain', [
            'domain' => 'quota.example',
            'description' => 'Quota test',
            'aliases' => 10,
            'mailboxes' => 10,
            'maxquota' => 100,
            'quota' => 100,
            'transport' => 'virtual',
            'backupmx' => 0,
            'active' => 1,
        ]);
        db_insert('mailbox', [
            'username' => 'existing@quota.example',
            'password' => 'test',
            'name' => 'Existing mailbox',
            'maildir' => 'quota.example/existing/',
            'quota' => 100 * (int)Config::read_string('quota_multiplier'),
            'local_part' => 'existing',
            'domain' => 'quota.example',
            'active' => 1,
        ]);

        $domainQuota = new MailboxQuotaTestHandler();
        $this->assertFalse($domainQuota->validateQuota('new@quota.example', 1));
        $this->assertSame(
            'The domain does not have enough quota available for this mailbox.',
            $domainQuota->errormsg['quota']
        );

        $mailboxQuota = new MailboxQuotaTestHandler();
        $this->assertFalse($mailboxQuota->validateQuota('large@quota.example', 101));
        $this->assertSame(
            'The quota that you specified is too high!',
            $mailboxQuota->errormsg['quota']
        );
    }


    public function testAddingDataEtc()
    {

        // Fake being an admin.
        $_SESSION = [
            'sessid' => [
                'roles' => ['global-admin']
            ]
        ];
        // Add example.com
        $dh = new DomainHandler(1, 'admin', true);

        $dh->init('example.com');

        $ret = $dh->set(
            [
                'domain' => 'example.com',
                'description' => 'test domain',
                'aliases' => 11,
                'mailboxes' => 12,
                'active' => 1,
                'quota' => 99999911111,
                'maxquota' => 99999999999,
                'backupmx' => 0,
                'default_aliases' => 1
            ]
        );


        $this->assertEmpty($dh->errormsg);
        $this->assertEmpty($dh->infomsg);

        $this->assertTrue($ret);

        $ret = $dh->save();

        $this->assertTrue($ret);

        // Need to add 'admin' as a domain_admin
        db_insert('domain_admins', ['username' => 'admin', 'domain' => 'example.com', 'created' => '2020-01-01', 'active' => 1], ['created'], true);

        $dh = new DomainHandler(0, 'admin', true);
        $dh->getList('');
        $result = $dh->result();

        $this->assertEmpty($dh->infomsg);
        $this->assertEmpty($dh->errormsg);

        $this->assertNotEmpty($result);

        $this->assertEquals('example.com', $result['example.com']['domain']);
        $this->assertEquals('test domain', $result['example.com']['description']);

        $this->assertEquals(11, $result['example.com']['aliases']);
        $this->assertEquals(12, $result['example.com']['mailboxes']); // default aliases.

        $this->assertEquals(4, $result['example.com']['alias_count']); // default aliases.
        $this->assertEquals(0, $result['example.com']['mailbox_count']);
        $this->assertEquals(1, $result['example.com']['active']);

        $x = new MailboxHandler(1, 'admin', true);

        $values = [
            'localpart' => 'david.test',
            'domain' => 'example.com',
            'active' => 1,
            'password' => 'test1234',
            'password2' => 'test1234',
            'name' => 'test person',
            'quota' => 1,
            'welcome_mail' => 0,
            'email_other' => '',
            'username' => 'david.test@example.com',

        ];

        $r = $x->init('david.test@example.com');
        $this->assertTrue($r);
        $x->getList('');
        $list = $x->result();
        $this->assertEquals(0, count($list));

        $x->set($values);
        $x->save();

        $x->getList('');
        $list = $x->result();

        $this->assertEquals(1, count($list), json_encode($x->errormsg));

        $found = false;

        foreach ($list as $key => $details) {
            if ($key == 'david.test@example.com') {
                $this->assertEquals('example.com', $details['domain']);
                $this->assertEquals('david.test@example.com', $details['username']);
                $this->assertEquals('test person', $details['name']);

                $this->assertNotEmpty($details['_modified']);
                $this->assertNotEmpty($details['_created']);

                $this->assertEquals($details['_modified'], $details['_created']); // new data should have them equal.
                $found = true;
                break;
            }
        }

        $this->assertTrue($found, "check output : " . json_encode($list));

        // need to make updated != created.
        sleep(1);

        // Try and edit.

        $h = new MailboxHandler(0, 'admin', true);
        $h->init('david.test@example.com');

        $r = $h->set([
            'password' => '',
            'password2' => '',
            'name' => 'test person 1234',
            'quota' => 123456,
            'active' => 1,
            'email_other' => 'fred@example.com',
            'username' => 'david.test@example.com'
        ]);

        $this->assertEmpty($h->errormsg, json_encode($h->errormsg));
        $this->assertEmpty($h->infomsg);
        $this->assertTrue($r);
        $this->assertTrue($h->save());

        $h->getList('');
        $list = $h->result();
        $this->assertEquals(1, count($list));
        $found = false;
        foreach ($list as $key => $details) {
            if ($key == 'david.test@example.com') {
                // Found!
                $this->assertEquals('example.com', $details['domain']);
                $this->assertEquals('david.test@example.com', $details['username']);
                $this->assertEquals(123456, $details['quota']);
                $this->assertEquals('test person 1234', $details['name']);

                $this->assertNotEmpty($details['_modified']);
                $this->assertNotEmpty($details['_created']);

                $this->assertNotEquals($details['_modified'], $details['_created']);

                $found = true;
                break;
            }
        }

        $this->assertTrue($found);
    }

    /**
     * If someone has defined $CONF['mailbox_postcreation_hook'] then this shows an example of the data password in (and that it gets called)
     */
    public function testPostCreateHookScript()
    {
        $CONF = Config::getInstance()->getAll();

        $args = [];

        $CONF['mailbox_postcreation_hook'] = function () use (&$args) {
            $args = func_get_args();
            return true;
        };

        Config::getInstance()->setAll($CONF);

        // Fake being an admin.
        $_SESSION = [
            'sessid' => [
                'roles' => ['global-admin']
            ]
        ];


        // test domain
        // Add example.com
        $dh = new DomainHandler(1, 'admin', true);

        $dh->init('example.com');

        $ret = $dh->set(
            [
                'domain' => 'example.com',
                'description' => 'test domain',
                'aliases' => 11,
                'mailboxes' => 12,
                'active' => 1,
                'quota' => 99999911111,
                'maxquota' => 99999999999,
                'backupmx' => 0,
                'default_aliases' => 1
            ]
        );


        $this->assertEmpty($dh->errormsg);
        $this->assertEmpty($dh->infomsg);

        $this->assertTrue($ret);

        $ret = $dh->save();

        $this->assertTrue($ret);

        // Need to add 'admin' as a domain_admin
        db_insert('domain_admins', ['username' => 'admin', 'domain' => 'example.com', 'created' => '2020-01-01', 'active' => 1], ['created'], true);

        $x = new MailboxHandler(1, 'admin', true);

        $values = [
            'localpart' => 'david.postcreation_hook',
            'domain' => 'example.com',
            'active' => 1,
            'password' => 'topsecret12',
            'password2' => 'topsecret12',
            'name' => 'test person',
            'quota' => 1,
            'welcome_mail' => 0,
            'email_other' => '',
            'username' => 'david.hooktest@example.com',
        ];

        $r = $x->init('david.hooktest@example.com');
        $this->assertTrue($r);
        $x->getList('');
        $list = $x->result();
        $this->assertEquals(0, count($list));

        $x->set($values);
        $x->save();

        $x->getList('');
        $list = $x->result();

        $this->assertEquals(1, count($list), json_encode($x->errormsg));


        $args_0 = "david.hooktest@example.com";
        $args_1 = /* @lang JSON */
            <<<'EOF'
{
    "username": "david.hooktest@example.com",
    "local_part": "david.hooktest",
    "domain": "example.com",
    "maildir": "example.com/david.hooktest/",
    "password": "topsecret12",
    "password2": "topsecret12",
    "name": "test person",
    "quota": 1024000,
    "active": 1,
    "smtp_active": 1,
    "welcome_mail": 0,
    "phone": "",
    "email_other": "",
    "token": "",
    "created": "",
    "modified": "",
    "_can_edit": "",
    "_can_delete": ""
}
EOF;

        $this->assertNotEmpty($args[1]['token_validity']);
        $this->assertNotEmpty($args[1]['password_expiry']);
        unset($args[1]['token_validity']);
        unset($args[1]['password_expiry']);

        $this->assertEquals($args_0, $args[0]);
        $this->assertJsonStringEqualsJsonString($args_1, json_encode($args[1]));

    }

    /**
     * Search conditions on password ('pass' type) fields must be ignored by getList() / getPagebrowser().
     * Otherwise an admin could use search parameters (e.g. ?search[password]=...&searchmode[password]=LIKE)
     * as an oracle to recover password hashes one character at a time.
     */
    public function testSearchOnPasswordFieldIsIgnored()
    {
        // Fake being an admin.
        $_SESSION = [
            'sessid' => [
                'roles' => ['global-admin']
            ]
        ];

        // insert directly rather than via DomainHandler/MailboxHandler to avoid DNS checks on the domain
        db_insert('domain', [
            'domain' => 'example.com',
            'description' => 'test domain',
            'aliases' => 10,
            'mailboxes' => 10,
            'maxquota' => 100,
            'quota' => 100,
            'transport' => 'virtual',
            'backupmx' => 0,
            'active' => 1,
        ]);
        db_insert('domain_admins', ['username' => 'admin', 'domain' => 'example.com', 'created' => '2020-01-01', 'active' => 1], ['created'], true);

        $hash = '{SHA512-CRYPT}$6$somesalt$notarealhash';
        db_insert('mailbox', [
            'username' => 'pwsearch@example.com',
            'password' => $hash,
            'name' => 'test person',
            'maildir' => 'example.com/pwsearch/',
            'quota' => 0,
            'local_part' => 'pwsearch',
            'domain' => 'example.com',
            'active' => 1,
        ]);

        // exact match on a value that is definitely not the hash - if the condition were applied, nothing would be returned.
        $x = new MailboxHandler(0, 'admin', true);
        $this->assertTrue($x->getList(['password' => 'not-the-hash']));
        $this->assertEquals(['pwsearch@example.com'], array_keys($x->result()));

        // LIKE prefix search (the oracle case) - a wrong prefix must not filter anything out either.
        $wrongPrefix = 'x%';
        $x = new MailboxHandler(0, 'admin', true);
        $this->assertTrue($x->getList(['password' => $wrongPrefix], ['password' => 'LIKE']));
        $this->assertEquals(['pwsearch@example.com'], array_keys($x->result()));

        // password2 is also a 'pass' field.
        $x = new MailboxHandler(0, 'admin', true);
        $this->assertTrue($x->getList(['password2' => 'whatever']));
        $this->assertEquals(['pwsearch@example.com'], array_keys($x->result()));

        // getPagebrowser() shares the same filtering - the result must be identical to an unfiltered call.
        $x = new MailboxHandler(0, 'admin', true);
        $withPassword = $x->getPagebrowser(['password' => $wrongPrefix], ['password' => 'LIKE']);
        $y = new MailboxHandler(0, 'admin', true);
        $this->assertEquals($y->getPagebrowser([], []), $withPassword);

        // non-password fields must still be filterable.
        $x = new MailboxHandler(0, 'admin', true);
        $this->assertTrue($x->getList(['name' => 'nobody by this name']));
        $this->assertEmpty($x->result());
    }
}

/* vim: set expandtab softtabstop=4 tabstop=4 shiftwidth=4: */
