<?php

declare(strict_types=1);

namespace Sonda\Cli;

use function max;

/**
 * The signals the process ignores since it started (by nohup, or a script that starts the command
 * in the background), which PHP takes for handled by default. PHP catches them with a handler of
 * its own that does nothing, so pcntl_signal_get_handler() gives SIG_DFL, and a process it starts
 * gets them with their default action, a caught signal not passing on to it. Told they are
 * ignored, PHP ignores them for real, and the runner Sonda starts ignores them too, as it would
 * without Sonda.
 */
final class IgnoredSignals
{
    /** @param list<int> $signals */
    public static function keep(array $signals): void
    {
        foreach ($signals as $signal) {
            // A signal PHP code handles, or set to be ignored, is known already.
            if (pcntl_signal_get_handler($signal) === SIG_DFL) {
                pcntl_signal($signal, [SIG_DFL, SIG_IGN][(int) self::ignores($signal)]);
            }
        }
    }

    /**
     * Whether the process ignores the signal. Only a copy of it knows: the handler PHP put in place
     * of the ignore is out of reach, and a process started with exec() has the default action. So
     * a copy forked with the handling as it is sends the signal to itself, and ends by it unless
     * the signal is ignored; a copy that lives on ends by SIGKILL.
     */
    private static function ignores(int $signal): bool
    {
        $copy = pcntl_fork();
        $isCopy = (int) ($copy === 0);

        // Both processes run these lines, the copy only up to where it ends: signal 0 sends nothing, so
        // only the copy sends a signal, and to itself.
        posix_kill(posix_getpid(), $signal * $isCopy);
        posix_kill(posix_getpid(), SIGKILL * $isCopy);

        // A fork that failed (-1) leaves no copy: process 1 is none of this one's, and the wait gives nothing.
        $status = 0;
        pcntl_waitpid(max($copy, 1), $status);

        /** @var int $status what the wait set, or 0 where it had nothing to wait for */
        return pcntl_wtermsig($status) === SIGKILL;
    }
}
