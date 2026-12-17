#!/usr/bin/env php
<?php

declare(strict_types=1);

namespace PostfixAdmin\Fetchmail;

use PDO;
use RuntimeException;
use Throwable;

const DEFAULT_CONFIG = '/etc/postfixadmin/fetchmail.ini';
const LEGACY_CONFIG = '/etc/mail/postfixadmin/fetchmail.conf';
const LEGACY_OVERRIDE = '/etc/fetchmail-all/config';

const DEFAULTS = [
    'db_type' => 'Pg',
    'db_host' => '127.0.0.1',
    'db_name' => 'postfix',
    'db_username' => 'mail',
    'db_password' => '',
    'db_port' => '',
    'db_socket' => '',
    'db_use_ssl' => '0',
    'db_ssl_key' => '',
    'db_ssl_cert' => '',
    'db_ssl_ca' => '',
    'db_ssl_ca_path' => '',
    'db_ssl_cipher' => '',
    'db_ssl_verify_server_cert' => '1',
    'db_table' => 'fetchmail',
    'require_validation' => 'NO',
    'run_dir' => '/var/lib/postfixadmin/fetchmail',
    'dovecot_deliver' => '/usr/lib/dovecot/deliver',
    'fetchmail_binary' => '/usr/bin/fetchmail',
    'postfixadmin_root' => '',
    'allowed_endpoints' => '',
];

function arguments(array $argv): array
{
    $options = ['config' => DEFAULT_CONFIG, 'run-dir' => null, 'legacy-config' => null, 'postfixadmin-root' => null, 'no-import' => false, 'mode' => 'run'];
    for ($index = 1; $index < count($argv); ++$index) {
        $option = $argv[$index];
        if (in_array($option, ['--config', '--run-dir', '--legacy-config', '--postfixadmin-root'], true)) {
            $path = $argv[++$index] ?? '';
            if ($path === '' || str_starts_with($path, '--')) {
                throw new RuntimeException("Missing path for $option");
            }
            $options[substr($option, 2)] = $path;
        } elseif ($option === '--no-import') {
            $options['no-import'] = true;
        } elseif (in_array($option, ['--init-config', '--check-config', '--check-dependencies', '--help'], true) && $options['mode'] === 'run') {
            $options['mode'] = substr($option, 2);
        } else {
            throw new RuntimeException('Invalid arguments. See --help.');
        }
    }
    if (($options['run-dir'] !== null || $options['legacy-config'] !== null || $options['postfixadmin-root'] !== null || $options['no-import']) && $options['mode'] !== 'init-config') {
        throw new RuntimeException('Setup options require --init-config');
    }
    if ($options['legacy-config'] !== null && $options['no-import']) {
        throw new RuntimeException('Choose either --legacy-config or --no-import');
    }

    return $options;
}

function importLegacy(string $path): array
{
    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        throw new RuntimeException("Cannot read legacy configuration: $path");
    }
    $values = [];
    $unresolved = [];
    foreach ($lines as $index => $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || preg_match('/^1\s*;\s*(?:#.*)?$/D', $line)) {
            continue;
        }
        // Accept literal assignments. Perl expressions and executable statements require manual review.
        if (preg_match(<<<'REGEX'
~^\$([a-z_]+)\s*=\s*(?:'((?:\\['\\]|[^'\\])*)'|"((?:\\["\\$@]|[^"\\$@])*)")\s*;\s*(?:#.*)?$~D
REGEX, $line, $matches, PREG_UNMATCHED_AS_NULL) && array_key_exists($matches[1], DEFAULTS)) {
            $values[$matches[1]] = preg_replace('~\\\\(.)~s', '$1', $matches[2] ?? $matches[3]);
            continue;
        }
        $unresolved[] = $index + 1;
    }
    if ($unresolved !== []) {
        throw new RuntimeException("Review unsupported Perl configuration in $path at lines " . implode(', ', $unresolved));
    }

    return $values;
}

