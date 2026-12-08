<?php

declare(strict_types=1);

namespace Sonda;

use TypeError;

use function max;

/**
 * What each finished test hit, for the report to say which tests cover a line.
 *
 * The tests of a suite mostly hit the same probes of the same files, so each distinct pair of a
 * file id and its packed probe ids is kept once, in a table, and a test keeps only the packed ids
 * of its pairs. On a suite of 18 thousand tests, the 1.2 million pairs its tests hit are 24
 * thousand distinct ones, and the saved records take 15 MB instead of 75 MB.
 *
 * A record also says whether what the test hit counts for the coverage: PHPUnit leaves out the
 * coverage of a test it marks incomplete, skips or considers risky, and of one that covers nothing.
 * The probes of such a test stay in its record for the test map: they are what it runs.
 *
 * @phpstan-type Size 'small'|'medium'|'large'|'unknown'
 * @phpstan-type TestRecord array{0: string, 1: Size, 2: bool, 3: float, 4: string, 5: bool}
 * @phpstan-type Pair array{0: string, 1: string}
 */
final class TestRecords
{
    /** @var array<string, TestRecord> test id => [test file, size, passed, seconds, pair ids packed, whether it counts for the coverage] */
    public private(set) array $records = [];

    /** @var array<int, Pair> pair id => [file id, probe ids packed] */
    public private(set) array $pairs = [];

    /**
     * The files of the classes each test file takes tests or data from: the classes its test class
     * extends, the traits they use, and the classes of the external data providers of its tests.
     * PHPUnit runs the tests a class inherits under each class that inherits them, and records them
     * under that class, so a change of one of those files changes the tests of this test file.
     *
     * @var array<string, array<string, true>> test file => file it depends on => true
     */
    public private(set) array $dependencies = [];

    /**
     * The test files with a test that inspects the code instead of running it: an architecture test,
     * in the group `arch`, where Pest's `arch()` puts each. What it reads of a class, the probes do
     * not see, nor a class another test loaded before it.
     *
     * @var array<string, true> test file => true
     */
    public private(set) array $inspecting = [];

    /**
     * Whether the merge that made these records left out of the coverage a test that one of the merged
     * records counted: the parent of an isolated test leaves it out where PHPUnit discarded what the
     * child ran, and the child counted it (see Hits::discarded()).
     */
    public private(set) bool $leftOutByMerge = false;

    /** @var array<string, array<string, int>> file id => probe ids packed => pair id */
    private array $pairIdLookup = [];

    /** @return array{tests: array<string, TestRecord>, pairs: array<int, Pair>, dependencies: array<string, array<string, true>>, inspecting: array<string, true>} */
    public function __serialize(): array
    {
        $data = [];
        $data['tests'] = $this->records;
        $data['pairs'] = $this->pairs;
        $data['dependencies'] = $this->dependencies;
        $data['inspecting'] = $this->inspecting;

        return $data;
    }

    /**
     * The lookup of the pair ids is left out of the saved records and built again here.
     *
     * @param array{tests?: array<string, TestRecord>, pairs: array<int, Pair>, dependencies?: array<string, array<string, true>>, inspecting?: array<string, true>} $data
     *
     * @throws TypeError saved by a version of sonda whose records, under another key, did not say whether they count, or did not keep what their test files depend on or which inspect the code (see Run::load())
     */
    public function __unserialize(array $data): void
    {
        $this->records = $data['tests'] ?? throw new TypeError('These test records do not say whether each counts for the coverage.');
        $this->pairs = $data['pairs'];
        $this->dependencies = $data['dependencies'] ?? throw new TypeError('These test records do not say what their test files depend on.');
        $this->inspecting = $data['inspecting'] ?? throw new TypeError('These test records do not say which test files inspect the code.');

        foreach ($this->pairs as $pairId => [$fileId, $packed]) {
            $this->pairIdLookup[$fileId][$packed] = $pairId;
        }
    }

    /**
     * The records of several runs in one, starting from the first. A test that more than one run
     * recorded hit what each of them saw, passed and counts only where each says so, and took the
     * longest of their times: PHPUnit runs an isolated test in a child process, and the parent
     * records it too, from the events of the child, without its probes.
     *
     * @param non-empty-list<self> $all
     */
    public static function merge(array $all): self
    {
        $first = array_shift($all);
        $merged = clone $first;
        $merged->leftOutByMerge = false;

        foreach ($all as $records) {
            $merged->absorb($records);
        }

        return $merged;
    }

