<?php

declare(strict_types=1);

namespace Sonda;

use Closure;

/**
 * Runtime storage written by the probes of the instrumented code.
 *
 * The instrumented code writes `Hits::$current[<file id>][<probe id>] = 1`, so that property
 * stays public and static: any other access path would cost more per probe. What lasts from the
 * first test of the process to its last is kept apart (see $instance).
 */
final class Hits
{
    /**
     * The key under which each property that a running test changes holds a closure, from the
     * start of the test to its end. With static properties backed up (`backupStaticProperties`,
     * `--static-backup`, `#[BackupStaticProperties(true)]`), PHPUnit copies the static properties
     * it can serialize as the test starts, and puts the copies back once the test has run, before
     * it finishes: the probes the test hit, whether it failed and what could not be measured
     * meanwhile would be gone by then. PHP serializes no closure, and PHPUnit leaves alone a
     * property that holds one. No file id, test id or sentence is empty.
     */
    private const string OUT_OF_BACKUP = '';

    /** @var array<string, array<int, int>> probes hit in the current collection window; also, while a test runs, the closure of OUT_OF_BACKUP */
    public static array $current = [];

    /** @var array<string, true|Closure> what the run could not measure or read, each in a sentence of its own, by sentence, and the closure of OUT_OF_BACKUP */
    public static array $problems = [];

    /** @var array<string, true|Closure> tests that failed or errored, until they finish, and the closure of OUT_OF_BACKUP */
    public static array $failed = [];

    /**
     * What lasts from the first test of the process to its last, given by a closure, which PHPUnit
     * leaves alone (see OUT_OF_BACKUP). With static properties backed up, PHPUnit walks, serializes
     * and unserializes the rest before and after every test: the probes of the finished tests and
     * their records grow with each test, and each test would take longer than the one before.
     *
     * @var (Closure(): self)|null
     */
    private static ?Closure $instance = null;

    /** @var array<string, array<int, int>> probes hit across all finished tests */
    private array $accumulated = [];

    /** What each finished test hit, created the first time it is asked for. */
    private ?TestRecords $tests = null;

    /** The id of the test that started last, until it finishes: the window is that test's; null once it finished. */
    private ?string $runningTest = null;

    /** Whether PHPUnit prepared the running test, its setUp() done: a test that starts before it finishes runs inside it. */
    private bool $runningTestPrepared = false;

    /** When the window of the running test opened (hrtime). */
    private int $startedAt = 0;

    /** Whether the window opened for a test that PHPUnit retries, which has not started yet (see startRetriedTest()). */
    private bool $openForRetriedTest = false;

    /**
     * Whether a child process runs, between PHPUnit telling that it started and that it finished. The
     * child of an isolated test (`processIsolation`, `#[RunInSeparateProcess]`) records what its test
     * hit in a run of its own, and PHPUnit sends the events of that test in the parent once the child
     * is gone, before it tells that the child finished.
     */
    private bool $childProcessRunning = false;

    /** @var array<string, array<int, int>> the probes that put off a read until their comparison is made, by file id, each keyed by itself (see putOffRead()) */
    private array $readsPutOff = [];

    /** @var array<string, true> tests that errored, until they finish */
    private array $errored = [];

    /** @var array<string, string> the ids of the files of the scope loaded in the current collection window, each keyed by itself (see load()) */
    private array $loaded = [];

    /** @var array<string, true> tests whose probes PHPUnit leaves out of its coverage, until they finish (see leaveOut()) */
    private array $leftOut = [];

    /** Whether PHPUnit stopped the run before its last test (see abortRun()). */
    private bool $runAborted = false;

    /** @var array<string, true> the files of the scope whose code ran outside the window of a test that finished, by file id (see ranOutsideTests()) */
    private array $ranOutside = [];

    /** What each finished test hit, for the report to say which tests cover a line. */
    public static function tests(): TestRecords
    {
        return self::instance()->tests ??= new TestRecords();
    }

    /**
     * Opens the window of a test that starts. A test that starts while a prepared one runs, a test
     * that runs another test inside it as PHPUnit's own tests do, runs inside it: the window stays
     * the running test's. And a test runs once: PHPUnit sends again the events of the last attempt
     * of a retried test, once all ran, which Sonda already had as the attempt ran (see
     * CollectionWindow).
     */
    public static function startTest(string $testId): void
    {
        $instance = self::instance();

        if ($instance->runningTestPrepared || isset(self::tests()->records[$testId])) {
            return;
        }

        $instance->runningTest = $testId;

        if ($instance->openForRetriedTest) {
            $instance->openForRetriedTest = false;
            // The probes stay, the time starts now: an attempt that ran in a process of its own took its time there.
            $instance->startedAt = hrtime(true);

            return;
        }

        self::openWindow();
    }

