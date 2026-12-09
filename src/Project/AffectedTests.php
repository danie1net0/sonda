<?php

declare(strict_types=1);

namespace Sonda\Project;

use Sonda\Filesystem;

/**
 * The test files a change affects, by the test map: those whose tests ran a changed source file,
 * plus the test files that changed and those that depend on them, which extend them or take data
 * from them, and those whose dependencies the map cannot see (an architecture test, a test that
 * only inspects classes), whatever changed, but never one that declares no test the runner can run
 * (an abstract class, a trait), and never one the whole suite does not run. The test files the whole
 * suite runs, as PHPUnit's own file iterator lists them (see TestFiles::in()), are those the map
 * knows and the only ones handed to the runner. Whatever the map cannot answer for runs the whole
 * suite: a configuration changed since the last run of its whole suite that passed taught the map,
 * git-ignored perhaps, so that no change lists it, a test file the whole suite runs that declares tests and did not change, which no run that
 * taught the map ran (added since by a commit, or under a phpVersion the PHP of those runs did not
 * meet), whose tests a change may affect unknown to it, a source file whose code ran outside the tests, one no test is known to run (new, or never
 * run), one a known test of which is gone or no longer among those the whole suite runs (its new
 * name runs it, unknown to the map), a test support file, a test file the whole suite does not run
 * (in a hidden directory, in a suite the configuration leaves out of a run with no arguments), whose
 * own tests are never the whole suite's but which a test of the suite may extend unknown to the map,
 * and any other file (configuration, routes, migrations, dependencies), since any test may read it,
 * or a file of these deleted, which a test may have read, unless the map knows it as a test file,
 * and a changed test file that declares no test the runner can run, on which no known test file
 * depends.
 */
