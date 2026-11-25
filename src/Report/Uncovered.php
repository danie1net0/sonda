<?php

declare(strict_types=1);

namespace Sonda\Report;

use Sonda\Filesystem;
use Sonda\Report\Compat\{CoverageApi, CoverageApis};
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Node\File;

use function implode;

/**
 * What a report leaves uncovered, per file: lines never executed and branches never taken,
 * in the whole report or within what a change touched.
 *
 * Reads the report tree, so it agrees with the summaries and the HTML: only the branches of
 * the methods and functions declared in the file count, as there.
 *
 * @phpstan-type Gaps array{lines: list<int>, branches: list<array{0: int, 1: int}>}
 */
final class Uncovered
{
    /** @return array<string, Gaps> by file, only the files with gaps */
    public static function of(CodeCoverage $coverage): array
    {
        return self::ofChanges($coverage, [])->uncovered;
    }

    /**
     * The gaps within what a change touched. In a file with changed lines, only those lines and
     * the methods and functions they fall in are checked; a file mapped to null (a new one) or
     * absent from the changes is checked whole. A file checked that the report has no node for,
     * a view no test rendered or a file php-parser cannot read, is unmeasured.
     *
     * @param array<string, list<int>|null> $changes changed lines by real path
     * @param list<string>|null             $files   the only files of the report checked, or all of them when null
     */
    public static function ofChanges(CodeCoverage $coverage, array $changes, ?array $files = null): ChangeCoverage
    {
        $checked = $files === null ? null : array_flip($files);
        $unmeasured = $checked ?? [];
        $api = CoverageApis::current();
        $change = new ChangeCoverage([], 0, 0, 0, 0);

        foreach ($coverage->getReport() as $node) {
            if (! $node instanceof File) {
                continue;
            }

            $file = $node->pathAsString();
            unset($unmeasured[$file]);

            if ($checked !== null && ! isset($checked[$file])) {
                continue;
            }

            $change = $change->plus(self::ofFile($api, $node, $changes[$file] ?? null));
        }

        return $change->plus(new ChangeCoverage([], 0, 0, 0, 0, array_keys($unmeasured)));
    }

    /**
     * One line per file, with the paths relative to the root.
     *
     * @param array<string, Gaps> $uncovered
     */
    public static function describe(array $uncovered, string $root): string
    {
        $lines = [];

        foreach ($uncovered as $file => $gaps) {
            $parts = [];

            if ($gaps['lines'] !== []) {
                $parts[] = 'lines ' . self::list(self::runs($gaps['lines']));
            }

            if ($gaps['branches'] !== []) {
                $parts[] = 'branches ' . self::list($gaps['branches']);
            }

            $lines[] = Filesystem::relative($file, $root) . ': ' . implode('; ', $parts);
        }

        return implode("\n", $lines);
    }

    /**
     * The runs of consecutive numbers: `[3, 4, 5, 9]` gives `[[3, 5], [9, 9]]`.
     *
     * @param list<int> $numbers sorted
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function runs(array $numbers): array
    {
        $runs = [];
        $current = null;

        foreach ($numbers as $number) {
            if ($current !== null && $current[1] === $number - 1) {
                $current = [$current[0], $number];

                continue;
            }

            if ($current !== null) {
                $runs[] = $current;
            }

            $current = [$number, $number];
        }

        if ($current !== null) {
            $runs[] = $current;
        }

        return $runs;
    }

    /**
     * The gaps of one file within its changed lines and the functions they touch, or in the
     * whole file when it has no changed lines (null).
     *
     * @param list<int>|null $changedLines
     */
    private static function ofFile(CoverageApi $api, File $node, ?array $changedLines): ChangeCoverage
    {
        $functions = $api->functionSpans($node);
        $checkedLines = null;

        if ($changedLines !== null) {
            $functions = self::touched($functions, $changedLines);
            $checkedLines = self::checkedLines($changedLines, $functions);
        }

        [$lines, $executableLines, $executedLines] = self::lineGaps($node, $checkedLines);
        [$branches, $executableBranches, $executedBranches] = self::branchGaps($api, $node, $functions);

        $uncovered = [];

        if ($lines !== [] || $branches !== []) {
            $uncovered[$node->pathAsString()] = ['lines' => $lines, 'branches' => $branches];
        }

        return new ChangeCoverage($uncovered, $executableLines, $executedLines, $executableBranches, $executedBranches);
    }

    /**
     * The lines of a file never executed, among those checked (all when null), with how many
     * were executable and how many ran.
     *
     * @param array<int, int>|null $checkedLines
     *
     * @return array{list<int>, int, int}
     */
    private static function lineGaps(File $node, ?array $checkedLines): array
    {
        $lines = [];
        $executable = 0;
        $executed = 0;

        foreach ($node->lineCoverageData() as $line => $tests) {
            if ($tests === null || ($checkedLines !== null && ! isset($checkedLines[$line]))) {
                continue;
            }

            $executable++;

            if ($tests === []) {
                $lines[] = $line;

                continue;
            }

            $executed++;
        }

        sort($lines);

        $gaps = [];
        $gaps[] = $lines;
        $gaps[] = $executable;
        $gaps[] = $executed;

        return $gaps;
    }

    /**
     * The branches never taken in the given functions of a file, with how many there were and
     * how many were taken.
     *
     * @param array<string, array{0: int, 1: int}> $functions
     *
     * @return array{list<array{0: int, 1: int}>, int, int}
     */
    private static function branchGaps(CoverageApi $api, File $node, array $functions): array
    {
        $branches = [];
        $executable = 0;
        $executed = 0;
        $branchData = $node->functionCoverageData();

        foreach (array_keys($functions) as $function) {
            // A function never loaded in the run has no branch data: its lines already say so.
            if (! isset($branchData[$function])) {
                continue;
            }

            foreach ($api->branches($branchData[$function]) as $branch) {
                $executable++;

                if ($branch['hit'] === []) {
                    $branches[] = [$branch['line_start'], $branch['line_end']];

                    continue;
                }

                $executed++;
            }
        }

        sort($branches);

        $gaps = [];
        $gaps[] = $branches;
        $gaps[] = $executable;
        $gaps[] = $executed;

        return $gaps;
    }

    /**
     * The functions a changed line falls in.
     *
     * @param array<string, array{0: int, 1: int}> $functions
     * @param list<int>                            $changedLines
     *
     * @return array<string, array{0: int, 1: int}>
     */
    private static function touched(array $functions, array $changedLines): array
    {
        $touched = [];

        foreach ($functions as $name => [$start, $end]) {
            if (array_any($changedLines, static fn (int $line): bool => $line >= $start && $line <= $end)) {
                $touched[$name] = [$start, $end];
            }
        }

        return $touched;
    }

    /**
     * The changed lines and every line of the functions they touch, as a set.
     *
     * @param list<int>                            $changedLines
     * @param array<string, array{0: int, 1: int}> $functions
     *
     * @return array<int, int> line => line
     */
    private static function checkedLines(array $changedLines, array $functions): array
    {
        $lines = array_combine($changedLines, $changedLines);

        foreach ($functions as [$start, $end]) {
            for ($line = $start; $line <= $end; $line++) {
                $lines[$line] = $line;
            }
        }

        return $lines;
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    private static function list(array $ranges): string
    {
        return implode(', ', array_map(static fn (array $range): string => self::range($range[0], $range[1]), $ranges));
    }

    private static function range(int $start, int $end): string
    {
        return $start === $end ? (string) $start : "{$start}-{$end}";
    }
}
