<?php

declare(strict_types=1);

namespace Sonda\Project;

use RuntimeException;
use SebastianBergmann\FileIterator\Facade;
use SimpleXMLElement;
use Sonda\Filesystem;

use function dirname, implode, in_array, strpos, substr, trim;

/**
 * What sonda needs from the project's phpunit.xml: the bootstrap, the test suites and the
 * `<source>`, both as the files PHPUnit measures and as the directories that hold them. A
 * directory of `<source>` is its path, its prefix, its suffix, and whether it counts for the coverage.
 * A path of a test suite is a directory, as the configuration names it, made absolute, a pattern
 * left for PHPUnit's file iterator to expand as PHPUnit has it do, with the prefix and the suffix of
 * its test files and what its suite excludes, the same way; or a file the suite lists, by its real
 * path, with none of these. A directory or a file whose `phpVersion` the PHP that runs the tests
 * does not meet is none, as PHPUnit passes over it.
 *
 * @phpstan-type Directory array{non-empty-string, string, non-empty-string, bool}
 * @phpstan-type TestPath array{non-empty-string, string, string, list<non-empty-string>}
 */
final readonly class TestConfiguration
{
    /**
     * The operators PHPUnit takes in the `phpVersionOperator` of a directory or a file of a suite.
     *
     * @var list<non-empty-string>
     */
    private const array VERSION_OPERATORS = ['<', 'lt', '<=', 'le', '>', 'gt', '>=', 'ge', '==', '=', 'eq', '!=', '<>', 'ne'];

    /**
     * @param list<string>   $sourceDirectories the directories of `<source><include>` that count for the coverage, patterns expanded, those that exist
     * @param list<string>   $excludedPaths     the directories and files `<source><exclude>` leaves out whole, whatever their names
     * @param string|null    $memoryLimit       the memory_limit of `<php><ini>`, what the tests may use
     * @param list<string>   $sourceFiles       the files of `<source><include><file>` that count for the coverage, those that exist
     * @param list<string>   $files             the files the coverage is about, those PHPUnit measures, as sorted real paths
     * @param list<TestPath> $defaultTestPaths  the directories and files of the suites PHPUnit runs with no arguments, those `defaultTestSuite` names, or all
     * @param list<TestPath> $archTestPaths     those of them the configuration puts in the group `arch` (`groups="arch"`), whose tests inspect the code instead of running it
     * @param bool           $choosesGroups     whether `<groups>` names groups to run or to leave out, which PHPUnit applies with no arguments
     * @param bool           $groupsTests       whether a directory or a file of the suites PHPUnit runs with no arguments puts its tests in groups (`groups="slow"`),
     *                                          which PHPUnit gives them only from its suites, not to a test file given by its path
     */
    public function __construct(
        public string $path,
        public ?string $bootstrap,
        public array $sourceDirectories,
        public array $excludedPaths,
        public ?string $memoryLimit = null,
        public array $sourceFiles = [],
        public array $files = [],
        public array $defaultTestPaths = [],
        public array $archTestPaths = [],
        public bool $choosesGroups = false,
        public bool $groupsTests = false,
    ) {
    }

    /** `phpunit.xml` wins over `phpunit.dist.xml`, and that one over `phpunit.xml.dist`, as in PHPUnit. */
    public static function find(string $projectRoot): string
    {
        foreach (['phpunit.xml', 'phpunit.dist.xml', 'phpunit.xml.dist'] as $name) {
            if (is_file($projectRoot . '/' . $name)) {
                return $projectRoot . '/' . $name;
            }
        }

        throw new RuntimeException("No phpunit.xml, phpunit.dist.xml or phpunit.xml.dist in {$projectRoot}.");
    }

    public static function load(string $path): self
    {
        $contents = Filesystem::read($path);
        $usedInternalErrors = libxml_use_internal_errors(true);

        try {
            $xml = simplexml_load_string($contents);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($usedInternalErrors);
        }

        if (! $xml instanceof SimpleXMLElement) {
            throw new RuntimeException("The file {$path} is not valid XML.");
        }

        $base = dirname($path);
        $bootstrap = isset($xml['bootstrap']) ? Filesystem::absolute((string) $xml['bootstrap'], $base) : null;
        $included = self::directories($xml, '/phpunit/source/include/directory', $base);
        $excluded = self::directories($xml, '/phpunit/source/exclude/directory', $base);
        $includedFiles = self::files($xml, '/phpunit/source/include/file', $base);
        $excludedFiles = array_keys(self::files($xml, '/phpunit/source/exclude/file', $base));
        $sources = self::sourceDirectories($included);
        $sourceFiles = self::existingFiles(array_keys(array_filter($includedFiles)));

        if ($sources === [] && $sourceFiles === []) {
            throw new RuntimeException("The file {$path} has no existing <source><include><directory> nor <source><include><file>: sonda needs one to know what to measure.");
        }

        return new self(
            $path,
            $bootstrap,
            $sources,
            [...self::wholeDirectories($excluded, [...array_column($included, 2), ...array_keys($includedFiles)]), ...$excludedFiles],
            self::memoryLimit($xml),
            $sourceFiles,
            self::coverageFiles($included, $includedFiles, $excluded, $excludedFiles),
            self::testPaths($xml, $base, self::defaultSuites($xml)),
            self::testPaths($xml, $base, self::defaultSuites($xml), 'arch'),
            isset($xml->groups->include->group) || isset($xml->groups->exclude->group),
            self::groupsTests($xml, self::defaultSuites($xml)),
        );
    }

    /**
     * The files PHPUnit measures, as its SourceMapper::mapForCodeCoverage() finds them: those of
     * the directories included, by their prefixes and suffixes, outside their hidden directories,
     * and the files included, minus those excluded, minus what does not count for the coverage.
     *
     * @param list<Directory>     $included
     * @param array<string, bool> $includedFiles path => whether it counts for the coverage
     * @param list<Directory>     $excluded
     * @param list<string>        $excludedFiles
     *
     * @return list<string>
     */
    private static function coverageFiles(array $included, array $includedFiles, array $excluded, array $excludedFiles): array
    {
        $files = [];

        // The iterator leaves out the directories whose name starts with a dot, as PHPUnit does.
        foreach (self::aggregated($included) as $directory => [$prefixes, $suffixes]) {
            $files = [...$files, ...new Facade()->getFilesAsArray($directory, $suffixes, $prefixes)];
        }

        $files = [...$files, ...self::realPaths(array_keys($includedFiles))];

        foreach (self::aggregated($excluded) as $directory => [$prefixes, $suffixes]) {
            $files = array_diff($files, new Facade()->getFilesAsArray($directory, $suffixes, $prefixes));
        }

        $files = array_diff($files, self::realPaths($excludedFiles));

        foreach ($included as [$directory, $prefix, $suffix, $counts]) {
            if (! $counts) {
                $files = array_diff($files, new Facade()->getFilesAsArray($directory, $suffix, $prefix));
            }
        }

        $files = array_unique(array_diff($files, self::realPaths(array_keys(array_diff_key($includedFiles, array_filter($includedFiles))))));
        sort($files);

        return $files;
    }

    /**
     * The directories as PHPUnit walks them: those of the same path together, with the prefixes
     * and suffixes of each, any of which a file may match.
     *
     * @param list<Directory> $directories
     *
     * @return array<non-empty-string, array{list<non-empty-string>, list<non-empty-string>}>
     */
    private static function aggregated(array $directories): array
    {
        $aggregated = [];

        foreach ($directories as [$path, $prefix, $suffix]) {
            $aggregated[$path][0] ??= [];
            $aggregated[$path][1][] = $suffix;

            if ($prefix !== '') {
                $aggregated[$path][0][] = $prefix;
            }
        }

        return $aggregated;
    }

    /**
     * The directories of `<source><include>` for the instrumentation to look in: those that count for
     * the coverage, each pattern as the directories it matches. A pattern with `**` matches at any
     * depth, so the directory it starts from stands for all it matches.
     *
     * @param list<Directory> $included
     *
     * @return list<string>
     */
    private static function sourceDirectories(array $included): array
    {
        $directories = [];

        foreach ($included as [$path, , , $counts]) {
            if (! $counts) {
                continue;
            }

            $globstar = strpos($path, '**');
            $directories = [...$directories, ...self::matches($globstar === false ? $path : substr($path, 0, $globstar))];
        }

        return $directories;
    }

    /**
     * The directories of `<source><exclude>` that leave out every file under them that `<include>`
     * takes, which the instrumentation can leave out whole: those without a prefix whose suffix ends
     * the suffix of every included directory and the name of every included file. The others only
     * narrow the files PHPUnit measures.
     *
     * @param list<Directory> $excluded
     * @param list<string>    $includedNames the suffixes of the included directories and the paths of the included files
     *
     * @return list<string>
     */
    private static function wholeDirectories(array $excluded, array $includedNames): array
    {
        $directories = [];

        foreach ($excluded as [$path, $prefix, $suffix]) {
            if ($prefix === '' && array_all($includedNames, static fn (string $name): bool => str_ends_with($name, $suffix))) {
                $directories = [...$directories, ...self::matches($path)];
            }
        }

        return $directories;
    }

    /**
     * The directories a path of the configuration names: those its pattern matches, or the path
     * itself when it is a directory; none when nothing is there.
     *
     * @return list<string>
     */
    private static function matches(string $pattern): array
    {
        return glob($pattern, GLOB_ONLYDIR) ?: [];
    }

    /**
     * The directories the query finds, each with its prefix and its suffix, `.php` when it names
     * none, and whether it counts for the coverage, as PHPUnit reads them.
     *
     * @return list<Directory>
     */
    private static function directories(SimpleXMLElement $xml, string $query, string $base): array
    {
        $directories = [];

        foreach ($xml->xpath($query) ?: [] as $element) {
            $suffix = (string) $element['suffix'];
            $directories[] = [Filesystem::absolute(trim((string) $element), $base), (string) $element['prefix'], $suffix !== '' ? $suffix : '.php', self::counts($element)];
        }

        return $directories;
    }

    /**
     * The files the query finds, each with whether it counts for the coverage.
     *
     * @return array<string, bool>
     */
    private static function files(SimpleXMLElement $xml, string $query, string $base): array
    {
        $files = [];

        foreach ($xml->xpath($query) ?: [] as $element) {
            $files[Filesystem::absolute(trim((string) $element), $base)] = self::counts($element);
        }

        return $files;
    }

    /** Whether an entry of `<source><include>` counts for the coverage: all do, but those that say no. */
    private static function counts(SimpleXMLElement $element): bool
    {
        return (string) $element['includeInCodeCoverage'] !== 'false';
    }

    /**
     * PHPUnit passes over a file of `<source>` that does not exist.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private static function existingFiles(array $paths): array
    {
        return array_values(array_filter($paths, is_file(...)));
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string> the real paths of the files that exist
     */
    private static function realPaths(array $paths): array
    {
        return array_map(Filesystem::realPath(...), self::existingFiles($paths));
    }

    /**
     * The directories and files of the test suites, as PHPUnit hands them to its file iterator: a
     * directory as the configuration names it, a pattern among them, with the prefix and the suffix
     * of its test files, `Test.php` when it names none, and the paths its suite excludes; a file
     * alone, by its real path, when it exists; but those PHPUnit passes over on this version of PHP.
     *
     * @param array<int, string> $suiteNames the suites to read, by name, or none for all of them
     * @param string|null        $group      the group whose directories and files to read, or null for all of them
     *
     * @return list<TestPath>
     */
    private static function testPaths(SimpleXMLElement $xml, string $base, array $suiteNames, ?string $group = null): array
    {
        $testPaths = [];

        foreach (self::suites($xml, $suiteNames) as $suite) {
            $testPaths = [...$testPaths, ...self::suiteTestPaths($suite, $base, $group)];
        }

        return $testPaths;
    }

    /**
     * The test suites of the configuration, those named or all of them.
     *
     * @param array<int, string> $suiteNames the suites to read, by name, or none for all of them
     *
     * @return list<SimpleXMLElement>
     */
    private static function suites(SimpleXMLElement $xml, array $suiteNames): array
    {
        $suites = [];

        foreach ($xml->xpath('/phpunit/testsuites/testsuite') ?: [] as $suite) {
            if ($suiteNames !== [] && ! in_array((string) $suite['name'], $suiteNames, true)) {
                continue;
            }

            $suites[] = $suite;
        }

        return $suites;
    }

    /**
     * Whether a directory or a file of the suites PHPUnit runs with no arguments puts its tests in
     * groups (`groups="slow"`), those it reads on this version of PHP. PHPUnit gives the tests those
     * groups only when it finds them in its suites, not when it runs a test file given by its path.
     *
     * @param array<int, string> $suiteNames the suites PHPUnit runs with no arguments, by name, or none for all of them
     */
    private static function groupsTests(SimpleXMLElement $xml, array $suiteNames): bool
    {
        $grouped = [];

        foreach (self::suites($xml, $suiteNames) as $suite) {
            $grouped = [...$grouped, ...($suite->xpath('directory[@groups] | file[@groups]') ?: [])];
        }

        return array_any($grouped, static fn (SimpleXMLElement $element): bool => self::groupNames($element) !== [] && self::readOnThisPhp($element));
    }

    /**
     * The suites PHPUnit runs with no arguments, by name: those `defaultTestSuite` lists, separated
     * by commas, or none when it names none, and then PHPUnit runs them all.
     *
     * @return array<int, string>
     */
    private static function defaultSuites(SimpleXMLElement $xml): array
    {
        $names = explode(',', (string) $xml['defaultTestSuite']);

        return array_filter($names, static fn (string $name): bool => $name !== '');
    }

    /**
     * The directories and files of one test suite, those of a group or all, those PHPUnit reads on
     * this version of PHP. What it excludes applies to its directories, not to the files it lists,
     * as in PHPUnit.
     *
     * @return list<TestPath>
     */
    private static function suiteTestPaths(SimpleXMLElement $suite, string $base, ?string $group): array
    {
        $excluded = self::suiteExclusions($suite, $base);
        $testPaths = [];

        foreach ($suite->directory as $element) {
            if (! self::inGroup($element, $group) || ! self::readOnThisPhp($element)) {
                continue;
            }

            $suffix = (string) $element['suffix'];
            $testPaths[] = [Filesystem::absolute(trim((string) $element), $base), (string) $element['prefix'], $suffix !== '' ? $suffix : 'Test.php', $excluded];
        }

        foreach ($suite->file as $element) {
            if (! self::inGroup($element, $group) || ! self::readOnThisPhp($element)) {
                continue;
            }

            $file = Filesystem::absolute(trim((string) $element), $base);

            if (is_file($file)) {
                $testPaths[] = [Filesystem::realPath($file), '', '', []];
            }
        }

        return $testPaths;
    }

    /**
     * Whether a directory or a file of a suite puts its tests in a group (see groupNames()). Any is
     * among all of them (null).
     */
    private static function inGroup(SimpleXMLElement $element, ?string $group): bool
    {
        return $group === null || in_array($group, self::groupNames($element), true);
    }

    /**
     * The groups a directory or a file of a suite puts its tests in, as PHPUnit reads its `groups`:
     * names separated by commas, the spaces around each and the empty ones left out.
     *
     * @return list<string>
     */
    private static function groupNames(SimpleXMLElement $element): array
    {
        $names = [];

        foreach (explode(',', (string) $element['groups']) as $name) {
            $name = trim($name);

            if ($name === '') {
                continue;
            }

            $names[] = $name;
        }

        return $names;
    }

    /**
     * Whether PHPUnit reads a directory or a file of a suite on the PHP that runs the tests, the one
     * that runs Sonda: when its version meets the `phpVersion` of the element by its
     * `phpVersionOperator`, its own version by `>=` when it names none. PHPUnit refuses any other
     * operator than those it lists.
     */
    private static function readOnThisPhp(SimpleXMLElement $element): bool
    {
        $version = isset($element['phpVersion']) ? (string) $element['phpVersion'] : PHP_VERSION;
        $operator = isset($element['phpVersionOperator']) ? (string) $element['phpVersionOperator'] : '>=';

        if (! in_array($operator, self::VERSION_OPERATORS, true)) {
            throw new RuntimeException("The phpVersionOperator \"{$operator}\" of a test suite is not one PHPUnit takes: " . implode(', ', self::VERSION_OPERATORS) . '.');
        }

        return version_compare(PHP_VERSION, $version, $operator);
    }

    /**
     * The paths a suite excludes, made absolute, patterns among them, for PHPUnit's file iterator to
     * resolve as it does for PHPUnit. An empty one, which PHPUnit passes over, would be the directory
     * of the configuration.
     *
     * @return list<non-empty-string>
     */
    private static function suiteExclusions(SimpleXMLElement $suite, string $base): array
    {
        $excluded = [];

        foreach ($suite->exclude as $element) {
            $pattern = trim((string) $element);

            if ($pattern === '') {
                continue;
            }

            $excluded[] = Filesystem::absolute($pattern, $base);
        }

        return $excluded;
    }

    private static function memoryLimit(SimpleXMLElement $xml): ?string
    {
        $values = $xml->xpath('/phpunit/php/ini[@name="memory_limit"]/@value') ?: [];

        return $values === [] ? null : trim((string) $values[0]);
    }
}