final readonly class AffectedTests
{
    /**
     * @param list<string>|null $tests  the test files to run, or null for the whole suite
     * @param string            $reason why the whole suite runs, with the paths relative to the project, empty otherwise
     */
    public function __construct(
        public ?array $tests,
        public string $reason = '',
    ) {
    }

    /**
     * @param list<string> $changed     every changed path, deleted ones included, as real paths
     * @param list<string> $sourceFiles every source file of the project
     * @param list<string> $testFiles   the test files the whole suite runs (see TestFiles::in())
     * @param string       $configuration the path of the configuration whose map it is
     */
    public static function of(array $changed, TestMap $map, array $sourceFiles, array $testFiles, string $projectRoot, string $configuration): self
    {
        if ($map->sources === []) {
            return new self(null, 'this project has no test map yet; a run of the whole suite that passes with no arguments for the runner creates it');
        }

        if ($map->fingerprint !== TestMap::fingerprint($configuration)) {
            return new self(null, Filesystem::relative($configuration, $projectRoot) . ' changed since a run of its whole suite that passed last taught the test map');
        }

        $isSource = array_flip($sourceFiles);
        $inWholeSuite = array_flip($testFiles);
        $ranOutside = array_flip($map->ranOutside);
        $changedSources = array_filter($changed, static fn (string $path): bool => isset($isSource[$path]));
        $tests = [];

        foreach ($changedSources as $source) {
            $runners = $map->testsOf($source);
            $unknown = self::unknownRunners($source, $runners, isset($ranOutside[$source]), $inWholeSuite, $projectRoot);

            if ($unknown !== '') {
                return new self(null, $unknown);
            }

            $tests = [...$tests, ...array_combine($runners, $runners)];
        }

        foreach (array_diff($changed, $changedSources) as $path) {
            $dependents = $map->dependentsOf($path);
            $unknown = self::unknownChange($path, isset($map->sources[$path]) || $dependents !== [], $inWholeSuite, $projectRoot);

            if ($unknown !== '') {
                return new self(null, $unknown);
            }

            // One the whole suite no longer runs has nothing left to run either.
            $dependents = array_filter($dependents, static fn (string $dependent): bool => isset($inWholeSuite[$dependent]));
            $tests = [...$tests, ...array_combine($dependents, $dependents)];

            // A test file deleted since has nothing left to run of its own.
            if (! isset($inWholeSuite[$path])) {
                continue;
            }

            if (TestFiles::declaresTests($path)) {
                $tests[$path] = $path;

                continue;
            }

            if ($dependents === []) {
                return new self(null, Filesystem::relative($path, $projectRoot) . ' changed, declares no test the runner can run, and no known test file depends on it');
            }
        }

        $unknownTestFile = self::unknownTestFile($changed, $map, $testFiles, $projectRoot);

        if ($unknownTestFile !== '') {
            return new self(null, $unknownTestFile);
        }

        // What a test file depends on, when the map cannot see it, any change may touch.
        $unseen = array_filter($map->unseen, static fn (string $testFile): bool => isset($inWholeSuite[$testFile]));
        $tests = [...$tests, ...array_combine($unseen, $unseen)];
        ksort($tests);

        return new self(array_values($tests));
    }

    /**
     * Why the map cannot answer for the test files the whole suite runs, or empty when it can: one
     * that declares tests is in none of the runs that taught the map, nor among those it always runs,
     * and did not change, which would run it anyway. A map starts only from a run in which every test
     * file of the whole suite recorded a test (see TestMap::unrecorded()), and a later one may be
     * new to it: committed since without a run that taught the map, or under a phpVersion the PHP of
     * those runs did not meet, as in a matrix of PHP versions that shares the map.
     *
     * @param list<string> $changed   every changed path, deleted ones included, as real paths
     * @param list<string> $testFiles the test files the whole suite runs (see TestFiles::in())
     */
    private static function unknownTestFile(array $changed, TestMap $map, array $testFiles, string $projectRoot): string
    {
        $known = array_flip([...array_keys($map->sources), ...$map->unseen, ...$changed]);

        foreach ($testFiles as $testFile) {
            if (isset($known[$testFile]) || ! TestFiles::declaresTests($testFile)) {
                continue;
            }

            return 'no run that taught the test map ran ' . Filesystem::relative($testFile, $projectRoot) . ', a test file the whole suite runs';
        }

        return '';
    }

    /**
     * Why the map cannot tell the test files that run a source file, or empty when it can: its code
     * ran outside any test, where any test may depend on it, no test file is known to run it, or one
     * known to is gone, renamed perhaps, with what it ran under a name the map does not know, or no
     * longer among those the whole suite runs, which the runner must not get.
     *
     * @param list<string>       $runners      the test files the map knows run it
     * @param bool               $ranOutside   whether its code ran outside any test
     * @param array<string, int> $inWholeSuite the test files the whole suite runs, as keys
     */
    private static function unknownRunners(string $source, array $runners, bool $ranOutside, array $inWholeSuite, string $projectRoot): string
    {
        $relativeSource = Filesystem::relative($source, $projectRoot);

        if ($ranOutside) {
            return "{$relativeSource} ran outside the tests, in a setUpBeforeClass(), a data provider or the bootstrap";
        }

        if ($runners === []) {
            return "no known test runs {$relativeSource}";
        }

        foreach ($runners as $runner) {
            if (! isset($inWholeSuite[$runner])) {
                return Filesystem::relative($runner, $projectRoot) . ", which ran {$relativeSource}, " . self::absence($runner);
            }
        }

        return '';
    }

    /** How a test file the map knows is missing from those the whole suite runs. */
    private static function absence(string $testFile): string
    {
        return is_file($testFile) ? 'is no longer a test file the whole suite runs' : 'is gone';
    }

    /**
     * Why a path that is not a <source> file runs the whole suite, or empty when it is a test file the
     * map answers for: one the whole suite runs, or one deleted that the map knows, which a test the
     * whole suite runs may have depended on.
     *
     * @param bool               $known        whether the map knows it as a test file, run or depended on
     * @param array<string, int> $inWholeSuite the test files the whole suite runs, as keys
     */
    private static function unknownChange(string $path, bool $known, array $inWholeSuite, string $projectRoot): string
    {
        $relative = Filesystem::relative($path, $projectRoot);

        if (isset($inWholeSuite[$path])) {
            return '';
        }

        if (file_exists($path)) {
            return "{$relative} changed and is neither a <source> file nor a test file the whole suite runs";
        }

        return $known ? '' : "{$relative} was deleted";
    }
}
