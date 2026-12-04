<?php

declare(strict_types=1);

namespace Sonda\Project;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use function str_starts_with;

/**
 * The test files of the suites, as TestConfiguration reads their directories and files: those a
 * suite lists, and those one of its directories holds with the prefix and the suffix of its test
 * files, outside what the suite excludes.
 */
final readonly class TestFiles
{
    /**
     * The test files the suites hold on disk, sorted. A directory reached through a symbolic link is
     * left out: PHP names the files it loads by their real paths, which are not under the directory.
     *
     * @param list<array{string, string, string, list<string>}> $testPaths the directories and files of the test suites, as TestConfiguration reads them
     *
     * @return list<string>
     */
    public static function in(array $testPaths): array
    {
        $files = [];

        foreach ($testPaths as $testPath) {
            foreach (self::under($testPath[0]) as $file) {
                if (self::contains($file, [$testPath])) {
                    $files[$file] = $file;
                }
            }
        }

        ksort($files);

        return array_values($files);
    }

    /**
     * Whether a path is a test file of the suites: one they list, or one of their directories holds
     * with the prefix and the suffix of its test files, outside what its suite excludes.
     *
     * @param list<array{string, string, string, list<string>}> $testPaths
     */
    public static function contains(string $path, array $testPaths): bool
    {
        return array_any($testPaths, static fn (array $testPath): bool => $path === $testPath[0] || self::isTestOf($path, ...$testPath));
    }

    /**
     * The files under a directory of a suite, or the file a suite lists.
     *
     * @return list<string>
     */
    private static function under(string $path): array
    {
        $files = [];
        $files[] = $path;

        if (is_file($path)) {
            return $files;
        }

        // Keyed by their paths.
        return array_keys(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path))));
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