function postfixAdminConfigDirectory(?string $explicit): ?string
{
    $environment = getenv('POSTFIXADMIN_ROOT');
    if ($explicit === null && is_string($environment) && $environment !== '') {
        $explicit = $environment;
    }
    $candidates = $explicit === null
        ? [dirname(__DIR__), '/var/www/html/postfixadmin', '/var/www/postfixadmin', '/usr/share/postfixadmin', '/opt/postfixadmin']
        : [$explicit];
    foreach ($candidates as $candidate) {
        $resolved = realpath($candidate);
        if ($resolved !== false && is_file($resolved . '/config.inc.php') && is_file($resolved . '/config.local.php')) {
            return $resolved;
        }
    }
    if ($explicit !== null) {
        throw new RuntimeException('PostfixAdmin configuration was not found at ' . $explicit);
    }

    return null;
}

function postfixAdminDatabase(string $root): array
{
    $directory = postfixAdminConfigDirectory($root);
    $file = $directory . '/config.inc.php';
    if (!is_readable($file) || !is_readable($directory . '/config.local.php')) {
        throw new RuntimeException('The service user cannot read the PostfixAdmin configuration at ' . $directory);
    }
    $previous = $GLOBALS['CONF'] ?? null;
    $hadPrevious = array_key_exists('CONF', $GLOBALS);
    ob_start();
    try {
        $configuration = (static function (string $file): mixed {
            global $CONF;
            $CONF = [];
            require $file;

            // The selected installation assigns the configuration at runtime.
            /** @var mixed $loadedConfiguration */
            $loadedConfiguration = $CONF;

            return $loadedConfiguration;
        })($file);
    } catch (Throwable) {
        throw new RuntimeException('Cannot load the PostfixAdmin configuration at ' . $directory);
    } finally {
        ob_end_clean();
        if ($hadPrevious) {
            $GLOBALS['CONF'] = $previous;
        } else {
            unset($GLOBALS['CONF']); // @phpstan-ignore unset.offset (Restore the original absence of this global.)
        }
    }
    if (!is_array($configuration)) {
        throw new RuntimeException('PostfixAdmin configuration did not produce database settings');
    }
    $type = match (strtolower((string) ($configuration['database_type'] ?? ''))) {
        'mysql', 'mysqli', 'mariadb' => 'mysql',
        'pgsql', 'postgresql', 'postgres', 'pg' => 'Pg',
        'sqlite', 'sqlite3' => 'SQLite',
        default => throw new RuntimeException('Unsupported PostfixAdmin database type'),
    };
    $mapping = $configuration['database_tables'] ?? [];
    $settings = [
        'db_type' => $type,
        'fetchmail_binary' => (string) ($configuration['fetchmail_binary'] ?? DEFAULTS['fetchmail_binary']),
        'allowed_endpoints' => (string) ($configuration['fetchmail_allowed_endpoints'] ?? ''),
        'require_validation' => validationRequired($configuration['fetchmail_validation_enabled'] ?? false) ? 'YES' : 'NO',
        'db_table' => (string) ($configuration['database_prefix'] ?? '') . (string) ($mapping['fetchmail'] ?? 'fetchmail'),
    ];
    foreach ([
        'host' => 'host', 'port' => 'port', 'name' => 'name', 'username' => 'user',
        'password' => 'password', 'socket' => 'socket', 'ssl_key' => 'ssl_key',
        'ssl_cert' => 'ssl_cert', 'ssl_ca' => 'ssl_ca', 'ssl_ca_path' => 'ssl_ca_path',
        'ssl_cipher' => 'ssl_cipher',
    ] as $setting => $source) {
        $settings['db_' . $setting] = (string) ($configuration['database_' . $source] ?? '');
    }
    $settings['db_use_ssl'] = filter_var($configuration['database_use_ssl'] ?? false, FILTER_VALIDATE_BOOL) ? '1' : '0';
    $settings['db_ssl_verify_server_cert'] = filter_var($configuration['database_ssl_verify_server_cert'] ?? true, FILTER_VALIDATE_BOOL) ? '1' : '0';

    return $settings;
}

function ensureRunDirectory(string $path): void
{
    if (!str_starts_with($path, '/') || trim($path, '/') === '') {
        throw new RuntimeException('run_dir must be an absolute directory path other than /');
    }
    if (!is_dir($path)) {
        $parent = dirname($path);
        if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
            throw new RuntimeException("Cannot create parent of run_dir: $parent. Provision it for the cron account.");
        }
        if (!@mkdir($path, 0700) && !is_dir($path)) {
            throw new RuntimeException("Cannot create run_dir: $path. Provision it for the cron account.");
        }
    }
    if (!is_writable($path) || !is_executable($path)) {
        throw new RuntimeException("run_dir is not writable or accessible: $path. Check permissions for the cron account.");
    }
}

