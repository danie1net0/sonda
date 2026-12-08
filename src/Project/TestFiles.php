<?php

declare(strict_types=1);

namespace Sonda\Project;

use PhpParser\Node\Identifier;
use PhpParser\{NodeFinder, ParserFactory};
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node\Stmt\{Class_, ClassLike};
use SebastianBergmann\FileIterator\Facade;
use Sonda\Filesystem;

/**
 * The test files of the suites, as TestConfiguration reads their directories and files: those a
 * suite lists, and those one of its directories holds with the prefix and the suffix of its test
 * files, outside what the suite excludes. Those of the suites PHPUnit runs with no arguments are
 * the test files the whole suite runs, the only ones the test map knows and `--affected` runs.
 *
 * @phpstan-import-type TestPath from TestConfiguration
 */
final readonly class TestFiles
{
    /**
     * The test files the suites hold on disk, as sorted real paths, listed as PHPUnit lists them, by
     * the file iterator of the project's PHPUnit: under a directory, or under each a pattern matches
     * (`**` at any depth, none included), through its symbolic links, outside its hidden directories
     * and those that cannot be read, where the version of PHPUnit leaves them out, and outside what
     * the suite excludes, resolved the same way.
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
     * The test files under a directory of a suite, or under those its pattern matches, or the file
     * a suite lists.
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
}
