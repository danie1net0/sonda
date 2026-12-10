<?php

declare(strict_types=1);

namespace Sonda\Cli;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Sonda\{ComposerFiles, Filesystem, Run, Scope, Settings};
use Sonda\Git\{ChangedLines, ChangedPaths, Git};
use Sonda\Project\{AffectedTests, DirectRequires, IncludedFiles, Runner, SuiteConfiguration, TestConfiguration, TestFiles, TestMap, TestSelection, ViewFolders};
use Sonda\Report\Compat\CoverageApis;
use Sonda\Report\{ChangeCoverage, CodeQuality, CoverageBuilder, TextSummary, Uncovered, UnparsableFiles};
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Report\{Clover, Cobertura};
use SebastianBergmann\CodeCoverage\Report\Html\Facade;

use function dirname, implode, str_starts_with, substr, trim;

/**
 * `sonda test`: runs the project's tests instrumented, then reports the coverage of the
 * `<source>` of its phpunit.xml. With `--changed=<ref>` or `--files=`, only those files are
 * measured and anything left uncovered fails the command: in a changed file, the changed lines
 * and the methods they touch; in a new file or one named in `--files=`, the whole file.
 *
 * @phpstan-import-type Gaps from Uncovered
 */
final readonly class TestCommand
{
    /**
     * @param array<string, string> $startEnvironment the environment sonda started in, which gives the work
     *                                                directory (WorkDirectory::default()): worked out only when a
     *                                                run measures, so `--version` and `compare` never touch it
     */
    public function __construct(
        private ProcessRunner $processes,
        private string $sondaRoot,
        private array $startEnvironment,
        private ?Signals $signals = null,
    ) {
    }

    /**
     * @param resource $output
     *
     * @return int the exit code
     */
    public function run(TestOptions $options, string $projectRoot, $output): int
    {
        $configuration = $this->configuration($options, $projectRoot);
        $selection = $this->sourceSelection($options, $configuration, $projectRoot);
        $checkedFiles = $selection->checkedFiles();
        $this->sayViewsAreNotMeasured($selection->unmeasuredViews(), $projectRoot, $output);

        if ($checkedFiles === [] && ! $options->hasFloor()) {
            return $this->measureNothing($options, $projectRoot, $output);
        }

        if ($checkedFiles === []) {
            fwrite($output, "No changed file inside <source>: with a coverage floor, the whole project is measured.\n");
            $checkedFiles = null;
        }

        return $this->measureAndJudge($options, $configuration, $selection, $checkedFiles, $projectRoot, $output);
    }

    /**
     * The configuration the runner reads: the one its arguments name, or the project's own. A
     * directory named stands, as for the runner, for the configuration file found in it.
     */
    private function configuration(TestOptions $options, string $projectRoot): TestConfiguration
    {
        $path = Filesystem::absolute($this->testSelection($options->runnerArguments, $options, $projectRoot)->configuration ?? $projectRoot, $projectRoot);

        return TestConfiguration::load(is_dir($path) ? TestConfiguration::find($path) : $path);
    }

    private function sourceSelection(TestOptions $options, TestConfiguration $configuration, string $projectRoot): SourceSelection
    {
        $changes = $options->changed !== null ? ChangedLines::since($projectRoot, $options->changed) : null;

        return SourceSelection::of($configuration, $changes, $this->explicitFiles($options, $projectRoot), $this->viewDirectories($options, $projectRoot));
    }

    /**
     * The views of `--changed` and `--files` that the check leaves out, since no view is measured.
     *
     * @param list<string> $views
     * @param resource     $output
     */
    private function sayViewsAreNotMeasured(array $views, string $projectRoot, $output): void
    {
        if ($views === []) {
            return;
        }

        $files = array_map(static fn (string $view): string => Filesystem::relative($view, $projectRoot), $views);
        fwrite($output, 'Blade views are not measured here (--no-blade, or no artisan and no --views), so the check leaves out: ' . implode(', ', $files) . "\n");
    }

    /**
     * Nothing of what changed is in the source: the reports asked for still exist, empty, for
     * whatever reads them after the job.
     *
     * @param resource $output
     *
     * @return int the exit code
     */
    private function measureNothing(TestOptions $options, string $projectRoot, $output): int
    {
        fwrite($output, "No changed file inside <source>: nothing to measure.\n");
        $this->writeReports($options, CoverageBuilder::empty(), $projectRoot, $output);
        $this->writeCodeQuality($options, [], $projectRoot, $output);

        return 0;
    }

    /**
     * Runs the tests, measures them and judges the files checked.
     *
     * @param list<string>|null $checkedFiles
     * @param resource          $output
     *
     * @return int the exit code
     */
    private function measureAndJudge(TestOptions $options, TestConfiguration $configuration, SourceSelection $selection, ?array $checkedFiles, string $projectRoot, $output): int
    {
        $workDirectory = $this->projectWorkDirectory($projectRoot, $output);
        $mapPath = $options->map !== null ? Filesystem::absolute($options->map, $projectRoot) : $workDirectory . '/tests.map';

        // Null when --affected runs the whole suite: then the whole project is measured, for the map to learn all of it.
        $affectedTests = $options->affected ? $this->affectedTests($options, $configuration, $selection, $mapPath, $projectRoot, $output) : [];
        // A floor is a promise about the whole project: with one, the whole project is measured, and
        // the verdict of --changed and --files still looks only at their files.
        $reported = $options->hasFloor() || $affectedTests === null ? $selection->wholeProject : $selection->narrowed;
        // The map learns only from a run that instruments the whole project: one that instruments some
        // files would map a test it sees first to those alone, and a change elsewhere would leave it
        // out. So --affected instruments the whole project, for the few tests it runs.
        $instrumented = $options->affected ? $selection->wholeProject : $reported;
        $sourceFiles = $selection->filesOf($instrumented);

        $this->refuseDoubleDeclarations($sourceFiles, $instrumented, $projectRoot);
        $runs = RunsDirectory::claim($workDirectory);

        try {
            $status = $this->runTests($options, $configuration, $projectRoot, $instrumented, $sourceFiles, $selection->viewDirectories, $workDirectory, $runs, $affectedTests ?? []);
            $measured = $this->measured($options, $configuration, $selection->filesOf($reported), $runs->path, $output);
        } finally {
            // Nothing measures the runs of tests a signal cut short; and once measured, the runs are no longer needed.
            $runs->remove();
        }

        if ($measured === null) {
            return $status === 0 ? 1 : $status;
        }

        [$run, $coverage, $unparsable] = $measured;

        if (! $instrumented->narrowsToFiles()) {
            // The whole suite ran to its end only if the runner got no arguments but the configuration and
            // passed: a failure may have stopped it early, and a crash surely did. The tests --affected chose come only from
            // a map there is, which any run teaches.
            $this->updateTestMap($mapPath, $projectRoot, $run, $status === 0, $options, $configuration, $output);
        }

        $status = $this->report($options, $run, $coverage, $unparsable, $status, $projectRoot, $output);

        return $this->verdict($options, $coverage, $selection->changes, $checkedFiles, $unparsable, $status, $projectRoot, $output);
    }

    /**
     * The private directory of the project's runs, as the real path php-code-coverage keeps.
     *
     * @param resource $output
     */
    private function projectWorkDirectory(string $projectRoot, $output): string
    {
        $workRoot = WorkDirectory::default($this->startEnvironment, sys_get_temp_dir(), $output);
        $workDirectory = $workRoot . '/' . substr(sha1($projectRoot), 0, 12);
        Filesystem::privateDirectory($workRoot);
        Filesystem::privateDirectory($workDirectory);

        // php-code-coverage keeps real paths: a symlinked temporary directory would lose the views' data.
        return Filesystem::realPath($workDirectory);
    }

    /**
     * Runs the tests instrumented, each process writing its hits into the runs directory.
     *
     * @param list<string> $sourceFiles
     * @param list<string> $viewDirectories
     * @param list<string> $affectedTests
     *
     * @return int the exit code of the runner
     */
    private function runTests(TestOptions $options, TestConfiguration $configuration, string $projectRoot, Scope $scope, array $sourceFiles, array $viewDirectories, string $workDirectory, RunsDirectory $runs, array $affectedTests): int
    {
        // All the runner needs but its arguments comes before the configuration generated for it, the
        // scan of includes() too (seconds, on a large project): a signal that comes meanwhile ends
        // Sonda with nothing in the project to remove.
        $command = [...Runner::command($projectRoot, $options->parallel), '--no-coverage', '--bootstrap=' . $this->sondaRoot . '/bootstrap.php'];
        $environment = $this->environment($configuration, $projectRoot, $scope->narrowsToFiles() ? $sourceFiles : [], $viewDirectories, $workDirectory . '/cache', $runs->path, $options, $this->includes($options, $sourceFiles, $projectRoot));

        return $this->held(function () use ($options, $configuration, $projectRoot, $runs, $affectedTests, $command, $environment): int {
            $invocation = $this->runnerArguments($options, $configuration, $projectRoot, $runs, $affectedTests);

            try {
                return $this->processes->run(Runner::withArguments($command, $invocation->arguments), $environment, $projectRoot);
            } finally {
                if ($invocation->generatedConfiguration !== null) {
                    unlink($invocation->generatedConfiguration);
                }
            }
        });
    }

    /**
     * Runs the work with the signals that end a command held off, where PHP has pcntl: what it
     * generates in the project goes away whenever a signal comes.
     *
     * @param Closure(): int $work
     *
     * @throws Interrupted when a signal that ends a command came while the work ran
     */
    private function held(Closure $work): int
    {
        return $this->signals?->held($work) ?? $work();
    }

    /**
     * The coverage of what the tests wrote, as measure() gives it, or null when the tests wrote
     * none, which is said.
     *
     * @param list<string> $sourceFiles
     * @param resource     $output
     *
     * @return array{Run, CodeCoverage, UnparsableFiles}|null
     */
    private function measured(TestOptions $options, TestConfiguration $configuration, array $sourceFiles, string $runsDirectory, $output): ?array
    {
        try {
            return $this->measure($options, $configuration, $sourceFiles, $runsDirectory);
        } catch (RuntimeException $runtimeException) {
            fwrite($output, "\nNo coverage data: {$runtimeException->getMessage()}\n");

            return null;
        }
    }

    /**
     * The coverage of what the tests wrote, and the files of it php-parser cannot read, which the
     * report leaves out: its analysis cannot read them either.
     *
     * @param list<string> $sourceFiles
     *
     * @return array{Run, CodeCoverage, UnparsableFiles}
     *
     * @throws RuntimeException when the tests wrote no coverage
     */
    private function measure(TestOptions $options, TestConfiguration $configuration, array $sourceFiles, string $runsDirectory): array
    {
        MemoryLimit::raiseTo($configuration->memoryLimit);
        $run = Run::loadDirectory($runsDirectory);
        $unparsable = UnparsableFiles::among($run, $sourceFiles);
        $coverage = CoverageBuilder::build($run, $unparsable->readable, $options->coveredBy);

        $measured = [];
        $measured[] = $run;
        $measured[] = $coverage;
        $measured[] = $unparsable;

        return $measured;
    }

    /**
     * Teaches the map of the tests of the configuration what the run learned, if the run teaches it
     * anything (see TestMap::learnsFrom()). A run that passed with no arguments for the runner but the
     * configuration may still have run only some of the tests, which is said: it starts no map. Nor
     * does one that passed with other arguments for the runner, which may have narrowed it: when
     * nothing else kept it from starting the map, that is said too. Only a run of the whole suite
     * that passed and ran all its tests (see partialRun()) gives the map the fingerprint of the
     * configuration as it is now (see TestMap::withFingerprint()), which a later `--affected` holds
     * it to: one that ran only some of them still adds what it ran to a map there is, and says why it
     * does not hold the map to a configuration that changed since (see unheldMap()). A map that
     * cannot be read or saved costs only the speed of the next `--affected`, which then runs the
     * whole suite: the coverage of this run still holds, so it is a warning and the command goes on.
     *
     * @param resource $output
     */
    private function updateTestMap(string $mapPath, string $projectRoot, Run $run, bool $passed, TestOptions $options, TestConfiguration $configuration, $output): void
    {
        try {
            $testMap = TestMap::load($mapPath, $projectRoot, $configuration->path);
            $testFiles = TestFiles::in($configuration->defaultTestPaths);
            $obstacle = $passed && $testMap->sources === [] ? $this->mapObstacle($run, $options, $testFiles, $projectRoot) : '';

            if ($obstacle !== '') {
                fwrite($output, "The test map does not start from this run: {$obstacle}, so the next --affected runs the whole suite.\n");

                return;
            }

            $wholeSuite = $passed && $this->runsWholeSuite($options, $projectRoot);

            if (! $testMap->learnsFrom($wholeSuite)) {
                return;
            }

            $updated = $testMap->updatedWith($run, $testFiles);
            $fingerprint = TestMap::fingerprint($configuration->path);
            // Only a run of the whole suite that passed and ran all its tests taught the map under the configuration as it is now.
            $partial = $wholeSuite ? $this->partialRun($run, $testFiles, $projectRoot) : '';
            ($wholeSuite && $partial === '' ? $updated->withFingerprint($fingerprint) : $updated)->save($mapPath, $projectRoot, $configuration->path);
            fwrite($output, $this->unheldMap($testMap->fingerprint !== $fingerprint ? $partial : '', $configuration, $projectRoot));
        } catch (RuntimeException $runtimeException) {
            fwrite($output, "Warning: Sonda could not save the test map, so the next --affected may run the whole suite: {$runtimeException->getMessage()}\n");
        }
    }

    /**
     * What to say of a run of the whole suite that passed but ran only some of its tests, under a
     * configuration that changed since the map was last held to it: the map learns what the run ran,
     * but stays held to the configuration as it was, and every `--affected` runs the whole suite,
     * blaming the configuration, until a run of the whole suite runs all its tests. Nothing when the
     * reason is empty.
     *
     * @param string $partial why the run ran only some of the tests (see partialRun()), empty when there is nothing to say
     */
    private function unheldMap(string $partial, TestConfiguration $configuration, string $projectRoot): string
    {
        if ($partial === '') {
            return '';
        }

        return 'This run does not hold the test map to ' . Filesystem::relative($configuration->path, $projectRoot) . " as it is now: {$partial}, so the next --affected runs the whole suite.\n";
    }

    /**
     * Why a run that passed starts no map, said when it is a single reason, or empty: one with no
     * arguments for the runner but the configuration ran only some of the tests (see partialRun()),
     * and one with other arguments that would otherwise have started it got them. With arguments that
     * narrowed the run, which then also ran only some of the tests (a filter, a group), the arguments
     * are the reason enough, and nothing is said.
     *
     * @param list<string> $testFiles the test files the whole suite runs (see TestFiles::in())
     */
    private function mapObstacle(Run $run, TestOptions $options, array $testFiles, string $projectRoot): string
    {
        $partial = $this->partialRun($run, $testFiles, $projectRoot);

        if ($this->runsWholeSuite($options, $projectRoot)) {
            return $partial;
        }

        if ($partial !== '') {
            return '';
        }

        return 'the runner got arguments (' . implode(' ', $options->runnerArguments) . '), and a map starts only from a run of the whole suite with none but a configuration';
    }

    /**
     * Whether the arguments for the runner leave it the whole suite: none, or only the configuration
     * they name (`-c`, `--configuration`), whose whole suite it then runs, and whose map the run
     * teaches (see TestMap).
     */
    private function runsWholeSuite(TestOptions $options, string $projectRoot): bool
    {
        $selection = $this->testSelection($options->runnerArguments, $options, $projectRoot);

        return $selection->options === [] && $selection->paths === [] && $selection->suites === [];
    }

    /**
     * Why a run that passed with no arguments for the runner ran only some of the tests, or empty when
     * it ran them all: PHPUnit stopped it before its last test, or no test of some test file of the
     * suites finished.
     *
     * @param list<string> $testFiles
     */
    private function partialRun(Run $run, array $testFiles, string $projectRoot): string
    {
        if ($run->aborted) {
            return 'PHPUnit stopped it before its last test, as the configuration asks';
        }

        $unrecorded = TestMap::unrecorded($run, $testFiles);

        return $unrecorded === [] ? '' : 'no test of ' . $this->namedTests($unrecorded, $projectRoot) . ' finished';
    }

    /**
     * The summary, the warnings and the reports of the run, and whether a floor failed it.
     *
     * @param UnparsableFiles $unparsable the files php-parser cannot read, which the report leaves out
     * @param resource        $output
     *
     * @return int the exit code so far
     */
    private function report(TestOptions $options, Run $run, CodeCoverage $coverage, UnparsableFiles $unparsable, int $status, string $projectRoot, $output): int
    {
        fwrite($output, "\n" . $this->summary($coverage) . "\n");

        foreach ($run->problems as $problem) {
            fwrite($output, "Warning: {$problem}\n");
        }

        foreach ($unparsable->warnings($projectRoot) as $warning) {
            fwrite($output, "Warning: {$warning}\n");
        }

        if ($options->text) {
            fwrite($output, TextSummary::of($coverage, $projectRoot) . "\n");
        }

        $belowMinimum = $this->belowMinimum($options, $coverage, $output);
        $this->writeReports($options, $coverage, $projectRoot, $output);

        return $status === 0 && $belowMinimum ? 1 : $status;
    }

    /**
     * The verdict on the files checked: anything of them left uncovered fails the command. Null
     * checks no file, only the floors.
     *
     * @param array<string, list<int>|null> $changes
     * @param list<string>|null             $checkedFiles
     * @param UnparsableFiles               $unparsable   the files php-parser cannot read, which the report has nothing of
     * @param resource                      $output
     *
     * @return int the exit code
     */
    private function verdict(TestOptions $options, CodeCoverage $coverage, array $changes, ?array $checkedFiles, UnparsableFiles $unparsable, int $status, string $projectRoot, $output): int
    {
        if ($checkedFiles === null) {
            // The gaps of the whole project only when the whole project is what was asked about: with
            // --changed or --files and nothing of them in scope, the floor measured it all, but nothing
            // changed for the merge request to point at.
            $asksAboutTheWholeProject = $options->changed === null && $options->files === [];
            $this->writeCodeQuality($options, $options->codeQuality !== null && $asksAboutTheWholeProject ? Uncovered::of($coverage) : [], $projectRoot, $output);

            return $status;
        }

        $change = Uncovered::ofChanges($coverage, $changes, $checkedFiles);
        $this->writeCodeQuality($options, $change->uncovered, $projectRoot, $output);

        if ($options->changed !== null) {
            fwrite($output, $this->changeSummary($change) . "\n");
        }

        if ($change->uncovered === [] && $change->unmeasured === []) {
            fwrite($output, ($options->changed !== null ? 'What changed is 100% covered.' : 'The changed files are 100% covered.') . "\n");

            return $status;
        }

        $this->describeGaps($change, $unparsable, $projectRoot, $output);

        return $status === 0 ? 1 : $status;
    }

    /**
     * What the files checked leave uncovered, and those of them the report could not measure: the
     * files php-parser cannot read, and the views no test rendered.
     *
     * @param resource $output
     */
    private function describeGaps(ChangeCoverage $change, UnparsableFiles $unparsable, string $projectRoot, $output): void
    {
        if ($change->uncovered !== []) {
            fwrite($output, "Uncovered:\n" . Uncovered::describe($change->uncovered, $projectRoot) . "\n");
        }

        $unreadable = [];
        $unrendered = [];

        foreach ($change->unmeasured as $file) {
            if (isset($unparsable->errors[$file])) {
                $unreadable[] = $file;

                continue;
            }

            $unrendered[] = $file;
        }

        $this->listUnmeasured('Not measured, as php-parser cannot read them', $unreadable, $projectRoot, $output);
        $this->listUnmeasured('Not measured, as no test rendered them', $unrendered, $projectRoot, $output);
    }

    /**
     * @param list<string> $files
     * @param resource     $output
     */
    private function listUnmeasured(string $heading, array $files, string $projectRoot, $output): void
    {
        if ($files === []) {
            return;
        }

        $relative = array_map(static fn (string $file): string => Filesystem::relative($file, $projectRoot), $files);
        fwrite($output, "{$heading}:\n" . implode("\n", $relative) . "\n");
    }

    /**
     * The files of `--files=`, as the real paths the report uses. One that is missing or a directory
     * stops the command: it would narrow the check to nothing, and the verdict would be a green
     * with nothing checked.
     *
     * @return list<string>
     */
    private function explicitFiles(TestOptions $options, string $projectRoot): array
    {
        $files = [];

        foreach ($options->files as $file) {
            $absolute = Filesystem::absolute($file, $projectRoot);

            if (! is_file($absolute)) {
                throw new InvalidArgumentException("The option --files takes files that exist, and {$file} is not one.");
            }

            $files[] = Filesystem::realPath($absolute);
        }

        return $files;
    }

    /**
     * The Blade views: `resources/views` of a Laravel project and of the packages and modules kept
     * in it, plus the directories of `--views`; `--no-blade` leaves them all out.
     *
     * @return list<string>
     */
    private function viewDirectories(TestOptions $options, string $projectRoot): array
    {
        if (! $options->blade) {
            return [];
        }

        $directories = [];
        $found = is_file($projectRoot . '/artisan') ? ViewFolders::in($projectRoot) : [];

        foreach ([...$found, ...$options->views] as $directory) {
            $realDirectory = realpath(Filesystem::absolute($directory, $projectRoot));

            if ($realDirectory === false) {
                throw new InvalidArgumentException("The views directory {$directory} does not exist.");
            }

            $directories[] = $realDirectory;
        }

        // A directory given twice, by two paths, is measured once, where it first came.
        return array_keys(array_flip($directories));
    }

    /**
     * The settings of the runs. The lists of paths go in files of the runs directory, which goes
     * away with it (see Sonda\Settings::listFile()): the list of the files a large change touches
     * would pass what the environment takes in one variable.
     *
     * @param list<string> $onlyFiles       the files to instrument, or all of the source when empty
     * @param list<string> $viewDirectories
     *
     * @return array<string, string>
     */
    private function environment(TestConfiguration $configuration, string $projectRoot, array $onlyFiles, array $viewDirectories, string $cacheDirectory, string $runsDirectory, TestOptions $options, bool $includes): array
    {
        $autoload = $projectRoot . '/vendor/autoload.php';
        $chained = $this->chainedBootstrap($options, $configuration, $projectRoot, $autoload);
        Filesystem::privateDirectory($runsDirectory);

        $environment = [];
        $environment['SONDA_AUTOLOAD'] = $autoload;
        $environment['SONDA_TARGET'] = Settings::listFile($runsDirectory . '/target.json', [...$configuration->sourceDirectories, ...$configuration->sourceFiles, ...$viewDirectories]);
        $environment['SONDA_VIEWS'] = Settings::listFile($runsDirectory . '/views.json', $viewDirectories);
        $environment['SONDA_EXCLUDE'] = Settings::listFile($runsDirectory . '/exclude.json', $configuration->excludedPaths);
        $environment['SONDA_ONLY'] = Settings::listFile($runsDirectory . '/only.json', $onlyFiles);
        $environment['SONDA_CACHE'] = $cacheDirectory;
        $environment['SONDA_OUT'] = $runsDirectory;
        $environment['SONDA_STRICT'] = $options->strict ? '1' : '0';
        $environment['SONDA_FAST'] = $options->fast ? '1' : '0';
        $environment['SONDA_CHAIN'] = $chained;
        $environment['SONDA_INCLUDES'] = $includes ? '1' : '0';
        // The PHP of the runner for its parallel workers too (see Sonda\Restart::launcher): one inherited
        // from a sonda run around this one is that run's launcher, whose prepend file would take these settings.
        $environment['PHP_BINARY'] = PHP_BINARY;

        return $environment;
    }

    /**
     * The bootstrap Sonda's own runs after itself: the one the runner would run, but for the
     * autoload, which Sonda loads anyway. One that does not exist stops the command before the
     * runner starts, as a missing file of --files does.
     */
    private function chainedBootstrap(TestOptions $options, TestConfiguration $configuration, string $projectRoot, string $autoload): string
    {
        $bootstrap = $this->runnerBootstrap($options, $configuration, $projectRoot);

        if ($bootstrap === null) {
            return '';
        }

        if (! is_file($bootstrap)) {
            throw new InvalidArgumentException('The bootstrap ' . Filesystem::relative($bootstrap, $projectRoot) . ' does not exist.');
        }

        return realpath($bootstrap) !== realpath($autoload) ? $bootstrap : '';
    }

    /**
     * The bootstrap the runner would run: the one given to it, which wins over the configuration's,
     * or the configuration's, unless the runner leaves it aside (`--no-configuration`, which
     * `php artisan test` overrides by naming the configuration), when it runs none: Sonda's run must
     * not pass where the runner alone fails, nor fail where it passes.
     */
    private function runnerBootstrap(TestOptions $options, TestConfiguration $configuration, string $projectRoot): ?string
    {
        if ($options->bootstrap !== null) {
            return Filesystem::absolute($options->bootstrap, $projectRoot);
        }

        return $this->testSelection($options->runnerArguments, $options, $projectRoot)->readsConfiguration() ? $configuration->bootstrap : null;
    }

    /** @param resource $output */
    private function writeReports(TestOptions $options, CodeCoverage $coverage, string $projectRoot, $output): void
    {
        $api = CoverageApis::current();
        $report = $api->reportInput($coverage);

        if ($options->html !== null) {
            $directory = Filesystem::absolute($options->html, $projectRoot);
            /** @phpstan-ignore argument.type (the input of the installed version) */
            new Facade()->process($report, $directory);
            fwrite($output, "HTML report in {$directory}\n");
        }

        if ($options->clover !== null) {
            $file = Filesystem::absolute($options->clover, $projectRoot);
            // Named as PHPUnit names its own, for a report the same byte for byte.
            /** @phpstan-ignore argument.type (the input of the installed version) */
            new Clover()->process($report, $file, 'Clover Coverage');
            fwrite($output, "Clover report in {$file}\n");
        }

        if ($options->phpReport !== null) {
            $file = Filesystem::absolute($options->phpReport, $projectRoot);
            $api->writeCoverageFile($coverage, $file);
            fwrite($output, ".cov report in {$file}\n");
        }

        if ($options->cobertura !== null) {
            $file = Filesystem::absolute($options->cobertura, $projectRoot);
            /** @phpstan-ignore argument.type (the input of the installed version) */
            new Cobertura()->process($report, $file);
            fwrite($output, "Cobertura report in {$file}\n");
        }
    }

    /**
     * The gaps as a GitLab Code Quality report, with paths from the root of the repository, which
     * is where GitLab reads them from: a project in a subdirectory of it is not.
     *
     * @param array<string, Gaps> $uncovered
     * @param resource            $output
     */
    private function writeCodeQuality(TestOptions $options, array $uncovered, string $projectRoot, $output): void
    {
        if ($options->codeQuality === null) {
            return;
        }

        try {
            $root = trim(Git::run($projectRoot, ['rev-parse', '--show-toplevel']));
        } catch (RuntimeException) {
            $root = $projectRoot;
        }

        $file = Filesystem::absolute($options->codeQuality, $projectRoot);
        Filesystem::ensureDirectory(dirname($file));
        Filesystem::writeAtomically($file, CodeQuality::of($uncovered, $root), 0o644);
        fwrite($output, "Code Quality report in {$file}\n");
    }

    /**
     * A file of the scope that Composer loads from its `files` and that another file of the scope
     * also requires by its path would be declared twice under the Sonda, from the instrumented copy
     * and from its own path: that stops the run before anything runs.
     *
     * @param list<string> $sourceFiles
     */
    private function refuseDoubleDeclarations(array $sourceFiles, Scope $scope, string $projectRoot): void
    {
        $listed = array_flip(ComposerFiles::listed($projectRoot . '/vendor/autoload.php'));

        foreach (DirectRequires::in($sourceFiles, $scope) as $require) {
            $where = Filesystem::relative($require->file, $projectRoot) . ':' . $require->line;
            $target = Filesystem::relative($require->target, $projectRoot);

            // A file required by its path is measured too; one Composer also loads from its `files`
            // comes from the instrumented copy there and from its own path here: declared twice.
            if (isset($listed[$require->target])) {
                throw new RuntimeException("{$target} is in Composer's files key and is still loaded by a direct require in {$where}: under Sonda it would be declared twice. Drop the require.");
            }
        }
    }

    /**
     * The arguments for the runner. ParaTest takes a single test path on its command line: with
     * several, in parallel, they go into a configuration generated beside the project's one, a copy
     * of it with their suite, or their suite alone when the runner reads none (`--no-configuration`,
     * but not under `php artisan test`, which names the configuration all the same), which the
     * configuration named beside it then stands for. Not beside `--test-files-file`, whose
     * files would take the place of the suite generated, paths and all: ParaTest refuses the option,
     * and PHPUnit takes the paths as given.
     *
     * @param list<string> $affectedTests the test files `--affected` chose, after the runner's own arguments
     *
     */
    private function runnerArguments(TestOptions $options, TestConfiguration $configuration, string $projectRoot, RunsDirectory $runs, array $affectedTests): RunnerInvocation
    {
        $arguments = [...$options->runnerArguments, ...$affectedTests];
        $selection = $this->testSelection($arguments, $options, $projectRoot);

        if (! $options->parallel || count($selection->paths) <= 1 || $selection->listsTestFiles) {
            return new RunnerInvocation($arguments);
        }

        $generated = SuiteConfiguration::beside($configuration->path, $projectRoot);
        // Named before it is there: where no pcntl holds a signal off, the run that the signal ends
        // leaves it in the project, and the next run removes it.
        $runs->generates($generated);
        SuiteConfiguration::write($generated, $selection->readsConfiguration() ? $configuration->path : null, $selection->paths, $projectRoot, $selection->testSuffixes());

        return new RunnerInvocation([...$selection->options, '--configuration=' . $generated], $generated);
    }

    /** @param list<string> $arguments */
    private function testSelection(array $arguments, TestOptions $options, string $projectRoot): TestSelection
    {
        return TestSelection::of(
            $arguments,
            is_file($projectRoot . '/vendor/bin/pest'),
            $options->parallel && is_file($projectRoot . '/vendor/bin/paratest'),
            is_file($projectRoot . '/artisan'),
        );
    }

    /**
     * Whether the files of the scope included by their path are instrumented too: as asked, or
     * when the scope has files the autoloader can never load, apart from Composer's `files`,
     * which it loads. The stream wrapper that does it costs memory for every file it opens.
     *
     * @param list<string> $sourceFiles
     */
    private function includes(TestOptions $options, array $sourceFiles, string $projectRoot): bool
    {
        if ($options->includes !== null) {
            return $options->includes;
        }

        $composerFiles = ComposerFiles::listed($projectRoot . '/vendor/autoload.php');

        return array_diff(IncludedFiles::in($sourceFiles), $composerFiles) !== [];
    }

    /**
     * The test files `--affected` runs, or null when the map sends the whole suite, or the tests the
     * runner runs with its arguments. With a coverage floor, or test paths, suites, a file of test
     * files, `--no-configuration`, `--all` or groups in place of those of the configuration given
     * to the runner, or groups that choose the tests when the configuration puts those of a
     * directory or a file in groups, `--affected` stands aside (none).
     *
     * @param resource $output
     *
     * @return list<string>|null
     */
    private function affectedTests(TestOptions $options, TestConfiguration $configuration, SourceSelection $selection, string $mapPath, string $projectRoot, $output): ?array
    {
        if ($this->affectedStandsAside($options, $configuration, $projectRoot, $output)) {
            return [];
        }

        // The configuration may put the tests of a test file in the group `arch`, with nothing a run sees.
        $architecture = array_filter(TestFiles::in($configuration->archTestPaths), TestFiles::declaresTests(...));
        $testMap = TestMap::load($mapPath, $projectRoot, $configuration->path)->withUnseen($architecture);
        $changes = $this->changedPaths($options, $selection, $mapPath, $projectRoot);
        $affected = AffectedTests::of($changes, $testMap, $selection->filesOf($selection->wholeProject), TestFiles::in($configuration->defaultTestPaths), $projectRoot, $configuration->path);

        if ($affected->tests === null) {
            // A filter or a group still narrows the run: only the whole project is measured.
            $running = $this->runsWholeSuite($options, $projectRoot) ? 'Running the whole suite' : 'Running the tests with the arguments for the runner';
            fwrite($output, "{$running} and measuring the whole project: {$affected->reason}.\n");

            return null;
        }

        fwrite($output, 'Running only the affected tests: ' . $this->describeTests($affected->tests, $testMap, $projectRoot) . "\n");

        return $affected->tests;
    }

    /**
     * Whether `--affected` leaves the choice of the tests alone, saying why: a floor runs the
     * whole suite, and tests given to the runner are the ones to run, by their paths or by their
     * suites, or by a file that lists them. Beside the test files `--affected` would hand it, the
     * runner would pass over the suites asked for (`--testsuite`, `--exclude-testsuite`), and run
     * tests of the whole suite in place of theirs; it would run them beside those of the file
     * (`--test-files-file`). The map knows only the tests the run with no arguments runs:
     * `--no-configuration` has the runner pass over the configuration that chose them, its
     * `<groups>` among the rest, `--all` runs those the configuration leaves out, and groups given
     * (`--group`, `--exclude-group`) take the place of those of `<groups>`, so the runner would run,
     * among the files `--affected` hands it, tests the map has never seen, and leave out those of
     * the changes. Without `<groups>`, groups given only narrow the tests the map knows, as a filter
     * does, but when the configuration puts the tests of a directory or a file of its suites in
     * groups: the runner gives those groups only to the tests it finds in its suites, not to those
     * of a test file given by its path, nor of the configuration generated for ParaTest, so groups
     * given, or those of `<groups>`, would keep or leave out other tests than in the run without
     * `--affected`.
     *
     * @param resource $output
     */
    private function affectedStandsAside(TestOptions $options, TestConfiguration $configuration, string $projectRoot, $output): bool
    {
        if ($options->hasFloor()) {
            fwrite($output, "--affected ignored: with a coverage floor, the whole suite runs.\n");

            return true;
        }

        $selection = $this->testSelection($options->runnerArguments, $options, $projectRoot);

        if ($selection->paths !== []) {
            fwrite($output, "--affected ignored: the tests to run were given.\n");

            return true;
        }

        if ($selection->suites !== []) {
            fwrite($output, "--affected ignored: the test suites to run were given.\n");

            return true;
        }

        if ($selection->listsTestFiles) {
            fwrite($output, "--affected ignored: the tests to run were given in a file (--test-files-file).\n");

            return true;
        }

        if ($selection->ignoresConfiguration) {
            fwrite($output, "--affected ignored: --no-configuration sets aside the configuration, by whose suites and groups the map learned the tests to run.\n");

            return true;
        }

        if ($selection->runsAll) {
            fwrite($output, "--affected ignored: --all sets aside the groups and the default suite of the configuration, whose tests alone the map knows.\n");

            return true;
        }

        if ($selection->choosesGroups && $configuration->choosesGroups) {
            fwrite($output, "--affected ignored: the groups to run were given, in place of those of the configuration, whose tests alone the map knows.\n");

            return true;
        }

        if (($selection->choosesGroups || $configuration->choosesGroups) && $configuration->groupsTests) {
            fwrite($output, "--affected ignored: groups choose the tests to run, and the configuration puts the tests of a directory or a file of its suites in groups (groups=\"...\"), which the runner gives them only from its suites, not from the test files --affected would hand it.\n");

            return true;
        }

        return false;
    }

    /**
     * What changed for `--affected`: the paths changed since the reference and the files given,
     * apart from those Sonda writes into the project itself, which a run before this one left there:
     * the map, which the project keeps for CI to cache, the reports asked for, and the configurations
     * generated for ParaTest that an interrupted run could not remove.
     *
     * @return list<string>
     */
    private function changedPaths(TestOptions $options, SourceSelection $selection, string $mapPath, string $projectRoot): array
    {
        $changed = $options->changed !== null ? [...ChangedPaths::since($projectRoot, $options->changed), ...$selection->explicitFiles] : $selection->explicitFiles;
        $written = $this->writtenBySonda($options, $mapPath, $projectRoot);
        $paths = [];

        foreach ($changed as $path) {
            if (! $this->isWrittenBySonda($path, $written)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * The map and the reports asked for, as the real paths the changes are listed by.
     *
     * @return list<string>
     */
    private function writtenBySonda(TestOptions $options, string $mapPath, string $projectRoot): array
    {
        $written = [];

        foreach ([$mapPath, $options->html, $options->clover, $options->phpReport, $options->cobertura, $options->codeQuality] as $path) {
            if ($path === null) {
                continue;
            }

            $absolute = Filesystem::absolute($path, $projectRoot);
            $written[] = realpath($absolute) ?: $absolute;
        }

        return $written;
    }

    /**
     * Whether Sonda wrote a path: one of the files it was asked for, one under the directory of the
     * HTML report, or a configuration generated for ParaTest.
     *
     * @param list<string> $written
     */
    private function isWrittenBySonda(string $path, array $written): bool
    {
        if (SuiteConfiguration::isGenerated($path)) {
            return true;
        }

        return array_any($written, static fn (string $file): bool => $path === $file || str_starts_with($path, $file . '/'));
    }

    /**
     * Up to ten test files are named; more only counted, against the test files the map knows that
     * still exist and those new to it that run too.
     *
     * @param list<string> $tests
     */
    private function describeTests(array $tests, TestMap $testMap, string $projectRoot): string
    {
        if (count($tests) > 10) {
            $known = array_filter(array_keys($testMap->sources), is_file(...));

            return count($tests) . ' of ' . count(array_unique([...$known, ...$tests])) . ' test files';
        }

        return $this->relativePaths($tests, $projectRoot);
    }

    /**
     * Up to ten test files are named; more only counted.
     *
     * @param list<string> $tests
     */
    private function namedTests(array $tests, string $projectRoot): string
    {
        return count($tests) > 10 ? count($tests) . ' test files' : $this->relativePaths($tests, $projectRoot);
    }

    /** @param list<string> $paths */
    private function relativePaths(array $paths, string $projectRoot): string
    {
        return implode(', ', array_map(static fn (string $path): string => Filesystem::relative($path, $projectRoot), $paths));
    }

    private function summary(CodeCoverage $coverage): string
    {
        $report = $coverage->getReport();

        return sprintf(
            'Coverage: lines %d/%d (%s), branches %d/%d (%s)',
            $report->numberOfExecutedLines(),
            $report->numberOfExecutableLines(),
            TextSummary::percentage($report->numberOfExecutedLines(), $report->numberOfExecutableLines()),
            $report->numberOfExecutedBranches(),
            $report->numberOfExecutableBranches(),
            TextSummary::percentage($report->numberOfExecutedBranches(), $report->numberOfExecutableBranches()),
        );
    }

    /**
     * Whether the whole report falls below the floors of --min-lines and --min-branches, saying so.
     *
     * @param resource $output
     */
    private function belowMinimum(TestOptions $options, CodeCoverage $coverage, $output): bool
    {
        $report = $coverage->getReport();
        $measures = [];
        $measures['lines'] = [$options->minLines, $report->numberOfExecutedLines(), $report->numberOfExecutableLines()];
        $measures['branches'] = [$options->minBranches, $report->numberOfExecutedBranches(), $report->numberOfExecutableBranches()];
        $below = [];

        foreach ($measures as $name => [$minimum, $covered, $total]) {
            if ($minimum !== null && TextSummary::ratio($covered, $total) < $minimum) {
                $below[] = $name . ' ' . TextSummary::percentage($covered, $total) . ' < ' . TextSummary::format($minimum);
            }
        }

        if ($below === []) {
            return false;
        }

        fwrite($output, 'Coverage below the minimum: ' . implode(', ', $below) . "\n");

        return true;
    }

    private function changeSummary(ChangeCoverage $change): string
    {
        return sprintf(
            'Of what changed: lines %d/%d (%s), branches %d/%d (%s)',
            $change->executedLines,
            $change->executableLines,
            TextSummary::percentage($change->executedLines, $change->executableLines),
            $change->executedBranches,
            $change->executableBranches,
            TextSummary::percentage($change->executedBranches, $change->executableBranches),
        );
    }
}
