<?php

declare(strict_types=1);

namespace PostfixAdmin\VirtualVacation;

use Closure;
use RuntimeException;

/** Check the Vacation pipe and optionally install a missing service. Never execute the command supplied by master.cf. */
final class VacationPipe
{
    public function __construct(private readonly ?Closure $runner = null, private readonly ?Closure $approveAccess = null)
    {
    }

    private function postconf(string $option, string $key): string
    {
        $command = ['postconf', $option, $key];

        $result = $this->runner ? ($this->runner)($command) : PostfixCommand::run($command);
        if (!is_string($result)) {
            throw new RuntimeException('Unexpected postconf result');
        }
        return $result;
    }

    public function recipientLimit(bool $fix = false): string
    {
        $parameter = 'vacation_destination_recipient_limit';
        $value = $this->postconf('-xh', $parameter);
        if ($value === '') {
            $parameter = 'default_destination_recipient_limit';
            $value = $this->postconf('-xh', $parameter);
        }
        if ($fix && $value !== '1') {
            $this->postconf('-e', 'vacation_destination_recipient_limit=1');

            return 'Updated main.cf. '.$this->recipientLimit().'. Reload Postfix.';
        }
        if ($value !== '1') {
            throw new RuntimeException("Set vacation_destination_recipient_limit = 1 in main.cf (current $parameter: $value)");
        }

        return "$parameter = 1";
    }

