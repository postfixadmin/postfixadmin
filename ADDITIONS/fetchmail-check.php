<?php

declare(strict_types=1);

namespace PostfixAdmin\Fetchmail;

use RuntimeException;
use Throwable;

require_once __DIR__ . '/fetchmail-runtime.php';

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

function checkConnection(array $rule, string $binary = '/usr/bin/fetchmail'): string
{
    if (!in_array(strtoupper((string) $rule['protocol']), ['IMAP', 'POP3'], true)
        || !in_array(strtolower((string) ($rule['src_auth'] ?? '')), ['', 'password', 'any'], true)
        || !empty($rule['extra_options'])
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
        $configuration = fetchmailConfig($rule, DEFAULTS, $password);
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

function invokeValidation(mixed $hook, array $rule): string
{
    try {
        $status = $hook(array_intersect_key($rule, array_flip(CONNECTION_FIELDS)));
    } catch (Throwable) {
        return 'error';
    }

    if (!is_string($status)) {
        return 'error';
    }
    [$cause, $code] = array_pad(explode(':', $status, 2), 2, '');
    if (!in_array($cause, VALIDATION_OUTCOMES, true)
        || ($code !== '' && ($cause === 'ok' || !preg_match('/^[0-9]{1,3}$/D', $code) || (int) $code > 255))) {
        return 'error';
    }

    return $code === '' ? $cause : $cause . ':' . (int) $code;
}
