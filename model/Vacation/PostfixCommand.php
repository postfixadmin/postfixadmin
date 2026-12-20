<?php

declare(strict_types=1);

namespace PostfixAdmin\VirtualVacation;

use RuntimeException;

/** Internal Postfix commands built by the transport services, never raw user input. */
final class PostfixCommand
{
    public static function run(array $command): ?string
    {
        if (! in_array($command[0] ?? null, ['postconf', 'postmap'], true)) {
            throw new RuntimeException('Unsupported Postfix utility');
        }
        $binary = '/usr/sbin/'.$command[0];
        if (! is_executable($binary) || ! function_exists('proc_open')) {
            throw new RuntimeException("Cannot run $binary locally. Check Postfix and proc_open.");
        }
        $command[0] = $binary;
        $process = proc_open($command, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        if (! is_resource($process)) {
            throw new RuntimeException("Cannot start $binary");
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        if (($command[1] ?? '') === '-q' && $status === 1 && $output === '') {
            return null;
        }
        if ($status !== 0 || $output === false) {
            throw new RuntimeException("$binary failed (exit $status). Check permissions, map driver and Postfix logs.");
        }

        return trim($output);
    }
}