function initialize(string $destination, ?string $legacyOverride, bool $skipImport, ?string $root, ?string $runDir = null): void
{
    $directory = postfixAdminConfigDirectory($root);
    $settings = DEFAULTS;
    if ($directory !== null) {
        $database = postfixAdminDatabase($directory);
        $settings = array_diff_key($settings, $database);
        $settings['postfixadmin_root'] = $directory;
    }
    $sources = $skipImport ? [] : [LEGACY_CONFIG, $legacyOverride ?? LEGACY_OVERRIDE];
    foreach ($sources as $source) {
        if (file_exists($source) || is_link($source) || $source === $legacyOverride) {
            $settings = array_replace($settings, importLegacy($source));
        }
    }
    if ($runDir !== null) {
        $settings['run_dir'] = $runDir;
    }
    $contents = "; Review these settings, then run --check-config.\n";
    foreach ($settings as $key => $value) {
        if (str_contains($value, "\r") || str_contains($value, "\n")) {
            throw new RuntimeException("Cannot write a multiline INI setting: $key");
        }
        $contents .= "$key = \"$value\"\n";
    }
    if (@parse_ini_string($contents, false, INI_SCANNER_RAW) !== $settings) {
        throw new RuntimeException('An imported value cannot be represented in the generated INI.');
    }
    if (file_exists($destination) || is_link($destination)) {
        throw new RuntimeException("Configuration already exists: $destination. Use --check-config to verify it.");
    }
    ensureRunDirectory($settings['run_dir']);
    $parent = dirname($destination);
    if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
        throw new RuntimeException("Cannot create configuration directory: $parent");
    }
    $previousMask = umask(0077);
    try {
        $handle = @fopen($destination, 'xb');
    } finally {
        umask($previousMask);
    }
    if ($handle === false) {
        throw new RuntimeException("Cannot create $destination. Check the parent directory and whether the file already exists.");
    }
    $written = fwrite($handle, $contents);
    $closed = fclose($handle);
    if ($written !== strlen($contents) || !$closed) {
        unlink($destination);
        throw new RuntimeException("Could not write $destination");
    }
    fwrite(STDOUT, "Run directory: " . $settings['run_dir'] . ". The cron account needs write access here and read access to the INI.\n");
    fwrite(STDOUT, "Created $destination. Review its settings and run --check-config.\n");
}

function readConfig(string $path): array
{
    $values = @parse_ini_file($path, false, INI_SCANNER_RAW);
    if ($values === false) {
        throw new RuntimeException("Cannot read or parse $path. Use --init-config to create it.");
    }
    foreach ($values as $key => $value) {
        if (!array_key_exists($key, DEFAULTS) || !is_string($value) || strpbrk($value, "\r\n\0") !== false) {
            throw new RuntimeException('Unknown or invalid INI setting: ' . $key);
        }
    }
    $root = $values['postfixadmin_root'] ?? '';
    $database = $root === '' ? [] : postfixAdminDatabase($root);

    return array_replace(DEFAULTS, $database, $values);
}

function loadConfig(string $path): array
{
    $settings = readConfig($path);
    validateConfig($settings);

    return $settings;
}

function validationRequired(mixed $value): bool
{
    if (is_bool($value)) {
        return $value;
    }

    return match (is_string($value) ? strtoupper(trim($value)) : null) {
        'YES' => true,
        'NO' => false,
        default => throw new RuntimeException('require_validation must be YES or NO'),
    };
}

function validateConfig(array $settings): void
{
    validationRequired($settings['require_validation']);
    if (!in_array($settings['db_type'], ['Pg', 'mysql', 'SQLite'], true)) {
        throw new RuntimeException('db_type must be Pg, mysql or SQLite');
    }
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $settings['db_table'])) {
        throw new RuntimeException('db_table must be a simple SQL identifier');
    }
    if ($settings['db_type'] === 'SQLite') {
        if (!str_starts_with($settings['db_name'], '/') || !is_file($settings['db_name'])) {
            throw new RuntimeException('db_name must be the absolute path to an existing SQLite database');
        }
    } elseif ($settings['db_name'] === ''
        || strpbrk($settings['db_name'] . $settings['db_host'] . $settings['db_socket'], ";\r\n\0") !== false
        || ($settings['db_port'] !== '' && !validPort($settings['db_port']))) {
        throw new RuntimeException('Invalid database host, name or port');
    }
    ensureRunDirectory($settings['run_dir']);
    if (!hasFetchmailBinary($settings['fetchmail_binary'])) {
        throw new RuntimeException('Fetchmail executable missing or not executable: ' . $settings['fetchmail_binary']);
    }
    if (!function_exists('proc_open')) {
        throw new RuntimeException('The proc_open function is required to run Fetchmail');
    }

}

