#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * PostfixAdmin Virtual Vacation transport and administration utility for PHP CLI.
 *
 * It preserves the vacation.pl pipe contract and adds configuration discovery,
 * diagnostics, an interactive SMTP test, and read-only message inspection.
 *
 * See DOCUMENTS/VACATION-CREDITS.txt for contributor credits.
 */

namespace PostfixAdmin\VirtualVacation;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PostfixAdmin\Model\Vacation\InvalidVacationConfiguration;
use PostfixAdmin\Model\Vacation\MessageDataException;
use PostfixAdmin\Model\Vacation\VacationMessageInspector;
use PostfixAdmin\Model\Vacation\VacationPipe;
use PostfixAdmin\Model\Vacation\VacationRepository;
use PostfixAdmin\Model\Vacation\VacationTransport;
use PostfixAdmin\Model\Vacation\VacationTransportMap;
use RuntimeException;
use Throwable;

abstract class VacationCliException extends RuntimeException
{
    public function __construct(string $message, public readonly int $exitStatus)
    {
        parent::__construct($message);
    }
}

final class UsageException extends VacationCliException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 64);
    }
}

final class ConfigurationException extends VacationCliException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 78);
    }
}

final class CheckResult
{
    public function __construct(
        public readonly string $section,
        public readonly string $name,
        public readonly string $status,
        public readonly string $detail = '',
    ) {
    }
}

final class VacationCli
{
    public const VERSION = '1.0.0';

    /** @var list<string> */
    private const TABLE_KEYS = ['vacation', 'vacation_notification', 'alias', 'alias_domain', 'mailbox'];

    /** @var resource|null */
    private $input;

    /** @var resource|null */
    private $output;

    /** @var resource|null */
    private $errorOutput;

    /**
     * @param resource|null $input
     * @param resource|null $output
     * @param resource|null $errorOutput
     */
    public function __construct(
        $input = null,
        $output = null,
        $errorOutput = null,
        private readonly ?string $projectRoot = null,
        private readonly ?array $configPaths = null,
    ) {
        $this->input = $input ?? STDIN;
        $this->output = $output ?? STDOUT;
        $this->errorOutput = $errorOutput ?? STDERR;
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        try {
            if (($argv[1] ?? null) === '--expire') {
                return $this->expire(array_slice($argv, 2));
            }
            $arguments = $this->parseArguments($argv);

            if ($arguments['fix'] && (!function_exists('posix_geteuid') || posix_geteuid() !== 0)) {
                $this->writeError("ERROR: --fix requires root and PHP POSIX. Run sudo php scripts/vacation.php --fix." . PHP_EOL);
                return 77;
            }
            if ($arguments['version']) {
                $this->write(self::VERSION . PHP_EOL);
                return 0;
            }
            if ($arguments['init_config']) {
                return $this->initConfig($arguments);
            }
            if ($arguments['check_dependencies']) {
                return $this->runCheck($arguments, true);
            }
            if ($arguments['test']) {
                return $this->runTest($arguments);
            }
            if ($arguments['inspect_message'] !== null) {
                return $this->runInspectMessage($arguments);
            }
            if ($arguments['show_config_path']) {
                return $this->showConfigPath($arguments);
            }
            if ($arguments['check'] || $arguments['fix']) {
                return $this->runCheck($arguments, false);
            }

            if ($arguments['envelope_sender'] !== null || $arguments['recipient'] !== null) {
                return $this->runTransport($arguments);
            }

            $this->writeError(
                'Use -f sender -- recipient for Vacation transport, or select --expire, --init-config, --check, --fix, --test, '
                . '--inspect-message, or --show-config-path.' . PHP_EOL
            );
            return 69;
        } catch (MessageDataException|InvalidVacationConfiguration $exception) {
            $this->writeError('ERROR: ' . $exception->getMessage() . PHP_EOL);
            return $exception instanceof MessageDataException ? 65 : 78;
        } catch (VacationCliException $exception) {
            $this->writeError('ERROR: ' . $exception->getMessage() . PHP_EOL);
            return $exception->exitStatus;
        } catch (Throwable $exception) {
            $this->writeError('ERROR: ' . $exception->getMessage() . PHP_EOL);
            return 75;
        }
    }

    /** @param list<string> $options */
    private function expire(array $options): int
    {
        if (array_diff($options, ['--dry-run', '--help', '-h'])) {
            throw new UsageException('Usage: vacation.php --expire [--dry-run]');
        }
        if (in_array('--help', $options, true) || in_array('-h', $options, true)) {
            $this->write("Usage: vacation.php --expire [--dry-run]\n");
            return 0;
        }
        $root = $this->choosePostfixAdminRoot($this->discoverPostfixAdminRoots(), true);
        if (!is_file($root . '/vendor/autoload.php') || !is_file($root . '/public/common.php')) {
            throw new ConfigurationException('Expiration requires a PostfixAdmin installation with Composer dependencies');
        }
        global $min_db_version;
        if (!defined('POSTFIXADMIN_CLI')) {
            define('POSTFIXADMIN_CLI', 1);
        }
        require_once $root . '/public/common.php';
        if (!isset($min_db_version)) {
            throw new ConfigurationException('Missing PostfixAdmin schema version');
        }
        check_db_version(true, false);
        $dryRun = in_array('--dry-run', $options, true);
        $result = \VacationHandler::expireDue($dryRun);
        $this->write(sprintf("%s: %d, skipped: %d, failed: %d.\n", $dryRun ? 'Would expire' : 'Expired', $result['expired'], $result['skipped'], $result['failed']));
        return $result['failed'] ? 1 : 0;
    }

    /**
     * @param list<string> $argv
     * @return array<string, bool|string|null>
     */
    public function parseArguments(array $argv): array
    {
        $arguments = [
            'fix' => false,
            'check' => false,
            'check_dependencies' => false,
            'init_config' => false,
            'test' => false,
            'show_config_path' => false,
            'inspect_message' => null,
            'version' => false,
            'config' => null,
            'import_legacy' => null,
            'postfixadmin_root' => null,
            'pipe_user' => null,
            'non_interactive' => false,
            'force' => false,
            'envelope_sender' => null,
            'recipient' => null,
            'transport_test' => false,
        ];
        $actions = [
            '--fix' => 'fix',
            '--check' => 'check',
            '--check-dependencies' => 'check_dependencies',
            '--init-config' => 'init_config',
            '--test' => 'test',
            '--show-config-path' => 'show_config_path',
        ];
        $values = [
            '--config' => 'config',
            '--import-legacy' => 'import_legacy',
            '--postfixadmin-root' => 'postfixadmin_root',
            '--pipe-user' => 'pipe_user',
            '-f' => 'envelope_sender',
            '-t' => 'transport_test',
        ];
        $selectedActions = 0;
        $positional = false;

        for ($index = 1, $count = count($argv); $index < $count; ++$index) {
            $argument = $argv[$index];
            if ($argument === '--') {
                $positional = true;
                continue;
            }
            if (!$positional && isset($actions[$argument])) {
                $arguments[$actions[$argument]] = true;
                ++$selectedActions;
                continue;
            }
            if (!$positional && $argument === '--inspect-message') {
                if (!isset($argv[$index + 1])) {
                    throw new UsageException('Missing value for --inspect-message');
                }
                $arguments['inspect_message'] = $argv[++$index];
                ++$selectedActions;
                continue;
            }
            if (!$positional && str_starts_with($argument, '--inspect-message=')) {
                $arguments['inspect_message'] = substr($argument, strlen('--inspect-message='));
                ++$selectedActions;
                continue;
            }
            if (!$positional && $argument === '--non-interactive') {
                $arguments['non_interactive'] = true;
                continue;
            }
            if (!$positional && $argument === '--force') {
                $arguments['force'] = true;
                continue;
            }
            if (!$positional && $argument === '--version') {
                $arguments['version'] = true;
                continue;
            }
            if (!$positional && isset($values[$argument])) {
                if (!isset($argv[$index + 1])) {
                    throw new UsageException("Missing value for {$argument}");
                }
                $arguments[$values[$argument]] = $argv[++$index];
                continue;
            }
            if (!$positional && str_starts_with($argument, '--') && str_contains($argument, '=')) {
                [$name, $value] = explode('=', $argument, 2);
                if (isset($values[$name])) {
                    $arguments[$values[$name]] = $value;
                    continue;
                }
            }
            if (!$positional && str_starts_with($argument, '-')) {
                throw new UsageException("Unknown option: {$argument}");
            }
            if ($arguments['recipient'] !== null) {
                throw new UsageException("Unexpected argument: {$argument}");
            }
            $arguments['recipient'] = $argument;
        }

        if ($arguments['pipe_user'] !== null && !$arguments['fix']) {
            throw new UsageException('--pipe-user requires --fix');
        }
        if ($selectedActions > 1) {
            throw new UsageException('Select only one action');
        }
        return $arguments;
    }

    /** @return list<string> */
    public function defaultConfigPaths(): array
    {
        return $this->configPaths ?? [
            '/etc/mail/postfixadmin/vacation.ini',
            '/etc/postfixadmin/vacation.ini',
            getcwd() . DIRECTORY_SEPARATOR . 'vacation.ini',
        ];
    }

    public function findVacationConfig(?string $explicit): ?string
    {
        $candidates = $explicit !== null ? [$explicit] : $this->defaultConfigPaths();
        foreach ($candidates as $candidate) {
            $expanded = $this->expandHome($candidate);
            if (is_file($expanded)) {
                return realpath($expanded) ?: $expanded;
            }
        }
        return null;
    }

    /** @return list<string> */
    public function discoverPostfixAdminRoots(?string $explicit = null): array
    {
        $candidates = [];
        $environment = getenv('POSTFIXADMIN_ROOT');
        if ($explicit !== null && $explicit !== '') {
            $candidates[] = $explicit;
        } elseif (is_string($environment) && $environment !== '') {
            $candidates[] = $environment;
        } elseif ($this->projectRoot !== null) {
            $candidates[] = $this->projectRoot;
        } else {
            foreach ([getcwd(), __DIR__] as $base) {
                if ($base === false) {
                    continue;
                }
                do {
                    $candidates[] = $base;
                    $parent = dirname($base);
                    if ($parent === $base) {
                        break;
                    }
                    $base = $parent;
                } while (true);
            }
            array_push(
                $candidates,
                '/var/www/html/postfixadmin',
                '/var/www/postfixadmin',
                '/usr/share/postfixadmin',
                '/opt/postfixadmin',
            );
        }

        $found = [];
        foreach ($candidates as $candidate) {
            $candidate = $this->expandHome($candidate);
            $resolved = realpath($candidate);
            if ($resolved === false) {
                continue;
            }
            $key = strtolower(str_replace('\\', '/', $resolved));
            if (isset($found[$key])) {
                continue;
            }
            if (is_file($resolved . '/config.inc.php') && is_file($resolved . '/config.local.php')) {
                $found[$key] = $resolved;
            }
        }
        return array_values($found);
    }

