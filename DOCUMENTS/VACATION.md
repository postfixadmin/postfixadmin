# Vacation transport and expiration

Start with the [complete setup and migration example](VACATION-EXAMPLE.md).
It follows one mailbox from PFA configuration through Postfix routing,
automatic replies, duplicate suppression and scheduled expiration.

| Task | Command from the application root | Effects |
| --- | --- | --- |
| Show selected INI | [`php scripts/vacation.php --show-config-path`](#6-general-configuration-reference) | Read only |
| Check prerequisites | [`php scripts/vacation.php --check-dependencies`](#4-check-dependencies) | Read only |
| Diagnose the local installation | [`php scripts/vacation.php --check`](#9-run-the-complete-check) | Checks the database and delivery path without sending mail |
| Repair routing | [`php scripts/vacation.php --fix`](#14-upgrade-an-existing-installation) | May write to MySQL, Postfix maps, main.cf, ACLs, master.cf and a legacy PHP path |
| Generate the Vacation INI | [`php scripts/vacation.php --init-config`](#5-create-the-vacation-ini) | Writes the selected file |
| Test SMTP | [`php scripts/vacation.php --test`](#10-send-a-simple-smtp-test) | Sends a real test message |
| Inspect headers | [`--inspect-message` with envelope arguments](#11-inspect-an-incoming-message-without-sending-a-reply) | No delivery or notification writes |
| Preview expiration | `php scripts/vacation.php --expire --dry-run` | Counts expired records |
| Process expiration | `php scripts/vacation.php --expire` | Deactivates expired replies |

See [credits](VACATION-CREDITS.txt) and [sample messages](../tests/Fixtures/Vacation/).

## 1. Install the transport

The original `VIRTUAL_VACATION/vacation.php` and `scripts/examples/vacation-cron.php`
paths remain available in the source tree. Perl installations can keep using
`VIRTUAL_VACATION/vacation.pl`. A confirmed switch updates the Postfix command
and keeps these files intact. Install the matching `model/Vacation/` services
before upgrading an external PHP launcher.

Automatic SQL map repair applies only to MySQL alias_domain maps. Check
PostgreSQL, SQLite, custom maps and domain.transport routes manually.

Use [scripts/vacation.php](../scripts/vacation.php) for message delivery,
diagnostics and expiration. Run these commands from the project root.

- `./scripts/vacation.php --check` checks the transport without making changes.
- `./scripts/vacation.php --expire --dry-run` counts expired replies.
- `./scripts/vacation.php --expire` disables expired replies through
  `VacationHandler`. Schedule only one expiration job.
  For a copied launcher, set `POSTFIXADMIN_ROOT` to the PostfixAdmin directory
  in cron. Expiration no longer discovers the project from the INI.

You can link or copy this same executable to `/opt/postfixadmin/vacation.php`.
An external copy needs access to the matching PostfixAdmin installation. Use
`POSTFIXADMIN_ROOT` or the `[postfixadmin]` root in vacation.ini to locate it.
Keep the application and any external copies at the same revision. A symlink
automatically follows updates to the executable.

The Postfix pipe account needs permission to run PHP and read the transport,
its shared classes, and the application configuration. Use restrictive file
permissions. This script runs as a separate Postfix pipe process.

## 2. Requirements

- PHP CLI 8.2 or later with the extensions required by PostfixAdmin
- PDO and the driver used by PostfixAdmin: `pdo_mysql`, `pdo_pgsql`, or
  `pdo_sqlite`
- `mbstring`
- `mailparse`
- `openssl` only when SMTP TLS/SSL is enabled
- `proc_open` for local Postfix map checks and when the optional `sendmail` transport is selected
- An existing PostfixAdmin installation and database
- For routing checks and repair, PHP POSIX, local `postconf` and `postmap`, and
  a Postfix MySQL driver. Verify `postconf -m` lists `mysql`. On Ubuntu the
  driver package is `postfix-mysql`. PHP's PDO driver is a separate dependency.
- An SMTP service, normally Postfix on `localhost:25`, or an absolute
  `sendmail`-compatible executable path

`mailparse` is a PECL extension and is not bundled with PHP. It requires
`mbstring` to be loaded first. Typical package names include:

```bash
# RHEL, Rocky Linux, or AlmaLinux, depending on the selected repository
dnf install php-pecl-mailparse

# Debian or Ubuntu
apt install php-mailparse
```

Package names can vary with versioned PHP streams. Verify the PHP CLI used by
Postfix rather than only the web server runtime:

```bash
php --ini
php -m | grep -E 'PDO|pdo_mysql|pdo_pgsql|pdo_sqlite|mbstring|mailparse'
php --ri mailparse
```

The message inspection action uses `mailparse` to process the incoming stream
and evaluates filtering rules before a reply can be sent.

## 3. Locate PostfixAdmin

Pass /path/to/postfixadmin as the PostfixAdmin root. The transport uses
config.inc.php and config.local.php from that checkout.

The CLI uses `--postfixadmin-root`, the INI root, then `POSTFIXADMIN_ROOT`.
The launcher then uses its project directory. An external copy searches the current
directory, its parent directories, the script directory and its parents, and
common installation locations.

When exactly one installation is found, it is selected automatically. When
none is found, the command fails and requests `--postfixadmin-root`. When more
than one is found, interactive setup asks the administrator to select one;
non-interactive checks require an explicit path.

PHP loads PostfixAdmin's normal `config.inc.php` and `config.local.php` flow.
It does not parse PHP assignments as text, and it never displays the database
password.

## 4. Check dependencies

Run:

```bash
php /path/to/postfixadmin/scripts/vacation.php --check-dependencies --postfixadmin-root /path/to/postfixadmin
```

This checks:

- PHP version
- `mbstring` and `mailparse`
- PDO
- The PDO driver selected by PostfixAdmin

It does not connect to the database, inspect tables, contact SMTP, or send a
message.

If PostfixAdmin cannot be found, the database driver cannot be selected and is
reported as `NOT TESTED`:

```text
Configuration:
  PostfixAdmin config          FAILED - No PostfixAdmin installation with config.local.php was found

Dependencies:
  Database driver              NOT TESTED - database type is unavailable because PostfixAdmin configuration was not loaded

Result: FAILED
```

Status meanings:

- `OK`: the individual check succeeded.
- `MISSING`: a required file or extension was not found.
- `NOT TESTED`: a prerequisite failed.
- `WARNING`: the item works but needs administrative attention.
- `FAILED`: the item was tested and failed.

## 5. Create the Vacation INI

Run:

```bash
php /path/to/postfixadmin/scripts/vacation.php --init-config --postfixadmin-root /path/to/postfixadmin
```

The command performs these steps.

1. Loads effective PostfixAdmin configuration.
2. Shows the selected database while hiding its password.
3. Prompts for SMTP server, port, and HELO. Enter accepts each proposed value.
4. Creates `/etc/postfixadmin/vacation.ini` with mode `0640`.
5. Leaves owner and group selection to the administrator.

The following excerpt shows the main settings.

```ini
[postfixadmin]
root = "/path/to/postfixadmin"

[smtp]
server = "localhost"
port = 25
helo = "mail.example.org"

[logging]
syslog = true
level = info
```

Database settings, table names, prefixes, mappings, and `vacation_domain` are
inherited from PostfixAdmin and are not duplicated by default.

The PHP configuration is deliberately separate from the Perl file:

```text
/etc/postfixadmin/vacation.conf       existing Perl configuration
/etc/postfixadmin/vacation.ini        PHP configuration
```

Creating `vacation.ini` never modifies `vacation.conf`.

## 6. General configuration reference

The following example shows the main sections. `[database]` and
`[vacation]` are optional overrides and should normally be omitted so that
PostfixAdmin remains the source of truth.

```ini
[postfixadmin]
root = "/path/to/postfixadmin"

[smtp]
server = "localhost"
port = 25
helo = "mail.example.org"
security = "none"
timeout = 120
local_address = ""
username = ""
password = ""
# Leave empty to use SMTP; otherwise use an absolute executable path.
sendmail = ""

# Optional dedicated database account. Normally omit this section.
[database]
type = "mysqli"
host = "127.0.0.1"
port = 3306
socket = ""
name = "postfix"
user = "postfix_vacation"
password = "change-me"

# Optional override. Normally inherit this from PostfixAdmin.
[vacation]
domain = "autoreply.example.org"

# Optional message-policy overrides. Normally inherit recipient_delimiter
# from PostfixAdmin and use the built-in no-reply protection.
[message]
recipient_delimiter = "+"
no_vacation_pattern = ""
custom_noreply_pattern = false
noreply_pattern = "bounce|do-not-reply|facebook|linkedin|list-|myspace|twitter"
default_noreply_pattern = "^(noreply|no-reply|do_not_reply|no_reply|postmaster|mailer-daemon|listserv|majordomo|owner-|request-|bounces-)|(-(owner|request|bounces)@)"

[reply]
friendly_from = ""
account_name = false
replace_from = "<%From_Date>"
replace_until = "<%Until_Date>"
date_format = "Y-m-d"

[logging]
syslog = true
level = info
file_enabled = false
file = "/var/log/vacation.log"
```

### Reply interval choices

Each mailbox has one reply interval. In the mailbox or administrator form,
choose **Reply once**, **Reply once a day**, **Reply once a week** or
**Custom**. With Custom, enter a positive whole number of hours or days.
For example, 12 hours saves 43200 seconds and 3 days saves 259200 seconds
in `vacation.interval_time`. A day is 24 elapsed hours. The limit is 596523
hours or 24855 days. The transport uses the saved value for each sender.
A zero interval means one reply for the vacation period.

Opening a mailbox preserves existing values, including intervals set by
XML-RPC that are shorter than an hour. Saving 24 hours or 7 days selects
the equivalent preset the next time the form opens.

The web form and `--expire` do not read `vacation.ini`. The Postfix pipe
account needs read access when a file is configured. Keep `vacation_config` for CLI path discovery
if needed. If `--check` reports an obsolete `[reply_intervals]` section, run `--fix` after upgrading all clients. The repair removes that section and preserves the other INI settings. PostfixAdmin still honors local `vacation_choice_of_reply` presets. Review the Postfix repairs before running `--fix`.

### Defaults and behavior

- `smtp.server`: `localhost`
- `smtp.port`: `25`
- `smtp.helo`: detected machine FQDN when empty. Only interactive testing can prompt for a missing HELO
- `smtp.security`: `none`, `ssl`, `starttls`, or `maybestarttls`. The default
  is `none`.
- `smtp.timeout`: connection and response timeout in seconds. Default `120`
- `smtp.local_address`: optional local source address
- `smtp.username` and `smtp.password`: optional SMTP authentication. The PHP
  client supports the server-advertised `PLAIN` and `LOGIN` mechanisms.
  `VACATION_SMTP_PASSWORD` can supply the password to the process without
  storing it in the file and takes precedence over `smtp.password`.
- `smtp.sendmail`: absolute executable path used instead of SMTP when set.
- `message.recipient_delimiter`: optional override for the value inherited
  from PostfixAdmin.
- `message.no_vacation_pattern`: optional regular-expression fragment for To
  addresses that must never trigger a Vacation reply.
- `message.custom_noreply_pattern` and `message.noreply_pattern`: enable and
  define an additional sender exclusion pattern.
- `message.default_noreply_pattern`: optional override for the built-in
  protection against bounce, daemon, list, owner, and request addresses. Omit
  it to retain the built-in expression. An explicitly empty value disables
  that protection and is not recommended.
- `reply.friendly_from`: optional display name used in the From header.
- `reply.account_name`: use the mailbox `name` value instead of
  `reply.friendly_from` when the database value is not empty.
- `reply.replace_from` and `reply.replace_until`: placeholders replaced in the
  body with the Vacation start and end dates.
- `reply.date_format`: PHP date format for those replacements. Default `Y-m-d`.
- `logging.syslog`: send transport events to syslog. Default `true`.
- `logging.level`: `error`, `info`, or `debug`. Default `info`.
- `logging.file_enabled` and `logging.file`: optional append-only file logging.

Without `--config`, the script searches in this order:

1. `/etc/mail/postfixadmin/vacation.ini`
2. `/etc/postfixadmin/vacation.ini`
3. `vacation.ini` in the current working directory
4. The file named by PostfixAdmin's vacation_config when the installation can be located independently

The INI is optional for local SMTP. Use `--init-config` to override defaults. The INI inherits the PostfixAdmin database configuration,
table mappings and vacation_domain. Local SMTP defaults to localhost:25 without
authentication. Administrative SMTP credentials are not copied.
Use `--postfixadmin-root` or `POSTFIXADMIN_ROOT` to locate the installation
when setting up an external copy.

Show the selected path with:

```bash
php /path/to/postfixadmin/scripts/vacation.php --show-config-path
```

## 7. Optional dedicated database account

The `[database]` section can select a dedicated account instead of the main
PostfixAdmin credentials. Read access is sufficient for diagnostics, while the
production transport requires:

- `SELECT` on `vacation`, `alias`, `alias_domain`, and `mailbox`.
- `SELECT`, `INSERT`, `UPDATE`, and `DELETE` on
  `vacation_notification`.
- No schema or privilege-management rights.

Example for standard MySQL or MariaDB names:

```sql
GRANT SELECT ON postfix.vacation TO 'postfix_vacation'@'localhost';
GRANT SELECT ON postfix.alias TO 'postfix_vacation'@'localhost';
GRANT SELECT ON postfix.alias_domain TO 'postfix_vacation'@'localhost';
GRANT SELECT ON postfix.mailbox TO 'postfix_vacation'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON postfix.vacation_notification
    TO 'postfix_vacation'@'localhost';
```

Adapt the database name, account host, prefix, table mappings, and engine. The
script never creates accounts or grants privileges.

These grants cover runtime delivery. The separate administrative `--fix` action
can also require `INSERT`, `UPDATE` and `DELETE` on `alias_domain` and `UPDATE` on `alias` for domain repairs
and rollback. Use appropriate administrative credentials for repairs. The
Postfix SQL lookup account needs only read access.

## 8. Optionally import settings from Perl

To read supported SMTP values from the existing Perl configuration:

```bash
php /path/to/postfixadmin/scripts/vacation.php --init-config --postfixadmin-root /path/to/postfixadmin --import-legacy /etc/postfixadmin/vacation.conf
```

The importer reads only simple assignments. In addition to `smtp_server`,
`smtp_server_port`, and `smtp_helo`, it preserves `smtp_ssl`, `smtp_timeout`,
`smtp_client`, `smtp_authid`, and `smtp_authpwd` when present. It does not
execute the Perl file and does not modify it. It also preserves simple
`recipient_delimiter`, `no_vacation_pattern`, `custom_noreply_pattern`,
`noreply_pattern`, and `default_noreply_pattern` assignments. Perl `smtp_ssl`
values map as follows: `0` to `none`, `1` to `ssl`, while `starttls` and
`maybestarttls` retain their names. It also preserves `sendmail_bin`,
`friendly_from`, `accountname_check`, `replace_from`, `replace_until`, and
`date_format`, together with `syslog`, `log_level`, `log_to_file`, and
`logfile`. Perl `strftime` date tokens are converted to their PHP equivalents
when the native configuration is generated.

If `vacation.ini` already exists, setup stops without changing it. Use
`--force` only when replacing the PHP configuration is intentional. A file
recognized as Perl configuration is never overwritten, even with `--force`.

## 9. Run the complete check

```bash
php /path/to/postfixadmin/scripts/vacation.php --check --config /etc/postfixadmin/vacation.ini
```

The read-only --check uses postconf -xh transport_maps and postmap -q on the local
Postfix host. It requires one mysql: or proxy:mysql: map returning vacation: for the configured
vacation_domain. An unavailable local map or a conflicting vacation.ini domain
fails this check. Message delivery never repairs maps.

Run `--fix` as root or via `sudo` from the trusted project directory. PHP POSIX is
required. Unprivileged invocations exit with code 77 before loading configuration.
The SQL account needs write access to `alias_domain` and, for a domain change, `alias`.

    sudo php scripts/vacation.php --fix

Set the single `$CONF['vacation_domain']` in `config.local.php`.
After a change, `--check` flags stale routes or an outdated INI override.
Back up the database and configuration. After verifying the new MySQL route,
`--fix` updates each mailbox's own encoded recipient in `alias.goto`, retains
ordinary forwards and removes obsolete `target_domain='vacation'` rows in the
same transaction. It synchronizes an existing `[vacation] domain` override.
Rows with other targets are preserved. Check the final INI and SQL status
separately, since file edits and SQL changes cannot share a transaction.

Activate the MySQL map in transport_maps first. A static map alone fails both
commands. The tool creates or reactivates the
vacation alias in alias_domain and preserves other targets. If a hash, btree,
cdb, lmdb or texthash map also routes this domain to vacation:, --check reports
a pending migration. The CLI also checks the transport file in the Postfix
configuration directory even if it is no longer listed in transport_maps.
After verifying MySQL, --fix removes only that exact entry,
rebuilds the index when applicable and checks both maps again. Conflicting
targets or multiple matching static maps require manual review.

For an `alias_domain` relay map returning `relay:[vacation]`, use `--fix`.
It comments the recognized relay query, activates the corrected query and
verifies that the domain returns `vacation:`. Other relay destinations retain
their existing behavior. A working query is left unchanged. See the
[complete example](VACATION-EXAMPLE.md#d-check-approve-and-verify-the-migration)
for the resulting query and verification commands.

The complete check validates PHP, extensions, effective PostfixAdmin
configuration, database connectivity, the five required tables, and the
configured SMTP or `sendmail` delivery path. It also displays the effective
Vacation domain inherited from PostfixAdmin or selected by the optional
`[vacation]` override. It does not send a message.

## 10. Send a simple SMTP test

```bash
php /path/to/postfixadmin/scripts/vacation.php --test --config /etc/postfixadmin/vacation.ini
```

SMTP server, port, and HELO come from `vacation.ini` or defaults and are
not prompted again. HELO is prompted only when it is neither configured nor
detectable. The test asks only for the envelope addresses:

```text
MAIL FROM [noreply@example.org]:
RCPT TO: admin@example.org
Sending test message from noreply@example.org to admin@example.org using localhost:25...
Test message sent successfully.
```

Enter accepts the proposed `MAIL FROM`. Test values are not saved. The message
is predefined, and the test neither queries vacation records nor reads or
modifies `vacation_notification`.

After SMTP accepts the message, queueing, routing, MX policy, retries, and final
delivery belong to the SMTP server. `vacation.php` does not implement MX policy.

The normal default remains plain local SMTP on `localhost:25`. Optional
implicit TLS/SSL, required STARTTLS, opportunistic STARTTLS, source-address
binding, timeouts, and SMTP authentication preserve the corresponding
delivery choices. TLS certificate and hostname verification are
enabled.

## 11. Inspect an incoming message without sending a reply

The inspection action reads a message, evaluates the same header protections,
and reports whether it is eligible for later Vacation processing:

```bash
php /path/to/postfixadmin/scripts/vacation.php --inspect-message /path/to/message.eml --config /etc/postfixadmin/vacation.ini -f sender@example.org -- user#example.org@autoreply.example.org
```

Use `--inspect-message -` to read the message from standard input. The action:

- reads MIME headers with `mailparse` and does not inspect message-body content
- requires From, To, Message-ID, envelope sender, and envelope recipient
- restores the real recipient from the configured `vacation_domain`
- honors the configured recipient delimiter
- rejects spam, virus, bulk, list, automatic-response, and Vacation-loop headers
- rejects invalid, no-reply, self-addressed, and configured excluded addresses
- performs no database writes and sends no message

An intentionally ignored message exits successfully, matching the safe pipe
filtering rules, and prints the reason:

```text
Message inspection: IGNORED - bulk or list Precedence header found
```

An eligible message reports the normalized envelope information but is not
sent or recorded:

```text
Message inspection: ELIGIBLE - message is eligible for Vacation processing
```

This action validates parsing and safety decisions without invoking the normal
database and delivery stages.

## 12. Production Vacation transport

The normal pipe contract accepts the following arguments:

```bash
php /path/to/postfixadmin/scripts/vacation.php --config /etc/postfixadmin/vacation.ini -f sender@example.org -- user#example.org@autoreply.example.org < message.eml
```

The production path:

- parses and rejects unsafe automatic, list, spam, virus, loop, and no-reply mail
- restores the original recipient from `vacation_domain`
- resolves direct Vacation records, aliases, alias domains, and catch-all aliases
- requires an active record within `activefrom` and `activeuntil`
- atomically claims or renews `vacation_notification` and honors
  `interval_time`, preventing concurrent messages from both sending a reply
- releases a newly claimed notification when generation or delivery fails so a
  Postfix retry is not suppressed
- substitutes `$SUBJECT` and configured date placeholders
- applies the configured friendly name or mailbox account name
- builds the UTF-8 plain-text reply with the historical loop-prevention headers
- delivers through SMTP, TLS/SSL/STARTTLS and authentication, or `sendmail`

Ignored messages and recipients without active Vacation exit successfully.
Exit statuses distinguish failures so Postfix does not retry permanent errors:

- `64`: invalid command-line usage
- `65`: invalid message data that cannot be parsed
- `75`: temporary database, SMTP, sendmail, or I/O failure
- `78`: invalid configuration or a missing required runtime dependency

The legacy `-t yes` transport option generates and prints the reply without
delivery. It still performs the database and notification
checks, so use it only with a sender whose notification state may be updated.

Running without an action or pipe arguments prints one usage line and exits
with status `69`.

## 13. Postfix Vacation pipe

Run ./scripts/vacation.php --check on the Postfix host to inspect vacation/unix
with postconf -M. It checks the pipe command, envelope arguments, script and PHP
paths, the service account and the effective recipient limit. PHP POSIX is needed
for user checks. Run as the service user or as root with setpriv to verify file
access. An unverified permission check produces a warning. Diagnostics never
execute the command from master.cf.

After verifying MySQL, `--fix` can install a missing service. It tries
`vacation`, then `vmail`. Use `--pipe-user NAME` to choose another existing
account for a new service. Existing services retain their account and flags.
The launcher discovers its installation and standard INI automatically.
A custom INI path or a necessary root override stays explicit. Confirm the
proposed migration to shorten a previously generated command.

Root performs administrative repairs. The Postfix pipe account needs access
to PHP, the script, `config.inc.php`, `config.local.php` and `vacation.ini`.
With `setpriv`, `getfacl` and `setfacl` installed, `--fix` offers named ACLs
for missing configuration access. Review each path before accepting. It grants
directory traversal (`--x`) and file read access (`r--`) only where needed,
then tests access as the service account. The account can read all credentials
in each file. Approval is separate from service migration. Declining an ACL
stops the pipe change. Earlier approved repairs remain in effect.

Administrators can also manage permissions manually. For `user=vmail` the
equivalent file grants for this example are

```bash
sudo setfacl -m u:vmail:r-- /etc/postfixadmin/vacation.ini
sudo setfacl -m u:vmail:r-- /var/www/html/postfixadmin/config.local.php
```

A manual `chmod o+r` would expose credentials to other local users.
The script never grants world access.

Example master.cf entry:

```text
vacation  unix  -       n       n       -       -       pipe flags=Rq
        user=vmail argv=/usr/bin/php /path/to/postfixadmin/scripts/vacation.php -f ${sender} -- ${recipient}
```

Vacation accepts one recipient per execution. After verifying the service,
`--fix` sets `vacation_destination_recipient_limit = 1` with `postconf -e`
when needed and reads it back. The global limit is unchanged.
Rerun `sudo php scripts/vacation.php --check` and reload Postfix after a
successful check. No reload is automatic.

## 14. Upgrade an existing installation

Run the new project launcher on the Postfix host. It reads the active
`vacation/unix` command with `postconf -M` and recognizes conventional absolute
paths ending in `vacation.php` or `vacation.pl`, directly or with an explicit
PHP or Perl interpreter. Custom wrappers and unsupported options require manual review.

| Existing command | After confirmation |
| --- | --- |
| In-tree PHP path | Update the command and retain the compatibility launcher. |
| External PHP copy such as `/opt/postfixadmin/vacation.php` | Remove only the confirmed old PHP path after verifying the new service. No link or backup is created. |
| Perl script | Change the Postfix command only. Leave the Perl script and its configuration untouched. Import or review settings separately before switching. |
| Retired project path `ADDITIONS/VIRTUAL_VACATION/vacation.php` | Update the pipe even if the old file has already been removed. No directory or link is created there. |
| Current project launcher | Redundant path arguments can be removed after confirmation. |

For a recognized legacy path, `--fix` prints the current and proposed service
and identifies the old PHP path to delete. Check for other callers before
approving. Reload Postfix promptly because running workers may still use
the old path. Previous backups and paths absent from master.cf are not scanned.
Declining, an empty answer, EOF or `--non-interactive` leaves this run read-only.
`--force` cannot bypass confirmation. The new command uses the project launcher
directly and retains the service account, flags and process limit. If updating
the service fails, the tool attempts to restore the original command and leaves the old PHP file in place. Review the result before reloading Postfix.

1. Stage the full application before switching paths. If the current pipe
   points into the retired project directory, plan the change before removing
   that installation. Replace the old `scripts/examples/vacation-cron.php` invocation
   with `php /path/to/postfixadmin/scripts/vacation.php --expire` using the same
   schedule and account. Preserve `--dry-run` for a count-only job.
2. From the project root, run `php scripts/vacation.php --show-config-path` and
   `php scripts/vacation.php --check`. Pass the same explicit INI and root
   options used by Postfix. Verify the service user can read the installation.
   Check the effective map list with `postconf -xh transport_maps`. Preserve
   unrelated routes. The relay query in section 9 sends every other active
   alias domain to a relay. Review that behavior before adopting it.
3. For the migration described in section 9, save the current Postfix
   configuration and the affected alias row. Run `php scripts/vacation.php --fix`
   with administrative permissions. A verified map change can remain in
   place even if a later pipe or SMTP check fails. Review each reported change.
4. Verify the resulting service path against section 13.
   If keeping a standalone copy, stage a copy of `scripts/vacation.php` and
   test it under the pipe account before replacing the old copy. Use
   `--inspect-message` with a sample message to avoid delivery and notification writes.
5. Run `php scripts/vacation.php --check` again. Postfix may ignore the service
   limit until the pipe exists. Check `postconf -M vacation/unix` and run
   `postfix check` before reloading a changed configuration. Then confirm delivery
   with a controlled mailbox. Keep only one expiration job.
6. To roll back, restore the previous application and matching script together,
   the original Postfix configuration and the affected alias row. Recover any needed PHP copy from your own backup. Rebuild any
   restored indexed map with its original type and path, verify and reload Postfix.
