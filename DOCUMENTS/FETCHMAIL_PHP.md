# PHP Fetchmail runner

The PHP runner is an alternative to the [original Perl runner](FETCHMAIL.md).

PostfixAdmin stores remote mail accounts in the fetchmail table. A scheduled CLI
process reads due rules and invokes the system Fetchmail executable. Install PHP
CLI 8.2 or later, Fetchmail and the PDO driver for MySQL, PostgreSQL or SQLite.
Use an unprivileged service account with a private writable runtime directory.

Run `php scripts/fetchmail.php --check-dependencies` to check the Fetchmail
binary, PHP functions and PDO drivers before creating the INI. The default
binary is `/usr/bin/fetchmail`. With an existing configuration, the command checks
the configured binary and PDO driver, the runtime directory and a read-only
database query. Use `--config PATH` for a different INI. The check returns a
nonzero status until the configuration and dependencies are ready.

## Create or import the configuration

Run `php scripts/fetchmail.php --init-config` to create
`/etc/postfixadmin/fetchmail.ini`. Use `--config PATH` to select a different
destination. The command creates a private file and refuses to overwrite an
existing file.

When run from a PostfixAdmin checkout, initialization detects its configuration
and records its path in `postfixadmin_root`, as with Vacation. Use
`--postfixadmin-root PATH` or the `POSTFIXADMIN_ROOT` environment variable to
choose a different installation. On each run, the worker reads the database
settings and table mapping from that installation. The service account must
be able to read its PostfixAdmin configuration. Explicit database settings in
the INI, including imported Perl settings, override the corresponding values
from PostfixAdmin.

The initializer reads `/etc/mail/postfixadmin/fetchmail.conf` first and then
`/etc/fetchmail-all/config`. Use `--legacy-config PATH` to replace the second
source, or `--no-import` to start from defaults. The importer accepts supported
settings assigned as quoted string literals. It reports line numbers when a
source contains unsupported Perl, such as variables, expressions or executable
statements. In that case initialize with `--no-import` and transfer the effective
settings manually. Keep the config readable by the service account and restrict
access to its database credentials.

For a standalone configuration or a dedicated database account, review `db_type` (`Pg`, `mysql` or `SQLite`), `db_host`, `db_name`,
`db_username`, `db_password` and the optional `db_port`. For SQLite, use an
absolute path to the existing database in `db_name`. Set `db_table` if the
installation uses a different physical table name. The server database account
needs SELECT and UPDATE on that table. Review `run_dir`, `fetchmail_binary` and
`dovecot_deliver` for local paths.

Run `php scripts/fetchmail.php --check-config --config PATH` as the service
account. It checks configuration, the Fetchmail executable, the PDO connection
and the rule-selection query without polling a mailbox or updating a rule.

## Create a rule

In **Fetch Email**, choose the local destination mailbox and enter the remote
server and user. Enter the password exactly as supplied by the provider.
Preserve any quote or other special character that is part of the password.

- Choose IMAP or POP3. With **SSL** selected, the usual ports are 993 for
  IMAP and 995 for POP3. Leave **Port** at `0` to use the default, or enter a
  custom port beside the protocol and SSL options.
- With IMAP, leave **Folder** blank for the inbox or enter the exact remote
  folder name. Leave it blank for POP3.
- By default, Fetchmail selects new messages. In IMAP, messages already
  marked as read are skipped. Turn on **Fetch all** if the rule should also
  retrieve messages already marked as read.
- **Keep** controls whether successfully retrieved messages remain on the
  remote server. Enable it for an initial test if you want to preserve the
  originals. It does not change which messages the rule selects.

The existing MTA and Dovecot delivery modes are available. The custom MDA and
extra options fields contain raw Fetchmail configuration. Enable their editing
only for trusted users.

## Authorize destinations for the PHP runner

Set `$CONF['fetchmail_allowed_endpoints']` in `config.local.php` to a
comma-separated list of approved DNS names and explicit ports, such as
`imap.example.org:993,pop.example.org:995`. Use `allowed_endpoints` in the
runner INI for a standalone installation. If the INI overrides the shared
setting, configure both lists consistently. Set the source port explicitly on
each rule. An empty list blocks validation and polling.

Enforce the permitted destination IP addresses and ports with outbound
network rules for both the PHP web service and the polling process. The
allowlist checks names and ports, and Fetchmail resolves the names at
connection time. The PHP runner rejects raw options and arbitrary MDA
commands. It supports the built-in `dovecot` delivery mode using the
administrator-configured `dovecot_deliver` executable. These restrictions
apply to the PHP runner. The parallel Perl runner has its own behavior.

## Validate a connection from the administration list

After applying the database revision that adds `fetchmail.validation_state`,
enable the built-in connection check in the installation's `config.local.php`:

~~~php
$CONF['fetchmail_validation_enabled'] = 'YES';
~~~

In **Actions**, choose **Validate connection** for a saved rule. The check
tests the IMAP or POP3 connection and authentication without downloading
messages or changing **Last attempt**. A successful check sets the rule to
**Active**. The status button then lets an editor pause or re-enable it.