    /** @param list<string> $roots */
    public function choosePostfixAdminRoot(array $roots, bool $nonInteractive): string
    {
        if ($roots === []) {
            throw new ConfigurationException('No PostfixAdmin installation with config.local.php was found');
        }
        if (count($roots) === 1) {
            return $roots[0];
        }
        if ($nonInteractive) {
            throw new ConfigurationException(
                'Multiple PostfixAdmin installations found: ' . implode(', ', $roots)
                . '; use --postfixadmin-root'
            );
        }

        $this->write('PostfixAdmin installations found:' . PHP_EOL);
        foreach ($roots as $index => $root) {
            $this->write(sprintf('  %d. %s%s', $index + 1, $root, PHP_EOL));
        }
        do {
            $selected = $this->prompt('Select installation', '1');
            if (ctype_digit($selected) && (int)$selected >= 1 && (int)$selected <= count($roots)) {
                return $roots[(int)$selected - 1];
            }
            $this->write('Invalid selection.' . PHP_EOL);
        } while (true);
    }

    /** @return array<string, mixed> */
    public function loadPostfixAdminConfig(string $root): array
    {
        $configFile = $root . DIRECTORY_SEPARATOR . 'config.inc.php';
        $localFile = $root . DIRECTORY_SEPARATOR . 'config.local.php';
        if (!is_file($configFile) || !is_file($localFile)) {
            throw new ConfigurationException("Invalid PostfixAdmin root: {$root}");
        }

        $previous = $GLOBALS['CONF'] ?? null;
        try {
            $configuration = $this->includePostfixAdminConfig($configFile);
        } finally {
            $GLOBALS['CONF'] = $previous;
        }
        if (!is_array($configuration)) {
            throw new ConfigurationException('PostfixAdmin configuration did not produce $CONF');
        }

        $prefix = (string)($configuration['database_prefix'] ?? '');
        $mapping = is_array($configuration['database_tables'] ?? null)
            ? $configuration['database_tables']
            : [];
        $configuration['resolved_tables'] = [];
        foreach (self::TABLE_KEYS as $key) {
            $configuration['resolved_tables'][$key] = $prefix . (string)($mapping[$key] ?? $key);
        }
        return $configuration;
    }

    private function includePostfixAdminConfig(string $configFile): mixed
    {
        global $CONF;

        $CONF = [];
        require $configFile;
        return $CONF;
    }

    private function loadMessageServices(string $root, bool $delivery): void
    {
        $services = ['InvalidVacationConfiguration', 'MessageDataException', 'MessageInspectionResult', 'VacationMessageInspector'];
        if ($delivery) {
            array_push($services, 'VacationRepository', 'VacationReplyComposer', 'VacationTransport');
        }
        foreach ($services as $service) {
            $this->loadSupportClass($service, $root);
        }
    }

    private function loadSupportClass(string $name, ?string $root): void
    {
        $class = 'PostfixAdmin\\Model\\Vacation\\' . $name;
        if (class_exists($class, false)) {
            return;
        }
        $directories = [$this->projectRoot, $root];
        if (basename(__DIR__) === 'scripts') {
            $directories[] = dirname(__DIR__);
        }
        $directories = array_filter($directories);
        $relative = 'model/Vacation/' . $name . '.php';
        foreach (array_unique($directories) as $directory) {
            $file = $directory . '/' . $relative;
            if (is_file($file) && is_readable($file)) {
                require_once $file;
                if (class_exists($class, false)) {
                    return;
                }
            }
        }
        throw new ConfigurationException(
            "Cannot load {$relative}. Set [postfixadmin] root in vacation.ini "
            . 'or use --postfixadmin-root with the full PostfixAdmin installation.'
        );
    }

    /** @return array{values: array<string, mixed>, warnings: list<string>, obsoleteIntervals: bool} */
    public function loadVacationConfig(?string $path): array
    {
        if ($path === null) {
            return ['values' => [], 'warnings' => [], 'obsoleteIntervals' => false];
        }
        $parsed = @parse_ini_file($path, true, INI_SCANNER_RAW);
        if ($parsed === false) {
            throw new ConfigurationException("Invalid INI configuration: {$path}");
        }
        $warnings = [];
        $values = [];
        if (class_exists(VacationMessageInspector::class)) {
            $values['message_no_vacation_pattern'] = VacationMessageInspector::DEFAULT_NO_VACATION_PATTERN;
        }
        if (isset($parsed['postfixadmin']) && is_array($parsed['postfixadmin'])) {
            $values['postfixadmin_root'] = trim((string)($parsed['postfixadmin']['root'] ?? ''));
        } else {
            $warnings[] = 'missing [postfixadmin] section';
        }
        if (isset($parsed['database']) && is_array($parsed['database'])) {
            $mapping = [
                'type' => 'database_type',
                'host' => 'database_host',
                'port' => 'database_port',
                'socket' => 'database_socket',
                'name' => 'database_name',
                'user' => 'database_user',
                'password' => 'database_password',
            ];
            foreach ($mapping as $iniKey => $internalKey) {
                if (array_key_exists($iniKey, $parsed['database'])) {
                    $values[$internalKey] = (string)$parsed['database'][$iniKey];
                }
            }
        }
        if (isset($parsed['vacation'])
            && is_array($parsed['vacation'])
            && array_key_exists('domain', $parsed['vacation'])
        ) {
            $values['vacation_domain'] = (string)$parsed['vacation']['domain'];
        }
        if (isset($parsed['message']) && is_array($parsed['message'])) {
            $mapping = [
                'recipient_delimiter' => 'recipient_delimiter',
                'no_vacation_pattern' => 'message_no_vacation_pattern',
                'noreply_pattern' => 'message_noreply_pattern',
                'default_noreply_pattern' => 'message_default_noreply_pattern',
            ];
            foreach ($mapping as $iniKey => $internalKey) {
                if (array_key_exists($iniKey, $parsed['message'])) {
                    $values[$internalKey] = (string)$parsed['message'][$iniKey];
                }
            }
            if (array_key_exists('custom_noreply_pattern', $parsed['message'])) {
                $values['message_custom_noreply_pattern'] = filter_var(
                    $parsed['message']['custom_noreply_pattern'],
                    FILTER_VALIDATE_BOOL,
                    FILTER_NULL_ON_FAILURE,
                ) ?? false;
            }
        }
        if (isset($parsed['smtp']) && is_array($parsed['smtp'])) {
            $values['smtp_server'] = trim((string)($parsed['smtp']['server'] ?? 'localhost'));
            $values['smtp_server_port'] = $this->validPort($parsed['smtp']['port'] ?? 25);
            $values['smtp_helo'] = trim((string)($parsed['smtp']['helo'] ?? ''));
            $values['smtp_security'] = $this->normalizeSmtpSecurity($parsed['smtp']['security'] ?? 'none');
            $values['smtp_timeout'] = $this->validTimeout($parsed['smtp']['timeout'] ?? 120);
            $values['smtp_local_address'] = trim((string)($parsed['smtp']['local_address'] ?? ''));
            $values['smtp_username'] = (string)($parsed['smtp']['username'] ?? '');
            $values['smtp_password'] = (string)($parsed['smtp']['password'] ?? '');
            $values['sendmail_path'] = trim((string)($parsed['smtp']['sendmail'] ?? ''));
            $environmentPassword = getenv('VACATION_SMTP_PASSWORD');
            if (is_string($environmentPassword) && $environmentPassword !== '') {
                $values['smtp_password'] = $environmentPassword;
            }
        } else {
            $warnings[] = 'missing [smtp] section; localhost:25 defaults will be used';
            $values['smtp_server'] = 'localhost';
            $values['smtp_server_port'] = 25;
            $values['smtp_helo'] = '';
            $values['smtp_security'] = 'none';
            $values['smtp_timeout'] = 120;
            $values['smtp_local_address'] = '';
            $values['smtp_username'] = '';
            $values['smtp_password'] = '';
            $values['sendmail_path'] = '';
        }
        if (isset($parsed['reply']) && is_array($parsed['reply'])) {
            $values['reply_friendly_from'] = (string)($parsed['reply']['friendly_from'] ?? '');
            $values['reply_account_name'] = filter_var(
                $parsed['reply']['account_name'] ?? false,
                FILTER_VALIDATE_BOOL,
                FILTER_NULL_ON_FAILURE,
            ) ?? false;
            $values['reply_replace_from'] = (string)($parsed['reply']['replace_from'] ?? '<%From_Date>');
            $values['reply_replace_until'] = (string)($parsed['reply']['replace_until'] ?? '<%Until_Date>');
            $values['reply_date_format'] = (string)($parsed['reply']['date_format'] ?? 'Y-m-d');
        }
        if (isset($parsed['logging']) && is_array($parsed['logging'])) {
            $values['log_syslog'] = filter_var(
                $parsed['logging']['syslog'] ?? true,
                FILTER_VALIDATE_BOOL,
                FILTER_NULL_ON_FAILURE,
            ) ?? true;
            $values['log_level'] = $this->normalizeLogLevel($parsed['logging']['level'] ?? 'info');
            $values['log_file'] = trim((string)($parsed['logging']['file'] ?? ''));
            $values['log_file_enabled'] = filter_var(
                $parsed['logging']['file_enabled'] ?? false,
                FILTER_VALIDATE_BOOL,
                FILTER_NULL_ON_FAILURE,
            ) ?? false;
        } else {
            $values['log_syslog'] = true;
            $values['log_level'] = 'info';
            $values['log_file'] = '';
            $values['log_file_enabled'] = false;
        }
        return [
            'values' => $values,
            'warnings' => $warnings,
            'obsoleteIntervals' => is_array($parsed['reply_intervals'] ?? null),
        ];
    }