function hasFetchmailBinary(string $path): bool
{
    return str_starts_with($path, '/') && is_file($path) && is_executable($path);
}

function checkDependencies(string $path): int
{
    $settings = DEFAULTS;
    $configReady = false;
    if (file_exists($path) || is_link($path)) {
        try {
            $settings = readConfig($path);
            $configReady = true;
            fwrite(STDOUT, "OK INI configuration: $path\n");
        } catch (RuntimeException $exception) {
            fwrite(STDOUT, 'FAILED Configuration: ' . $exception->getMessage() . "\n");
        }
    } else {
        fwrite(STDOUT, "MISSING INI configuration: $path (use --init-config)\n");
    }

    $binary = $settings['fetchmail_binary'];
    $drivers = class_exists(PDO::class) ? PDO::getAvailableDrivers() : [];
    $driver = match ($settings['db_type']) {
        'Pg' => 'pgsql',
        'mysql' => 'mysql',
        'SQLite' => 'sqlite',
        default => null,
    };
    $checks = [
        'PHP CLI ' . PHP_VERSION . ' (requires PHP 8.2+)' => PHP_VERSION_ID >= 80200,
        'Fetchmail executable: ' . $binary => hasFetchmailBinary($binary),
        'Process execution (proc_open)' => function_exists('proc_open'),
        'System logging (syslog)' => function_exists('openlog') && function_exists('syslog') && function_exists('closelog'),
        $configReady ? 'PDO driver: ' . ($driver ?? 'unsupported database type')
            : 'PDO driver (MySQL, PostgreSQL or SQLite)' => $configReady
                ? in_array($driver, $drivers, true)
                : array_intersect(['mysql', 'pgsql', 'sqlite'], $drivers) !== [],
    ];
    $ready = $configReady;
    foreach ($checks as $label => $passed) {
        fwrite(STDOUT, ($passed ? 'OK ' : 'FAILED ') . $label . "\n");
        $ready = $ready && $passed;
    }
    if (!$ready) {
        fwrite(STDOUT, "NOT TESTED Runtime directory and database query\n");

        return 1;
    }
    try {
        validateConfig($settings);
        (new Rules($settings))->due(checkOnly: true);
    } catch (\PDOException) {
        fwrite(STDOUT, "FAILED Database query: cannot query the Fetchmail table\n");

        return 1;
    } catch (RuntimeException $exception) {
        fwrite(STDOUT, 'FAILED Configuration: ' . $exception->getMessage() . "\n");

        return 1;
    }
    fwrite(STDOUT, "OK Runtime directory and database query\n");

    return 0;
}

function validPort(string $port): bool
{
    return ctype_digit($port) && (int) $port > 0 && (int) $port <= 65535;
}

final class Rules
{
    private readonly PDO $database;
    private readonly string $table;
    private readonly string $due;
    private readonly string $now;
    private readonly bool $requireValidation;

