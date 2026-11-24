<?php

declare(strict_types=1);

namespace Sonda\Project;

use Closure;
use RuntimeException;
use TypeError;
use Sonda\{Filesystem, Run};

use function dirname;

/**
 * Which source files the tests of each test file ran, kept between runs: what tells the tests
 * a change affects. Each run adds what the test files it ran ran.
 */
final readonly class TestMap
{
    /** @param array<string, list<string>> $sources test file => source files its tests ran, sorted */
    public function __construct(public array $sources = [])
    {
    }

    /**
     * The map saved at a path, or an empty one when there is none yet or it cannot be read. The
     * file keeps the paths relative to the project, so that a map cached by CI serves a checkout
     * of the project in another directory.
     */
    public static function load(string $path, string $projectRoot): self
    {
        $root = rtrim($projectRoot, '/');

        // A missing or unreadable file fails the read. Typed properties are checked while the file is
        // unserialized: a map whose sources are not an array of path lists fails there or while its
        // paths move, and is no map this command wrote.
        try {
            $map = unserialize(Filesystem::read($path), ['allowed_classes' => [self::class]]);

            if (! $map instanceof self) {
                return new self();
            }

            return $map->mapped(static fn (string $path): string => Filesystem::absolute($path, $root));
        } catch (TypeError|RuntimeException) {
            return new self();
        }
    }

    /** Written whole and then moved into place: a parallel run never reads half a map. */
    public function save(string $path, string $projectRoot): void
    {
        Filesystem::ensureDirectory(dirname($path));
        Filesystem::writeAtomically($path, serialize($this->mapped(static fn (string $path): string => Filesystem::relative($path, $projectRoot))));
    }

    /**
     * The map after a run: each test file it ran maps to what it mapped before and what its tests
     * ran now; a test file gone from disk leaves the map. A run tells only what it ran, which may be
     * some of the tests of a file (a filter, a group, a stop at the first failure, a crash): that a
     * test file no longer runs a source file never comes from a run, or the map would leave out a
     * test the change of that file affects.
     */
    public function updatedWith(Run $run): self
    {
        $ran = [];

        foreach ($run->tests->records as [$testFile, , , , $packedPairIds]) {
            $ran[$testFile] ??= [];

            foreach ($run->tests->pairsOf($packedPairIds) as [$fileId]) {
                $ran[$testFile][] = $run->files[$fileId][0];
            }
        }

        $sources = $this->sources;

        foreach ($ran as $testFile => $hit) {
            $merged = array_unique([...$sources[$testFile] ?? [], ...$hit]);
            sort($merged);
            $sources[$testFile] = $merged;
        }

        $sources = array_filter($sources, is_file(...), ARRAY_FILTER_USE_KEY);
        ksort($sources);

        return new self($sources);
    }

    /**
     * The test files whose tests ran any of the source files.
     *
     * @param list<string> $sources
     *
     * @return list<string>
     */
    public function testsOf(array $sources): array
    {
        $wanted = array_flip($sources);

        return array_keys(array_filter($this->sources, static fn (array $ran): bool => array_any($ran, static fn (string $source): bool => isset($wanted[$source]))));
    }

    /** @param Closure(string): string $move what becomes of each path */
    private function mapped(Closure $move): self
    {
        $sources = [];

        foreach ($this->sources as $testFile => $ran) {
            $sources[$move($testFile)] = array_map($move, $ran);
        }

        return new self($sources);
    }
}
