# Vacation setup and migration example

See the [Vacation reference](VACATION.md) for all command options and configuration settings.

This example upgrades one server with a PHP pipe at `/opt/postfixadmin/vacation.php`
and a static Vacation route. A fresh installation can skip the old file and the
static entry. Use your own domain and controlled test mailboxes for live mail.
The addresses below are examples.

| Setting | Example |
| --- | --- |
| PostfixAdmin installation | `/var/www/html/postfixadmin` |
| Postfix pipe user | `vmail` |
| Mailbox | `user@example.org` |
| External sender | `sender@example.net` |
| Internal Vacation domain | `autoreply.example.org` |
| MySQL transport map | `/etc/postfix/sql/mysql_transport_maps.cf` |

## A. Locate the application and check prerequisites

Run the following on the Postfix host. Use the same PHP CLI version as the pipe.
The application, Composer dependencies, Postfix and the mail database must
already be installed. Keep a copy of the current Postfix configuration, the
external script and any existing alias row before applying changes.

```bash
cd /var/www/html/postfixadmin
php scripts/vacation.php --check-dependencies
postconf -m | grep -x mysql
postconf -xh transport_maps
postconf -M vacation/unix
id vmail
```

Expect `mysql` in the map types. The last Postfix command may report an
unmatched request on a new installation. Select an existing unprivileged
account that can read the application, its configuration and the Vacation INI.

## B. Configure the internal address

In `config.local.php`, set the following values once.

```php
$CONF['vacation'] = 'YES';
$CONF['vacation_domain'] = 'autoreply.example.org';
```

Keep this domain reserved for internal routing. When the mailbox owner enables
Vacation, PFA adds `user#example.org@autoreply.example.org` to the mailbox alias
alongside the normal delivery destination. The transport uses the same domain
to recover `user@example.org`.

For optional SMTP overrides, keep your current INI or run `php scripts/vacation.php --init-config`.
A minimal example for
`/etc/postfixadmin/vacation.ini` follows.

```ini
[postfixadmin]
root = "/var/www/html/postfixadmin"

[smtp]
server = "localhost"
port = 25
helo = "mail.example.org"
```

Verify the selected path and grant the Postfix pipe account read access.
The web form and expiration job do not read the INI. If `--check` reports an obsolete `[reply_intervals]` section, run `--fix` after upgrading all clients. The repair removes that section and preserves the other INI settings.
Only transport and diagnostic commands need access to the selected INI.

```bash
php scripts/vacation.php --show-config-path
```

## C. Identify the existing relay map

This example uses a MySQL relay map backed by `alias_domain`. If the lookup
returns `relay:[vacation]` instead of `vacation:`, run `--fix` in step D.
It updates the relay query automatically. No manual SQL edit is needed.

The example starts with these `main.cf` settings.
Preserve any other required routes. On a new host without a static map, omit
the `hash:` entry. The repair changes only the Vacation recipient limit in `main.cf`.

```ini
transport_maps = hash:/etc/postfix/transport, proxy:mysql:/etc/postfix/sql/mysql_transport_maps.cf
vacation_destination_recipient_limit = 50
```

The old `/etc/postfix/transport` contains `autoreply.example.org vacation:`.
Its existing `master.cf` service calls the external copy.

```text
vacation  unix  -       n       n       -       -       pipe flags=Rq
        user=vmail argv=/usr/bin/php /opt/postfixadmin/vacation.php -f ${sender} -- ${recipient}
```

## D. Check, approve and verify the migration

First run the read-only diagnostic. A missing MySQL row, an incorrect
Vacation lookup or a remaining static entry can appear before migration. Resolve unrelated failures before continuing.

```bash
php scripts/vacation.php --check
```

With administrative permissions, run the repair from the trusted project directory.

```bash
sudo php scripts/vacation.php --fix --pipe-user vmail
```

For an existing service the current account is retained. For a missing service
`--pipe-user` selects the new account. Review the proposed command and paths.
Confirm the migration, then review any ACL prompts for the account named
in `master.cf`. The tool verifies access before switching the service and
sets `vacation_destination_recipient_limit = 1` without changing the global limit.

