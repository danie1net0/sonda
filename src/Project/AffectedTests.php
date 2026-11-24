<?php

declare(strict_types=1);

namespace Sonda\Project;

use function str_starts_with;

/**
 * The test files a change affects, by the test map: those whose tests ran a changed source file,
 * plus the test files that changed. Whatever the map cannot answer for runs the whole suite: a
 * source file no test is known to run (new, or never run), a deleted source file, a test support
 * file, and any other file (configuration, routes, migrations, dependencies), since any test may
 * read it.
 */
final readonly class AffectedTests
{
    /**
     * @param list<string>|null $tests  the test files to run, or null for the whole suite
     * @param string            $reason why the whole suite runs, empty otherwise
     */
    public function __construct(
        public ?array $tests,
        public string $reason = '',
    ) {
    }

    /**
     * @param list<string>                $changed     every changed path, deleted ones included, as real paths
     * @param list<string>                $sourceFiles every source file of the project
     * @param list<array{string, string}> $testPaths   the directories and files of the test suites, as real paths, each with the suffix of its test files
     */
    public static function of(array $changed, TestMap $map, array $sourceFiles, array $testPaths): self
    {
        if ($map->sources === []) {
            return new self(null, 'this project has no test map yet; this run creates it');
        }

        $isSource = array_flip($sourceFiles);
        $changedSources = [];
        $tests = [];

        foreach ($changed as $path) {
            if (isset($isSource[$path]) && ! $map->knows($path)) {
                return new self(null, "no known test runs {$path}");
            }

            if (isset($isSource[$path])) {
                $changedSources[] = $path;

                continue;
            }

            if (! isset($map->sources[$path]) && ! self::isTest($path, $testPaths)) {
                return new self(null, "{$path} changed and is neither a <source> file nor a test");
            }

            // A test file deleted since has nothing left to run.
            if (is_file($path)) {
                $tests[$path] = $path;
            }
        }

        foreach ($map->testsOf($changedSources) as $test) {
            $tests[$test] = $test;
        }

        ksort($tests);

        return new self(array_values($tests));
    }

    /**
     * Whether a path is a test file of the suites: one they list, or one of their directories holds
     * with the suffix of its test files.
     *
     * @param list<array{string, string}> $testPaths
     */
    private static function isTest(string $path, array $testPaths): bool
    {
        return array_any($testPaths, static fn (array $testPath): bool => $path === $testPath[0] || (str_starts_with($path, $testPath[0] . '/') && str_ends_with($path, $testPath[1])));
    }
}
