<?php

declare(strict_types=1);

namespace Sonda\Report;

use Closure;
use Sonda\Run;
use Sonda\Report\Compat\{CoverageApi, CoverageApis};
use SebastianBergmann\CodeCoverage\{CodeCoverage, Filter};

use function max, min;

/**
 * A php-code-coverage object holding a run, ready for any of its reports.
 *
 * A Blade view enters through the analysis copy of its compiled code, whose lines php-code-coverage
 * can tell executable from not; once appended, its lines and branches are mapped back to the
 * template and the file takes the template's path, so every report shows the view itself. The
 * reports keep reading the copy for the view's code units: it declares the function `view` whose
 * branches they count.
 */
final class CoverageBuilder
{
    /**
     * @param list<string> $sourceFiles only these files enter the report, covered or not
     * @param bool         $coveredBy   whether each covered line and branch names the tests that ran it,
     *                                  instead of the single test `sonda`: heavy, with a large suite
     */
    public static function build(Run $run, array $sourceFiles, bool $coveredBy = false): CodeCoverage
    {
        $api = CoverageApis::current();
        $views = self::views($run, $sourceFiles);
        $analyser = $api->analyser([]);
        $appended = self::coverage($api, [...$sourceFiles, ...array_column($views, 0)], $analyser);
        $appended->append(RawCoverageBuilder::build($run, $sourceFiles), 'sonda');

        $data = $appended->getData(true);
        $lines = $data->lineCoverage();
        $functions = $data->functionCoverage();
        $tests = $appended->getTests();

        if ($coveredBy) {
            $attribution = TestAttribution::of($run, $sourceFiles);
            $hits = $api->testHits($data, array_keys($attribution->tests));
            $lines = self::attributedLines($lines, $attribution, $api, $analyser, $hits);
            $functions = self::attributedFunctions($functions, $attribution, $api, $hits);
            $tests = $attribution->tests;
        }

        [$lines, $functions] = self::onTemplates($lines, $functions, $views, $api);
        /** @phpstan-ignore argument.type (the tests of each line, of the kind the installed version keeps) */
        $data->setLineCoverage($lines);
        $api->setFunctionCoverage($data, $functions);

        $coverage = self::coverage($api, self::reported($sourceFiles, $views), $api->analyser(array_map(static fn (array $view): string => $view[0], $views)));
        $coverage->setData($data);
        /** @var array<non-empty-string, array{size: string, status: string, time: float}> $tests a test always has an id */
        $coverage->setTests($tests);

        return $coverage;
    }

    /** A report of nothing: what the reports are written from when there was nothing to measure. */
    public static function empty(): CodeCoverage
    {
        $api = CoverageApis::current();

        return self::coverage($api, [], $api->analyser([]));
    }

    /**
     * The lines and functions of each view moved from its analysis copy onto its template.
     *
     * @param array<string, array<int, array<mixed>|null>>              $lines
     * @param array<string, array<string, mixed>>                       $functions
     * @param array<string, array{0: string, 1: array<int, int>}>       $views     view path => [analysis path, compiled line => template line]
     *
     * @return array{array<string, array<int, array<mixed>|null>>, array<string, array<string, mixed>>}
     */
    private static function onTemplates(array $lines, array $functions, array $views, CoverageApi $api): array
    {
        foreach ($views as $viewPath => [$analysisPath, $lineMap]) {
            // php-code-coverage has the lines of every file it analysed, an empty one included; the
            // functions only of a copy that declares one, which an empty view does not.
            $lines[$viewPath] = self::mapped($lines[$analysisPath], $lineMap, $api);
            $functions[$viewPath] = self::mappedFunctions($functions[$analysisPath] ?? [], $lineMap, $api);
            unset($lines[$analysisPath], $functions[$analysisPath]);
        }

        $mapped = [];
        $mapped[] = $lines;
        $mapped[] = $functions;

        return $mapped;
    }

    /**
     * php-code-coverage marks every executable line of a block executed when one line of it ran:
     * such a line was run by the tests of the lines of its block that hold probes.
     *
     * @param array<string, array<int, array<mixed>|null>> $lines the tests of each line, of the kind php-code-coverage keeps
     * @param Closure(list<string>): array<mixed>         $hits  the tests of a line from their ids
     *
     * @return array<string, array<int, array<mixed>|null>>
     */
    private static function attributedLines(array $lines, TestAttribution $attribution, CoverageApi $api, object $analyser, Closure $hits): array
    {
        // Every file with tests to name has data: php-code-coverage keeps each file of its filter.
        /** @var non-empty-string $file the path of a loaded source file, or of the analysis copy of a view */
        foreach ($attribution->lines as $file => $attributedLines) {
            $blocks = $api->executableLines($analyser, $file);
            $blockTests = [];

            foreach ($attributedLines as $line => $tests) {
                if (isset($blocks[$line])) {
                    $blockTests[$blocks[$line]] = ($blockTests[$blocks[$line]] ?? []) + array_flip($tests);
                }
            }

            // A line no test ran names none; nor does one php-code-coverage 14 found unreachable (code
            // after a return), which it marks not executable, null, whatever sonda's raw data says.
            foreach ($lines[$file] as $line => $tests) {
                if (($tests ?? []) !== []) {
                    $lines[$file][$line] = $hits(array_keys($blockTests[$blocks[$line]]));
                }
            }
        }

        return $lines;
    }