    /**
     * Opens the window of a test that PHPUnit 13 retries (`#[Retry]`, `--retry`), before its first
     * attempt runs, for the attempt that starts first to take. Since 13.4.2 PHPUnit tells of each
     * attempt as it runs (see CollectionWindow), and the first attempt takes it with nothing in it
     * yet. Before, PHPUnit holds back the events of each attempt, and sends only those of the last
     * one once all ran: the last attempt starts after the probes of every attempt, and keeps them all.
     */
    public static function startRetriedTest(): void
    {
        self::openWindow();
        self::instance()->openForRetriedTest = true;
    }

    /**
     * Forgets the window opened for a retried test whose attempts ended with none started: in a
     * process of their own, each crashed, and a test of another class would take what its
     * setUpBeforeClass() ran.
     */
    public static function finishRetriedTest(): void
    {
        self::instance()->openForRetriedTest = false;
    }

    /**
     * Records that a file of the scope was loaded, its code run from the top, in the current
     * collection window. A file with no probe (an enum of cases alone, a class of constants or of
     * properties) is hit by no test, but PCOV and Xdebug see its code run as it loads, and
     * php-code-coverage lists the test that loaded it among the tests of the report.
     */
    public static function load(string $fileId): void
    {
        self::instance()->loaded[$fileId] = $fileId;
    }

    /** Records that PHPUnit prepared a test: once it did, a test that starts before it finishes runs inside it. */
    public static function prepareTest(string $testId): void
    {
        $instance = self::instance();

        if ($instance->runningTest === $testId) {
            $instance->runningTestPrepared = true;
        }
    }

    /** Records that a test failed or errored, before it finishes. */
    public static function failTest(string $testId): void
    {
        self::$failed[$testId] = true;
    }

    /** Records that a test errored, before it finishes: it failed, and an error is not an assertion that failed. */
    public static function errorTest(string $testId): void
    {
        self::failTest($testId);
        self::instance()->errored[$testId] = true;
    }

    /** Whether a test that has not finished yet errored. */
    public static function errored(string $testId): bool
    {
        return self::instance()->errored[$testId] ?? false;
    }

    /**
     * Whether the error of a test ends it: the test runs, and PHPUnit has not prepared it, its setUp()
     * or what comes before it errored. PHPUnit finishes no test it did not prepare, but counts what
     * such a test ran. In the parent of an isolated test the child recorded it already.
     */
    public static function endsWithError(string $testId): bool
    {
        $instance = self::instance();

        return $instance->runningTest === $testId && ! $instance->runningTestPrepared && ! $instance->childProcessRunning;
    }

    /**
     * Whether PHPUnit discarded what a test that errored ran in a process of its own: the child ran,
     * and the parent reports the test errored with none of the events of the child, as when the child
     * wrote to its error output, crashed or left a result that cannot be read. The child may have
     * recorded the test and saved its probes, which then count for nothing, as in PHPUnit's coverage.
     */
    public static function discarded(string $testId): bool
    {
        $instance = self::instance();

        return $instance->childProcessRunning
            && $instance->runningTest !== $testId
            && ! $instance->runningTestPrepared
            && ! isset(self::tests()->records[$testId]);
    }

    /** Records that PHPUnit started a child process (see $childProcessRunning). */
    public static function startChildProcess(): void
    {
        self::instance()->childProcessRunning = true;
    }

    /** Records that the child process PHPUnit started finished (see $childProcessRunning). */
    public static function finishChildProcess(): void
    {
        self::instance()->childProcessRunning = false;
    }

    /**
     * Records that PHPUnit stopped the run before its last test, as the configuration asks it to at
     * the first failure, error, risky test, warning, notice, deprecation, skipped or incomplete test
     * (`stopOnFailure`, `stopOnRisky`...): the run may pass and still leave tests out, and the test
     * map does not start from it.
     */
    public static function abortRun(): void
    {
        self::instance()->runAborted = true;
    }

    /** Whether PHPUnit stopped the run before its last test (see abortRun()). */
    public static function runAborted(): bool
    {
        return self::instance()->runAborted;
    }

    /**
     * Leaves out of the coverage what a test hit, as PHPUnit does for a test it marks incomplete,
     * skips or considers risky, and for one that covers nothing. The test keeps its record and its
     * probes, for --affected to know what it runs, but no line counts as covered by it.
     */
    public static function leaveOut(string $testId): void
    {
        self::instance()->leftOut[$testId] = true;
    }

