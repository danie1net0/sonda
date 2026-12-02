<?php

declare(strict_types=1);

namespace Sonda\Project;

use Sonda\Filesystem;

use function str_starts_with;

/**
 * The test files a change affects, by the test map: those whose tests ran a changed source file,
 * plus the test files that changed. Whatever the map cannot answer for runs the whole suite: a
 * source file no test is known to run (new, or never run), one a known test of which is gone (its
 * new name runs it, unknown to the map), a test support file, and any other file (configuration,
 * routes, migrations, dependencies), since any test may read it, or a file of these deleted, which
 * a test may have read.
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
     * @param list<array{string, string, string, list<string>}> $testPaths the directories and files of the test suites, as TestConfiguration reads them
     */
    public static function of(array $changed, TestMap $map, array $sourceFiles, array $testPaths, string $projectRoot): self
    {
        if ($map->sources === []) {
            return new self(null, 'this project has no test map yet; a run of the whole suite that passes creates it');
        }

        $isSource = array_flip($sourceFiles);
        $changedSources = array_filter($changed, static fn (string $path): bool => isset($isSource[$path]));
        $tests = [];

        foreach ($changedSources as $source) {
            $runners = $map->testsOf([$source]);
            $unknown = self::unknownRunners($source, $runners, $projectRoot);

            if ($unknown !== '') {
                return new self(null, $unknown);
            }

            $tests = [...$tests, ...array_combine($runners, $runners)];
        }

        foreach (array_diff($changed, $changedSources) as $path) {
            if (! isset($map->sources[$path]) && ! self::isTest($path, $testPaths)) {
                return new self(null, self::unknownChange($path, $projectRoot));
            }

            // A test file deleted since has nothing left to run.
            if (is_file($path)) {
                $tests[$path] = $path;
            }
        }

        ksort($tests);

        return new self(array_values($tests));
    }

    /**
     * Why the map cannot tell the test files that run a source file, or empty when it can: no test
     * file is known to run it, or one known to is gone, renamed perhaps, with what it ran under a
     * name the map does not know.
     *
     * @param list<string> $runners the test files the map knows run it
     */
    private static function unknownRunners(string $source, array $runners, string $projectRoot): string
    {
        $relativeSource = Filesystem::relative($source, $projectRoot);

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

    /**
     * Whether a path is a test file of the suites: one they list, or one of their directories holds
     * with the prefix and the suffix of its test files, outside what its suite excludes.
     *
     * @param list<array{string, string, string, list<string>}> $testPaths
     */
    private static function isTest(string $path, array $testPaths): bool
    {
        return array_any($testPaths, static fn (array $testPath): bool => $path === $testPath[0] || self::isTestOf($path, ...$testPath));
    }

    /** @param list<string> $excluded */
    private static function isTestOf(string $path, string $directory, string $prefix, string $suffix, array $excluded): bool
    {
        $isNamedAsTest = str_starts_with(basename($path), $prefix) && str_ends_with($path, $suffix);

        return str_starts_with($path, $directory . '/') && $isNamedAsTest && ! self::isExcluded($path, $excluded);
    }

    /** @param list<string> $excluded */
    private static function isExcluded(string $path, array $excluded): bool
    {
        return array_any($excluded, static fn (string $exclusion): bool => $path === $exclusion || str_starts_with($path, $exclusion . '/'));
    }
}