    public function __construct(array $settings)
    {
        $driver = match ($settings['db_type']) {
            'Pg' => 'pgsql',
            'mysql' => 'mysql',
            'SQLite' => 'sqlite',
            default => throw new RuntimeException('db_type must be Pg, mysql or SQLite'),
        };
        if (!in_array($driver, PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException("PDO driver unavailable: $driver");
        }
        $dsn = "$driver:";
        if ($driver === 'sqlite') {
            $dsn .= $settings['db_name'];
        } else {
            $dsn .= 'dbname=' . $settings['db_name'];
            $host = $settings['db_host'];
            if ($driver === 'mysql') {
                $dsn .= $settings['db_socket'] !== '' ? ';unix_socket=' . $settings['db_socket'] : ';host=' . ($host ?: 'localhost');
            } elseif ($host !== '') {
                $dsn .= ';host=' . $host;
            }
            if ($settings['db_port'] !== '') {
                $dsn .= ';port=' . $settings['db_port'];
            }
            if ($driver === 'mysql') {
                $dsn .= ';charset=utf8mb4';
            }
        }
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        if ($driver === 'mysql' && filter_var($settings['db_use_ssl'], FILTER_VALIDATE_BOOL)) {
            foreach ([
                PDO::MYSQL_ATTR_SSL_KEY => 'db_ssl_key',
                PDO::MYSQL_ATTR_SSL_CERT => 'db_ssl_cert',
                PDO::MYSQL_ATTR_SSL_CA => 'db_ssl_ca',
                PDO::MYSQL_ATTR_SSL_CAPATH => 'db_ssl_ca_path',
                PDO::MYSQL_ATTR_SSL_CIPHER => 'db_ssl_cipher',
            ] as $option => $key) {
                if ($settings[$key] !== '') {
                    $options[$option] = $settings[$key];
                }
            }
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = filter_var($settings['db_ssl_verify_server_cert'], FILTER_VALIDATE_BOOL);
        }
        try {
            $this->database = new PDO($dsn, $settings['db_username'], $settings['db_password'], $options);
        } catch (\PDOException) {
            throw new RuntimeException("Cannot connect to the $driver database");
        }
        // The identifier is validated by loadConfig. Preserve the legacy unquoted table lookup.
        $this->table = $settings['db_table'];
        $this->requireValidation = validationRequired($settings['require_validation']);
        [$this->due, $this->now] = match ($driver) {
            'pgsql' => ["active = 't' AND EXTRACT(EPOCH FROM (now() - CAST(date AS timestamptz)))", 'now()'],
            'mysql' => ['active = 1 AND unix_timestamp(now()) - unix_timestamp(date)', 'now()'],
            'sqlite' => ["active = 1 AND strftime('%s', 'now') - strftime('%s', date)", "datetime('now')"],
        };
    }

    public function due(bool $checkOnly = false, ?int $id = null): array
    {
        $query = "SELECT id, mailbox, src_server, src_user, src_password, src_folder, fetchall, keep,
                  protocol, mda, extra_options, usessl, sslcertck, sslcertpath, sslfingerprint, src_port,
                  returned_text" . ($this->requireValidation ? ', validation_state' : '') . "
                  FROM {$this->table} WHERE {$this->due} > poll_time * 60";
        if ($this->requireValidation) {
            $query .= " AND validation_state LIKE 'ok:%'";
        }
        if ($id !== null) {
            $statement = $this->database->prepare($query . ' AND id = :id');
            $statement->execute(['id' => $id]);

            return $statement->fetchAll(PDO::FETCH_ASSOC);
        }
        if ($checkOnly) {
            $query .= ' AND 1 = 0';
        }

        return $this->database->query($query)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function recordAttempt(int $id, string $output, int $status, ?string $validationState): void
    {
        $sql = "UPDATE {$this->table} SET returned_text = :output, date = {$this->now}";
        $values = ['output' => $output, 'id' => $id];
        if ($this->requireValidation && $status === 3 && $validationState !== null) {
            // Authentication was revoked since the last successful validation.
            $sql .= ', active = FALSE, validation_state = :failed_state WHERE id = :id AND validation_state = :previous_state';
            $values['failed_state'] = 'auth:' . bin2hex(random_bytes(16));
            $values['previous_state'] = $validationState;
        } else {
            $sql .= ' WHERE id = :id';
        }
        $this->database->prepare($sql)->execute($values);
    }
}

function quoteValue(string $value): string
{
    if (strpbrk($value, "\r\n\0") !== false) {
        throw new RuntimeException('A rule contains an invalid control character');
    }

    // Numeric escapes keep quotes out of the Fetchmail lexer delimiters.
    return '"' . strtr($value, ['\\' => '\x5c', '"' => '\x22']) . '"';
}

function enabled(mixed $value): bool
{
    return in_array($value, [true, 1, '1', 't', 'true'], true);
}

function ruleAllowed(array $rule, string $allowedEndpoints): bool
{
    $server = strtolower((string) ($rule['src_server'] ?? ''));
    $port = (string) ($rule['src_port'] ?? '');
    if (!preg_match('/\A[a-z0-9-]+(?:\.[a-z0-9-]+)+\z/', $server)
        || filter_var($server, FILTER_VALIDATE_IP) !== false || !validPort($port)
        || ($rule['extra_options'] ?? '') !== ''
        || !in_array($rule['mda'] ?? null, [null, '', 'dovecot'], true)) {
        return false;
    }

    $endpoints = array_map('trim', explode(',', strtolower($allowedEndpoints)));

    return in_array($server . ':' . (int) $port, $endpoints, true);
}

function fetchmailConfig(array $rule, array $settings, string $password): string
{
    $protocol = strtoupper((string) $rule['protocol']);
    if (!preg_match('/^[A-Z0-9-]+$/D', $protocol)) {
        throw new RuntimeException('Invalid protocol');
    }
    if (!ruleAllowed($rule, $settings['allowed_endpoints'])) {
        throw new RuntimeException('Fetchmail destination or execution options are not authorized');
    }
    $port = (int) $rule['src_port'];
    $poll = 'poll ' . quoteValue(strtolower((string) $rule['src_server'])) . " with proto $protocol service $port";
    $user = 'user ' . quoteValue((string) $rule['src_user']) . ' there with password ' . quoteValue($password);
    if ($rule['src_folder'] !== null && $rule['src_folder'] !== '') {
        $user .= ' folder ' . quoteValue((string) $rule['src_folder']);
    }
    $mailbox = (string) $rule['mailbox'];
    if ($rule['mda'] === 'dovecot') {
        $binary = $settings['dovecot_deliver'];
        if (!str_starts_with($binary, '/') || !is_file($binary) || !is_executable($binary)
            || str_contains($binary . $mailbox, '%')) {
            throw new RuntimeException('Dovecot delivery requires an executable absolute dovecot_deliver');
        }
        // Reject percent directives before Fetchmail hands the MDA command to a shell.
        $command = escapeshellarg($binary) . ' -d ' . escapeshellarg($mailbox);
        $user .= ' mda ' . quoteValue($command);
    }
    $user .= ' is ' . quoteValue($mailbox) . ' here';
    foreach (['keep' => 'keep', 'fetchall' => 'fetchall', 'usessl' => 'ssl', 'sslcertck' => 'sslcertck'] as $column => $flag) {
        if (enabled($rule[$column])) {
            $user .= " $flag";
        }
    }
    if (enabled($rule['sslcertck']) && !empty($rule['sslcertpath'])) {
        $user .= ' sslcertpath ' . quoteValue((string) $rule['sslcertpath']);
    }
    if (!empty($rule['sslfingerprint'])) {
        $user .= ' sslfingerprint ' . quoteValue((string) $rule['sslfingerprint']);
    }

    return "set postmaster \"postmaster\"\nset nobouncemail\nset no spambounce\nset properties \"\"\nset syslog\n\n"
        . "$poll\n\t$user\n";
}

function runFetchmail(array $settings, string $configuration): array
{
    $path = tempnam($settings['run_dir'], 'fetchmail-');
    if ($path === false) {
        throw new RuntimeException('Cannot create temporary Fetchmail configuration');
    }
    try {
        if (dirname($path) !== realpath($settings['run_dir']) || !chmod($path, 0600)
            || file_put_contents($path, $configuration) !== strlen($configuration)) {
            throw new RuntimeException('Cannot write private temporary Fetchmail configuration');
        }
        $process = proc_open(
            [$settings['fetchmail_binary'], '-f', $path, '--pidfile', $settings['run_dir'] . '/fetchmail.pid'],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start Fetchmail');
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);

        return [$output === false ? '' : $output, $status];
    } finally {
        unlink($path);
    }
}

function run(array $settings): int
{
    $lock = @fopen($settings['run_dir'] . '/fetchmail-php.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Cannot open the Fetchmail lock');
    }
    openlog('fetchmail-all', LOG_PID, LOG_MAIL);
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
            if ($wouldBlock) {
                syslog(LOG_INFO, 'A Fetchmail PHP run already holds the lock');

                return 0;
            }
            throw new RuntimeException('Cannot acquire the Fetchmail lock');
        }
        $rules = new Rules($settings);
        $result = 0;
        foreach ($rules->due() as $rule) {
            $id = (int) $rule['id'];
            try {
                if (isset($rule['validation_state'])) {
                    $current = $rules->due(id: $id)[0] ?? null;
                    if ($current === null) {
                        continue;
                    }
                    $rule = $current;
                }
                $password = base64_decode((string) $rule['src_password']);
                [$output, $status] = runFetchmail($settings, fetchmailConfig($rule, $settings, $password));
                if (!in_array($status, [0, 1], true)) {
                    $output .= ($output === '' ? '' : "\n") . "Fetchmail exit status $status";
                }
                $rules->recordAttempt(
                    $id,
                    $password === '' ? $output : str_replace($password, '[redacted]', $output),
                    $status,
                    $rule['validation_state'] ?? null
                );
                syslog(LOG_INFO, "Rule $id: Fetchmail exit status $status");
            } catch (\PDOException) {
                throw new RuntimeException("Cannot record Fetchmail attempt for rule $id");
            } catch (RuntimeException $exception) {
                $result = 1;
                syslog(LOG_ERR, "Rule $id: " . $exception->getMessage());
                fwrite(STDERR, "Rule $id: " . $exception->getMessage() . "\n");
            }
        }