    /** @return array{values: array<string, bool|int|string>, warnings: list<string>} */
    public function loadLegacyConfig(string $path): array
    {
        $contents = file($path, FILE_IGNORE_NEW_LINES);
        if ($contents === false) {
            throw new RuntimeException("Could not read legacy configuration: {$path}");
        }
        $values = [];
        $warnings = [];
        foreach ($contents as $index => $line) {
            if (!preg_match('/^\s*\$([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*?)\s*;\s*(?:#.*)?$/', $line, $matches)) {
                continue;
            }
            try {
                $values[$matches[1]] = $this->parsePerlValue($matches[2]);
            } catch (RuntimeException $exception) {
                $warnings[] = 'line ' . ($index + 1) . ': ' . $exception->getMessage();
            }
        }
        return ['values' => $values, 'warnings' => $warnings];
    }

    public function isLegacyConfig(string $path): bool
    {
        if (!is_file($path)) {
            return false;
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        try {
            while (($line = fgets($handle)) !== false) {
                if (preg_match('/^\s*\$[A-Za-z_][A-Za-z0-9_]*\s*=.*;/', $line)) {
                    return true;
                }
            }
        } finally {
            fclose($handle);
        }
        return false;
    }

    /**
     * @param array<string, mixed> $smtpOptions
     * @param array<string, mixed> $messageOptions
     * @param array<string, mixed> $replyOptions
     * @param array<string, mixed> $loggingOptions
     */
    public function renderConfig(
        string $root,
        string $server,
        int $port,
        string $helo,
        array $smtpOptions = [],
        array $messageOptions = [],
        array $replyOptions = [],
        array $loggingOptions = [],
    ): string {
        $lines = [
            '# PostfixAdmin Virtual Vacation PHP configuration',
            '# Database settings and vacation_domain are inherited from PostfixAdmin.',
            '',
            '[postfixadmin]',
            'root = ' . $this->iniValue(str_replace('\\', '/', $root)),
            '',
            '[smtp]',
            'server = ' . $this->iniValue($server),
            "port = {$port}",
            'helo = ' . $this->iniValue($helo),
        ];
        $optional = [
            'security' => $this->normalizeSmtpSecurity($smtpOptions['security'] ?? 'none'),
            'timeout' => $this->validTimeout($smtpOptions['timeout'] ?? 120),
            'local_address' => trim((string)($smtpOptions['local_address'] ?? '')),
            'username' => (string)($smtpOptions['username'] ?? ''),
            'password' => (string)($smtpOptions['password'] ?? ''),
            'sendmail' => trim((string)($smtpOptions['sendmail'] ?? '')),
        ];
        if ($optional['security'] !== 'none') {
            $lines[] = 'security = ' . $this->iniValue($optional['security']);
        }
        if ($optional['timeout'] !== 120) {
            $lines[] = 'timeout = ' . $optional['timeout'];
        }
        foreach (['local_address', 'username', 'password', 'sendmail'] as $key) {
            if ($optional[$key] !== '') {
                $lines[] = $key . ' = ' . $this->iniValue((string)$optional[$key]);
            }
        }
        $messageValues = [
            'recipient_delimiter' => (string)($messageOptions['recipient_delimiter'] ?? ''),
            'no_vacation_pattern' => (string)($messageOptions['no_vacation_pattern'] ?? ''),
            'noreply_pattern' => (string)($messageOptions['noreply_pattern'] ?? ''),
            'default_noreply_pattern' => (string)($messageOptions['default_noreply_pattern'] ?? ''),
        ];
        $customNoReply = filter_var(
            $messageOptions['custom_noreply_pattern'] ?? false,
            FILTER_VALIDATE_BOOL,
        );
        if (array_filter($messageValues, static fn ($value) => $value !== '') !== [] || $customNoReply) {
            array_push($lines, '', '[message]');
            foreach ($messageValues as $key => $value) {
                if ($value !== '') {
                    $lines[] = $key . ' = ' . $this->iniValue($value);
                }
            }
            if ($customNoReply) {
                $lines[] = 'custom_noreply_pattern = true';
            }
        }
        $replyValues = [
            'friendly_from' => (string)($replyOptions['friendly_from'] ?? ''),
            'replace_from' => (string)($replyOptions['replace_from'] ?? ''),
            'replace_until' => (string)($replyOptions['replace_until'] ?? ''),
            'date_format' => (string)($replyOptions['date_format'] ?? ''),
        ];
        $accountName = filter_var($replyOptions['account_name'] ?? false, FILTER_VALIDATE_BOOL);
        if (array_filter($replyValues, static fn ($value) => $value !== '') !== [] || $accountName) {
            array_push($lines, '', '[reply]');
            foreach ($replyValues as $key => $value) {
                if ($value !== '') {
                    $lines[] = $key . ' = ' . $this->iniValue($value);
                }
            }
            if ($accountName) {
                $lines[] = 'account_name = true';
            }
        }
        $logSyslog = filter_var($loggingOptions['syslog'] ?? true, FILTER_VALIDATE_BOOL);
        $logFileEnabled = filter_var($loggingOptions['file_enabled'] ?? false, FILTER_VALIDATE_BOOL);
        array_push($lines, '', '[logging]');
        $lines[] = 'syslog = ' . ($logSyslog ? 'true' : 'false');
        $lines[] = 'level = ' . $this->iniValue($this->normalizeLogLevel($loggingOptions['level'] ?? 'info'));
        if ($logFileEnabled) {
            $lines[] = 'file_enabled = true';
            $lines[] = 'file = ' . $this->iniValue((string)($loggingOptions['file'] ?? '/var/log/vacation.log'));
        }
        $lines[] = '';
        return implode(PHP_EOL, $lines);
    }

    /** @param array<string, bool|string|null> $arguments */
    private function initConfig(array $arguments): int
    {
        $roots = $this->discoverPostfixAdminRoots($this->nullableString($arguments['postfixadmin_root']));
        $root = $this->choosePostfixAdminRoot($roots, (bool)$arguments['non_interactive']);
        $source = $this->loadPostfixAdminConfig($root);

        $this->write("PostfixAdmin configuration: {$root}/config.local.php" . PHP_EOL);
        $this->write('Database: ' . $this->normalizeDatabaseType($source['database_type'] ?? '')
            . ' / ' . ($source['database_name'] ?? '') . PHP_EOL);
        $this->write('Database host: ' . (($source['database_host'] ?? '') ?: 'local socket/default') . PHP_EOL);
        $this->write('Database user: ' . ($source['database_user'] ?? '') . PHP_EOL);
        $this->write('Database password: '
            . (($source['database_password'] ?? '') !== '' ? 'configured (hidden)' : 'empty') . PHP_EOL);
        $this->write('Vacation domain: ' . ($source['vacation_domain'] ?? '') . PHP_EOL);

        $legacy = [];
        $legacyPath = $this->nullableString($arguments['import_legacy']);
        if ($legacyPath !== null) {
            $legacyPath = $this->expandHome($legacyPath);
            if (!is_file($legacyPath)) {
                throw new RuntimeException("Legacy configuration not found: {$legacyPath}");
            }
            $loaded = $this->loadLegacyConfig($legacyPath);
            $legacy = $loaded['values'];
            $this->write("Legacy configuration: {$legacyPath}" . PHP_EOL);
            foreach ($loaded['warnings'] as $warning) {
                $this->writeError("WARNING: {$warning}" . PHP_EOL);
            }
        }

        $nonInteractive = (bool)$arguments['non_interactive'];
        $server = $this->promptValue('SMTP server', (string)($legacy['smtp_server'] ?? 'localhost'), $nonInteractive);
        $port = $this->validPort(
            $this->promptValue('SMTP port', (string)($legacy['smtp_server_port'] ?? 25), $nonInteractive)
        );
        $defaultHelo = (string)($legacy['smtp_helo'] ?? $this->detectedFqdn() ?? 'localhost.localdomain');
        $helo = $this->promptValue('SMTP HELO', $defaultHelo, $nonInteractive);
        $smtpOptions = [
            'security' => $legacy['smtp_ssl'] ?? 'none',
            'timeout' => $legacy['smtp_timeout'] ?? 120,
            'local_address' => $legacy['smtp_client'] ?? '',
            'username' => $legacy['smtp_authid'] ?? '',
            'password' => $legacy['smtp_authpwd'] ?? '',
            'sendmail' => $legacy['sendmail_bin'] ?? '',
        ];
        $messageOptions = [
            'recipient_delimiter' => $legacy['recipient_delimiter'] ?? '',
            'no_vacation_pattern' => $legacy['no_vacation_pattern'] ?? '',
            'custom_noreply_pattern' => $legacy['custom_noreply_pattern'] ?? false,
            'noreply_pattern' => $legacy['noreply_pattern'] ?? '',
            'default_noreply_pattern' => $legacy['default_noreply_pattern'] ?? '',
        ];
        $replyOptions = [
            'friendly_from' => $legacy['friendly_from'] ?? '',
            'account_name' => $legacy['accountname_check'] ?? false,
            'replace_from' => $legacy['replace_from'] ?? '',
            'replace_until' => $legacy['replace_until'] ?? '',
            'date_format' => isset($legacy['date_format'])
                ? $this->perlDateFormatToPhp((string)$legacy['date_format'])
                : '',
        ];
        $legacyLogLevel = (int)($legacy['log_level'] ?? 1);
        $loggingOptions = [
            'syslog' => $legacy['syslog'] ?? true,
            'level' => $legacyLogLevel >= 2 ? 'debug' : ($legacyLogLevel === 1 ? 'info' : 'error'),
            'file_enabled' => $legacy['log_to_file'] ?? false,
            'file' => $legacy['logfile'] ?? '/var/log/vacation.log',
        ];
        $destination = $this->expandHome(
            $this->nullableString($arguments['config']) ?? '/etc/postfixadmin/vacation.ini'
        );
        if ($legacyPath !== null && $this->samePath($destination, $legacyPath)) {
            throw new RuntimeException('The PHP configuration destination cannot be the legacy Perl configuration');
        }
        if (is_file($destination) && $this->isLegacyConfig($destination)) {
            throw new RuntimeException(
                'Refusing to overwrite a Perl vacation.conf; use a separate vacation.ini path'
            );
        }
        if (file_exists($destination) && !(bool)$arguments['force']) {
            throw new RuntimeException("Configuration already exists: {$destination}; use --force to replace it");
        }
        $directory = dirname($destination);
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException("Could not create configuration directory: {$directory}");
        }
        $this->writeConfigurationFile(
            $destination,
            $this->renderConfig(
                $root,
                $server,
                $port,
                $helo,
                $smtpOptions,
                $messageOptions,
                $replyOptions,
                $loggingOptions,
            ),
        );
        $this->write("Created: {$destination}" . PHP_EOL);
        $this->write('Review the file owner and group for the service user configured in Postfix master.cf.' . PHP_EOL);
        $this->write("Next: run vacation.php --check --config {$destination}" . PHP_EOL);
        return 0;
    }

