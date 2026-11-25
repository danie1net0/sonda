<?php

declare(strict_types=1);

namespace Sonda\Cli;

/** The exit code of a command that ended, as the shells give it. */
final class ExitCode
{
    /** Of a command a signal ended: 128 plus the signal. */
    public static function ofSignal(int $signal): int
    {
        return 128 + $signal;
    }

    /**
     * Of a command, from what the system says of how it ended: the code it exited with, or for one
     * a signal ended, 128 plus the signal.
     */
    public static function of(bool $signaled, int $signal, int $exited): int
    {
        if ($signaled) {
            return self::ofSignal($signal);
        }

        return $exited;
    }
}
