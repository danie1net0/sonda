<?php

declare(strict_types=1);

namespace Sonda\Report;

use InvalidArgumentException;
use RuntimeException;
use Sonda\Run;

/** `report.php <runs directory> <source directory> <output .cov file> [excluded directory]...`. */
final class ReportCommand
{
    public const string USAGE = 'usage: report.php <runs directory> <source directory> <output .cov file> [excluded directory]...';

    /**
     * Runs the command for report.php: what it has to tell goes to the error output, and a run
     * that cannot be read, or a file that cannot be, ends with its message, not a stack trace.
     *
     * @param list<string> $arguments   the command-line arguments, without the script name
     * @param resource     $errorOutput
     *
     * @return int the exit code
     */
    public static function main(array $arguments, mixed $errorOutput): int
    {
        try {
            $message = self::run($arguments);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            fwrite($errorOutput, $exception->getMessage() . "\n");

            return 1;
        }

        fwrite($errorOutput, $message . "\n");

        return 0;
    }

    /**
     * @param list<string> $arguments the command-line arguments, without the script name
     *
     * @return string what to tell the user
     */
    public static function run(array $arguments): string
    {
        if (count($arguments) < 3) {
            throw new InvalidArgumentException(self::USAGE);
        }

        // The three required arguments come off the front: whatever follows the output file is excluded.
        $excluded = $arguments;
        [$runDirectory, $sourceDirectory, $outputFile] = array_splice($excluded, 0, 3);

        $startedAt = microtime(true);
        ReportWriter::write(Run::loadDirectory($runDirectory), [$sourceDirectory], $excluded, $outputFile);

        return sprintf('report built in %.2fs', microtime(true) - $startedAt);
    }
}
