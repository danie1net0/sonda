<?php

declare(strict_types=1);

namespace Sonda\Project;

use Closure;
use RuntimeException;
use Sonda\{Filesystem, Run};

use function dirname, in_array;

/**
 * Which source files the tests of each test file ran, and which they only loaded, kept between
 * runs, with the source files whose code ran outside any test and the test files each test file
 * depends on, and the fingerprint of the configuration whose whole suite last taught it: what tells
 * the tests a change affects. A run of the whole suite that passes starts
 * it, and each run that instruments the whole project adds what the test files it ran ran, loaded
 * and depend on, and what ran outside them, and the test files whose dependencies it cannot see. It
 * knows only the test files the whole suite runs (see TestFiles::in()), the same ones `--affected`
 * chooses among. A configuration has a map of its own, which only its runs teach: the whole suite
 * of one is not that of another, and a run of one knows nothing of the test files only another
 * runs. One file keeps the maps of all of them.
 */
final readonly class TestMap
{
    /**
     * The format of a saved map, raised whenever what a saved map holds changes meaning: a map of
     * another format reads as none, and the next run of the whole suite that passes builds it again,
     * since a run only ever adds to a map. The maps saved before the format had a number may name an
     * abstract test case or a trait as a test file, which PHPUnit refuses to run; those of format 2
     * kept no source file that a test only loaded, nor any whose code ran outside the tests; those of
     * format 3, no test file that another extends; those of format 4 named test files the whole suite
     * does not run, and left out a test file that another extends when it is reached through a
     * symbolic link or a pattern of the suite; those of format 5, no test file whose dependencies the
     * map cannot see; those of format 6 kept a single map that the runs of every configuration taught
     * and pruned; those of format 7, no fingerprint of the configuration.
     */
    private const int FORMAT = 8;

    /**
     * @param array<string, list<string>> $sources test file => source files its tests ran code of, sorted
     * @param array<string, list<string>> $loaded     test file => source files its tests only loaded, no probe of them hit, sorted
     * @param list<string>                $ranOutside source files whose code ran outside any test (see Hits::ranOutsideTests()), sorted
     * @param array<string, list<string>> $dependencies test file => the other test files of the whole suite it depends on (see TestRecords::$dependencies), sorted
     * @param list<string>                $unseen       test files the map cannot see what they depend on, which `--affected` always runs: one of their tests inspects the code instead of running it (see TestRecords::$inspecting), or hit no probe at all, sorted
     * @param string                      $fingerprint  that of the configuration as it was when the last run of its whole suite that passed taught the map (see fingerprint()), empty before any: a configuration changed since, git-ignored perhaps and so no change `--changed` lists, may run other tests or run them otherwise
     */
    public function __construct(public array $sources = [], public array $loaded = [], public array $ranOutside = [], public array $dependencies = [], public array $unseen = [], public string $fingerprint = '')
    {
    }

    /**
     * What tells a configuration from the same one changed: a hash of its contents.
     *
     * @throws RuntimeException when it cannot be read
     */
    public static function fingerprint(string $configuration): string
    {
        return sha1(Filesystem::read($configuration));
    }

    /**
     * The map of a configuration saved at a path, or an empty one when there is none yet or it
     * cannot be read. The file keeps the paths relative to the project, the configurations' among
     * them, so that a map cached by CI serves a checkout of the project in another directory.
     *
     * @param string $configuration the path of the configuration whose map it is (see key())
     */
    public static function load(string $path, string $projectRoot, string $configuration): self
    {
        $root = rtrim($projectRoot, '/');
        $read = self::configurations($path)[self::key($configuration, $root)] ?? null;

        return self::validated($read)->mapped(static fn (string $path): string => Filesystem::absolute($path, $root));
    }

    /**
     * Saved as the map of a configuration, beside those of the others the file keeps. Written whole
     * and then moved into place: a parallel run never reads half a map.
     *
     * @param string $configuration the path of the configuration whose map it is (see key())
     */
    public function save(string $path, string $projectRoot, string $configuration): void
    {
        Filesystem::ensureDirectory(dirname($path));
        $map = [];
        $relative = $this->mapped(static fn (string $path): string => Filesystem::relative($path, $projectRoot));
        $map['sources'] = $relative->sources;
        $map['loaded'] = $relative->loaded;
        $map['ranOutside'] = $relative->ranOutside;
        $map['dependencies'] = $relative->dependencies;
        $map['unseen'] = $relative->unseen;
        $map['fingerprint'] = $this->fingerprint;
        $configurations = self::configurations($path);
        $configurations[self::key($configuration, $projectRoot)] = $map;
        $saved = [];
        $saved['format'] = self::FORMAT;
        $saved['configurations'] = $configurations;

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
     * The test files of the suites none of whose tests a run recorded, among those that declare tests
     * (see TestFiles::declaresTests()): PHPUnit runs no test of an abstract class or a trait under its
     * own file. A run that leaves one out ran only some of the tests even when it passed with no
     * arguments for the runner (Pest's `only()`, a stop of the configuration, `exit(0)` in a test
     * under PHPUnit 11), and starts no map: a later `--affected` would leave the tests of that file
     * out of those a change affects.
     *
     * @param list<string> $testFiles
     *
     * @return list<string>
     */
    public static function unrecorded(Run $run, array $testFiles): array
    {
        $recorded = array_flip(array_column($run->tests->records, 0));
        $unrecorded = array_filter($testFiles, static fn (string $testFile): bool => ! isset($recorded[$testFile]));

        return array_values(array_filter($unrecorded, TestFiles::declaresTests(...)));
    }

    /**
     * The map after a run: each test file it ran maps to what it mapped before and what its tests
     * ran and loaded now, and to the test files of the whole suite it depends on, and what ran
     * outside the tests joins what did before, and so do the test files whose dependencies the map
     * cannot see: one with a test that inspects the code, or one that hit no probe, which read
     * classes, files or constants, or was skipped before it ran any code. A test file the whole suite
     * does not run, gone from disk or left out of the suites since, leaves the map, and one a run gave
     * the runner outside them never enters it. A run tells only what it ran, which may be some of the
     * tests of a file (a filter, a group, a stop at the first failure, a crash): that a test file no
     * longer runs a source file never comes from a run, or the map would leave out a test the change
     * of that file affects.
     *
     * @param list<string> $testFiles the test files the whole suite runs (see TestFiles::in())
     */
    public function updatedWith(Run $run, array $testFiles): self
    {
        $inWholeSuite = array_flip($testFiles);
        $ran = [];
        $loaded = [];
        $unseen = array_keys($run->tests->inspecting);

        foreach ($run->tests->records as [$testFile, , , , $packedPairIds]) {
            $ran[$testFile] ??= [];
            $pairs = $run->tests->pairsOf($packedPairIds);

            if ($this->hitNoProbe($pairs)) {
                $unseen[] = $testFile;
            }

            foreach ($pairs as [$fileId, $packedProbes]) {
                // A file only loaded, no probe of it hit, by a test that uses its constants or cases.
                if ($packedProbes === '') {
                    $loaded[$testFile][] = $run->files[$fileId][0];

                    continue;
                }

                $ran[$testFile][] = $run->files[$fileId][0];
            }
        }

        $ranOutside = [...$this->ranOutside, ...array_map(static fn (int|string $fileId): string => $run->files[$fileId][0], array_keys($run->ranOutside))];
        $ranOutside = array_unique($ranOutside);
        sort($ranOutside);
        $dependencies = $this->merged($this->dependencies, $this->testDependencies($run, $inWholeSuite));
        $unseen = array_keys(array_intersect_key(array_flip([...$this->unseen, ...$unseen]), $inWholeSuite));
        sort($unseen);

        return new self($this->kept($this->merged($this->sources, $ran), $inWholeSuite), $this->kept($this->merged($this->loaded, $loaded), $inWholeSuite), $ranOutside, $this->kept($dependencies, $inWholeSuite), $unseen, $this->fingerprint);
    }

    /**
     * The map as a run of the whole suite of the configuration that passed leaves it: taught under
     * the configuration with this fingerprint (see fingerprint()). Any other run keeps the
     * fingerprint of before: it may have run only some of the tests.
     */
    public function withFingerprint(string $fingerprint): self
    {
        return new self($this->sources, $this->loaded, $this->ranOutside, $this->dependencies, $this->unseen, $fingerprint);
    }

    /**
     * The map with more test files whose dependencies it cannot see, each once and sorted: those the
     * configuration puts in the group `arch`, whose tests a run sees with no metadata of the group.
     *
     * @param array<int, string> $testFiles
     */
    public function withUnseen(array $testFiles): self
    {
        $unseen = array_unique([...$this->unseen, ...$testFiles]);
        sort($unseen);

        return new self($this->sources, $this->loaded, $this->ranOutside, $this->dependencies, $unseen, $this->fingerprint);
    }

    /**
     * The test files that depend on a test file (see $dependencies).
     *
     * @return list<string>
     */
    public function dependentsOf(string $testFile): array
    {
        return array_keys(array_filter($this->dependencies, static fn (array $files): bool => in_array($testFile, $files, true)));
    }

    /**
     * The test files whose tests ran a source file, and those whose tests only loaded it once one
     * ran its code: a class file loads once a process, so a later test that also uses only its
     * constants or cases goes unseen. With the tests that loaded it alone, a change of it would leave
     * the later ones out; with none, it runs the whole suite. With a test that runs its code too, the
     * change runs the tests known to use it.
     *
     * @return list<string>
     */
    public function testsOf(string $source): array
    {
        $uses = static fn (array $files): bool => in_array($source, $files, true);
        $runners = array_filter($this->sources, $uses);

        if ($runners === []) {
            return [];
        }

        return array_keys($runners + array_filter($this->loaded, $uses));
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
     * The maps a file keeps, by configuration, as read, when it is of this format; none when there is
     * no file, it cannot be read, or holds anything else, no map this version of the command wrote.
     *
     * @return array<mixed>
     */
    private static function configurations(string $path): array
    {
        // A missing or unreadable file fails the read.
        try {
            $read = self::unserialized(Filesystem::read($path));
        } catch (RuntimeException) {
            return [];
        }

        if (! is_array($read) || ($read['format'] ?? null) !== self::FORMAT || ! is_array($read['configurations'] ?? null)) {
            return [];
        }

        return $read['configurations'];
    }

    /**
     * What names the map of a configuration in the file: its real path, relative to the project,
     * whatever path named it (`./phpunit.xml`, a symbolic link), or the path given when nothing is
     * there.
     */
    private static function key(string $configuration, string $projectRoot): string
    {
        return Filesystem::relative(realpath($configuration) ?: $configuration, $projectRoot);
    }

    /**
     * The map of a configuration read, when it is one. Anything else is no map this version of the
     * command wrote, and reads as an empty one.
     */
    private static function validated(mixed $read): self
    {
        if (! is_array($read)) {
            return new self();
        }

        $sources = self::validatedSources($read['sources'] ?? null);
        $loaded = self::validatedSources($read['loaded'] ?? null);
        $ranOutside = self::validatedPaths($read['ranOutside'] ?? null);
        $dependencies = self::validatedSources($read['dependencies'] ?? null);
        $unseen = self::validatedPaths($read['unseen'] ?? null);
        $fingerprint = $read['fingerprint'] ?? null;

        if ($sources === null || $loaded === null || $ranOutside === null || $dependencies === null || $unseen === null || ! is_string($fingerprint)) {
            return new self();
        }

        return new self($sources, $loaded, $ranOutside, $dependencies, $unseen, $fingerprint);
    }

    /**
     * The source files of a map of this format: test files, each with a list of source files, or
     * null when it is anything else, no map this command wrote.
     *
     * @return array<string, list<string>>|null
     */
    private static function validatedSources(mixed $read): ?array
    {
        // A scalar, or an object revived incomplete, has no paths for keys.
        if (! is_array($read)) {
            return null;
        }

        $sources = [];

        foreach ($read as $testFile => $ran) {
            $paths = self::validatedPaths($ran);

            if (! is_string($testFile) || $paths === null) {
                return null;
            }

            $sources[$testFile] = $paths;
        }

        return $sources;
    }

    /**
     * A list of paths read, or null when it is anything else.
     *
     * @return list<string>|null
     */
    private static function validatedPaths(mixed $read): ?array
    {
        // Only a list of paths is the same list once its paths are kept and renumbered.
        $paths = array_values(array_filter((array) $read, is_string(...)));

        return $paths === $read ? $paths : null;
    }

    /**
     * Whether a test hit no probe, of all the files it loaded: it ran no code of the source, and what
     * it depends on, the map cannot see.
     *
     * @param array<int, array{0: string, 1: string}> $pairs pair id => [file id, probe ids packed], those of the test
     */
    private function hitNoProbe(array $pairs): bool
    {
        return array_all($pairs, static fn (array $pair): bool => $pair[1] === '');
    }

    /**
     * The test files of the whole suite each test file of a run depends on, its own left out: the
     * same test files `--affected` knows, by their real paths, those PHP names their classes by.
     *
     * @param array<string, int> $inWholeSuite the test files the whole suite runs, as keys
     *
     * @return array<string, array<int, string>>
     */
    private function testDependencies(Run $run, array $inWholeSuite): array
    {
        $dependencies = [];

        foreach ($run->tests->dependencies as $testFile => $files) {
            $dependencies[$testFile] = array_filter(array_keys($files), static fn (string $file): bool => $file !== $testFile && isset($inWholeSuite[$file]));
        }

        return $dependencies;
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

    /**
     * The test files the whole suite runs, sorted.
     *
     * @param array<string, list<string>> $sources
     * @param array<string, int>          $inWholeSuite the test files the whole suite runs, as keys
     *
     * @return array<string, list<string>>
     */
    private function kept(array $sources, array $inWholeSuite): array
    {
        $kept = array_intersect_key($sources, $inWholeSuite);
        ksort($kept);

        return $kept;
    }

    /** @param Closure(string): string $move what becomes of each path */
    private function mapped(Closure $move): self
    {
        return new self($this->moved($this->sources, $move), $this->moved($this->loaded, $move), array_map($move, $this->ranOutside), $this->moved($this->dependencies, $move), array_map($move, $this->unseen), $this->fingerprint);
    }

    /**
     * @param array<string, list<string>> $sources
     * @param Closure(string): string     $move    what becomes of each path
     *
     * @return array<string, list<string>>
     */
    private function moved(array $sources, Closure $move): array
    {
        $moved = [];

        foreach ($sources as $testFile => $ran) {
            $moved[$move($testFile)] = array_map($move, $ran);
        }

        return $moved;
    }
}
