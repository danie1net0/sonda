<?php

declare(strict_types=1);

namespace Sonda\Project;

use PhpParser\Node\Identifier;
use PhpParser\{NodeFinder, ParserFactory};
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node\Stmt\{Class_, ClassLike};
use SebastianBergmann\FileIterator\Facade;
use Sonda\Filesystem;

use function str_starts_with;

/**
 * The test files of the suites, as TestConfiguration reads their directories and files: those a
 * suite lists, and those one of its directories holds with the prefix and the suffix of its test
 * files, outside what the suite excludes.
 *
 * @phpstan-import-type TestPath from TestConfiguration
 */
final readonly class TestFiles
{
    /**
     * The test files the suites hold on disk, as sorted real paths, listed as PHPUnit lists them, by
     * the file iterator of the project's PHPUnit: under a directory, through its symbolic links,
     * outside its hidden directories and those that cannot be read, where the version of PHPUnit
     * leaves them out.
     *
     * @param list<TestPath> $testPaths the directories and files of the test suites, as TestConfiguration reads them
     *
     * @return list<string>
     */
    public static function in(array $testPaths): array
    {
        $files = [];

        foreach ($testPaths as [$path, $prefix, $suffix, $excluded]) {
            $files = [...$files, ...self::under($path, $prefix, $suffix, $excluded)];
        }

        $files = array_unique($files);
        sort($files);

        return $files;
    }

    /**
     * Whether a path is a test file of the suites: one they list, or one of their directories holds
     * with the prefix and the suffix of its test files, outside what its suite excludes.
     *
     * @param list<TestPath> $testPaths
     */
    public static function contains(string $path, array $testPaths): bool
    {
        return array_any($testPaths, static fn (array $testPath): bool => $path === $testPath[0] || self::isTestOf($path, ...$testPath));
    }

    /**
     * Whether a test file declares tests the runner can run under it: a class that is not abstract,
     * or no class at all, as a Pest file, or one that does not parse, whose error the runner reports.
     * PHPUnit refuses a file that declares only an abstract class, a trait, an interface or an enum,
     * whose tests it runs under the classes that use them, each under its own file.
     */
    public static function declaresTests(string $path): bool
    {
        $statements = new ParserFactory()->createForHostVersion()->parse(Filesystem::read($path), new Collecting()) ?? [];
        $declared = array_filter(new NodeFinder()->findInstanceOf($statements, ClassLike::class), static fn (ClassLike $class): bool => $class->name instanceof Identifier);

        return $declared === [] || array_any($declared, static fn (ClassLike $class): bool => $class instanceof Class_ && ! $class->isAbstract());
    }

    /**
     * The test files under a directory of a suite, or the file a suite lists.
     *
     * @param non-empty-string       $path
     * @param list<non-empty-string> $excluded
     *
     * @return list<string>
     */
    private static function under(string $path, string $prefix, string $suffix, array $excluded): array
    {
        $files = [];
        $files[] = $path;

        if (is_file($path)) {
            return $files;
        }

        return new Facade()->getFilesAsArray($path, $suffix, $prefix, $excluded);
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
