<?php

declare(strict_types=1);

namespace Sonda;

/**
 * Runtime storage written by the probes of the instrumented code.
 *
 * The instrumented code writes `Hits::$current[<file id>][<probe id>] = 1`, so these
 * properties stay public and static: any other access path would cost more per probe.
 */
final class Hits
{
    /** @var array<string, array<int, int>> probes hit in the current collection window */
    public static array $current = [];

    /** @var array<string, array<int, int>> probes hit across all finished tests */
    public static array $accumulated = [];

    /** When true, only probes hit inside a test count (the window PHPUnit gives Xdebug). */
    public static bool $perTest = false;

    /** @var array<string, true> what the run could not measure or read, each in a sentence of its own, by sentence */
    public static array $problems = [];

    /** @var array<string, true> tests that failed or errored, until they finish */
    public static array $failed = [];

    /** What each finished test hit, created the first time it is asked for. */
    private static ?TestRecords $tests = null;

    /** When the running test started (hrtime), or null between tests. */
    private static ?int $startedAt = null;

    /** What each finished test hit, for the report to say which tests cover a line. */
    public static function tests(): TestRecords
    {
        return self::$tests ??= new TestRecords();
    }

    public static function startTest(): void
    {
        self::emptyWindow();
        self::$startedAt = hrtime(true);
    }

    /** Records that a test failed or errored, before it finishes. */
    public static function failTest(string $testId): void
    {
        self::$failed[$testId] = true;
    }

    /**
     * Adds the probes of the test that finished to the accumulated ones and keeps which probes it hit.
     *
     * A test can finish without having started: the child of an isolated test that crashed (exit,
     * a fatal error, the memory exhausted) sends none of its events, and the parent reports the
     * test errored and finished. What ran since the last test, setUpBeforeClass() for one, is not
     * that test's: it gets no probes and no time, and those probes stay out, as outside any test.
     *
     * @param 'small'|'medium'|'large'|'unknown' $size
     */
    public static function finishTest(string $testId, string $testFile, string $size): void
    {
        $packedHits = [];
        $seconds = 0.0;

        if (self::$startedAt !== null) {
            $seconds = (hrtime(true) - self::$startedAt) / 1e9;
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

    /** @return array<string, array<int, int>> */
    public static function collected(): array
    {
        if (self::$perTest) {
            return self::$accumulated;
        }

        return self::$current;
    }

    /**
     * Ends the window of the running test: its probes join the accumulated ones.
     *
     * @return array<string, string> file id => the probes the test hit, packed
     */
    private static function closeWindow(): array
    {
        $packedHits = [];

        foreach (self::$current as $fileId => $hits) {
            // A file an earlier test hit and this one did not: its entry stays, empty (see emptyWindow()).
            if ($hits === []) {
                continue;
            }

            self::$accumulated[$fileId] = (self::$accumulated[$fileId] ?? []) + $hits;
            $packedHits[$fileId] = pack('V*', ...array_keys($hits));
        }

        self::emptyWindow();
        self::$startedAt = null;

        return $packedHits;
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