    private function writeConfigurationFile(string $destination, string $contents): void
    {
        $temporary = tempnam(dirname($destination), '.vacation.ini.');
        if ($temporary === false) {
            throw new RuntimeException("Could not create a temporary configuration file for {$destination}");
        }
        try {
            if (!chmod($temporary, 0600)) {
                throw new RuntimeException("Could not protect temporary configuration file: {$temporary}");
            }
            if (file_put_contents($temporary, $contents, LOCK_EX) === false) {
                throw new RuntimeException("Could not write configuration: {$destination}");
            }
            if (!chmod($temporary, 0640)) {
                throw new RuntimeException("Could not set mode 0640 on configuration: {$destination}");
            }
            clearstatcache(true, $temporary);
            if (PHP_OS_FAMILY !== 'Windows') {
                $mode = fileperms($temporary);
                if ($mode === false || ($mode & 0777) !== 0640) {
                    throw new RuntimeException("Configuration mode is not 0640: {$destination}");
                }
            }
            if (!rename($temporary, $destination)) {
                throw new RuntimeException("Could not install configuration atomically: {$destination}");
            }
            $temporary = '';
        } finally {
            if ($temporary !== '' && is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /**
     * @param array<string, mixed> $configuration
     * @param list<CheckResult> $results
     */
    public function checkDependencies(array $configuration, array &$results): bool
    {
        $ok = true;
        $runtimeVersion = phpversion();
        if (version_compare($runtimeVersion, '8.2.0', '<')) {
            $detail = $runtimeVersion . '; PHP 8.2 or newer is required';
            $results[] = new CheckResult('PHP', 'Version', 'FAILED', $detail);
            $ok = false;
        } else {
            $results[] = new CheckResult('PHP', 'Version', 'OK', $runtimeVersion);
        }
        foreach (['mbstring' => 'required by mailparse', 'mailparse' => 'MIME message parser'] as $extension => $reason) {
            if (extension_loaded($extension)) {
                $results[] = new CheckResult('Dependencies', $extension, 'OK', $reason);
            } else {
                $results[] = new CheckResult('Dependencies', $extension, 'MISSING', $reason);
                $ok = false;
            }
        }
        if (trim((string)($configuration['sendmail_path'] ?? '')) !== '') {
            if (function_exists('proc_open')) {
                $results[] = new CheckResult('Dependencies', 'proc_open', 'OK', 'sendmail transport');
            } else {
                $results[] = new CheckResult('Dependencies', 'proc_open', 'MISSING', 'sendmail transport');
                $ok = false;
            }
        } elseif (trim((string)($configuration['smtp_server'] ?? 'localhost')) === '') {
            if (function_exists('dns_get_record')) {
                $results[] = new CheckResult('Dependencies', 'dns_get_record', 'OK', 'dynamic MX delivery');
            } else {
                $results[] = new CheckResult('Dependencies', 'dns_get_record', 'MISSING', 'dynamic MX delivery');
                $ok = false;
            }
        }
        if (trim((string)($configuration['sendmail_path'] ?? '')) === ''
            && ($configuration['smtp_security'] ?? 'none') !== 'none'
        ) {
            if (extension_loaded('openssl')) {
                $results[] = new CheckResult('Dependencies', 'openssl', 'OK', 'SMTP TLS support');
            } else {
                $results[] = new CheckResult('Dependencies', 'openssl', 'MISSING', 'SMTP TLS support');
                $ok = false;
            }
        }
        if (!extension_loaded('pdo')) {
            $results[] = new CheckResult('Dependencies', 'PDO', 'MISSING', 'database abstraction');
            return false;
        }
        $results[] = new CheckResult('Dependencies', 'PDO', 'OK', 'database abstraction');

        $type = $this->normalizeDatabaseType($configuration['database_type'] ?? '');
        if ($type === '') {
            $results[] = new CheckResult(
                'Dependencies',
                'Database driver',
                'NOT TESTED',
                'database type is unavailable because PostfixAdmin configuration was not loaded',
            );
            return false;
        }
        $driver = ['mysql' => 'mysql', 'postgresql' => 'pgsql', 'sqlite' => 'sqlite'][$type] ?? null;
        if ($driver === null) {
            $results[] = new CheckResult('Dependencies', 'PDO driver', 'MISSING', "unsupported database type: {$type}");
            return false;
        }
        if (in_array($driver, PDO::getAvailableDrivers(), true)) {
            $results[] = new CheckResult('Dependencies', "pdo_{$driver}", 'OK', "{$type} database driver");
        } else {
            $results[] = new CheckResult('Dependencies', "pdo_{$driver}", 'MISSING', "{$type} database driver");
            $ok = false;
        }
        return $ok;
    }

    /** @param array<string, mixed> $configuration */
    public function connectDatabase(array $configuration): PDO
    {
        $type = $this->normalizeDatabaseType($configuration['database_type'] ?? '');
        $host = (string)($configuration['database_host'] ?? '');
        $port = (string)($configuration['database_port'] ?? '');
        $socket = (string)($configuration['database_socket'] ?? '');
        $name = (string)($configuration['database_name'] ?? '');
        $user = (string)($configuration['database_user'] ?? '');
        $password = (string)($configuration['database_password'] ?? '');
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ];

        if ($type === 'mysql') {
            $dsn = $socket !== '' ? "mysql:unix_socket={$socket}" : 'mysql:host=' . ($host ?: 'localhost');
            if ($port !== '') {
                $dsn .= ";port={$port}";
            }
            $dsn .= ";dbname={$name};charset=utf8mb4";
            if (filter_var($configuration['database_use_ssl'] ?? false, FILTER_VALIDATE_BOOL)) {
                $mysqlAttributePrefix = class_exists(\Pdo\Mysql::class) ? \Pdo\Mysql::class . '::ATTR_' : PDO::class . '::MYSQL_ATTR_';
                $options[constant($mysqlAttributePrefix . 'SSL_KEY')] = (string)($configuration['database_ssl_key'] ?? '');
                $options[constant($mysqlAttributePrefix . 'SSL_CA')] = (string)($configuration['database_ssl_ca'] ?? '');
                $options[constant($mysqlAttributePrefix . 'SSL_CAPATH')] = (string)($configuration['database_ssl_ca_path'] ?? '');
                $options[constant($mysqlAttributePrefix . 'SSL_CERT')] = (string)($configuration['database_ssl_cert'] ?? '');
                $options[constant($mysqlAttributePrefix . 'SSL_CIPHER')] = (string)($configuration['database_ssl_cipher'] ?? '');
                $options[constant($mysqlAttributePrefix . 'SSL_VERIFY_SERVER_CERT')] = filter_var(
                    $configuration['database_ssl_verify_server_cert'] ?? true,
                    FILTER_VALIDATE_BOOL,
                );
            }
        } elseif ($type === 'postgresql') {
            $dsn = "pgsql:dbname={$name}";
            if ($host !== '') {
                $dsn .= ";host={$host}";
            }
            if ($port !== '') {
                $dsn .= ";port={$port}";
            }
        } elseif ($type === 'sqlite') {
            $dsn = "sqlite:{$name}";
            $user = '';
            $password = '';
        } else {
            throw new ConfigurationException('Unsupported database type: ' . ($type ?: '(empty)'));
        }

        return new PDO($dsn, $user, $password, $options);
    }

    /** @param array<string, mixed> $configuration */
    private function databaseDependenciesAvailable(array $configuration): bool
    {
        if (!extension_loaded('pdo')) {
            return false;
        }
        $type = $this->normalizeDatabaseType($configuration['database_type'] ?? '');
        $driver = ['mysql' => 'mysql', 'postgresql' => 'pgsql', 'sqlite' => 'sqlite'][$type] ?? null;
        return $driver !== null && in_array($driver, PDO::getAvailableDrivers(), true);
    }

    /**
     * @param array<string, mixed> $configuration
     * @param list<CheckResult> $results
     */
    private function checkDatabase(array $configuration, bool $dependenciesOk, array &$results): void
    {
        if ($this->normalizeDatabaseType($configuration['database_type'] ?? '') === '') {
            $results[] = new CheckResult(
                'Database',
                'Connection',
                'NOT TESTED',
                'PostfixAdmin database configuration was not loaded',
            );
            return;
        }
        if (!$dependenciesOk) {
            $results[] = new CheckResult('Database', 'Connection', 'NOT TESTED', 'the required PDO driver is missing');
            return;
        }
        try {
            $database = $this->connectDatabase($configuration);
            $results[] = new CheckResult('Database', 'Connection', 'OK');
            $tables = is_array($configuration['resolved_tables'] ?? null)
                ? $configuration['resolved_tables']
                : array_combine(self::TABLE_KEYS, self::TABLE_KEYS);
            foreach (self::TABLE_KEYS as $key) {
                $table = (string)($tables[$key] ?? $key);
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_$]*$/', $table)) {
                    $results[] = new CheckResult('Database', "Table {$key}", 'FAILED', "unsafe identifier: {$table}");
                    continue;
                }
                $quoted = $this->quoteIdentifier($table, $this->normalizeDatabaseType($configuration['database_type'] ?? ''));
                try {
                    $database->query("SELECT 1 FROM {$quoted} LIMIT 1");
                    $results[] = new CheckResult('Database', "Table {$key}", 'OK', $table);
                } catch (Throwable $exception) {
                    $results[] = new CheckResult('Database', "Table {$key}", 'FAILED', $exception->getMessage());
                }
            }
        } catch (Throwable $exception) {
            $results[] = new CheckResult('Database', 'Connection', 'FAILED', $exception->getMessage());
        }
    }

