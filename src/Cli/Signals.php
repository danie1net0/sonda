<?php

declare(strict_types=1);

namespace Sonda\Cli;

use Closure;

/**
 * The signals that end a command (SIGHUP, SIGINT, SIGTERM), held off while Sonda has something
 * to undo: a configuration generated in the project, a process to wait for. A signal that comes
 * meanwhile is only noted; once what was held is over, and what cleans up after it has run, Sonda
 * throws, for the command to end as the signal asked. Anywhere else a signal ends Sonda at once,
 * as it would any program: what that leaves is Sonda's own, which the next run sweeps.
 *
 * A signal the process ignores stays ignored. nohup, or a script that starts a job in the
 * background, ignores SIGHUP or SIGINT for the command: Sonda catching the signal would end, and
 * the runner with it, where the runner alone would go on.
 */
final class Signals
{
    /** The signal that came first, as which the command ends. */
    private ?int $received = null;

    /** @var list<int> the signals that came since the wait last looked */
    private array $pending = [];

    /** How many holds are open: only the outermost sets the handlers, and gives the old ones back. */
    private int $depth = 0;

    /** @var array<int, callable|int> what each signal held was handled by before */
    private array $previous = [];

    /**
     * @param list<int>                              $ending     the signals that end a command
     * @param Closure(int): (callable|int)           $handlerOf  pcntl_signal_get_handler()
     * @param Closure(int, callable|int, bool): bool $setHandler pcntl_signal()
     * @param Closure(): bool                        $dispatch   pcntl_signal_dispatch(), which runs the handlers of the signals that came
     * @param Closure(int): array{int, int}          $waitpid    pcntl_waitpid(): what it gives, and the status it sets
     */
    public function __construct(
        private readonly array $ending,
        private readonly Closure $handlerOf,
        private readonly Closure $setHandler,
        private readonly Closure $dispatch,
        private readonly Closure $waitpid,
    ) {
    }

    /**
     * Whether PHP has every pcntl and posix function that the holding of the signals calls (here,
     * in IgnoredSignals and in the wait of SystemProcessRunner), for bin/sonda, the bootstrap and
     * the self-coverage to ask the same. A PHP that disables one of them (`disable_functions`)
     * goes without, as one without the extensions does.
     *
     * @param (Closure(string): bool)|null $exists function_exists(), unless another is given
     */
    public static function available(?Closure $exists = null): bool
    {
        $exists ??= function_exists(...);
        $functions = ['pcntl_fork', 'pcntl_signal', 'pcntl_signal_dispatch', 'pcntl_signal_get_handler', 'pcntl_waitpid', 'pcntl_wexitstatus', 'pcntl_wifsignaled', 'pcntl_wtermsig', 'posix_getpid', 'posix_kill'];

        // Through a closure of its own: array_all() passes the key too, which function_exists() refuses.
        return array_all($functions, static fn (string $function): bool => $exists($function));
    }

    /**
     * The signals of the system, where PHP has the pcntl and posix functions to hold them: none
     * without (see available()). SIGCHLD goes back to its default first: ignored (a parent may leave it so), it has
     * the system reap the processes Sonda starts, which leaves no status to wait for, of a copy
     * either. Then those the process ignores since it started are made known to PHP as ignored, so
     * that the hold leaves them alone.
     */
    public static function native(bool $available): ?self
    {
        if (! $available) {
            return null;
        }

        pcntl_signal(SIGCHLD, SIG_DFL);
        $ending = [SIGHUP, SIGINT, SIGTERM];
        IgnoredSignals::native()->keep($ending);

        return new self($ending, pcntl_signal_get_handler(...), pcntl_signal(...), pcntl_signal_dispatch(...), self::waitpid(...));
    }

    /**
     * Runs the work with the signals that end a command held off; then, if one came, throws. Work
     * held inside other work shares its hold, and does not start once a signal came.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     *
     * @throws Interrupted when a signal that ends a command came while the work ran
     */
    public function held(Closure $work): mixed
    {
        if ($this->depth === 0) {
            $this->setHandlers();
        }

        $this->depth++;

        try {
            ($this->dispatch)();
            $this->throwIfReceived();
            $result = $work();
        } finally {
            $this->depth--;
            // The signals that came and wait for their handler reach this one, not one given back.
            ($this->dispatch)();
            $this->giveHandlersBackIfOutermost();
        }

        $this->throwIfReceived();

        return $result;
    }

    /**
     * Waits for a process, for which a signal held ends the wait early: the status the system gave.
     * Each signal that comes meanwhile is passed to $passOn, but SIGINT.
     *
     * Ctrl-C makes the terminal send SIGINT to its whole foreground process group, and the runner,
     * which proc_open() starts in Sonda's own group, is in it: it has the signal already, and
     * passing it on would be its second Ctrl-C, which PHPUnit takes as "stop at once", leaving the
     * test it was in without its tear-down. What stands in for a terminal (an IDE, a script, GNU
     * timeout) signals the group as well, and the shells, for the same reason, never pass a
     * signal on to the command they wait for. SIGTERM and SIGHUP are passed on: kill, docker
     * stop, a supervisor or a CI job cancelled send SIGTERM to Sonda alone, and a hangup goes to
     * the process that leads the session; the runner seeing one twice, when it got it from its
     * group as well, costs nothing, since a runner ends on the first. Only a SIGINT sent with
     * kill to Sonda alone leaves the runner to finish, after which Sonda ends as interrupted.
     *
     * @param Closure(int): mixed $passOn
     */
    public function waitFor(int $pid, Closure $passOn): int
    {
        // First for a signal that came after the process started, before the wait began, which it would not end.
        // With SIGCHLD at its default the process is there to wait for: only a signal ends the wait early.
        do {
            $this->passOn($passOn);
            [$waited, $status] = ($this->waitpid)($pid);
        } while ($waited === -1);

        return $status;
    }

    /**
     * What pcntl_waitpid() gives, and the status it sets.
     *
     * @return array{int, int}
     */
    private static function waitpid(int $pid): array
    {
        $waited = [];
        $waited[] = pcntl_waitpid($pid, $status);
        /** @var int $status pcntl_waitpid() always sets it */
        $waited[] = $status;

        return $waited;
    }

    /** @param Closure(int): mixed $passOn */
    private function passOn(Closure $passOn): void
    {
        ($this->dispatch)();

        foreach ($this->pending as $signal) {
            if ($signal !== SIGINT) {
                $passOn($signal);
            }
        }

        $this->pending = [];
    }

    private function setHandlers(): void
    {
        $this->received = null;
        $this->pending = [];
        $this->previous = [];

        foreach ($this->ending as $signal) {
            $this->setHandler($signal);
        }
    }

    /**
     * The handler only takes note of the signal; with the calls it ends not restarted, it ends a
     * wait. A signal PHP code set to be ignored stays so too.
     */
    private function setHandler(int $signal): void
    {
        $handler = ($this->handlerOf)($signal);

        if ($handler === SIG_IGN) {
            return;
        }

        $this->previous[$signal] = $handler;
        ($this->setHandler)($signal, $this->note(...), false);
    }

    private function note(int $signal): void
    {
        $this->received ??= $signal;
        $this->pending[] = $signal;
    }

    private function giveHandlersBackIfOutermost(): void
    {
        if ($this->depth > 0) {
            return;
        }

        foreach ($this->previous as $signal => $handler) {
            ($this->setHandler)($signal, $handler, true);
        }
    }

    /** @throws Interrupted */
    private function throwIfReceived(): void
    {
        if ($this->received !== null) {
            throw new Interrupted($this->received);
        }
    }
}
