<?php

declare(strict_types=1);

namespace Sonda\Cli;

use RuntimeException;

/**
 * A signal that ends a command (Ctrl-C, a CI job cancelled) came while Sonda held the signals off:
 * while it waited for a process, which it passed the signal on to, but SIGINT, which the terminal
 * sent the process too (see Signals::waitFor()); or before it started one, which then it did not.
 */
final class Interrupted extends RuntimeException
{
    public function __construct(public readonly int $signal)
    {
        parent::__construct("Interrupted by signal {$signal}.");
    }

    /** The exit code of a command the signal ended, as the shells give it. */
    public function exitCode(): int
    {
        return ExitCode::ofSignal($this->signal);
    }
}