    /** @param list<CheckResult> $results */
    private function checkSmtp(array $configuration, array &$results): void
    {
        $sendmail = trim((string)($configuration['sendmail_path'] ?? ''));
        if ($sendmail !== '') {
            $results[] = str_starts_with($sendmail, '/') && is_executable($sendmail)
                ? new CheckResult('Delivery', 'sendmail', 'OK', $sendmail)
                : new CheckResult('Delivery', 'sendmail', 'FAILED', 'an absolute executable path is required');
            return;
        }
        $server = (string)($configuration['smtp_server'] ?? 'localhost');
        if ($server === '') {
            $results[] = new CheckResult('Delivery', 'SMTP', 'OK', 'MX lookup selected at delivery time');
            return;
        }
        $port = $this->validPort($configuration['smtp_server_port'] ?? 25);
        $security = $this->normalizeSmtpSecurity($configuration['smtp_security'] ?? 'none');
        $helo = trim((string)($configuration['smtp_helo'] ?? '')) ?: $this->detectedFqdn();
        if ($helo === null || !$this->validHelo($helo)) {
            $results[] = new CheckResult('Delivery', 'SMTP', 'FAILED', 'a valid configured or detected HELO is required');
            return;
        }
        try {
            $socket = $this->smtpConnect($configuration, $helo);
            try {
                [$code, $response] = $this->smtpCommand($socket, 'NOOP');
            } finally {
                $this->smtpQuit($socket);
            }
            if ($code >= 200 && $code < 400) {
                $results[] = new CheckResult('Delivery', 'SMTP', 'OK', "{$server}:{$port} ({$security})");
                return;
            }
            $results[] = new CheckResult('Delivery', 'SMTP', 'FAILED', "NOOP returned {$code}: {$response}");
        } catch (Throwable $exception) {
            $results[] = new CheckResult('Delivery', 'SMTP', 'FAILED', "{$server}:{$port}: {$exception->getMessage()}");
        }
    }

    /**
     * @param array<string, mixed> $configuration
     * @param list<CheckResult> $results
     */
    private function checkLogging(array $configuration, array &$results): void
    {
        if (empty($configuration['log_file_enabled'])) {
            return;
        }
        $path = trim((string)($configuration['log_file'] ?? ''));
        $writable = $path !== '' && (is_file($path) ? is_writable($path) : is_writable(dirname($path)));
        $results[] = $writable
            ? new CheckResult('Logging', 'File', 'OK', $path)
            : new CheckResult('Logging', 'File', 'FAILED', $path !== '' ? $path : 'logging.file is empty');
    }

    private function repairIni(string $path, bool $intervals, ?string $domain): void
    {
        // Keep the inode so that ownership, permissions and ACLs survive the upgrade.
        $file = @fopen($path, 'r+b');
        if (!$file) {
            throw new ConfigurationException("Cannot update {$path}");
        }
        try {
            if (!flock($file, LOCK_EX)) {
                throw new ConfigurationException("Cannot lock {$path}");
            }
            $original = stream_get_contents($file);
            $expected = $original === false ? false : @parse_ini_string($original, true, INI_SCANNER_RAW);
            if ($expected === false) {
                throw new ConfigurationException('Configuration changed. Run --check again.');
            }
            $updated = $original;
            if ($intervals) {
                unset($expected['reply_intervals']);
                $updated = preg_replace('/^\h*\[reply_intervals\][^\n]*(?:\n(?!\h*\[)[^\n]*)*\n?/m', '', $updated);
            }
            if ($domain !== null && $updated !== null) {
                $expected['vacation']['domain'] = $domain;
                $updated = preg_replace_callback('/^\h*\[vacation\][^\n]*(?:\n(?!\h*\[)[^\n]*)*/m',
                    fn ($match) => preg_replace('/^\h*domain\h*=[^\r\n]*/m', 'domain = "'.$domain.'"', $match[0]) ?? throw new ConfigurationException('Cannot update Vacation domain'),
                    $updated);
            }
            if ($updated === null || @parse_ini_string($updated, true, INI_SCANNER_RAW) !== $expected) {
                throw new ConfigurationException('Cannot safely update vacation.ini. Review it manually.');
            }
            $replace = function (string $contents) use ($file, $path): void {
                $error = "Cannot save {$path}";
                if (!rewind($file)) {
                    throw new ConfigurationException($error);
                }
                $this->writeAll($file, $contents, $error);
                if (!fflush($file) || !ftruncate($file, strlen($contents))) {
                    throw new ConfigurationException($error);
                }
            };
            try {
                $replace($updated);
            } catch (Throwable $exception) {
                $replace($original);
                throw $exception;
            }
        } finally {
            fclose($file);
        }
    }

    /** @param array<string, bool|string|null> $arguments */
    private function runCheck(array $arguments, bool $dependenciesOnly): int
    {
        $results = [];
        $settings = $this->resolveSettings($arguments, diagnostics: true);
        $configuration = $settings['values'];
        $root = $settings['root'];
        $postfixAdmin = $settings['pfa'];
        $path = $settings['path'];
        if ($path !== null) {
            $results[] = new CheckResult('Configuration', 'Vacation config', 'OK', $path);
        } elseif (!$dependenciesOnly) {
            $results[] = new CheckResult('Configuration', 'Vacation config', 'OK', 'Using PostfixAdmin defaults without vacation.ini');
        }
        foreach ($settings['warnings'] as $warning) {
            $results[] = new CheckResult('Configuration', 'Parse warning', 'WARNING', $warning);
        }
        $results[] = $postfixAdmin !== null
            ? new CheckResult('Configuration', 'PostfixAdmin config', 'OK', "{$root}/config.local.php")
            : new CheckResult('Configuration', 'PostfixAdmin config', 'FAILED', $settings['error']);

        if (!$dependenciesOnly) {
            $configuredDomain = trim((string)($configuration['vacation_domain'] ?? ''));
            $vacationDomain = trim((string)($postfixAdmin['vacation_domain'] ?? $configuredDomain));
            $domainChanged = $configuredDomain !== $vacationDomain;
            $results[] = $vacationDomain !== ''
                ? new CheckResult('Configuration', 'Vacation domain', 'OK', $vacationDomain)
                : new CheckResult(
                    'Configuration',
                    'Vacation domain',
                    'MISSING',
                    'set vacation_domain in PostfixAdmin or [vacation] domain in vacation.ini',
                );
        }

        $this->checkDependencies($configuration, $results);
        if (!$dependenciesOnly && ($postfixAdmin !== null || $settings['path'] !== null)) {
            $this->checkDatabase($configuration, $this->databaseDependenciesAvailable($configuration), $results);
            $this->checkSmtp($configuration, $results);
            $this->checkLogging($configuration, $results);
        }

        $migration = null;
        if (!$dependenciesOnly && $postfixAdmin !== null) {
            try {
                $this->loadSupportClass('PostfixCommand', $root);
                $this->loadSupportClass('VacationPipe', $root);
                $pipe = new VacationPipe(approveAccess: function (string $user, string $permissions, string $path) use ($arguments): bool {
                    $this->write("Proposed ACL: setfacl -m u:{$user}:{$permissions} {$path}" . PHP_EOL);
                    return $this->confirm('Grant the pipe account this access?', (bool)$arguments['non_interactive']);
                });
                $migration = $pipe->migration($settings['path'], $root);
                if ($migration !== null) {
                    $results[] = new CheckResult('Postfix', 'Legacy path', 'WARNING', $migration['source'] . ' -> ' . $migration['target']);
                    if ($arguments['fix'] && !$this->confirmMigration($migration, $arguments['non_interactive'])) {
                        $this->write("Migration declined. Running read-only checks." . PHP_EOL);
                        $arguments['fix'] = false;
                    }
                }
            } catch (Throwable $exception) {
                $arguments['fix'] = false;
                $results[] = new CheckResult('Postfix', 'Migration preflight', 'FAILED', $exception->getMessage());
            }
        }

        if (!$dependenciesOnly && $path !== null && $settings['obsoleteIntervals']) {
            if ($arguments['fix'] && $postfixAdmin !== null) {
                try {
                    $this->repairIni($path, true, null);
                    $results[] = new CheckResult('Configuration', 'Reply intervals', 'OK', "Removed obsolete [reply_intervals] from {$path}");
                } catch (Throwable $exception) {
                    $arguments['fix'] = false;
                    $results[] = new CheckResult('Configuration', 'Reply intervals', 'FAILED', $exception->getMessage());
                }
            } else {
                $results[] = new CheckResult('Configuration', 'Reply intervals', 'FAILED', "Obsolete [reply_intervals] in {$path}. Run --fix to remove it.");
            }
        }

        $mapVerified = false;
        if (!$dependenciesOnly && $postfixAdmin !== null && $vacationDomain !== ''
            && $this->normalizeDatabaseType($configuration['database_type'] ?? 'mysql') !== 'mysql'
        ) {
            $results[] = new CheckResult('Postfix', 'Transport map', 'NOT TESTED', 'Verify non-MySQL routing manually. No map or service changes made.');
        } elseif (!$dependenciesOnly && $postfixAdmin !== null && $vacationDomain !== '') {
            try {
                if ($domainChanged && !$arguments['fix']) {
                    throw new ConfigurationException('Vacation domain differs in vacation.ini. Run --fix to synchronize with PostfixAdmin.');
                }
                $this->loadSupportClass('PostfixCommand', $root);
                $this->loadSupportClass('VacationTransportMap', $root);
                $map = new VacationTransportMap();
                $details = $map->check(
                    $vacationDomain,
                    $arguments['fix'],
                    fn () => $this->connectDatabase($configuration),
                    $postfixAdmin['resolved_tables']['alias_domain'] ?? 'alias_domain',
                    $postfixAdmin['resolved_tables']['alias'] ?? 'alias',
                );
                if ($domainChanged && $path !== null) {
                    $this->repairIni($path, false, $vacationDomain);
                    $details .= ". Updated vacation.ini domain to {$vacationDomain}";
                }
                $mapVerified = true;
                $results[] = new CheckResult('Postfix', 'Transport map', 'OK', $details);
            } catch (Throwable $exception) {
                $results[] = new CheckResult('Postfix', 'Transport map', 'FAILED', $exception->getMessage());
            }
        }

        if (isset($pipe)) {
            try {
                $fix = $arguments['fix'] && $mapVerified;
                $service = $fix && $migration !== null
                    ? $pipe->migrate($migration, $settings['path'], $root)
                    : $pipe->service($settings['path'], $root, $fix, $this->nullableString($arguments['pipe_user']));
                $results[] = new CheckResult('Postfix', 'Vacation pipe', $service['warning'] ? 'WARNING' : 'OK',
                    trim($service['detail'] . ' ' . $service['warning']));
            } catch (Throwable $exception) {
                $results[] = new CheckResult('Postfix', 'Vacation pipe', 'FAILED', $exception->getMessage());
            }
            // Postfix only recognizes per-transport settings once the service exists.
            if (!isset($service)) {
                $results[] = new CheckResult('Postfix', 'Recipient limit', 'NOT TESTED', 'verify the Vacation pipe first');
            } else {
                try {
                    $results[] = new CheckResult('Postfix', 'Recipient limit', 'OK', $pipe->recipientLimit($fix));
                } catch (Throwable $exception) {
                    $results[] = new CheckResult('Postfix', 'Recipient limit', 'FAILED', $exception->getMessage());
                }
            }
        }

        $this->write('PostfixAdmin Virtual Vacation - system check' . PHP_EOL . PHP_EOL);
        $this->printResults($results);
        $failed = false;
        foreach ($results as $result) {
            if (in_array($result->status, ['FAILED', 'MISSING'], true)) {
                $failed = true;
                break;
            }
        }
        $this->write(PHP_EOL . 'Result: ' . ($failed ? 'FAILED' : 'OK') . PHP_EOL);
        return $failed ? 1 : 0;
    }

