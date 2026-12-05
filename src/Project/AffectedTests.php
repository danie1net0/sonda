<?php

declare(strict_types=1);

namespace Sonda\Project;

use Sonda\Filesystem;

/**
 * The test files a change affects, by the test map: those whose tests ran a changed source file,
 * plus the test files that changed and those that depend on them, which extend them or take data
 * from them, but never one that declares no test the runner can run (an abstract class, a trait).
 * Whatever the map cannot answer for runs the whole suite: a source file whose code ran outside
 * the tests, one no test is known to run (new, or never run), one a known test of which is gone (its
 * new name runs it, unknown to the map), a test support file, and any other file (configuration,
 * routes, migrations, dependencies), since any test may read it, or a file of these deleted, which
 * a test may have read, and a changed test file that declares no test the runner can run, on which
 * no known test file depends.
 *
 * @phpstan-import-type TestPath from TestConfiguration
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
     * @param list<string>                $changed     every changed path, deleted ones included, as real paths
     * @param list<string>                $sourceFiles every source file of the project
     * @param list<TestPath> $testPaths the directories and files of the test suites, as TestConfiguration reads them
     */
    public static function of(array $changed, TestMap $map, array $sourceFiles, array $testPaths, string $projectRoot): self
    {
        if ($map->sources === []) {
            return new self(null, 'this project has no test map yet; a run of the whole suite that passes with no arguments for the runner creates it');
        }

        $isSource = array_flip($sourceFiles);
        $ranOutside = array_flip($map->ranOutside);
        $changedSources = array_filter($changed, static fn (string $path): bool => isset($isSource[$path]));
        $tests = [];

        foreach ($changedSources as $source) {
            $runners = $map->testsOf($source);
            $unknown = self::unknownRunners($source, $runners, isset($ranOutside[$source]), $projectRoot);

            if ($unknown !== '') {
                return new self(null, $unknown);
            }

            $tests = [...$tests, ...array_combine($runners, $runners)];
        }

        foreach (array_diff($changed, $changedSources) as $path) {
            if (! isset($map->sources[$path]) && ! TestFiles::contains($path, $testPaths)) {
                return new self(null, self::unknownChange($path, $projectRoot));
            }

            // One deleted since has nothing left to run either.
            $dependents = array_filter($map->dependentsOf($path), is_file(...));
            $tests = [...$tests, ...array_combine($dependents, $dependents)];

            // A test file deleted since has nothing left to run of its own.
            if (! is_file($path)) {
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

        ksort($tests);

        return new self(array_values($tests));
    }

    /**
     * Why the map cannot tell the test files that run a source file, or empty when it can: its code
     * ran outside any test, where any test may depend on it, no test file is known to run it, or one
     * known to is gone, renamed perhaps, with what it ran under a name the map does not know.
     *
     * @param list<string> $runners    the test files the map knows run it
     * @param bool         $ranOutside whether its code ran outside any test
     */
    private static function unknownRunners(string $source, array $runners, bool $ranOutside, string $projectRoot): string
    {
        $relativeSource = Filesystem::relative($source, $projectRoot);

        if ($ranOutside) {
            return "{$relativeSource} ran outside the tests, in a setUpBeforeClass(), a data provider or the bootstrap";
        }

        if ($runners === []) {
            return "no known test runs {$relativeSource}";
        }

        foreach ($runners as $runner) {
            if (! is_file($runner)) {
                return Filesystem::relative($runner, $projectRoot) . ", which ran {$relativeSource}, is gone";
            }
        }

        return '';
    }

    /** Why a path that is neither a <source> file nor a test runs the whole suite. */
    private static function unknownChange(string $path, string $projectRoot): string
    {
        $relative = Filesystem::relative($path, $projectRoot);

        if (! file_exists($path)) {
            return "{$relative} was deleted";
        }

        return "{$relative} changed and is neither a <source> file nor a test";
    }
}