    /**
     * @param array<string, array<string, mixed>> $functions the processed data of each function, by file
     * @param Closure(list<string>): array<mixed> $hits      the tests of a branch from their ids
     *
     * @return array<string, array<string, mixed>>
     */
    private static function attributedFunctions(array $functions, TestAttribution $attribution, CoverageApi $api, Closure $hits): array
    {
        foreach ($functions as $file => $fileFunctions) {
            foreach ($fileFunctions as $name => $function) {
                $branches = $api->branches($function);

                foreach ($branches as $id => $branch) {
                    $branches[$id]['hit'] = $branch['hit'] === [] ? [] : $hits($attribution->branches[$file][$branch['op_start']]);
                }

                $functions[$file][$name] = $api->withBranches($function, $branches);
            }
        }

        return $functions;
    }

    /**
     * The views of the run that enter the report, with their analysis copies and line maps.
     *
     * @param list<string> $sourceFiles
     *
     * @return array<string, array{0: string, 1: array<int, int>}> view path => [analysis path, compiled line => template line]
     */
    private static function views(Run $run, array $sourceFiles): array
    {
        $isSource = array_flip($sourceFiles);
        $views = [];

        foreach ($run->files as [$path, $cacheKey]) {
            $lineMap = isset($isSource[$path]) ? $run->lineMapOf($cacheKey) : null;

            if ($lineMap !== null) {
                $views[$path] = [$run->analysisPathOf($cacheKey), $lineMap];
            }
        }

        return $views;
    }

    /**
     * The source files that enter the report: a view only with the data of a run, since
     * php-code-coverage cannot tell the executable lines of a template on its own.
     *
     * @param list<string>                                        $sourceFiles
     * @param array<string, array{0: string, 1: array<int, int>}> $views
     *
     * @return list<string>
     */
    private static function reported(array $sourceFiles, array $views): array
    {
        $reported = [];

        foreach ($sourceFiles as $file) {
            if (! str_ends_with($file, '.blade.php') || isset($views[$file])) {
                $reported[] = $file;
            }
        }

        return $reported;
    }

    /**
     * @param list<string> $files
     * @param object       $analyser what analyser() gave: the views need their own
     */
    private static function coverage(CoverageApi $api, array $files, object $analyser): CodeCoverage
    {
        $filter = new Filter();
        $filter->includeFiles($files);

        $driver = new CoverageDriver();
        $coverage = new CodeCoverage($driver, $filter);
        $api->enableBranches($coverage, $driver);
        $api->useAnalyser($coverage, $analyser);

        return $coverage;
    }

    /**
     * The line data of a compiled view on the lines of its template: a template line is
     * executed by the tests of all its compiled lines, each test once. php-code-coverage 14
     * marks an unreachable compiled line (code after a return) not executable, null: it adds
     * nothing to its template line, which stays null only when all its compiled lines are.
     *
     * @param array<int, array<mixed>|null> $compiledLines the tests of each line, of the kind php-code-coverage keeps
     * @param array<int, int>               $lineMap
     *
     * @return array<int, array<mixed>|null>
     */
    private static function mapped(array $compiledLines, array $lineMap, CoverageApi $api): array
    {
        $lines = [];

        foreach ($compiledLines as $compiledLine => $tests) {
            // The line map has every line of the compiled code, which the analysis copy keeps.
            $templateLine = $lineMap[$compiledLine];
            $lines[$templateLine] = self::merged($lines[$templateLine] ?? null, $tests, $api);
        }

        ksort($lines);

        return $lines;
    }

    /**
     * The tests of a template line with those of one more of its compiled lines.
     *
     * @param array<mixed>|null $templateTests null while no compiled line of it is executable
     * @param array<mixed>|null $compiledTests null for a line not executable
     *
     * @return array<mixed>|null
     */
    private static function merged(?array $templateTests, ?array $compiledTests, CoverageApi $api): ?array
    {
        if ($compiledTests === null) {
            return $templateTests;
        }

        return $api->mergedHits($templateTests ?? [], $compiledTests);
    }

    /**
     * The branches of a compiled view on the lines of its template. The line map may go back to an
     * earlier line (the layout `@extends` renders at the end of the compiled code is on its line), so
     * a branch spans from the lower template line of its ends to the higher one.
     *
     * @param array<string, mixed> $functions the processed data of each function
     * @param array<int, int>                              $lineMap
     *
     * @return array<string, mixed>
     */
    private static function mappedFunctions(array $functions, array $lineMap, CoverageApi $api): array
    {
        $mapped = [];

        foreach ($functions as $name => $function) {
            $branches = $api->branches($function);

            foreach ($branches as $id => $branch) {
                $start = $lineMap[$branch['line_start']];
                $end = $lineMap[$branch['line_end']];
                $branches[$id]['line_start'] = min($start, $end);
                $branches[$id]['line_end'] = max($start, $end);
            }

            $mapped[$name] = $api->withBranches($function, $branches);
        }

        return $mapped;
    }
}