    /**
     * @param Size                  $size
     * @param array<string, string> $packedHits file id => probe ids packed
     * @param bool                  $counted    whether what the test hit counts for the coverage
     */
    public function add(string $testId, string $testFile, string $size, bool $passed, float $seconds, array $packedHits, bool $counted): void
    {
        $pairIds = [];

        foreach ($packedHits as $fileId => $packed) {
            $pairIds[] = $this->pairId((string) $fileId, $packed);
        }

        $this->records[$testId] = [$testFile, $size, $passed, $seconds, pack('V*', ...$pairIds), $counted];
    }

    /**
     * Records the files a test file depends on (see $dependencies).
     *
     * @param list<string> $files
     */
    public function depend(string $testFile, array $files): void
    {
        foreach ($files as $file) {
            $this->dependencies[$testFile][$file] = true;
        }
    }

    /** Records that a test of a test file inspects the code instead of running it (see $inspecting). */
    public function inspect(string $testFile): void
    {
        $this->inspecting[$testFile] = true;
    }

    /**
     * What the tests that count for the coverage hit, file by file.
     *
     * @return array<string, array<int, int>> file id => probe id => 1
     */
    public function countedHits(): array
    {
        $pairIds = [];

        foreach ($this->records as [, , , , $packedPairIds, $counted]) {
            if ($counted) {
                $pairIds += array_flip($this->unpacked($packedPairIds));
            }
        }

        $hits = [];

        foreach (array_keys($pairIds) as $pairId) {
            [$fileId, $packed] = $this->pairs[$pairId];
            $hits[$fileId] = ($hits[$fileId] ?? []) + array_fill_keys($this->unpacked($packed), 1);
        }

        return $hits;
    }

    /**
     * The pairs a test hit, from the packed ids of its record.
     *
     * @return array<int, Pair> pair id => [file id, probe ids packed]
     */
    public function pairsOf(string $packedPairIds): array
    {
        $pairs = [];

        foreach ($this->unpacked($packedPairIds) as $pairId) {
            $pairs[$pairId] = $this->pairs[$pairId];
        }

        return $pairs;
    }

    /**
     * Adds the records of another table, their pairs moved into this one, joining those of a test
     * both have, and the files its test files depend on, and those that inspect the code.
     */
    private function absorb(self $other): void
    {
        foreach ($other->dependencies as $testFile => $files) {
            $this->depend($testFile, array_keys($files));
        }

        $this->inspecting += $other->inspecting;

        foreach ($other->records as $testId => [$testFile, $size, $passed, $seconds, $packedPairIds, $counted]) {
            $packedHits = $other->packedHitsOf($packedPairIds);

            if (isset($this->records[$testId])) {
                $this->join($testId, $passed, $seconds, $packedHits, $counted);

                continue;
            }

            $this->add($testId, $testFile, $size, $passed, $seconds, $packedHits, $counted);
        }
    }

    /**
     * Joins to the record of a test what another run recorded of it; the file and the size of the
     * test are the same in both.
     *
     * @param array<string, string> $packedHits file id => probe ids packed
     */
    private function join(string $testId, bool $passed, float $seconds, array $packedHits, bool $counted): void
    {
        [$testFile, $size, $passedHere, $secondsHere, $packedPairIds, $countedHere] = $this->records[$testId];

        foreach ($this->packedHitsOf($packedPairIds) as $fileId => $packed) {
            $probes = [...$this->unpacked($packed), ...$this->unpacked($packedHits[$fileId] ?? '')];
            $packedHits[$fileId] = pack('V*', ...array_unique($probes));
        }

        $this->add($testId, $testFile, $size, $passed && $passedHere, max($seconds, $secondsHere), $packedHits, $counted && $countedHere);
        $this->leftOutByMerge = $this->leftOutByMerge || $counted !== $countedHere;
    }

    /** @return array<int, int> the ids of a packed list */
    private function unpacked(string $packed): array
    {
        /** @var array<int, int> $ids a packed list of ids always unpacks */
        $ids = unpack('V*', $packed);

        return $ids;
    }

    /** @return array<string, string> file id => probe ids packed, of the pairs of a record */
    private function packedHitsOf(string $packedPairIds): array
    {
        return array_column($this->pairsOf($packedPairIds), 1, 0);
    }

    private function pairId(string $fileId, string $packed): int
    {
        if (isset($this->pairIdLookup[$fileId][$packed])) {
            return $this->pairIdLookup[$fileId][$packed];
        }

        $pairId = count($this->pairs);
        $this->pairs[] = [$fileId, $packed];
        $this->pairIdLookup[$fileId][$packed] = $pairId;

        return $pairId;
    }
}
