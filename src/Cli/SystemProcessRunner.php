<?php

declare(strict_types=1);

namespace Sonda\Cli;

use Closure;
use RuntimeException;

final readonly class SystemProcessRunner implements ProcessRunner
{
    /**
     * @param resource|array{string, string, string}                                                              $input    what the command reads: a stream, or a file to open, as proc_open() takes it
     * @param resource|array{string, string, string}                                                              $output   where its output goes
     * @param resource|array{string, string, string}                                                              $error    where its errors go
     * @param Signals|null                                                                                         $signals  where PHP has pcntl: the signals held off while the process runs, which Sonda passes on to it, but SIGINT
     * @param (Closure(resource): array{running: bool, pid: int, exitcode: int, signaled: bool, termsig: int})|null $statusOf proc_get_status(), unless another is given
     * @param (Closure(int): mixed)|null                                                                           $pause    usleep(), unless another is given: the pause between two looks at a process, without pcntl
     */
    public function __construct(private mixed $input, private mixed $output, private mixed $error, private ?Signals $signals = null, private ?Closure $statusOf = null, private ?Closure $pause = null)
    {
    }

    /**
     * The runner whose commands run on the descriptors of this process themselves, opened anew for
     * each: handed to proc_open() as a stream, STDOUT or STDERR moves the offset of the file behind it
     * back to where that stream last wrote, the start of it for one that wrote nothing, and with the
     * output and the errors in the same file (`> log 2>&1`), which share that offset, the command
     * would write over what this process wrote before it. Opened anew, a descriptor starts where the
     * file is at. A filtered stream, as the test runner may make STDOUT, PHP refuses to hand to
     * another process at all.
     *
     * @param Signals|null $signals where PHP has pcntl: the signals held off while the process runs (see run())
     */
    public static function onOwnDescriptors(?Signals $signals): self
    {
        return new self(['file', 'php://fd/0', 'r'], ['file', 'php://fd/1', 'w'], ['file', 'php://fd/2', 'w'], $signals);
    }

    /** @throws Interrupted when a signal that ends a command came while the process ran, or before it started */
    public function run(array $command, array $environment, string $directory): int
    {
        if (! $this->signals instanceof Signals) {
            return $this->ended($this->open($command, $environment, $directory));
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
     * Waits for the process, passing on to it the signals that come meanwhile but SIGINT, which the
     * terminal sent its whole group, the process in it (see Signals::waitFor()), for what cleans up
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
            return ExitCode::of($status['signaled'], $status['termsig'], $status['exitcode']);
        }

        $waited = $signals->waitFor($status['pid'], static fn (int $signal): bool => proc_terminate($process, $signal));

        // Reaped here, the process leaves its resource nothing to wait for: it goes with the variable.
        /** @phpstan-ignore argument.type (false only on a system without WTERMSIG), argument.type (or WEXITSTATUS, which POSIX requires) */
        return ExitCode::of(pcntl_wifsignaled($waited), pcntl_wtermsig($waited), pcntl_wexitstatus($waited));
    }

    /**
     * Without pcntl, waits for the process by looking at it until it has ended; then its exit code,
     * or for a process a signal ended, 128 plus the signal. proc_close() would give the bare number
     * of the signal, 9 for a runner the system killed out of memory, where the shells give 137.
     *
     * With SIGCHLD ignored, which a parent may leave so and exec() keeps, the system reaps the
     * process itself: ended, but by no signal and with no exit code, it leaves nothing to tell how
     * it ended, and only pcntl sets SIGCHLD back to its default (see Signals::native()).
     *
     * @param resource $process
     *
     * @throws RuntimeException when the system reaped the process itself
     */
    private function ended($process): int
    {
        $status = $this->status($process);

        while ($status['running']) {
            // A hundredth of a second: a run ends that much later at most.
            ($this->pause ?? usleep(...))(10_000);
            $status = $this->status($process);
        }

        if (! $status['signaled'] && $status['exitcode'] === -1) {
            throw new RuntimeException('The system reaped the process before Sonda could read its exit code: Sonda runs with SIGCHLD ignored, as a parent left it, and without pcntl cannot set it back to its default. Start sonda with SIGCHLD at its default, or with the pcntl and posix extensions of PHP.');
        }

        return ExitCode::of($status['signaled'], $status['termsig'], $status['exitcode']);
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
}