    private function confirmMigration(array $plan, bool $nonInteractive): bool
    {
        $this->write("Current master.cf: {$plan['entry']}" . PHP_EOL);
        $this->write("Proposed master.cf: {$plan['candidate']}" . PHP_EOL);
        if ($plan['fingerprint'] !== null) {
            $this->write("Delete {$plan['source']} after verifying master.cf. No backup or link will be created. Reload Postfix immediately after migration." . PHP_EOL);
        }
        if (str_ends_with($plan['source'], '.pl')) {
            $this->write('The Perl script and settings will remain unchanged. Verify PHP settings before switching.' . PHP_EOL);
        }
        return $this->confirm('Apply transport repairs and migrate this service?', $nonInteractive);
    }

    private function confirm(string $question, bool $nonInteractive): bool
    {
        if ($nonInteractive) {
            return false;
        }
        $this->write($question . ' [y/N] ');
        $answer = fgets($this->input);
        return $answer !== false && in_array(strtolower(trim($answer)), ['yes', 'y', 'si', 'sí', 's'], true);
    }

    /** @param array<string, bool|string|null> $arguments */
    private function runTest(array $arguments): int
    {
        $configuration = $this->resolveSettings($arguments, smtpOnly: true)['values'];
        $server = (string)($configuration['smtp_server'] ?? 'localhost');
        if ($server === '') {
            throw new ConfigurationException(
                '--test requires a configured SMTP server; dynamic MX delivery is message-specific'
            );
        }
        $port = $this->validPort($configuration['smtp_server_port'] ?? 25);
        $helo = $this->resolveSmtpHelo($configuration);
        $sender = $this->prompt('MAIL FROM', $this->defaultTestSender($helo));
        if (!$this->validEmailAddress($sender)) {
            throw new UsageException('Invalid test sender address');
        }
        $recipient = $this->prompt('RCPT TO');
        if (!$this->validEmailAddress($recipient)) {
            throw new UsageException('Invalid test recipient address');
        }

        $this->write("Sending test message from {$sender} to {$recipient} using {$server}:{$port}..." . PHP_EOL);
        $socket = $this->smtpConnect($configuration, $helo);
        try {
            $this->smtpExpect($this->smtpCommand($socket, "MAIL FROM:<{$sender}>"), [250], 'MAIL FROM');
            $this->smtpExpect($this->smtpCommand($socket, "RCPT TO:<{$recipient}>"), [250, 251], 'RCPT TO');
            $this->smtpExpect($this->smtpCommand($socket, 'DATA'), [354], 'DATA');
            $message = $this->testMessage($sender, $recipient, $helo, $server, $port);
            $message = preg_replace('/(?m)^\./', '..', $message) ?? $message;
            $this->writeAll(
                $socket,
                str_replace("\n", "\r\n", str_replace("\r\n", "\n", $message)) . "\r\n.\r\n",
                'Could not write the test message to SMTP',
            );
            $this->smtpExpect($this->smtpReadResponse($socket), [250], 'message body');
        } finally {
            $this->smtpQuit($socket);
        }
        $this->write('Test message sent successfully.' . PHP_EOL);
        return 0;
    }

    /** @param array<string, bool|string|null> $arguments */
    private function runTransport(array $arguments): int
    {
        $envelopeSender = $this->nullableString($arguments['envelope_sender']);
        $envelopeRecipient = $this->nullableString($arguments['recipient']);
        if ($envelopeSender === null || $envelopeRecipient === null) {
            throw new UsageException('Vacation transport requires -f sender -- recipient');
        }
        $configuration = $this->runtimeConfiguration($arguments);
        try {
            $inspection = (new VacationMessageInspector())->inspectStream(
                $this->input,
                $envelopeSender,
                $envelopeRecipient,
                $configuration,
            );
            $testMode = in_array(strtolower((string)($arguments['transport_test'] ?? '')), ['1', 'true', 'yes'], true);
            $transport = new VacationTransport(fn () => new VacationRepository(
                $this->connectDatabase($configuration),
                $configuration['resolved_tables'] ?? [],
                $this->normalizeDatabaseType($configuration['database_type'] ?? ''),
            ));
            $transport->process(
                $inspection,
                $configuration,
                function (string $from, string $to, string $message) use ($configuration, $testMode): void {
                    if ($testMode) {
                        $this->write($message);
                        return;
                    }
                    $sendmail = trim((string)($configuration['sendmail_path'] ?? ''));
                    if ($sendmail !== '') {
                        $this->deliverWithSendmail($sendmail, $from, $to, $message);
                    } else {
                        $this->deliverWithSmtp($this->resolveDeliveryConfiguration($configuration, $from), $from, $to, $message);
                    }
                },
                function (string $level, string $message) use ($configuration, $testMode): void {
                    if ($testMode && $level === 'info') {
                        $message = 'Transport test generated a Vacation reply without delivery';
                    }
                    $this->log($configuration, $level, $message);
                },
            );
            return 0;
        } catch (Throwable $exception) {
            try {
                $this->log($configuration, 'error', $exception->getMessage());
            } catch (Throwable) {
                // Preserve the original transport failure for Postfix.
            }
            throw $exception;
        }
    }

    /**
     * Resolve the optional transport overrides once, before loading message services.
     * An explicitly selected file must never silently fall back to default credentials.
     *
     * @return array{path:?string,root:?string,pfa:?array,values:array,warnings:array,error:string,obsoleteIntervals:bool}
     */
    private function resolveSettings(array $arguments, bool $diagnostics = false, bool $smtpOnly = false): array
    {
        $explicit = $this->nullableString($arguments['config']);
        $path = $this->findVacationConfig($explicit);
        if ($explicit !== null && $path === null) {
            throw new ConfigurationException("Vacation configuration not found: {$explicit}");
        }
        $override = $this->nullableString($arguments['postfixadmin_root']);
        $loaded = $this->loadVacationConfig($path);
        $root = null;
        $pfa = null;
        $error = '';
        // An existing INI is sufficient for standalone SMTP tests.
        if (!$smtpOnly || $path === null) {
            try {
                $requested = $override ?? ($loaded['values']['postfixadmin_root'] ?? null);
                $root = $this->choosePostfixAdminRoot($this->discoverPostfixAdminRoots($requested), true);
                $pfa = $this->loadPostfixAdminConfig($root);
            } catch (Throwable $exception) {
                if (!$diagnostics) {
                    throw $exception;
                }
                $error = $exception->getMessage();
            }
            if ($path === null && $pfa !== null) {
                $configured = trim((string)($pfa['vacation_config'] ?? ''));
                if ($configured !== '' && ($path = $this->findVacationConfig($configured)) !== null) {
                    $loaded = $this->loadVacationConfig($path);
                    $target = $this->nullableString($loaded['values']['postfixadmin_root'] ?? null);
                    if ($override === null && $target !== null
                        && $this->choosePostfixAdminRoot($this->discoverPostfixAdminRoots($target), true) !== $root
                    ) {
                        throw new ConfigurationException('vacation_config points to a different PostfixAdmin installation');
                    }
                }
            }
        }
        $warnings = $loaded['warnings'];
        if (!$diagnostics) {
            foreach ($warnings as $warning) {
                $this->writeError("WARNING: {$warning}" . PHP_EOL);
            }
        }
        // Administrative SMTP credentials are not the pipe account's credentials.
        $values = $pfa ?? [];
        unset($values['smtp_username'], $values['smtp_password'], $values['admin_smtp_password']);
        if ($path === null) {
            $values['smtp_server'] = 'localhost';
            $values['smtp_server_port'] = 25;
            $values['smtp_helo'] = $this->detectedFqdn() ?? 'localhost.localdomain';
        }
        $values = array_replace($values, $loaded['values']);
        $obsoleteIntervals = $loaded['obsoleteIntervals'];
        return compact('obsoleteIntervals', 'path', 'root', 'pfa', 'values', 'warnings', 'error');
    }

    /** @param array<string, bool|string|null> $arguments @return array<string, mixed> */
    private function runtimeConfiguration(array $arguments, bool $delivery = true): array
    {
        $settings = $this->resolveSettings($arguments);
        $this->loadMessageServices($settings['root'], $delivery);
        $configuration = $settings['values'];
        if (trim((string)($configuration['vacation_domain'] ?? '')) === '') {
            throw new ConfigurationException('vacation_domain is required for Vacation transport');
        }
        return $configuration;
    }

