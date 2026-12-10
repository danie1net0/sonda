<?php

declare(strict_types=1);

namespace Sonda\Project;

use InvalidArgumentException;

use function implode, in_array, preg_match, str_contains, str_starts_with, substr;

/** The test paths among the arguments handed to the runner, apart from its options and its configuration file. */
final readonly class TestSelection
{
    /**
     * Options whose next token is a required value in PHPUnit, Pest or ParaTest.
     * ParaTest also accepts separate optional values, unlike PHPUnit's CLI parser.
     * Inline values and unknown options are left to the runner to interpret and validate.
     * `--bootstrap` is not among them: TestOptions takes it, with its value, off the arguments of
     * the runner, and Sonda gives the runner its own.
     *
     * @var list<string>
     */
    private const array VALUE_OPTIONS = [
        '--atleast-version', '--cache-directory', '--columns',
        '--coverage-filter', '--coverage-clover', '--coverage-cobertura', '--coverage-crap4j',
        '--coverage-html', '--coverage-openclover', '--coverage-php', '--coverage-xml', '--coverage-jsonl',
        '--default-time-limit', '--exclude-group', '--filter', '--exclude-filter',
        '--generate-baseline', '--use-baseline', '--group', '--covers', '--uses',
        '--requires-php-extension', '--include-path', '--list-tests-xml', '--log-junit', '--log-json',
        '--log-otr', '--log-teamcity', '--order-by', '--random-order-seed', '--random-seed', '--testdox-html',
        '--testdox-text', '--test-suffix',
        '--log-events-text', '--log-events-verbose-text', '--extension', '-d',
        '--diff-context', '--repeat', '--retry', '--run-test-id', '--test-files-file',
        '--test-id-filter-file', '--timeout', '--details-limit', '--triggering-tests-limit',
        '--max-batch-size', '-m', '--passthru-php', '--processes', '-p', '--max-processes',
        '--runner', '--tmp-dir', '--shard', '--shard-test-distribution', '--shard-test-distribution-seed',
        '--min', '--exactly', '--id', '--class', '--ignore', '--issue', '--pr', '--pull-request',
        '--test-directory', '--assignee', '--ticket',
    ];

    /**
     * Options that choose among the suites of the configuration: beside a generated one, whose only
     * suite is the paths given, they would leave it out. PHPUnit ignores them when paths are given.
     *
     * @var list<string>
     */
    private const array SUITE_FILTERS = ['--testsuite', '--exclude-testsuite'];

    /**
     * Flags of the runners spelled as an abbreviation of an option with a value: `--testdox` is a
     * flag of its own, not `--testdox-html` cut short. `--coverage` is Pest's.
     *
     * @var list<string>
     */
    private const array FLAGS_LIKE_ABBREVIATIONS = ['--coverage', '--list-tests', '--random-order', '--testdox'];

    /**
     * The option of PHPUnit 13 that names a file listing test files to run, which choose the tests
     * as paths do: PHPUnit runs them beside the paths given, in place of the suites of the configuration.
     */
    private const string TEST_FILES_FILE = '--test-files-file';

    /**
     * The options that choose the groups to run and to leave out: they take the place of those of
     * the configuration, whose `<groups>` the run with no arguments applies.
     *
     * @var list<string>
     */
    private const array GROUP_FILTERS = ['--group', '--exclude-group'];

    /**
     * The flag of PHPUnit 12.5 that runs the tests the configuration leaves out: it sets aside its
     * `<groups>` and its `defaultTestSuite`.
     */
    private const string ALL = '--all';

    /**
     * The flag that has the runner leave the configuration aside: its suites, its `<groups>` and
     * the groups of its directories and files, by which the run with no arguments chose the tests
     * the map knows.
     */
    private const string NO_CONFIGURATION = '--no-configuration';

    /**
     * Options Sonda reads itself: the suite filters, `--test-files-file`, the group filters, `--all`
     * and `--no-configuration`, which make `--affected` stand aside, and `--test-suffix`, which the
     * configuration generated for several paths takes. PHPUnit and Pest expand an abbreviation of
     * them, the value inline too (`--testsu=Unit`), which Sonda would miss.
     *
     * @var list<string>
     */
    private const array READ_BY_SONDA = [...self::SUITE_FILTERS, '--test-suffix', self::TEST_FILES_FILE, ...self::GROUP_FILTERS, self::ALL, self::NO_CONFIGURATION];

    /**
     * The suffixes of the test files PHPUnit looks for in a directory of its command line when
     * `--test-suffix` names none.
     *
     * @var list<non-empty-string>
     */
    private const array TEST_SUFFIXES = ['Test.php', '.phpt'];

    /**
     * @param list<string> $options the arguments that are not paths, minus `-c`/`--configuration` and its file
     *                              and minus the suite filters, `--testsuite` and `--exclude-testsuite`, with their values
     * @param list<string> $paths   test files and directories, as given
     * @param list<string> $suites         the suite filters with their values, as given, which choose the tests to run as paths do
     * @param bool         $listsTestFiles whether the options name a file of test files to run (`--test-files-file`), which
     *                                     choose the tests as paths do
     * @param bool         $choosesGroups  whether the options name groups to run or to leave out (`--group`, `--exclude-group`)
     * @param bool         $runsAll        whether the options ask for the tests the configuration leaves out (`--all`)
     * @param bool         $ignoresConfiguration whether the options have the runner leave the configuration aside (`--no-configuration`)
     * @param bool         $artisan        whether the runner is `php artisan test`, whose Collision names the configuration of
     *                                     the project to PHPUnit and ParaTest whatever the arguments: a configuration named
     *                                     beats `--no-configuration`, so the runner reads it all the same
     */
    public function __construct(
        public array $options,
        public array $paths,
        public ?string $configuration = null,
        public array $suites = [],
        public bool $listsTestFiles = false,
        public bool $choosesGroups = false,
        public bool $runsAll = false,
        public bool $ignoresConfiguration = false,
        public bool $artisan = false,
    ) {
    }

    /** @param list<string> $runnerArguments */
    public static function of(array $runnerArguments, bool $pest = false, bool $parallel = false, bool $artisan = false): self
    {
        $options = [];
        $paths = [];
        $configuration = null;
        $suites = [];
        $listsTestFiles = false;
        $choosesGroups = false;
        $runsAll = false;
        $ignoresConfiguration = false;
        $count = count($runnerArguments);

        for ($index = 0; $index < $count; $index++) {
            $argument = $runnerArguments[$index];
            $next = $runnerArguments[$index + 1] ?? null;

            if ($argument === '--') {
                array_push($paths, ...array_slice($runnerArguments, $index + 1));

                break;
            }

            $found = self::configurationAt($argument, $next);

            if ($found !== null) {
                [$configuration, $taken] = $found;
                $index += $taken - 1;

                continue;
            }

            if (in_array($argument, self::SUITE_FILTERS, true)) {
                array_push($suites, ...array_slice($runnerArguments, $index, 2));
                $index++;

                continue;
            }

            if (self::isInlineSuiteFilter($argument)) {
                $suites[] = $argument;

                continue;
            }

            if (! str_starts_with($argument, '-')) {
                $paths[] = $argument;

                continue;
            }

            self::refuseAbbreviation($argument);
            self::refuseAbbreviationReadBySonda($argument);
            $options[] = $argument;
            $listsTestFiles = $listsTestFiles || self::names($argument, self::TEST_FILES_FILE);
            $choosesGroups = $choosesGroups || array_any(self::GROUP_FILTERS, static fn (string $filter): bool => self::names($argument, $filter));
            $runsAll = $runsAll || $argument === self::ALL;
            $ignoresConfiguration = $ignoresConfiguration || $argument === self::NO_CONFIGURATION;

            if ($next !== null && self::takesValue($argument, $next, $pest, $parallel)) {
                $options[] = $next;
                $index++;
            }
        }

        return new self($options, $paths, $configuration, $suites, $listsTestFiles, $choosesGroups, $runsAll, $ignoresConfiguration, $artisan);
    }

    /**
     * Whether the runner reads a configuration: the one named (`-c`, `--configuration`), which it
     * reads even beside `--no-configuration`, the one `php artisan test` names to it, or its own,
     * unless `--no-configuration` leaves it aside, and with it its bootstrap, its suites, its groups
     * and its `<php>` settings.
     */
    public function readsConfiguration(): bool
    {
        return ! $this->ignoresConfiguration || $this->configuration !== null || $this->artisan;
    }

    /**
     * The suffixes of the test files in the directories given, as the runner takes them: those of
     * every `--test-suffix`, which older versions of PHPUnit separate by commas, or its own.
     *
     * @return list<non-empty-string>
     */
    public function testSuffixes(): array
    {
        $suffixes = [];

        foreach ($this->options as $index => $option) {
            $value = match (true) {
                $option === '--test-suffix' => $this->options[$index + 1] ?? '',
                str_starts_with($option, '--test-suffix=') => substr($option, strlen('--test-suffix=')),
                default => '',
            };
            $suffixes = [...$suffixes, ...array_filter(explode(',', $value), static fn (string $suffix): bool => $suffix !== '')];
        }

        return $suffixes !== [] ? $suffixes : self::TEST_SUFFIXES;
    }

    /**
     * The configuration file an argument names, with how many arguments that takes: two for
     * `-c file` and `--configuration file`, one for `--configuration=file` and `-cfile`. Null when
     * the argument names none.
     *
     * @return array{non-empty-string, int}|null
     */
    private static function configurationAt(string $argument, ?string $next): ?array
    {
        if ($argument === '-c' || $argument === '--configuration') {
            return self::configurationFile($next ?? '', 2);
        }

        if (str_starts_with($argument, '--configuration=')) {
            return self::configurationFile(substr($argument, strlen('--configuration=')), 1);
        }

        if (str_starts_with($argument, '-c')) {
            return self::configurationFile(substr($argument, 2), 1);
        }

        return null;
    }

    /** Whether the argument is the option given, its value apart or inline, as `--group slow` or `--group=slow`. */
    private static function names(string $argument, string $option): bool
    {
        return $argument === $option || str_starts_with($argument, $option . '=');
    }

    /** Whether the argument is a suite filter with its value inline, as `--testsuite=Unit`. */
    private static function isInlineSuiteFilter(string $argument): bool
    {
        return array_any(self::SUITE_FILTERS, static fn (string $filter): bool => str_starts_with($argument, $filter . '='));
    }

    /**
     * An abbreviation of a long option whose value comes apart, as `--filt Short`, stops the command:
     * PHPUnit and Pest expand it, and would read the next argument as its value, which Sonda would
     * take for a test path. ParaTest expands none. Inline, as `--filt=Short`, the value goes with
     * the option whatever it stands for (see refuseAbbreviationReadBySonda()).
     */
    private static function refuseAbbreviation(string $argument): void
    {
        if (! str_starts_with($argument, '--') || str_contains($argument, '=') || in_array($argument, [...self::VALUE_OPTIONS, ...self::FLAGS_LIKE_ABBREVIATIONS], true)) {
            return;
        }

        $expansions = array_filter([...self::VALUE_OPTIONS, ...self::SUITE_FILTERS], static fn (string $option): bool => str_starts_with($option, $argument));

        if ($expansions === []) {
            return;
        }

        throw new InvalidArgumentException("The option {$argument} may stand for " . implode(' or ', $expansions) . ', whose value Sonda must tell apart from the test paths: write the option in full.');
    }

    /**
     * An abbreviation of an option Sonda reads, as `--al` or `--testsu=Unit` with its value inline,
     * stops the command: PHPUnit and Pest expand it, and Sonda would miss the option, running other
     * tests than those it asks for. An empty name, as in `--=Unit`, abbreviates nothing. Apart, the
     * abbreviation of an option with a value has already stopped it (see refuseAbbreviation()).
     */
    private static function refuseAbbreviationReadBySonda(string $argument): void
    {
        if (preg_match('/^--[^=]+/', $argument, $match) !== 1) {
            return;
        }

        $option = $match[0];
        $expansions = array_filter(self::READ_BY_SONDA, static fn (string $full): bool => $full !== $option && str_starts_with($full, $option));

        if ($expansions === []) {
            return;
        }

        throw new InvalidArgumentException("The option {$option} may stand for " . implode(' or ', $expansions) . ', which Sonda reads before the runner does: write the option in full.');
    }

    /** @return array{non-empty-string, int} */
    private static function configurationFile(string $file, int $taken): array
    {
        if ($file === '') {
            throw new InvalidArgumentException('The option --configuration needs a file.');
        }

        $found = [];
        $found[] = $file;
        $found[] = $taken;

        return $found;
    }

    /** Whether the runner reads the argument after an option as the option's value. */
    private static function takesValue(string $option, string $next, bool $pest, bool $parallel): bool
    {
        // ParaTest gives these an optional value of their own, which may come apart. Written with an
        // empty `=`, the value is the empty one and the next argument stays apart, as Symfony Console reads it.
        if ($parallel && in_array($option, ['--colors', '--coverage-text'], true)) {
            return ! str_starts_with($next, '-');
        }

        // ParaTest gives --shard an optional value too, but Pest reads it before, always with the next argument.
        if ($parallel && ! $pest && $option === '--shard') {
            return ! str_starts_with($next, '-');
        }

        // Pest uses -p and --retry as flags, unlike ParaTest and PHPUnit 13.
        return in_array($option, self::VALUE_OPTIONS, true)
            && (! $pest || ! in_array($option, ['-p', '--retry'], true));
    }
}
