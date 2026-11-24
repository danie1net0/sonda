<?php

declare(strict_types=1);

namespace Sonda\Report;

use InvalidArgumentException;
use Sonda\Run;

/** `report.php <runs directory> <source directory> <output .cov file> [excluded directory]...`. */
final class ReportCommand
{
    public const string USAGE = 'usage: report.php <runs directory> <source directory> <output .cov file> [excluded directory]...';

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