    /** @param array<string, mixed> $configuration @return array<string, mixed> */
    private function resolveDeliveryConfiguration(array $configuration, string $vacationAddress): array
    {
        $server = trim((string)($configuration['smtp_server'] ?? 'localhost'));
        if ($server !== '') {
            $configuration['smtp_server'] = $server;
            if (strcasecmp($server, 'localhost') !== 0
                && strcasecmp(trim((string)($configuration['smtp_local_address'] ?? '')), 'localhost') === 0
            ) {
                $configuration['smtp_local_address'] = '';
            }
            return $configuration;
        }
        [, $domain] = explode('@', $vacationAddress, 2);
        $records = dns_get_record($domain, DNS_MX);
        if (!is_array($records) || $records === []) {
            throw new RuntimeException("No MX record found for {$domain}");
        }
        usort($records, static fn ($left, $right) => ($left['pri'] ?? 0) <=> ($right['pri'] ?? 0));
        $target = rtrim((string)($records[0]['target'] ?? ''), '.');
        if ($target === '') {
            throw new RuntimeException("No usable MX target found for {$domain}");
        }
        $configuration['smtp_server'] = $target;
        if (strcasecmp(trim((string)($configuration['smtp_local_address'] ?? '')), 'localhost') === 0) {
            $configuration['smtp_local_address'] = '';
        }
        return $configuration;
    }

    /** @param array<string, mixed> $configuration */
    private function deliverWithSmtp(
        array $configuration,
        string $sender,
        string $recipient,
        string $message,
    ): void {
        $helo = $this->resolveSmtpHelo($configuration, false);
        $socket = $this->smtpConnect($configuration, $helo);
        try {
            $this->smtpExpect($this->smtpCommand($socket, "MAIL FROM:<{$sender}>"), [250], 'MAIL FROM');
            $this->smtpExpect($this->smtpCommand($socket, "RCPT TO:<{$recipient}>"), [250, 251], 'RCPT TO');
            $this->smtpExpect($this->smtpCommand($socket, 'DATA'), [354], 'DATA');
            $message = preg_replace('/(?m)^\./', '..', $message) ?? $message;
            $this->writeAll(
                $socket,
                rtrim($message, "\r\n") . "\r\n.\r\n",
                'Could not write the Vacation message to SMTP',
            );
            $this->smtpExpect($this->smtpReadResponse($socket), [250], 'message body');
        } finally {
            $this->smtpQuit($socket);
        }
    }

    private function deliverWithSendmail(string $path, string $sender, string $recipient, string $message): void
    {
        if (!str_starts_with($path, '/') || !is_executable($path)) {
            throw new ConfigurationException('sendmail must be an absolute executable path');
        }
        if (!function_exists('proc_open')) {
            throw new ConfigurationException('The proc_open function is required for sendmail delivery');
        }
        $process = proc_open(
            [$path, '-f', $sender, $recipient],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException("Could not execute sendmail: {$path}");
        }
        $this->writeAll($pipes[0], $message, 'Could not write the Vacation message to sendmail');
        fclose($pipes[0]);
        $standardOutput = stream_get_contents($pipes[1]);
        $standardError = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        if ($status !== 0) {
            $detail = trim((string)$standardError) ?: trim((string)$standardOutput);
            throw new RuntimeException("sendmail exited with status {$status}" . ($detail !== '' ? ": {$detail}" : ''));
        }
    }

    /** @param array<string, mixed> $configuration */
    private function log(array $configuration, string $level, string $message): void
    {
        $priorities = ['error' => LOG_ERR, 'info' => LOG_INFO, 'debug' => LOG_DEBUG];
        $configured = strtolower((string)($configuration['log_level'] ?? 'info'));
        $rank = ['error' => 0, 'info' => 1, 'debug' => 2];
        if (($rank[$level] ?? 0) > ($rank[$configured] ?? 1)) {
            return;
        }
        if (!empty($configuration['log_syslog'])) {
            openlog('postfixadmin-vacation', LOG_PID, LOG_MAIL);
            syslog($priorities[$level] ?? LOG_INFO, $message);
            closelog();
        }
        if (!empty($configuration['log_file_enabled'])) {
            $path = trim((string)($configuration['log_file'] ?? ''));
            if ($path === '') {
                throw new ConfigurationException('File logging is enabled but logging.file is empty');
            }
            $line = sprintf("%s %-5s %s%s", date(DATE_ATOM), strtoupper($level), $message, PHP_EOL);
            if (file_put_contents($path, $line, FILE_APPEND | LOCK_EX) === false) {
                throw new RuntimeException("Could not write Vacation log: {$path}");
            }
        }
    }

    /** @param array<string, bool|string|null> $arguments */
    private function runInspectMessage(array $arguments): int
    {
        $envelopeSender = $this->nullableString($arguments['envelope_sender']);
        $envelopeRecipient = $this->nullableString($arguments['recipient']);
        if ($envelopeSender === null || $envelopeRecipient === null) {
            throw new UsageException('--inspect-message requires -f sender -- recipient');
        }

        $configuration = $this->runtimeConfiguration($arguments, false);

        $messagePath = $this->nullableString($arguments['inspect_message']);
        if ($messagePath === null) {
            throw new UsageException('--inspect-message requires a file path or - for standard input');
        }
        $closeStream = false;
        if ($messagePath === '-') {
            $stream = $this->input;
        } else {
            $messagePath = $this->expandHome($messagePath);
            $stream = fopen($messagePath, 'rb');
            if ($stream === false) {
                throw new RuntimeException("Could not open message: {$messagePath}");
            }
            $closeStream = true;
        }
        try {
            $result = (new VacationMessageInspector())->inspectStream(
                $stream,
                $envelopeSender,
                $envelopeRecipient,
                $configuration,
            );
        } finally {
            if ($closeStream) {
                fclose($stream);
            }
        }

        $status = $result->eligible ? 'ELIGIBLE' : 'IGNORED';
        $this->write("Message inspection: {$status} - {$result->reason}" . PHP_EOL);
        if ($result->eligible) {
            $this->write("Envelope sender: {$result->envelopeSender}" . PHP_EOL);
            $this->write("Vacation recipient: {$result->envelopeRecipient}" . PHP_EOL);
            $this->write("Message-ID: {$result->messageId}" . PHP_EOL);
        }
        return 0;
    }

    /** @param array<string, bool|string|null> $arguments */
    private function showConfigPath(array $arguments): int
    {
        $path = $this->resolveSettings($arguments, smtpOnly: true)['path'];
        $this->write(($path ?? 'Using PostfixAdmin defaults without vacation.ini.') . PHP_EOL);
        return 0;
    }

    /** @param list<CheckResult> $results */
    private function printResults(array $results): void
    {
        $section = null;
        foreach ($results as $result) {
            if ($result->section !== $section) {
                if ($section !== null) {
                    $this->write(PHP_EOL);
                }
                $this->write($result->section . ':' . PHP_EOL);
                $section = $result->section;
            }
            $detail = $result->detail !== '' ? ' - ' . $result->detail : '';
            $this->write(sprintf('  %-28s %s%s%s', $result->name, $result->status, $detail, PHP_EOL));
        }
    }

    /** @param array<string, mixed> $configuration @return resource */
    private function smtpConnect(array $configuration, string $helo)
    {
        $server = (string)($configuration['smtp_server'] ?? 'localhost');
        $port = $this->validPort($configuration['smtp_server_port'] ?? 25);
        $timeout = $this->validTimeout($configuration['smtp_timeout'] ?? 120);
        $security = $this->normalizeSmtpSecurity($configuration['smtp_security'] ?? 'none');
        if ($security !== 'none' && !extension_loaded('openssl')) {
            throw new ConfigurationException('The openssl extension is required for SMTP TLS');
        }
        $socketOptions = [];
        $localAddress = trim((string)($configuration['smtp_local_address'] ?? ''));
        if ($localAddress !== '') {
            $socketOptions['bindto'] = filter_var($localAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
                ? "[{$localAddress}]:0"
                : "{$localAddress}:0";
        }
        $context = stream_context_create([
            'socket' => $socketOptions,
            'ssl' => [
                'peer_name' => $server,
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ],
        ]);
        $host = filter_var($server, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[{$server}]" : $server;
        $scheme = $security === 'ssl' ? 'tls' : 'tcp';
        $errorCode = 0;
        $errorMessage = '';
        $socket = @stream_socket_client(
            "{$scheme}://{$host}:{$port}",
            $errorCode,
            $errorMessage,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $context,
        );
        if ($socket === false) {
            throw new RuntimeException("SMTP connection failed ({$errorCode}): {$errorMessage}");
        }
        try {
            stream_set_timeout($socket, $timeout);
            $this->smtpExpect($this->smtpReadResponse($socket), [220], 'greeting');
            $hello = $this->smtpHello($socket, $helo, $security !== 'starttls');
            if (in_array($security, ['starttls', 'maybestarttls'], true)) {
                $supportsStartTls = preg_match('/^250[ -]STARTTLS\b/im', $hello[1]) === 1;
                if (!$supportsStartTls && $security === 'starttls') {
                    throw new ConfigurationException('SMTP server does not advertise STARTTLS');
                }
                if ($supportsStartTls) {
                    $this->smtpExpect($this->smtpCommand($socket, 'STARTTLS'), [220], 'STARTTLS');
                    if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                        throw new RuntimeException('SMTP TLS negotiation failed');
                    }
                    $hello = $this->smtpHello($socket, $helo);
                }
            }
            $username = (string)($configuration['smtp_username'] ?? '');
            if ($username !== '') {
                $password = (string)($configuration['smtp_password'] ?? '');
                if ($password === '') {
                    throw new ConfigurationException('SMTP password is required when username is configured');
                }
                $this->smtpAuthenticate($socket, $hello[1], $username, $password);
            }
            return $socket;
        } catch (Throwable $exception) {
            @fclose($socket);
            throw $exception;
        }
    }

    /** @param resource $socket */
    private function smtpAuthenticate($socket, string $capabilities, string $username, string $password): void
    {
        if (preg_match('/^250[ -]AUTH\b[^\r\n]*\bPLAIN\b/im', $capabilities)) {
            $credentials = base64_encode("\0{$username}\0{$password}");
            $this->smtpExpect(
                $this->smtpCommand($socket, "AUTH PLAIN {$credentials}", 'AUTH PLAIN [redacted]'),
                [235],
                'authentication',
            );
            return;
        }
        if (preg_match('/^250[ -]AUTH\b[^\r\n]*\bLOGIN\b/im', $capabilities)) {
            $this->smtpExpect($this->smtpCommand($socket, 'AUTH LOGIN'), [334], 'AUTH LOGIN');
            $this->smtpExpect(
                $this->smtpCommand($socket, base64_encode($username), 'AUTH username [redacted]'),
                [334],
                'AUTH username',
            );
            $this->smtpExpect(
                $this->smtpCommand($socket, base64_encode($password), 'AUTH password [redacted]'),
                [235],
                'AUTH password',
            );
            return;
        }
        throw new ConfigurationException(
            'SMTP authentication is configured but the server offers neither PLAIN nor LOGIN'
        );
    }

    /** @param resource $socket @return array{0: int, 1: string} */
    private function smtpHello($socket, string $helo, bool $allowHeloFallback = true): array
    {
        $response = $this->smtpCommand($socket, "EHLO {$helo}");
        if ($response[0] >= 400 && $allowHeloFallback) {
            $response = $this->smtpCommand($socket, "HELO {$helo}");
        }
        $this->smtpExpect($response, [250], 'HELO');
        return $response;
    }

    /** @param resource $socket @return array{0: int, 1: string} */
    private function smtpCommand($socket, string $command, ?string $displayCommand = null): array
    {
        $this->writeAll(
            $socket,
            $command . "\r\n",
            'Could not write SMTP command: ' . ($displayCommand ?? $command),
        );
        return $this->smtpReadResponse($socket);
    }

    /** @param resource $stream */
    private function writeAll($stream, string $data, string $error): void
    {
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $written = fwrite($stream, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException($error);
            }
            $offset += $written;
        }
    }

