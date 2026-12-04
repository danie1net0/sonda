<?php

declare(strict_types=1);

namespace Sonda\Project;

use Closure;
use RuntimeException;
use Sonda\{Filesystem, Run};

use function dirname;

/**
 * Which source files the tests of each test file ran, kept between runs: what tells the tests
 * a change affects. A run of the whole suite that passes starts it, and each run that instruments
 * the whole project adds what the test files it ran ran.
 */
final readonly class TestMap
{
    /**
     * The format of a saved map, raised whenever what a saved map holds changes meaning: a map of
     * another format reads as none, and the next run of the whole suite that passes builds it again,
     * since a run only ever adds to a map. The maps saved before the format had a number may name an
     * abstract test case or a trait as a test file, which PHPUnit refuses to run.
     */
    private const int FORMAT = 2;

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

        // A missing or unreadable file fails the read.
        try {
            $sources = self::unserialized(Filesystem::read($path));
        } catch (RuntimeException) {
            return new self();
        }

        return new self(self::validated($sources))->mapped(static fn (string $path): string => Filesystem::absolute($path, $root));
    }

    /** Written whole and then moved into place: a parallel run never reads half a map. */
    public function save(string $path, string $projectRoot): void
    {
        Filesystem::ensureDirectory(dirname($path));
        $saved = [];
        $saved['format'] = self::FORMAT;
        $saved['sources'] = $this->mapped(static fn (string $path): string => Filesystem::relative($path, $projectRoot))->sources;

        Filesystem::writeAtomically($path, serialize($saved));
    }

    /**
     * Whether a run teaches this map: one grows from any run that instruments the whole project,
     * since a run only adds to it, but one starts only from a run of the whole suite that passed. A
     * map started by a run of some tests (a filter, a group, test paths, the tests `--affected`
     * chose, a stop at the first failure, a crash) would know only those, and a later `--affected`
     * would leave the others out of the tests a change affects.
     */
    public function learnsFrom(bool $wholeSuite): bool
    {
        return $wholeSuite || $this->sources !== [];
    }

    /**
     * The test files of the suites none of whose tests a run recorded. A run that leaves one out ran
     * only some of the tests even when it passed with no arguments for the runner (Pest's `only()`, a
     * stop of the configuration, `exit(0)` in a test under PHPUnit 11), and starts no map: a later
     * `--affected` would leave the tests of that file out of those a change affects.
     *
     * @param list<string> $testFiles
     *
     * @return list<string>
     */
    public static function unrecorded(Run $run, array $testFiles): array
    {
        $recorded = array_flip(array_column($run->tests->records, 0));

        return array_values(array_filter($testFiles, static fn (string $testFile): bool => ! isset($recorded[$testFile])));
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
        $hit = [];
        $touched = [];

        foreach ($run->tests->records as [$testFile, , , , $packedPairIds]) {
            $hit[$testFile] ??= [];

            foreach ($run->tests->pairsOf($packedPairIds) as [$fileId, $packedProbes]) {
                $touched[$testFile][] = $run->files[$fileId][0];

                if ($packedProbes !== '') {
                    $hit[$testFile][] = $run->files[$fileId][0];
                }
            }
        }

        $sources = $this->merged($this->sources, $hit);
        // A file only loaded, no probe of it hit, by a test that uses its constants or cases: a class
        // file loads once a process, so a later test that does the same goes unseen. Mapped to the
        // test that loaded it alone, a change of it would leave the later ones out; mapped to none,
        // it runs the whole suite. So the test that loaded it maps to it only once a test that runs
        // its code does, of a test file still there: the change then runs the tests known to use it.
        $ranCode = array_flip(array_merge(...array_values(array_filter($sources, is_file(...), ARRAY_FILTER_USE_KEY))));
        $known = array_map(static fn (array $files): array => array_filter($files, static fn (string $file): bool => isset($ranCode[$file])), $touched);

        $sources = array_filter($this->merged($sources, $known), is_file(...), ARRAY_FILTER_USE_KEY);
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

    /**
     * What a file holds, revived as plain values only: an object comes back incomplete, a value
     * that is no serialization as false, without the warning it raises.
     */
    private static function unserialized(string $contents): mixed
    {
        set_error_handler(static fn (): bool => true);

        try {
            return unserialize($contents, ['allowed_classes' => false]);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The sources of a map read, when it is of this format. Anything else is no map this version of
     * the command wrote, and reads as an empty one.
     *
     * @return array<string, list<string>>
     */
    private static function validated(mixed $read): array
    {
        if (! is_array($read) || ($read['format'] ?? null) !== self::FORMAT) {
            return [];
        }

        return self::validatedSources($read['sources'] ?? null);
    }

    /**
     * The sources of a map of this format: test files, each with the list of the source files its
     * tests ran. Anything else is no map this command wrote, and reads as an empty one.
     *
     * @return array<string, list<string>>
     */
    private static function validatedSources(mixed $read): array
    {
        $sources = [];

        // A scalar turns into a list, and an object, revived incomplete, into its properties with the
        // name of its class: neither has paths for keys.
        foreach ((array) $read as $testFile => $ran) {
            // Only a list of paths is the same list once its paths are kept and renumbered.
            $paths = array_values(array_filter((array) $ran, is_string(...)));

            if (! is_string($testFile) || $paths !== $ran) {
                return [];
            }

            $sources[$testFile] = $paths;
        }

        return $sources;
    }

    /**
     * The sources with what the test files ran added, each source file once and sorted.
     *
     * @param array<string, list<string>>       $sources
     * @param array<string, array<int, string>> $ran     test file => source files its tests ran
     *
     * @return array<string, list<string>>
     */
    private function merged(array $sources, array $ran): array
    {
        foreach ($ran as $testFile => $files) {
            $merged = array_unique([...$sources[$testFile] ?? [], ...$files]);
            sort($merged);
            $sources[$testFile] = $merged;
        }

        return $sources;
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
