<?php

declare(strict_types=1);

namespace Sonda\Cli;

use InvalidArgumentException;

use function in_array, str_starts_with, substr;

/** The options of `sonda compare`: the output directory, the knobs of the comparison script, and the rest for the runner. */
final readonly class CompareOptions
{
    /** @param list<string> $runnerArguments */
    public function __construct(
        public string $outputDirectory,
        public ?int $processes = null,
        public ?int $batch = null,
        public ?string $xdebug = null,
        public array $runnerArguments = [],
    ) {
    }

    /** @param list<string> $arguments */
    public static function parse(array $arguments): self
    {
        $outputDirectory = null;
        $processes = null;
        $batch = null;
        $xdebug = null;
        $runnerArguments = [];

        foreach ($arguments as $argument) {
            // Bare, the value of an option of the comparison would pass for the output directory.
            if (in_array($argument, ['--processes', '--batch', '--xdebug'], true)) {
                throw new InvalidArgumentException("The option {$argument} takes its value after =: {$argument}=<value>.");
            }

            if (str_starts_with($argument, '--processes=')) {
                $processes = self::count($argument, '--processes');

                continue;
            }

            if (str_starts_with($argument, '--batch=')) {
                $batch = self::count($argument, '--batch');

                continue;
            }

            if (str_starts_with($argument, '--xdebug=')) {
                $xdebug = substr($argument, strlen('--xdebug='));

                continue;
            }

            if ($outputDirectory === null && ! str_starts_with($argument, '-')) {
                $outputDirectory = $argument;

                continue;
            }

            $runnerArguments[] = $argument;
        }

        if ($outputDirectory === null) {
            throw new InvalidArgumentException('The compare command needs the output directory: sonda compare <output>.');
        }

        return new self($outputDirectory, $processes, $batch, $xdebug, $runnerArguments);
    }

    private static function count(string $argument, string $option): int
    {
        $value = substr($argument, strlen($option) + 1);
        // One cast for the check and the result: a value that is not all digits fails the check before its cast counts.
        $count = (int) $value;

        if (! ctype_digit($value) || $count < 1) {
            throw new InvalidArgumentException("The option {$option} needs an integer of 1 or more.");
        }

        return $count;
    }
}
