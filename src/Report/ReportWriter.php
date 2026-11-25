<?php

declare(strict_types=1);

namespace Sonda\Report;

use InvalidArgumentException;
use Sonda\Run;
use Sonda\Report\Compat\CoverageApis;

/**
 * Writes a run as a php-code-coverage `.cov` file, which every report format can read, without the
 * files php-parser cannot read, as `sonda test` leaves them out.
 */
final class ReportWriter
{
    /**
     * @param list<string> $sourceDirectories
     * @param list<string> $excludedPaths
     *
     * @return UnparsableFiles the files left out, to tell of
     */
    public static function write(Run $run, array $sourceDirectories, array $excludedPaths, string $outputFile): UnparsableFiles
    {
        if ($outputFile === '') {
            throw new InvalidArgumentException('The report path cannot be empty.');
        }

        $unparsable = UnparsableFiles::among($run, SourceFiles::findAll($sourceDirectories, $excludedPaths));

        CoverageApis::current()->writeCoverageFile(CoverageBuilder::build($run, $unparsable->readable), $outputFile);

        return $unparsable;
    }
}
