<?php

declare(strict_types=1);

namespace Sonda\Report;

use InvalidArgumentException;
use RuntimeException;
use Sonda\Run;

use function implode;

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
     * @param string       $projectRoot where the command runs, which the paths it tells of are relative to
     *
     * @return int the exit code
     */
    public static function main(array $arguments, mixed $errorOutput, string $projectRoot): int
    {
        try {
            $message = self::run($arguments, $projectRoot);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            fwrite($errorOutput, $exception->getMessage() . "\n");

            return 1;
        }

        fwrite($errorOutput, $message . "\n");

        return 0;
    }

    /**
     * @param list<string> $arguments   the command-line arguments, without the script name
     * @param string       $projectRoot which the paths it tells of are relative to
     *
     * @return string what to tell the user: a warning for each file left out, then how long the report took
     */
    public static function run(array $arguments, string $projectRoot): string
    {
        if (count($arguments) < 3) {
            throw new InvalidArgumentException(self::USAGE);
        }

        // The three required arguments come off the front: whatever follows the output file is excluded.
        $excluded = $arguments;
        [$runDirectory, $sourceDirectory, $outputFile] = array_splice($excluded, 0, 3);

        $startedAt = microtime(true);
        $unparsable = ReportWriter::write(Run::loadDirectory($runDirectory), [$sourceDirectory], $excluded, $outputFile);
        $lines = [];

        foreach ($unparsable->warnings($projectRoot) as $warning) {
            $lines[] = "Warning: {$warning}";
        }

        $lines[] = sprintf('report built in %.2fs', microtime(true) - $startedAt);

        return implode("\n", $lines);
    }
}