    /**
     * Adds the probes of the test that finished to the accumulated ones, unless PHPUnit leaves them
     * out, and keeps which probes it hit.
     *
     * A test gets the probes of its own window only. A test can finish without having started: the
     * child of an isolated test that crashed (exit, a fatal error, the memory exhausted) sends none
     * of its events, and the parent reports the test errored, which records it (see discarded()),
     * and finished. And a test can start without finishing: PHPUnit does not finish a test it did
     * not prepare, one skipped or missing a requirement in setUp(), or whose setUp() threw; the one
     * that threw finishes as it errors (see endsWithError()). A test that finishes with no window of
     * its own gets no probes and no time: what ran since the last test that finished,
     * setUpBeforeClass() or the setUp() of a test that never finished, stays out, as outside any
     * test. A test that ran inside the running one, or that finished already, changes nothing (see
     * startTest()).
     *
     * @param 'small'|'medium'|'large'|'unknown' $size
     */
    public static function finishTest(string $testId, string $testFile, string $size): void
    {
        $instance = self::instance();

        if ($instance->runsInside($testId) || isset(self::tests()->records[$testId])) {
            $instance->forget($testId);

            return;
        }

        unset(self::$failed[self::OUT_OF_BACKUP], self::$problems[self::OUT_OF_BACKUP]);

        $packedHits = [];
        $seconds = 0.0;
        $counted = ! ($instance->leftOut[$testId] ?? false);

        if ($instance->runningTest === $testId) {
            $seconds = (hrtime(true) - $instance->startedAt) / 1e9;
            $packedHits = self::closeWindow($counted);
        }

        self::tests()->add($testId, $testFile, $size, ! isset(self::$failed[$testId]), $seconds, $packedHits, $counted);
        $instance->forget($testId);
    }

    /**
     * Probes the left side of `?->` and passes it through: `$order?->total()` becomes
     * `Hits::nullsafe('file', 4, 5, $order)?->total()`. The null probe is null unless both
     * outcomes count (strict mode).
     */
    public static function nullsafe(string $fileId, int $nonNullProbe, ?int $nullProbe, mixed $value): mixed
    {
        if ($value !== null) {
            self::$current[$fileId][$nonNullProbe] = 1;

            return $value;
        }

        if ($nullProbe !== null) {
            self::$current[$fileId][$nullProbe] = 1;
        }

        return null;
    }

    /**
     * Probes the left operand of `&&`, `||`, `and` and `or` deciding alone and passes it
     * through: `$a && $b` becomes `Hits::shortCircuit('file', 4, false, $a) && $b`. The
     * probe is hit when the operand's truthiness is the one that skips the right operand.
     */
    public static function shortCircuit(string $fileId, int $probe, bool $decidesWhenTruthy, mixed $value): mixed
    {
        if ((bool) $value === $decidesWhenTruthy) {
            self::$current[$fileId][$probe] = 1;
        }

        return $value;
    }

    /**
     * Puts off the read of a variable a `case` or an arm compares with another one, neither with a
     * value, and gives the null PHP reads there: PHP warns of an undefined one after the other, the
     * subject of the comparison first. isReadPutOff() tells what the comparison leads to of it.
     */
    public static function putOffRead(string $fileId, int $probe): null
    {
        self::instance()->readsPutOff[$fileId][$probe] = $probe;

        return null;
    }

    /** Whether the comparison of a probe has just put off a read, which is made now: asked again, there is none. */
    public static function isReadPutOff(string $fileId, int $probe): bool
    {
        $instance = self::instance();
        $isPutOff = isset($instance->readsPutOff[$fileId][$probe]);
        unset($instance->readsPutOff[$fileId][$probe]);

        return $isPutOff;
    }

    /**
     * The variables of a function without the reference the fast mode keeps in it:
     * `get_defined_vars()` becomes `Hits::definedVariables(get_defined_vars())`.
     *
     * @param array<string, mixed> $variables
     *
     * @return array<string, mixed>
     */
    public static function definedVariables(array $variables): array
    {
        unset($variables['__sonda']);

        return $variables;
    }

    /**
     * The probes of the finished tests: only probes hit inside a test count, as in the window
     * PHPUnit gives Xdebug or PCOV, and not those of a test whose coverage PHPUnit leaves out.
     *
     * @return array<string, array<int, int>>
     */
    public static function collected(): array
    {
        return self::instance()->accumulated;
    }