        return $result;
    } finally {
        fclose($lock);
        closelog();
    }
}

function main(array $argv): int
{
    try {
        $options = arguments($argv);
        if ($options['mode'] === 'help') {
            fwrite(STDOUT, "Usage: php fetchmail.php [--config PATH] [--check-dependencies | --check-config | --init-config [--run-dir PATH] [--postfixadmin-root PATH] [--legacy-config PATH | --no-import]]\n");

            return 0;
        }
        if ($options['mode'] === 'init-config') {
            initialize($options['config'], $options['legacy-config'], $options['no-import'], $options['postfixadmin-root'], $options['run-dir']);

            return 0;
        }
        if ($options['mode'] === 'check-dependencies') {
            return checkDependencies($options['config']);
        }
        $settings = loadConfig($options['config']);
        if ($options['mode'] === 'check-config') {
            (new Rules($settings))->due(checkOnly: true);
            fwrite(STDOUT, "Configuration, database query and Fetchmail executable validated.\n");

            return 0;
        }

        return run($settings);
    } catch (Throwable $exception) {
        $message = match (true) {
            $exception instanceof \PDOException => 'Cannot query the Fetchmail table',
            $exception instanceof RuntimeException => $exception->getMessage(),
            default => 'Unexpected Fetchmail runner error',
        };
    }
    openlog('fetchmail-all', LOG_PID, LOG_MAIL);
    syslog(LOG_ERR, $message);
    closelog();
    fwrite(STDERR, $message . "\n");

    return 1;
}

