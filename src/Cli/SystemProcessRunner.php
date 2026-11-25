<?php

declare(strict_types=1);

namespace Sonda\Cli;

use Closure;

final readonly class SystemProcessRunner implements ProcessRunner
{
    /**
     * @param resource                                                                                             $input    what the command reads
     * @param resource                                                                                             $output   where its output goes
     * @param resource                                                                                             $error    where its errors go
     * @param Signals|null                                                                                         $signals  where PHP has pcntl: the signals held off while the process runs, which Sonda passes on to it
     * @param (Closure(resource): array{running: bool, pid: int, exitcode: int, signaled: bool, termsig: int})|null $statusOf proc_get_status(), unless another is given
     */
    public function __construct(private mixed $input, private mixed $output, private mixed $error, private ?Signals $signals = null, private ?Closure $statusOf = null)
    {
    }

    /** @throws Interrupted when a signal that ends a command came while the process ran, or before it started */
    public function run(array $command, array $environment, string $directory): int
    {
        if (! $this->signals instanceof Signals) {
            return proc_close($this->open($command, $environment, $directory));
        }

        $signals = $this->signals;

        return $signals->held(fn (): int => $this->wait($signals, $this->open($command, $environment, $directory)));
    }

    /**
     * @param list<string>          $command
     * @param array<string, string> $environment
     *
     * @return resource
     */
    private function open(array $command, array $environment, string $directory)
    {
        $pipes = [];

        return Process::open($command, [0 => $this->input, 1 => $this->output, 2 => $this->error], $pipes, $directory, [...getenv(), ...$environment]);
    }

    /**
     * Waits for the process, passing on to it the signals that come meanwhile, for what cleans up
     * after it (a configuration generated in the project, say) to run once it ended; then its exit
     * code, or for a process a signal ended, 128 plus the signal, as the shells give it.
     *
     * @param resource $process
     */
    private function wait(Signals $signals, $process): int
    {
        // Asked of a process that has ended, proc_get_status() reaps it: nothing is left to wait for,
        // and only this first answer tells the signal that ended it.
        $status = $this->status($process);

        if (! $status['running']) {
            return $this->exitCodeOf($status);
        }

        $waited = $signals->waitFor($status['pid'], static fn (int $signal): bool => proc_terminate($process, $signal));

        // Reaped by something else (with SIGCHLD ignored, the system does it): what PHP kept of it.
        if ($waited === null) {
            return $this->exitCodeOf($this->status($process));
        }

        // Reaped here, the process leaves its resource nothing to wait for: it goes with the variable.
        if (pcntl_wifsignaled($waited)) {
            return 128 + pcntl_wtermsig($waited);
        }

        /** @phpstan-ignore return.type (false only on a system without WEXITSTATUS, which POSIX requires) */
        return pcntl_wexitstatus($waited);
    }

    /**
     * @param resource $process
     *
     * @return array{running: bool, pid: int, exitcode: int, signaled: bool, termsig: int}
     */
    private function status($process): array
    {
        return ($this->statusOf ?? proc_get_status(...))($process);
    }

    /** @param array{running: bool, pid: int, exitcode: int, signaled: bool, termsig: int} $status */
    private function exitCodeOf(array $status): int
    {
        if ($status['signaled']) {
            return 128 + $status['termsig'];
        }

        return $status['exitcode'];
    }
}
