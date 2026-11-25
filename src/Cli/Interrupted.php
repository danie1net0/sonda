<?php

declare(strict_types=1);

namespace Sonda\Cli;

use RuntimeException;

/** A signal that ends a command (Ctrl-C, a CI job cancelled) came while Sonda waited for a process, which it passed the signal on to. */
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
