<?php

declare(strict_types=1);

namespace Sonda\Cli;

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
    /**
     * Makes PHP know of those of the signals the process ignores since it started as ignored. It
     * runs before Sonda starts a process, which a failed fork could otherwise take for its copy.
     *
     * @param list<int> $signals
     *
     * @return list<int> the signals given, for what holds them next
     */
    public static function kept(array $signals): array
    {
        foreach ($signals as $signal) {
            // A signal PHP code handles, or set to be ignored, is known already.
            if (pcntl_signal_get_handler($signal) === SIG_DFL) {
                pcntl_signal($signal, self::ignores($signal) ? SIG_IGN : SIG_DFL);
            }
        }

        return $signals;
    }

    /**
     * Whether the process ignores the signal. Only a copy of it knows: the handler PHP put in place
     * of the ignore is out of reach, and a process started with exec() has the default action. So
     * a copy forked with the handling as it is sends the signal to itself, and ends by it unless
     * the signal is ignored (or blocked, which keeps it from ending the process too); a copy that
     * lives on ends by SIGKILL.
     */
    private static function ignores(int $signal): bool
    {
        $copy = pcntl_fork();
        $isCopy = $copy === 0;

        // Both processes run these lines, the copy only up to where it ends: times false, the parent's
        // signal is 0, which sends nothing, so only the copy sends a signal, and to itself.
        posix_kill(posix_getpid(), $signal * $isCopy);
        posix_kill(posix_getpid(), SIGKILL * $isCopy);

        // A fork that failed (-1) leaves no copy, and with no process started yet the wait gives 0.
        pcntl_waitpid($copy, $status);

        /** @var int $status what the wait set: pcntl_waitpid() always sets it */
        return pcntl_wtermsig($status) === SIGKILL;
    }
}