    /**
     * The files of the scope whose code ran outside the window of any test that finished: in a
     * setUpBeforeClass(), a data provider, the bootstrap, after the last test, or in a test that
     * never finished. No test counts it, as in PHPUnit's coverage, and no test is known to depend on
     * it, but any test may: the test map runs the whole suite for a change of such a file. A file
     * only loaded there, no probe of it hit, is left out: Pest's `covers()` loads every class it
     * names as the test file loads, which would run the whole suite for every change of them.
     *
     * @return array<string, true> file id => true
     */
    public static function ranOutsideTests(): array
    {
        return self::instance()->ranOutside + self::hitInWindow();
    }

    /**
     * What the run could not measure or read, each in a sentence. A test that started and never
     * finished, one that PHPUnit did not prepare or whose process ended by a fatal error or an exit,
     * leaves the closure of OUT_OF_BACKUP.
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        $problems = self::$problems;
        unset($problems[self::OUT_OF_BACKUP]);

        return array_keys($problems);
    }

    /**
     * Ends the window of the running test: its probes join the accumulated ones, when they count.
     *
     * @return array<string, string> file id => the probes the test hit, packed
     */
    private static function closeWindow(bool $counted): array
    {
        unset(self::$current[self::OUT_OF_BACKUP]);

        $instance = self::instance();
        $packedHits = [];

        foreach (self::$current as $fileId => $hits) {
            // A file an earlier test hit and this one did not: its entry stays, empty (see emptyWindow()).
            if ($hits === []) {
                continue;
            }

            $packedHits[$fileId] = pack('V*', ...array_keys($hits));
        }

        if ($counted) {
            $instance->accumulate(array_keys($packedHits));
        }

        // A file the test loaded and hit no probe of: no probes, which cover no line and list the test.
        foreach ($instance->loaded as $fileId) {
            $packedHits[$fileId] ??= '';
        }

        self::emptyWindow();
        $instance->runningTest = null;
        $instance->runningTestPrepared = false;

        return $packedHits;
    }

    /**
     * Adds the probes the window holds for some files to the accumulated ones.
     *
     * @param list<string> $fileIds
     */
    private function accumulate(array $fileIds): void
    {
        foreach ($fileIds as $fileId) {
            $this->accumulated[$fileId] = ($this->accumulated[$fileId] ?? []) + self::$current[$fileId];
        }
    }

    /** Whether a test that finishes ran inside the running one, prepared before it started. */
    private function runsInside(string $testId): bool
    {
        return $this->runningTestPrepared && $this->runningTest !== $testId;
    }

    /** Forgets what was recorded of a test until it finished. */
    private function forget(string $testId): void
    {
        unset(self::$failed[$testId], $this->errored[$testId], $this->leftOut[$testId]);
    }

    /** What lasts from the first test of the process to its last, created the first time it is asked for (see $instance). */
    private static function instance(): self
    {
        if (self::$instance instanceof Closure) {
            return (self::$instance)();
        }

        $instance = new self();
        self::$instance = static fn (): self => $instance;

        return $instance;
    }

    /**
     * Opens an empty window, out of PHPUnit's backup of static properties until the test finishes
     * (see OUT_OF_BACKUP). What the window held ran outside the window of any test that finished.
     */
    private static function openWindow(): void
    {
        self::instance()->ranOutside += self::hitInWindow();
        self::emptyWindow();

        $outOfBackup = static fn (): null => null;
        /** @phpstan-ignore assign.propertyType (no probe reads it, and closeWindow() takes it out first) */
        self::$current[self::OUT_OF_BACKUP] = $outOfBackup;
        self::$failed[self::OUT_OF_BACKUP] = $outOfBackup;
        self::$problems[self::OUT_OF_BACKUP] = $outOfBackup;

        self::instance()->startedAt = hrtime(true);
    }

    /**
     * The files of the scope the current window hit a probe of.
     *
     * @return array<string, true> file id => true
     */
    private static function hitInWindow(): array
    {
        $current = self::$current;
        unset($current[self::OUT_OF_BACKUP]);

        return array_fill_keys(array_keys(array_filter($current)), true);
    }

    /**
     * Empties the probes of each file in place. In the fast mode a running function holds a
     * reference to the entry of its file, bound once per call: a generator or a fiber that one
     * test started and a later one resumes still writes there. A new array in place of the old
     * one would leave that reference writing to an array nobody reads.
     */
    private static function emptyWindow(): void
    {
        foreach (array_keys(self::$current) as $fileId) {
            self::$current[$fileId] = [];
        }

        self::instance()->loaded = [];
    }
}
