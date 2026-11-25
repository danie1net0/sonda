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

    /** When the window of the running test opened (hrtime). */
    private int $startedAt = 0;

    /** Whether the window opened for a test that PHPUnit retries, which has not started yet (see startRetriedTest()). */
    private bool $openForRetriedTest = false;

    /** What each finished test hit, for the report to say which tests cover a line. */
    public static function tests(): TestRecords
    {
        return self::instance()->tests ??= new TestRecords();
    }

    /** Opens the window of a test that starts, unless it is the test that PHPUnit retries, whose window is open already. */
    public static function startTest(string $testId): void
    {
        $instance = self::instance();
        $instance->runningTest = $testId;

        if ($instance->openForRetriedTest) {
            $instance->openForRetriedTest = false;

            return;
        }

        self::openWindow();
    }

    /**
     * Opens the window of a test that PHPUnit 13 retries (`#[Retry]`, `--retry`), before its first
     * attempt runs. PHPUnit holds back the events of each attempt while it runs, and sends those of
     * the last one once it has run: the test starts after its probes, and keeps the window opened
     * here. Every attempt counts, as in PHPUnit's own coverage.
     */
    public static function startRetriedTest(): void
    {
        self::openWindow();
        self::instance()->openForRetriedTest = true;
    }

    /** Records that a test failed or errored, before it finishes. */
    public static function failTest(string $testId): void
    {
        self::$failed[$testId] = true;
    }

    /**
     * Adds the probes of the test that finished to the accumulated ones and keeps which probes it hit.
     *
     * A test gets the probes of its own window only. A test can finish without having started: the
     * child of an isolated test that crashed (exit, a fatal error, the memory exhausted) sends none
     * of its events, and the parent reports the test errored and finished. And a test can start
     * without finishing: PHPUnit does not finish a test it did not prepare, one skipped or missing a
     * requirement in setUp(), or whose setUp() threw. A test that finishes with no window of its own
     * gets no probes and no time: what ran since the last test that finished, setUpBeforeClass()
     * or the setUp() of a test that never finished, stays out, as outside any test.
     *
     * @param 'small'|'medium'|'large'|'unknown' $size
     */
    public static function finishTest(string $testId, string $testFile, string $size): void
    {
        unset(self::$failed[self::OUT_OF_BACKUP], self::$problems[self::OUT_OF_BACKUP]);

        $packedHits = [];
        $seconds = 0.0;

        $instance = self::instance();

        if ($instance->runningTest === $testId) {
            $seconds = (hrtime(true) - $instance->startedAt) / 1e9;
            $packedHits = self::closeWindow();
        }

        self::tests()->add($testId, $testFile, $size, ! isset(self::$failed[$testId]), $seconds, $packedHits);
        unset(self::$failed[$testId]);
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
     * The probes of the finished tests: only probes hit inside a test count, the window PHPUnit gives Xdebug.
     *
     * @return array<string, array<int, int>>
     */
    public static function collected(): array
    {
        return self::instance()->accumulated;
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
     * Ends the window of the running test: its probes join the accumulated ones.
     *
     * @return array<string, string> file id => the probes the test hit, packed
     */
    private static function closeWindow(): array
    {
        unset(self::$current[self::OUT_OF_BACKUP]);

        $instance = self::instance();
        $packedHits = [];

        foreach (self::$current as $fileId => $hits) {
            // A file an earlier test hit and this one did not: its entry stays, empty (see emptyWindow()).
            if ($hits === []) {
                continue;
            }

            $instance->accumulated[$fileId] = ($instance->accumulated[$fileId] ?? []) + $hits;
            $packedHits[$fileId] = pack('V*', ...array_keys($hits));
        }

        self::emptyWindow();
        $instance->runningTest = null;

        return $packedHits;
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

    /** Opens an empty window, out of PHPUnit's backup of static properties until the test finishes (see OUT_OF_BACKUP). */
    private static function openWindow(): void
    {
        self::emptyWindow();

        $outOfBackup = static fn (): null => null;
        /** @phpstan-ignore assign.propertyType (no probe reads it, and closeWindow() takes it out first) */
        self::$current[self::OUT_OF_BACKUP] = $outOfBackup;
        self::$failed[self::OUT_OF_BACKUP] = $outOfBackup;
        self::$problems[self::OUT_OF_BACKUP] = $outOfBackup;

        self::instance()->startedAt = hrtime(true);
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
    }
}
