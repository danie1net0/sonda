<?php

declare(strict_types=1);

namespace Sonda\Cli;

final readonly class SystemProcessRunner implements ProcessRunner
{
    /** The signals that end a command, which Sonda passes on to the process it waits for. */
    private const array SIGNALS = [SIGHUP, SIGINT, SIGTERM];

    /**
     * @param resource $input           what the command reads
     * @param resource $output          where its output goes
     * @param resource $error           where its errors go
     * @param bool     $passesSignalsOn whether PHP has the pcntl functions that pass a signal on to the process
     */
    public function __construct(private mixed $input, private mixed $output, private mixed $error, private bool $passesSignalsOn = false)
    {
    }

    /** @throws Interrupted when a signal that ends a command came while the process ran */
    public function run(array $command, array $environment, string $directory): int
    {
        if (! $this->passesSignalsOn) {
            return proc_close($this->open($command, $environment, $directory));
        }

        return $this->runPassingSignalsOn($command, $environment, $directory);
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
     * Runs the process with each signal that ends a command passed on to it: Sonda itself waits for
     * the process to end, for what cleans up after it to still run (a configuration generated in the
     * project, say), and then throws, for the command to end as the signal asked.
     *
     * @param list<string>          $command
     * @param array<string, string> $environment
     *
     * @throws Interrupted
     */
    private function runPassingSignalsOn(array $command, array $environment, string $directory): int
    {
        $received = null;
        $handlers = [];
        $asynchronous = pcntl_async_signals(true);

        // The handler only takes note of the signal; with the wait not restarted, the signal ends it.
        foreach (self::SIGNALS as $signal) {
            $handlers[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, static function (int $signal) use (&$received): void {
                $received = $signal;
            }, false);
        }

        try {
            $status = $this->wait($this->open($command, $environment, $directory), $received);
        } finally {
            foreach ($handlers as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }

            pcntl_async_signals($asynchronous);
        }

        if ($received !== null) {
            throw new Interrupted($received);
        }

        return $status;
    }

    /**
     * Waits for the process, passing on to it each signal that ends the wait early; then its exit
     * code, or for a process a signal ended, 128 plus the signal, as the shells give it.
     *
     * @param resource $process
     */
    private function wait($process, ?int &$received): int
    {
        $pid = proc_get_status($process)['pid'];
        $status = 0;

        while (pcntl_waitpid($pid, $status) === -1) {
            /** @var int $received the wait ends early only on a signal, of which the handler took note */
            proc_terminate($process, $received);
        }

        // Reaped here, the process leaves its resource nothing to wait for: it goes with the variable.
        /** @var int $status what the wait that reaped the process set */
        if (pcntl_wifsignaled($status)) {
            return 128 + pcntl_wtermsig($status);
        }

        /** @phpstan-ignore return.type (false only on a system without WEXITSTATUS, which POSIX requires) */
        return pcntl_wexitstatus($status);
    }
}