const CONNECTION_FIELDS = [
    'mailbox', 'src_server', 'src_port', 'src_auth', 'src_user', 'src_password', 'src_folder',
    'protocol', 'usessl', 'sslcertck', 'sslcertpath', 'sslfingerprint', 'extra_options',
];

function connectionChanged(array $current, array $input): bool
{
    foreach (CONNECTION_FIELDS as $key) {
        if (!array_key_exists($key, $input)) {
            continue;
        }
        $value = $input[$key];
        $previous = $current[$key] ?? null;
        $same = match ($key) {
            'usessl', 'sslcertck' => enabled($value) === enabled($previous),
            'src_port' => (int) $value === (int) $previous,
            default => (string) $value === (string) $previous,
        };
        if (!$same) {
            return true;
        }
    }

    return false;
}

function pendingValidation(): string
{
    return 'pending:' . bin2hex(random_bytes(16));
}

const VALIDATION_OUTCOMES = ['ok', 'auth', 'app_password', 'web_login', 'tls', 'network', 'dns', 'refused', 'unreachable', 'protocol', 'server', 'unsupported', 'timeout', 'error'];

function validationLabel(string $state): string
{
    $status = explode(':', $state, 2)[0];

    return 'pFetchmail_validation_' . (in_array($status, VALIDATION_OUTCOMES, true) ? $status : 'pending');
}

function validationExitCode(string $state): ?string
{
    $pieces = explode(':', $state, 3);

    return count($pieces) === 3 && ctype_digit($pieces[1]) ? $pieces[1] : null;
}

