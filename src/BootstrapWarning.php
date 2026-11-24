<?php

declare(strict_types=1);

namespace Sonda;

/**
 * A warning of the bootstrap. The child of an isolated test (`processIsolation`,
 * `#[RunInSeparateProcess]`) writes it to no output: PHPUnit takes anything that child writes to
 * its error output for an error of the test, and drops what the test did. There the warning goes
 * with the run, for the command to give after the suite.
 */
final class BootstrapWarning
{
    /**
     * @param bool     $inIsolation whether this process is the child of an isolated test
     * @param resource $errorOutput
     */
    public static function give(string $message, bool $inIsolation, mixed $errorOutput): void
    {
        if ($inIsolation) {
            Hits::$problems["Sonda, in the process of an isolated test: {$message}"] = true;

            return;
        }

        fwrite($errorOutput, "Sonda: {$message}\n");
    }
}