```text
Delete /opt/postfixadmin/vacation.php after verifying master.cf. No backup or link will be created. Reload Postfix immediately after migration.
Apply transport repairs and migrate this service? [y/N] yes
```

The repair creates or reactivates one row for the whole installation.
Verify it from a SQL client connected to the PFA database.

```sql
SELECT alias_domain, target_domain, active FROM alias_domain WHERE alias_domain='autoreply.example.org';
```

Expect the row `autoreply.example.org | vacation | 1`. In the relay example
the previous query becomes a comment and the active query becomes the following.

```ini
query = SELECT CASE WHEN target_domain='vacation' THEN 'vacation:' ELSE CONCAT('relay:[',target_domain,']') END FROM alias_domain WHERE alias_domain='%s' AND active='1'
```

After the MySQL lookup succeeds, the matching static entry is removed and the
index rebuilt. The service now calls the project script directly. Verify the
result before reloading Postfix.

```bash
postmap -q autoreply.example.org mysql:/etc/postfix/sql/mysql_transport_maps.cf
postmap -q autoreply.example.org hash:/etc/postfix/transport
postconf -M vacation/unix
postconf -xh vacation_destination_recipient_limit
test ! -e /opt/postfixadmin/vacation.php && test ! -L /opt/postfixadmin/vacation.php
php scripts/vacation.php --check
```

Expect `vacation:` from MySQL. The old hash lookup should print nothing and
exit with status 1 for a missing key. Skip it when there is no hash map.
Verify that an unrelated destination still resolves as before. The recipient
limit should be `1`, and the service should point to
`/var/www/html/postfixadmin/scripts/vacation.php`. Review any warnings even
when the final status is `OK`. If a check fails, see the
[upgrade and rollback instructions](VACATION.md#14-upgrade-an-existing-installation).

```bash
postfix check && postfix reload
```

## E. Test the message path

In PFA, enable Vacation for `user@example.org`. Choose an active date range,
set the subject to `Away`, the body to `Back soon` and select **Custom**.
Enter **12** and choose **Hours**. Save and reopen the mailbox to verify the
interval. PFA stores 43200 seconds for this mailbox. First inspect a message without sending or recording a reply.

```bash
printf 'From: sender@example.net\r\nTo: user@example.org\r\nSubject: Hello\r\nMessage-ID: <sample@example.net>\r\n\r\nHello\r\n' | php scripts/vacation.php --config /etc/postfixadmin/vacation.ini --inspect-message - -f sender@example.net -- 'user#example.org@autoreply.example.org'
```

A successful inspection includes these lines.

```text
Message inspection: ELIGIBLE - message is eligible for Vacation processing
Envelope sender: sender@example.net
Vacation recipient: user@example.org
```

Inspection verifies the headers and address conversion. For a live test, send
a normal message from a controlled external mailbox to the **ordinary mailbox**.
Confirm normal delivery and one automatic reply. Send a second message from
the same sender during the interval and confirm no second automatic reply.
The following read-only query shows the notification timestamp.

```sql
SELECT on_vacation, notified, notified_at FROM vacation_notification WHERE on_vacation='user@example.org' AND notified='sender@example.net';
```

Use the real test addresses in this query. `--test` sends a separate SMTP
message. The legacy `-t yes` preview can update notification state and suppress
the next reply, so avoid it before testing delivery.

## F. Schedule expiration once

Count expired records first. This command uses the application's database.

```bash
php scripts/vacation.php --expire --dry-run
```

For example, in the application account's crontab, replace the old expiration
job with this single entry. Use an account with access to the PostfixAdmin configuration and database.

```cron
*/15 * * * * /usr/bin/php /var/www/html/postfixadmin/scripts/vacation.php --expire
```

After the test period ends, confirm the mailbox no longer has the internal
Vacation target in `alias.goto`. Its normal delivery and forwarding addresses
should remain. The global `alias_domain` route stays active for other mailboxes.