    /** @return array{detail:string,warning:?string} */
    public function service(?string $ini, string $configRoot, bool $fix = false, ?string $pipeUser = null): array
    {
        $entry = $this->postconf('-M', 'vacation/unix');
        if ($entry !== '') {
            if (preg_match('~/vacation\.pl\s~', $entry)) {
                throw new RuntimeException('Legacy Perl pipe detected. Review PHP settings and run the project launcher with --fix to migrate.');
            }

            $checked = $this->validate($entry, $ini, $configRoot, $fix);
            if ($fix && $checked['warning'] === null) {
                $this->formatService($entry);
            }

            return $checked;
        }
        if (! $fix) {
            throw new RuntimeException('Define vacation unix in master.cf using the pipe transport or run --fix');
        }
        if (! function_exists('posix_getpwnam')) {
            throw new RuntimeException('Enable PHP POSIX to verify the Vacation pipe account');
        }
        $pipeUser ??= posix_getpwnam('vacation') ? 'vacation' : 'vmail';
        if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_.-]*$/D', $pipeUser) || ! posix_getpwnam($pipeUser)) {
            throw new RuntimeException('Select an existing unprivileged service account with --fix --pipe-user NAME');
        }
        $project = $configRoot;
        $candidate = "vacation unix - n n - - pipe flags=Rq user=$pipeUser argv=".$this->launcher($project, $configRoot, $ini);
        $checked = $this->validate($candidate, $ini, $configRoot, true);
        if ($checked['warning'] !== null) {
            throw new RuntimeException($checked['warning'].' Service not created.');
        }
        if ($this->postconf('-M', 'vacation/unix') !== '') {
            throw new RuntimeException('Vacation service changed during validation. Run --check again.');
        }
        $this->writeService($candidate);
        $checked['detail'] = 'Created and verified vacation/unix in master.cf: '.$checked['detail'].'. Reload Postfix after successful checks.';

        return $checked;
    }

    private function launcher(string $project, string $configRoot, ?string $ini): string
    {
        $script = $project.'/scripts/vacation.php';
        foreach ([PHP_BINARY, $script, $ini, $configRoot] as $path) {
            if ($path !== null && ! preg_match('~^/[A-Za-z0-9_./+-]+$~D', $path)) {
                throw new RuntimeException('Use simple absolute paths for automatic Vacation pipe setup');
            }
        }

        $default = is_file('/etc/mail/postfixadmin/vacation.ini') ? '/etc/mail/postfixadmin/vacation.ini' : '/etc/postfixadmin/vacation.ini';
        $options = $ini !== null && $ini !== $default ? " --config $ini" : '';
        $settings = $ini ? @parse_ini_file($ini, true, INI_SCANNER_RAW) : [];
        $iniRoot = $settings['postfixadmin']['root'] ?? '';
        if ($iniRoot !== '' && ! in_array(realpath($iniRoot), [$project, $configRoot], true)) {
            $options .= " --postfixadmin-root $configRoot";
        }
        $php = realpath('/usr/bin/php') === realpath(PHP_BINARY) ? '/usr/bin/php' : PHP_BINARY;

        return "$php $script".$options.' -f ${sender} -- ${recipient}';
    }

    /** @return array{entry:string, candidate:string, source:string, target:string, fingerprint:?string}|null */
    public function migration(?string $ini, string $configRoot): ?array
    {
        $entry = $this->postconf('-M', 'vacation/unix');
        $pattern = '~^(.+?\sargv=)(?:(/[A-Za-z0-9_./+-]*/(?:perl|php(?:-?\d+(?:\.\d+)*)?))\s+)?(/[A-Za-z0-9_./+-]*/vacation\.(?:php|pl))\s+(.+)$~D';
        if (! preg_match($pattern, trim($entry), $match)) {
            return null;
        }
        [, $prefix, $interpreter, $source, $arguments] = $match;
        $project = $configRoot;
        $target = $project.'/scripts/vacation.php';
        $retiredPath = $source === $project.'/ADDITIONS/VIRTUAL_VACATION/vacation.php';
        if (($source === $target && ! str_contains($arguments, '--postfixadmin-root')) || (! $retiredPath && ! str_ends_with($source, '.pl') && ! is_file($source)) || ! is_file($target)) {
            return null;
        }
        if (str_ends_with($source, '.pl') && $interpreter !== '' && basename($interpreter) !== 'perl') {
            throw new RuntimeException('Review the legacy Perl interpreter manually.');
        }
        if (str_ends_with($source, '.php') && is_link($source) && realpath($source) !== realpath($target)) {
            throw new RuntimeException("Existing symlink at $source has another target. Review manually.");
        }
        $this->arguments(preg_split('/\s+/', $arguments), $ini, $configRoot);
        $candidate = $prefix.$this->launcher($project, $configRoot, $ini);
        if ($source === $target && preg_replace('/\s+/', ' ', $entry) === preg_replace('/\s+/', ' ', $candidate)) {
            return null;
        }
        // The in-tree compatibility launcher remains part of the installation.
        $fingerprint = $source === $project.'/VIRTUAL_VACATION/vacation.php' ? null : $this->legacyFingerprint($source, $target);

        return compact('entry', 'candidate', 'source', 'target', 'fingerprint');
    }

    private function legacyFingerprint(string $source, string $target): ?string
    {
        if ($source === $target || ! str_ends_with($source, '.php') || ! is_file($source)) {
            return null;
        }
        if (is_link($target) || realpath(dirname($source)) !== dirname($source)) {
            throw new RuntimeException("Review linked installation paths before removing $source");
        }
        $stat = lstat($source);
        $identity = is_link($source) ? readlink($source) : hash_file('sha256', $source);
        if (! $stat || $identity === false) {
            throw new RuntimeException("Cannot inspect $source");
        }

        return $stat['dev'].':'.$stat['ino'].':'.$identity;
    }

    /** The caller must obtain approval for this exact plan before applying it. */
    public function migrate(array $plan, ?string $ini, string $configRoot): array
    {
        clearstatcache(true);
        if ($this->migration($ini, $configRoot) !== $plan) {
            throw new RuntimeException('Vacation configuration changed after confirmation. Run --check again.');
        }
        $checked = $this->validate($plan['candidate'], $ini, $configRoot, true);
        if ($checked['warning'] !== null) {
            throw new RuntimeException($checked['warning'].' Migration stopped.');
        }
        $source = $plan['source'];
        $target = $plan['target'];
        try {
            $this->writeService($plan['candidate']);
        } catch (\Throwable $error) {
            try {
                $this->writeService($plan['entry']);
            } catch (\Throwable) {
                throw new RuntimeException($error->getMessage().' Check vacation/unix in master.cf immediately.', 0, $error);
            }
            throw $error;
        }
        $checked['detail'] = "Migrated vacation/unix to $target. Review and reload Postfix.";
        if ($plan['fingerprint'] !== null) {
            clearstatcache(true);
            if ($this->legacyFingerprint($source, $target) !== $plan['fingerprint'] || ! @unlink($source)) {
                throw new RuntimeException("New service verified but could not safely remove $source. Review it manually and reload Postfix.");
            }
            $checked['detail'] .= " Removed $source.";
        }

        return $checked;
    }

    /** Preserve other services and only reflow the exact entry verified by postconf. */
    private function formatService(string $entry): void
    {
        $dir = $this->postconf('-xh', 'config_directory');
        if (! str_starts_with($dir, '/') || ! is_file($dir.'/master.cf') || is_link($dir.'/master.cf')) {
            return;
        }
        $path = $dir.'/master.cf';
        $file = @fopen($path, 'r+b');
        if (! $file) {
            throw new RuntimeException("Cannot read $path");
        }
        try {
            if (! flock($file, LOCK_EX)) {
                throw new RuntimeException("Cannot lock $path");
            }
            $original = stream_get_contents($file);
            $line = preg_replace('/\s+/', ' ', trim($entry));
            $blocks = preg_replace_callback('/^vacation[ \t]+unix[ \t]+[^\n]*(?:\n[ \t]+[^#\s][^\n]*)*/m', static function ($match) use ($line) {
                if (preg_replace('/\s+/', ' ', trim($match[0])) !== $line) {
                    return $match[0];
                }

                $aligned = sprintf('%-9s %-5s %-7s %-7s %-7s %-7s %-7s %s', ...explode(' ', $line, 8));

                return preg_replace('/ user=/', "\n        user=", $aligned, 1) ?? $match[0];
            }, $original);
            if ($blocks === null || $blocks === $original) {
                return;
            }
            $save = static function ($text) use ($file) {
                return rewind($file) && fwrite($file, $text) === strlen($text) && fflush($file) && ftruncate($file, strlen($text));
            };
            if (! $save($blocks)) {
                $save($original);
                throw new RuntimeException("Could not format $path. Verify vacation/unix.");
            }
        } finally {
            fclose($file);
        }
    }

    private function writeService(string $entry): void
    {
        $this->postconf('-M', 'vacation/unix='.$entry);
        $this->formatService($entry);
        $installed = $this->postconf('-M', 'vacation/unix');
        if (preg_replace('/\s+/', ' ', trim($installed)) !== preg_replace('/\s+/', ' ', trim($entry))) {
            throw new RuntimeException('Could not verify vacation/unix in master.cf.');
        }
    }

    /** @return array{detail:string,warning:?string} */
    private function validate(string $entry, ?string $ini, string $configRoot, bool $fix): array
    {
        $fields = preg_split('/\s+/', trim($entry), 9);
        if (count($fields) !== 9 || $fields[0] !== 'vacation' || $fields[1] !== 'unix' || $fields[7] !== 'pipe') {
            throw new RuntimeException('Expected vacation/unix to use pipe in master.cf');
        }
        if ($fields[4] === 'y') {
            throw new RuntimeException('The Vacation pipe requires chroot=n for access to the PostfixAdmin installation');
        }
        $parts = preg_split('/\s+argv=/', ' '.$fields[8], 2);
        if (count($parts) !== 2 || ! preg_match('/\suser=([^\s:]+)(?::([^\s:]+))?(?=\s|$)/', $parts[0], $user)) {
            throw new RuntimeException('Specify user=account and argv= in the Vacation pipe');
        }
        $args = preg_split('/\s+/', $parts[1]);
        $binary = array_shift($args);
        $direct = str_ends_with($binary, '/vacation.php');
        $script = $direct ? $binary : array_shift($args);
        if (! $script || ! str_starts_with($script, '/') || basename($script) !== 'vacation.php' || ! is_file($script)) {
            throw new RuntimeException('Set argv to an existing absolute path to vacation.php');
        }
        if ($direct) {
            $line = trim((string) file_get_contents($script, false, null, 0, 256));
            $line = trim(explode("\n", $line, 2)[0]);
            if (! preg_match('~^#!\s*(?:/usr/bin/env\s+)?(\S+)$~', $line, $match)) {
                throw new RuntimeException('Expected a PHP shebang in '.$script);
            }
            $binary = $match[1] === 'php' ? '/usr/bin/php' : $match[1];
        }
        if (! preg_match('~^/(?:[^/]+/)*php(?:-?\d+(?:\.\d+)*)?$~D', $binary) || ! is_file($binary)) {
            throw new RuntimeException("Expected an absolute PHP CLI executable, found $binary");
        }
        $this->arguments($args, $ini, $configRoot);
        if (! function_exists('posix_getpwnam') || ! function_exists('posix_geteuid')) {
            throw new RuntimeException('Enable PHP POSIX to verify the Vacation pipe account');
        }
        $account = posix_getpwnam($user[1]);
        if (! $account || ! $account['uid'] || $user[1] === $this->postconf('-xh', 'mail_owner')) {
            throw new RuntimeException('The pipe needs an existing non-root user different from the Postfix mail owner');
        }
        $gid = $account['gid'];
        if (isset($user[2])) {
            $group = posix_getgrnam($user[2]);
            if (! $group) {
                throw new RuntimeException("Unknown pipe group {$user[2]}");
            }
            $gid = $group['gid'];
        }
        $checks = [[$binary, '-x'], [$script, '-r'], [$configRoot.'/config.local.php', '-r']];
        if ($direct) {
            $checks[] = [$script, '-x'];
        }
        if ($ini !== null) {
            $checks[] = [$ini, '-r'];
        }
        if (is_file($configRoot.'/config.inc.php')) {
            $checks[] = [$configRoot.'/config.inc.php', '-r'];
        }
        $detail = "$user[1] $binary $script";
        foreach ($checks as [$path,$mode]) {
            $allowed = $this->checkAccess($account['uid'], $gid, $path, $mode);
            if ($allowed === false) {
                if (! $fix || ! $this->approveAccess || $mode !== '-r' || $path === $script || posix_geteuid() !== 0) {
                    throw new RuntimeException("Pipe account $user[1] failed permission check ($mode) for $path. Review access with sudo php scripts/vacation.php --fix.");
                }
                $this->repairAccess($user[1], $account['uid'], $gid, $path);
                $detail .= ". Verified ACL for $path";
            }
            if ($allowed === null) {
                return ['detail' => $detail, 'warning' => 'Permissions unverified. Run --check as the pipe account or as root with setpriv.'];
            }
        }

        return ['detail' => $detail, 'warning' => null];
    }

    private function arguments(array $args, ?string $ini, string $root): void
    {
        $tail = array_splice($args, -4);
        if (str_replace(['${sender}', '${recipient}'], ['$sender', '$recipient'], $tail) !== ['-f', '$sender', '--', '$recipient']) {
            throw new RuntimeException('End pipe argv with -f ${sender} -- ${recipient}');
        }
        while ($args) {
            [$option,$path] = array_pad(explode('=', array_shift($args), 2), 2, null);
            $path ??= array_shift($args);
            if (! $path || ! str_starts_with($path, '/') || ! in_array($option, ['--config', '--postfixadmin-root'], true)) {
                throw new RuntimeException('Unsupported Vacation pipe arguments. Use absolute --config or --postfixadmin-root paths.');
            }
            $expected = $option === '--config' ? [$ini] : [$root];
            if (! realpath($path) || ! in_array(realpath($path), $expected, true)) {
                throw new RuntimeException("Pipe $option differs from the checked configuration. Check using the same options.");
            }
        }
    }

    private function repairAccess(string $name, int $uid, int $gid, string $path): void
    {
        if (! is_file($path) || realpath($path) !== $path || fileowner($path) === $uid) {
            throw new RuntimeException("Check missing or linked configuration manually: $path");
        }
        foreach (['/usr/bin/setfacl', '/usr/bin/getfacl'] as $tool) {
            if (! is_executable($tool)) {
                throw new RuntimeException("Install the acl package for $tool and rerun --fix.");
            }
        }
        $parents = [];
        for ($dir = dirname($path); $dir !== '/'; $dir = dirname($dir)) {
            $parents[] = $dir;
        }
        foreach ([...array_reverse($parents), $path] as $item) {
            $directory = $item !== $path;
            $mode = $directory ? '-x' : '-r';
            if ($this->checkAccess($uid, $gid, $item, $mode)) {
                continue;
            }
            $permission = $directory ? '--x' : 'r--';
            $acl = $this->aclCommand(['/usr/bin/getfacl', '-cpn', '--', $item]);
            if (str_contains($acl, '#effective:') || fileowner($item) === $uid) {
                throw new RuntimeException("Review owner or masked ACL manually for $item");
            }
            if (preg_match("/^user:$uid:([rwx-]{3})/m", $acl, $existing)) {
                $permission = $existing[1];
                $permission[$directory ? 2 : 0] = $directory ? 'x' : 'r';
            }
            if (! ($this->approveAccess)($name, $permission, $item)) {
                throw new RuntimeException("ACL declined for $item. Pipe unchanged.");
            }
            clearstatcache(true);
            if (realpath($item) !== $item || $this->aclCommand(['/usr/bin/getfacl', '-cpn', '--', $item]) !== $acl) {
                throw new RuntimeException("Access changed for $item. Run --check again.");
            }
            $this->aclCommand(['/usr/bin/setfacl', '-m', "u:$uid:$permission", '--', $item]);
            if (! $this->checkAccess($uid, $gid, $item, $mode)) {
                throw new RuntimeException("ACL applied but $name still lacks $mode on $item");
            }
        }
    }

    private function aclCommand(array $command): string
    {
        $process = proc_open($command, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        if (! is_resource($process)) {
            throw new RuntimeException("Cannot start $command[0]");
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0 || $output === false) {
            throw new RuntimeException("ACL operation failed with $command[0]");
        }

        return $output;
    }

    private function checkAccess(int $uid, int $gid, string $path, string $mode): ?bool
    {
        if (posix_geteuid() === $uid && posix_getegid() === $gid) {
            $allowed = $mode === '-x' ? is_executable($path) : is_readable($path);
        } elseif (posix_geteuid() === 0 && is_executable('/usr/bin/setpriv') && is_executable('/usr/bin/test') && function_exists('proc_open')) {
            $proc = proc_open(['/usr/bin/setpriv', "--reuid=$uid", "--regid=$gid", '--clear-groups', '--', '/usr/bin/test', $mode, $path], [], $pipes);
            if (! is_resource($proc)) {
                return null;
            }
            $allowed = proc_close($proc) === 0;
        } else {
            return null;
        }

        return $allowed;
    }
}
