<?php

declare(strict_types=1);

namespace Sonda\Cli;

use Closure;

/**
 * The signals the process ignores since it started (by nohup, or a script that starts the command
 * in the background), which PHP takes for handled by default. PHP catches them with a handler of
 * its own that does nothing, so pcntl_signal_get_handler() gives SIG_DFL, and a process it starts
 * gets them with their default action, a caught signal not passing on to it. Told they are
 * ignored, PHP ignores them for real, and the runner Sonda starts ignores them too, as it would
 * without Sonda.
 */
final readonly class IgnoredSignals
{
    /**
     * @param Closure(int): (callable|int) $handlerOf  pcntl_signal_get_handler()
     * @param Closure(int, int): bool      $setHandler pcntl_signal()
     * @param Closure(): int               $fork       pcntl_fork(): the id of the copy to the parent, 0 to the copy, -1 when it failed
     * @param Closure(int, int): bool      $kill       posix_kill(): the process, and the signal sent to it
     * @param Closure(int): int            $endedBy    waits for the copy, and gives the signal that ended it
     */
    public function __construct(
        private Closure $handlerOf,
        private Closure $setHandler,
        private Closure $fork,
        private Closure $kill,
        private Closure $endedBy,
    ) {
    }

    /** The signals of the system, where PHP has the pcntl and posix functions to find them. */
    public static function native(): self
    {
        return new self(pcntl_signal_get_handler(...), pcntl_signal(...), pcntl_fork(...), posix_kill(...), self::endedBy(...));
    }

    /**
     * Makes PHP know of those of the signals the process ignores since it started as ignored.
     * SIGCHLD must be at its default by then (see Signals::native()): ignored, it would have the
     * system reap each copy, and the wait would find no status to tell what ended the copy.
     *
     * @param list<int> $signals
     */
    public function keep(array $signals): void
    {
        foreach ($signals as $signal) {
            if ($this->ignoredSinceStart($signal)) {
                ($this->setHandler)($signal, SIG_IGN);
            }
        }
    }

    private function ignoredSinceStart(int $signal): bool
    {
        // A signal PHP code handles, or set to be ignored, is known already.
        if (($this->handlerOf)($signal) !== SIG_DFL) {
            return false;
        }

        return $this->ignores($signal);
    }

    /**
     * Whether the process ignores the signal. Only a copy of it knows: the handler PHP put in place
     * of the ignore is out of reach, and a process started with exec() has the default action. So
     * a copy forked with the handling as it is sends the signal to itself, and ends by it unless
     * the signal is ignored (or blocked, which keeps it from ending the process too); a copy that
     * lives on ends by SIGKILL. Without a copy nothing tells: the signal keeps its default action.
     */
    private function ignores(int $signal): bool
    {
        $copy = ($this->fork)();

        if ($copy === -1) {
            return false;
        }

        // Only the copy runs these lines, and it does not live past the second signal.
        if ($copy === 0) {
            ($this->kill)(posix_getpid(), $signal);
            ($this->kill)(posix_getpid(), SIGKILL);
        }

        return ($this->endedBy)($copy) === SIGKILL;
    }

    /** Waits for the copy: the signal that ended it. */
    private static function endedBy(int $copy): int
    {
        pcntl_waitpid($copy, $status);

        /**
         * @var int $status what the wait set: pcntl_waitpid() always sets it
         *
         * @phpstan-ignore return.type (false only on a system without WTERMSIG, which POSIX requires)
         */
        return pcntl_wtermsig($status);
    }
}