New rules and rules with changed connection settings need validation. If
authentication is rejected during a scheduled poll, the rule is deactivated
and needs another successful check. The PHP runner skips unvalidated rules
when connection validation is enabled. For a standalone INI that does not read the
PostfixAdmin configuration, set `require_validation = "YES"` as well.

**View details** shows the validation diagnostic and the Fetchmail exit code
when available. If the provider requires an app password, enter that
credential in **Password**. If it requires OAuth or browser authorization,
the current runner cannot complete that flow. The built-in check is for
standard IMAP/POP3 password connections. Rules with custom raw Fetchmail
options are outside the built-in check.

## CLI and web validation

Run `scripts/fetchmail.php` from the PostfixAdmin installation. The CLI entry
point loads `model/Fetchmail/Runner.php` relative to its own location and
returns the runner's exit status. Web validation loads the same implementation
without starting a poll. The cron working directory does not matter.

If you previously copied the PHP script elsewhere, update cron to call the
installed entry point. Keep the existing INI and pass its path with
`--config` if necessary. Verify with `--check-config` as the cron account
before switching. Avoid scheduling both copies.

## Runtime directory

New configurations default to `/var/lib/postfixadmin/fetchmail`. Use
`--init-config --run-dir /absolute/path` to override the default or an imported
path. Initialization, configuration checks and polling create a missing run
directory with mode 0700 under the invoking account. Existing permissions
and configured paths are preserved. Use persistent storage for retrieval history.

Use the account that runs the cron job. A user named `fetchmail` is optional.
You can use a dedicated unprivileged account or the Apache account, typically
`apache` on RHEL and Fedora or `www-data` on Debian and Ubuntu. Web validation
alone does not require access to the runner's INI.

For an existing INI, run the following as root from the PostfixAdmin directory.
Set `runner` to the actual cron user and match `ini` and `run_dir` to your
configuration. If the parent directory requires elevated privileges, create
the missing runtime directory first. Grant read access only if needed, as
the INI may contain credentials.

~~~sh
runner=apache
ini=/etc/postfixadmin/fetchmail.ini
run_dir=/var/lib/postfixadmin/fetchmail
test -d "$run_dir" || install -d -m 0700 -o "$runner" -g "$(id -gn "$runner")" "$run_dir"
runuser -u "$runner" -- test -r "$ini" || setfacl -m "u:$runner:r--" "$ini"
runuser -u "$runner" -- test -r "$ini" && runuser -u "$runner" -- test -w "$run_dir" && echo OK
runuser -u "$runner" -- php scripts/fetchmail.php --config "$ini" --check-config
runuser -u "$runner" -- php scripts/fetchmail.php --config "$ini" --check-dependencies
~~~

## Schedule the runner

Use an unprivileged account that can read the PHP file and the INI, read the
PostfixAdmin configuration when inherited, query and update the Fetchmail
table, and write in `run_dir`. When invoked through PHP, the script only
needs to be readable by that account.

Choose one scheduling method. The cron schedule controls when the runner
wakes up. The rule's **Poll interval** controls when that rule is due, so a
rule is processed on the next scheduled run after its interval has elapsed.

### User crontab

Run `crontab -e` as the user that will run Fetchmail. This example checks
for due rules every five minutes:

~~~cron
*/5 * * * * /usr/bin/php /var/www/postfixadmin/scripts/fetchmail.php
~~~

### System cron file

For a centrally managed schedule, create `/etc/cron.d/postfixadmin-fetchmail`
owned by root with mode `0644`. The extra field after the schedule names
the cron user. Replace `apache` with the account selected above. This example checks every
fifteen minutes:

~~~cron
*/15 * * * * apache /usr/bin/php /var/www/postfixadmin/scripts/fetchmail.php
~~~

In both examples, use the actual paths to your PHP CLI and `fetchmail.php`.
The runner uses a lock to prevent overlapping PHP runs.

Stop the Perl job and let its current run finish before scheduling PHP against the same rules. The Perl runner does not enforce connection validation.

## Check polling and delivery

The worker records its polling time as **Last attempt**. That time shows
the rule was processed. Delivery is confirmed separately by the local mail
server or the destination mailbox.

On hosts with systemd, view recent runner and Fetchmail messages together:

~~~sh
journalctl -t fetchmail-all -t fetchmail -n 50 --no-pager
~~~

On hosts using a mail log, check the equivalent entries in `/var/log/mail.log`
or `/var/log/maillog`. Inspect local Postfix or Dovecot delivery logs to
confirm that the destination mailbox received the message. The runner's
syslog tag is `fetchmail-all` and the Fetchmail binary uses `fetchmail`.

For example, `3 messages (3 seen)` followed by exit code `1` means all
three messages were already read and no eligible messages were retrieved.
That is expected with **Fetch all** disabled. For a delivery test, send a new
message to the remote inbox and leave it unread. Exit code `3` means the
remote server rejected authentication. See the
[Fetchmail exit codes](https://www.fetchmail.info/fetchmail-man.html#EXIT-CODES)
for the other statuses.