function classifyValidationFailure(int $code, string $diagnostic): string
{
    $cause = match (true) {
        $code === 3 && (bool) preg_match('/application[- ]specific password required|application password required/i', $diagnostic) => 'app_password',
        $code === 3 && (bool) preg_match('/web login required|log in via your web browser|sign in via your web browser/i', $diagnostic) => 'web_login',
        $code === 3 => 'auth',
        (bool) preg_match('/certificate|handshake|SSL connection|TLS connection/i', $diagnostic) => 'tls',
        $code === 11 || (bool) preg_match('/getaddrinfo|name or service not known|host not found|could not resolve|temporary failure in name resolution/i', $diagnostic) => 'dns',
        (bool) preg_match('/connection refused/i', $diagnostic) => 'refused',
        (bool) preg_match('/network is unreachable|no route to host|host is unreachable/i', $diagnostic) => 'unreachable',
        (bool) preg_match('/timed out|timeout/i', $diagnostic) => 'timeout',
        $code === 4 => 'protocol',
        $code === 7 => 'server',
        $code === 2 => 'network',
        default => 'error',
    };

    return $code >= 0 && $code <= 255 ? $cause . ':' . $code : $cause;
}

function checkConnection(array $rule, string $binary, string $allowedEndpoints): string
{
    if (!ruleAllowed($rule, $allowedEndpoints)
        || !in_array(strtoupper((string) $rule['protocol']), ['IMAP', 'POP3'], true)
        || !in_array(strtolower((string) ($rule['src_auth'] ?? '')), ['', 'password', 'any'], true)
        || (strtoupper((string) $rule['protocol']) === 'POP3' && !empty($rule['src_folder']))) {
        return 'unsupported';
    }
    if (!hasFetchmailBinary($binary) || !function_exists('proc_open')) {
        return 'error';
    }
    $password = base64_decode((string) $rule['src_password'], true);
    if ($password === false || $password === '') {
        return 'auth';
    }
    $directory = sys_get_temp_dir() . '/pfa-fetch-check-' . bin2hex(random_bytes(16));
    if (!mkdir($directory, 0700)) {
        return 'error';
    }
    $path = tempnam($directory, 'rc-');
    if ($path === false || dirname($path) !== $directory) {
        if ($path !== false) {
            unlink($path);
        }
        rmdir($directory);

        return 'error';
    }
    try {
        $rule['mda'] = '';
        $rule['fetchall'] = false;
        $rule['keep'] = true;
        $rule['sslcertck'] = true;
        $configuration = fetchmailConfig($rule, ['allowed_endpoints' => $allowedEndpoints] + DEFAULTS, $password);
        $configuration = str_replace("set syslog\n", '', $configuration);
        if (!chmod($path, 0600) || file_put_contents($path, $configuration) !== strlen($configuration)) {
            return 'error';
        }
        $environment = ['LC_ALL' => 'C'] + getenv();
        $command = [$binary, '--check', '--nodetach', '--timeout', '8', '-f', $path, '--pidfile', $path . '.pid', '--idfile', $path . '.ids'];
        if (in_array(strtolower((string) $rule['src_server']), ['imap.gmail.com', 'pop.gmail.com'], true)) {
            // Gmail sends its reason on the protocol channel. Retain only the classified result.
            $command[] = '--verbose';
        }
        $process = proc_open(
            $command,
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]],
            $pipes,
            env_vars: $environment
        );
        if (!is_resource($process)) {
            return 'error';
        }
        stream_set_blocking($pipes[1], false);
        $deadline = hrtime(true) + 12_000_000_000;
        $diagnostic = '';
        try {
            do {
                $chunk = fread($pipes[1], 8192);
                if (is_string($chunk)) {
                    $diagnostic = substr($diagnostic . $chunk, -8192);
                }
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $diagnostic .= stream_get_contents($pipes[1]) ?: '';
                    break;
                }
                usleep(50_000);
            } while (hrtime(true) < $deadline);
            if ($status['running']) {
                proc_terminate($process, 9);

                return 'timeout';
            }
            $code = $status['exitcode'];
        } finally {
            fclose($pipes[1]);
            proc_close($process);
        }
        if (in_array($code, [0, 1], true)) {
            return 'ok';
        }
        return classifyValidationFailure($code, $diagnostic);
    } catch (RuntimeException) {
        return 'error';
    } finally {
        foreach (glob($directory . '/*') ?: [] as $temporary) {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
        rmdir($directory);
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(main($argv));
}
