<?php

declare(strict_types=1);

namespace Sonda\Project;

use PhpParser\Node\{Expr, Identifier, Name, Stmt};
use PhpParser\{NodeFinder, ParserFactory};
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node\Expr\{FuncCall, Include_, MethodCall};
use PhpParser\Node\Stmt\{Class_, ClassLike, Const_, Declare_, Else_, Expression, Function_, GroupUse, If_, Namespace_, Nop, Use_};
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
    /** The functions of Pest that configure it and declare no test, by their names in lower case. */
    private const array PEST_CONFIGURATION = ['afterall' => true, 'aftereach' => true, 'beforeall' => true, 'beforeeach' => true, 'covers' => true, 'dataset' => true, 'expect' => true, 'mutates' => true, 'pest' => true, 'uses' => true];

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
     * or code at its top, as a Pest file declares its tests with calls, an enum or a trait of its
     * own beside them, or one that does not parse, whose error the runner reports. PHPUnit refuses a
     * file that declares only an abstract class, a trait, an interface or an enum, whose tests it
     * runs under the classes that use them, each under its own file. A file with no class declares
     * none either where its top holds declarations and calls that configure Pest (see
     * configuresPest()), and nothing else: the `tests/Pest.php` of a suite whose suffix is `.php`,
     * which Pest loads before the run, or a file of helpers or of datasets. An empty one is taken
     * for a test file still to be written.
     */
    public static function declaresTests(string $path): bool
    {
        $errors = new Collecting();
        $statements = new ParserFactory()->createForHostVersion()->parse(Filesystem::read($path), $errors) ?? [];
        $declared = array_filter(new NodeFinder()->findInstanceOf($statements, ClassLike::class), static fn (ClassLike $class): bool => $class->name instanceof Identifier);
        $topLevel = self::topLevel($statements);

        if ($errors->hasErrors() || self::runsCodeAtTheTop($topLevel)) {
            return true;
        }

        if ($declared === []) {
            return $topLevel === [] || ! array_all($topLevel, self::declaresOnly(...));
        }

        return array_any($declared, static fn (ClassLike $class): bool => $class instanceof Class_ && ! $class->isAbstract());
    }

    /**
     * The statements at the top of a file, in a namespace or not.
     *
     * @param array<Stmt> $statements
     *
     * @return array<Stmt>
     */
    private static function topLevel(array $statements): array
    {
        $topLevel = [];

        foreach ($statements as $statement) {
            $topLevel = [...$topLevel, ...($statement instanceof Namespace_ ? $statement->stmts : [$statement])];
        }

        return $topLevel;
    }

    /**
     * Whether a file runs code at its top, as the calls of a Pest file that declare its tests
     * (test(), it(), describe()): an expression outside any function or class, but a require or an
     * include, which a file of PHPUnit that declares only an abstract class may start with, and a
     * call that configures Pest.
     *
     * @param array<Stmt> $topLevel
     */
    private static function runsCodeAtTheTop(array $topLevel): bool
    {
        return array_any($topLevel, static fn (Stmt $statement): bool => $statement instanceof Expression && ! $statement->expr instanceof Include_ && ! self::configuresPest($statement->expr));
    }

    /**
     * Whether a call configures Pest, outside any test: one of its functions that declare no test,
     * and the calls chained to it (`uses(TestCase::class)->in('Feature')`, `pest()->extend(...)`,
     * `expect()->extend(...)`, `dataset(...)`, `beforeEach(...)`).
     */
    private static function configuresPest(Expr $expression): bool
    {
        while ($expression instanceof MethodCall) {
            $expression = $expression->var;
        }

        return $expression instanceof FuncCall && $expression->name instanceof Name && isset(self::PEST_CONFIGURATION[$expression->name->toLowerString()]);
    }

    /**
     * Whether a statement at the top of a file with no class declares something, and runs nothing
     * that may declare a test: a function, one declared in a condition included, a constant, an
     * import, `declare()`, and an expression that runsCodeAtTheTop() leaves out, a require or a call
     * that configures Pest.
     */
    private static function declaresOnly(Stmt $statement): bool
    {
        if ($statement instanceof If_) {
            return self::declaresFunctionsOnly($statement);
        }

        return $statement instanceof Function_ || $statement instanceof Const_ || $statement instanceof Use_ || $statement instanceof GroupUse || $statement instanceof Declare_ || $statement instanceof Nop || $statement instanceof Expression;
    }

    /** Whether a condition holds only functions, as a helper declared unless it exists (`if (! function_exists('shout'))`). */
    private static function declaresFunctionsOnly(If_ $condition): bool
    {
        return $condition->elseifs === [] && ! $condition->else instanceof Else_ && array_all($condition->stmts, static fn (Stmt $statement): bool => $statement instanceof Function_);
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