    /** @param resource $socket @return array{0: int, 1: string} */
    private function smtpReadResponse($socket): array
    {
        $lines = [];
        $code = 0;
        do {
            $line = fgets($socket, 4096);
            if ($line === false) {
                $metadata = stream_get_meta_data($socket);
                throw new RuntimeException(!empty($metadata['timed_out']) ? 'SMTP response timed out' : 'SMTP connection closed');
            }
            $lines[] = rtrim($line, "\r\n");
            if (preg_match('/^(\d{3})([ -])/', $line, $matches)) {
                $code = (int)$matches[1];
                $continued = $matches[2] === '-';
            } else {
                $continued = false;
            }
        } while ($continued);
        return [$code, implode("\n", $lines)];
    }

    /** @param array{0: int, 1: string} $response @param list<int> $expected */
    private function smtpExpect(array $response, array $expected, string $operation): void
    {
        if (!in_array($response[0], $expected, true)) {
            throw new RuntimeException("SMTP {$operation} failed: {$response[1]}");
        }
    }

    /** @param resource $socket */
    private function smtpQuit($socket): void
    {
        if (!is_resource($socket)) {
            return;
        }
        @fwrite($socket, "QUIT\r\n");
        @fclose($socket);
    }

    private function testMessage(string $sender, string $recipient, string $helo, string $server, int $port): string
    {
        $date = new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get()));
        $messageId = sprintf('<%s@%s>', bin2hex(random_bytes(16)), $helo);
        return implode("\n", [
            "From: {$sender}",
            "To: {$recipient}",
            'Subject: PostfixAdmin vacation.php test',
            'Date: ' . $date->format(DATE_RFC2822),
            "Message-ID: {$messageId}",
            'Auto-Submitted: auto-generated',
            'X-PostfixAdmin-Vacation-Test: yes',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
            '',
            'This is a test message sent by PostfixAdmin vacation.php.',
            '',
            "SMTP server: {$server}:{$port}",
            "SMTP HELO: {$helo}",
        ]);
    }

    /** @param array<string, mixed> $configuration */
    public function resolveSmtpHelo(array $configuration, bool $allowPrompt = true): string
    {
        $configured = trim((string)($configuration['smtp_helo'] ?? ''));
        $helo = $configured !== '' ? $configured : $this->detectedFqdn();
        if ($helo === null && $allowPrompt) {
            $helo = $this->prompt('SMTP HELO');
        }
        if ($helo === null) {
            throw new ConfigurationException(
                'A valid smtp.helo setting is required when no system FQDN can be detected'
            );
        }
        if (!$this->validHelo($helo)) {
            throw new ConfigurationException('A valid SMTP HELO name is required');
        }
        return $helo;
    }

    public function detectedFqdn(): ?string
    {
        $hostname = gethostname();
        if (!is_string($hostname)) {
            return null;
        }
        $candidates = [$hostname];
        $address = gethostbyname($hostname);
        if ($address !== $hostname) {
            $reverse = gethostbyaddr($address);
            if (is_string($reverse)) {
                array_unshift($candidates, $reverse);
            }
        }
        foreach ($candidates as $candidate) {
            $candidate = strtolower(trim($candidate, ". \t\n\r\0\x0B"));
            if ($this->validHelo($candidate) && !in_array($candidate, ['localhost', 'localhost.localdomain'], true)) {
                return $candidate;
            }
        }
        return null;
    }

    public function baseDomain(string $hostname): string
    {
        $labels = array_values(array_filter(explode('.', strtolower(trim($hostname, '.'))), static fn ($label) => $label !== ''));
        if (count($labels) >= 3) {
            array_shift($labels);
        }
        return $labels !== [] ? implode('.', $labels) : 'localhost';
    }

    public function defaultTestSender(string $helo): string
    {
        return 'noreply@' . $this->baseDomain($helo);
    }

    public function validEmailAddress(string $address): bool
    {
        return !str_contains($address, "\r")
            && !str_contains($address, "\n")
            && filter_var($address, FILTER_VALIDATE_EMAIL) === $address;
    }

    private function validHelo(string $helo): bool
    {
        return str_contains($helo, '.') && !preg_match('/\s/', $helo);
    }

    private function validPort(mixed $value): int
    {
        $port = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($port === false) {
            throw new ConfigurationException('SMTP port must be between 1 and 65535');
        }
        return $port;
    }

    private function validTimeout(mixed $value): int
    {
        $timeout = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3600]]);
        if ($timeout === false) {
            throw new ConfigurationException('SMTP timeout must be between 1 and 3600 seconds');
        }
        return $timeout;
    }

    private function normalizeSmtpSecurity(mixed $value): string
    {
        $value = strtolower(trim((string)$value));
        return match ($value) {
            '', '0', 'false', 'none', 'plain' => 'none',
            '1', 'true', 'ssl', 'tls' => 'ssl',
            'starttls' => 'starttls',
            'maybestarttls' => 'maybestarttls',
            default => throw new ConfigurationException(
                'SMTP security must be none, ssl, starttls, or maybestarttls'
            ),
        };
    }

    private function normalizeLogLevel(mixed $value): string
    {
        $level = strtolower(trim((string)$value));
        if (!in_array($level, ['error', 'info', 'debug'], true)) {
            throw new ConfigurationException('Logging level must be error, info, or debug');
        }
        return $level;
    }

    private function normalizeDatabaseType(mixed $value): string
    {
        return match (strtolower((string)$value)) {
            'mysql', 'mysqli', 'mariadb' => 'mysql',
            'pgsql', 'postgres', 'postgresql', 'pg' => 'postgresql',
            'sqlite', 'sqlite3' => 'sqlite',
            default => strtolower((string)$value),
        };
    }

    private function quoteIdentifier(string $identifier, string $databaseType): string
    {
        return $databaseType === 'mysql' ? "`{$identifier}`" : '"' . $identifier . '"';
    }

    private function parsePerlValue(string $value): bool|int|string
    {
        $value = trim($value);
        if (preg_match("/^'(.*)'$/s", $value, $matches)) {
            return str_replace(["\\'", "\\\\"], ["'", "\\"], $matches[1]);
        }
        if (preg_match('/^"(.*)"$/s', $value, $matches)) {
            return stripcslashes($matches[1]);
        }
        if (preg_match('/^-?\d+$/', $value)) {
            return (int)$value;
        }
        return match (strtolower($value)) {
            'true', 'yes' => true,
            'false', 'no' => false,
            default => throw new RuntimeException("unsupported Perl value: {$value}"),
        };
    }

    private function perlDateFormatToPhp(string $format): string
    {
        return strtr($format, [
            '%Y' => 'Y',
            '%y' => 'y',
            '%m' => 'm',
            '%d' => 'd',
            '%b' => 'M',
            '%B' => 'F',
            '%H' => 'H',
            '%M' => 'i',
            '%S' => 's',
            '%%' => '%',
        ]);
    }

    private function iniValue(string $value): string
    {
        return '"' . addcslashes($value, "\\\"") . '"';
    }

    private function promptValue(string $label, string $default, bool $nonInteractive): string
    {
        return $nonInteractive ? $default : $this->prompt($label, $default);
    }

    public function prompt(string $label, ?string $default = null): string
    {
        $suffix = $default !== null ? " [{$default}]" : '';
        $this->write("{$label}{$suffix}: ");
        $line = fgets($this->input);
        if ($line === false) {
            throw new RuntimeException("No input received for {$label}");
        }
        $value = trim($line);
        if ($value === '' && $default !== null) {
            return $default;
        }
        return $value;
    }

    private function expandHome(string $path): string
    {
        if (!str_starts_with($path, '~/') && !str_starts_with($path, '~\\')) {
            return $path;
        }
        $home = getenv(PHP_OS_FAMILY === 'Windows' ? 'USERPROFILE' : 'HOME');
        return is_string($home) && $home !== '' ? $home . substr($path, 1) : $path;
    }

    private function samePath(string $left, string $right): bool
    {
        $leftReal = realpath($left);
        $rightReal = realpath($right);
        if ($leftReal !== false && $rightReal !== false) {
            return strcasecmp($leftReal, $rightReal) === 0;
        }
        return strcasecmp(str_replace('\\', '/', $left), str_replace('\\', '/', $right)) === 0;
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function write(string $message): void
    {
        fwrite($this->output, $message);
    }

    private function writeError(string $message): void
    {
        fwrite($this->errorOutput, $message);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (PHP_SAPI !== 'cli') {
        exit(1);
    }
    $root = dirname(__DIR__);
    $project = basename(__DIR__) === 'scripts' && is_file($root.'/config.inc.php') ? $root : null;
    exit((new VacationCli(projectRoot: $project))->run($argv));
}
