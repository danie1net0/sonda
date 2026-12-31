<?php

declare(strict_types=1);

namespace Sonda;

use ReflectionClass;
use RuntimeException;
use TypeError;

use function str_starts_with;

/**
 * What one test process collected: the instrumented files it loaded and the probes they hit.
 * With --parallel, each ParaTest worker saves its own run in the same directory.
 */
final readonly class Run
{
    /**
     * @param array<string, array{0: string, 1: string}> $files file id => [source path, cache key]
     * @param array<string, array<int, int>>             $hits  file id => probe id => 1
     * @param TestRecords                                $tests    what each test hit
     * @param list<string>                               $problems what the run could not measure or read, each in a sentence
     * @param bool                                       $aborted    whether PHPUnit stopped the run before its last test (see Hits::abortRun())
     * @param array<string, true>                        $ranOutside the files whose code ran outside any test, by file id (see Hits::ranOutsideTests())
     */
    public function __construct(
        public string $cacheDirectory,
        public array $files,
        public array $hits,
        public TestRecords $tests = new TestRecords(),
        public array $problems = [],
        public bool $aborted = false,
        public array $ranOutside = [],
    ) {
    }

    /** The run saved in a file. */
    public static function load(string $path): self
    {
        $serialized = Filesystem::read($path);

        try {
            $run = unserialize($serialized, ['allowed_classes' => [self::class, TestRecords::class]]);
        } catch (TypeError $typeError) {
            // Saved by a version of sonda that kept the test records in another shape.
            throw new RuntimeException("The file {$path} holds a run of another version of sonda; run the tests again.", previous: $typeError);
        }

        if (! $run instanceof self) {
            throw new RuntimeException("The file {$path} does not hold a sonda run.");
        }

        // Saved by sonda 1.0 to 1.10, which kept no test records: what the file lacks stays uninitialized.
        if (count(get_object_vars($run)) !== count(new ReflectionClass(self::class)->getProperties())) {
            throw new RuntimeException("The file {$path} holds a run of another version of sonda; run the tests again.");
        }

        return $run;
    }

    /**
     * All the runs saved in a directory, merged into one. Each run is folded in as it is read, so
     * only the merge and one run are in memory at a time, not every worker's run at once.
     */
    public static function loadDirectory(string $directory): self
    {
        $files = self::runFilesIn($directory);

        if ($files === []) {
            throw new RuntimeException("The directory {$directory} has no sonda runs.");
        }

        $merged = self::load(array_shift($files));

        foreach ($files as $file) {
            $merged = self::merge([$merged, self::load($file)]);
        }

        return $merged;
    }

    /** @param non-empty-list<self> $runs every run of one test suite, sharing the cache */
    public static function merge(array $runs): self
    {
        $files = [];
        $hits = [];
        $tests = [];
        $problems = [];
        $aborted = false;
        $ranOutside = [];

        foreach ($runs as $run) {
            $files += $run->files;
            $aborted = $aborted || $run->aborted;
            $ranOutside += $run->ranOutside;
            $tests[] = $run->tests;
            $problems = [...$problems, ...$run->problems];

            foreach ($run->hits as $fileId => $fileHits) {
                $hits[$fileId] = ($hits[$fileId] ?? []) + $fileHits;
            }
        }

        $merged = TestRecords::merge($tests);

        // What a test hit counts where every run that recorded it counts it: once one leaves it out
        // (the parent of an isolated test whose child PHPUnit discarded), only the tests that count make the total.
        if ($merged->leftOutByMerge) {
            $hits = $merged->countedHits();
        }

        return new self($runs[0]->cacheDirectory, $files, $hits, $merged, array_values(array_unique($problems)), $aborted, $ranOutside);
    }

    /** Saves whole or not at all: the command reads every run after the suite, and a cut one would not load. */
    public function save(string $path): void
    {
        Filesystem::writeAtomically($path, serialize($this));
    }

    /** Saves under a name of its own, so the processes of a parallel run do not overwrite each other. */
    public function saveIn(string $directory): string
    {
        Filesystem::privateDirectory($directory);

        $path = $directory . '/run-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.ser';
        $this->save($path);

        return $path;
    }

    /** @return array<int, Probe> */
    public function probesOf(string $cacheKey): array
    {
        return $this->cache()->probes($cacheKey);
    }

    /**
     * The line map of a view, or null for a file instrumented as it is.
     *
     * @return array<int, int>|null compiled line => template line
     */
    public function lineMapOf(string $cacheKey): ?array
    {
        return $this->cache()->lineMap($cacheKey);
    }

    /** The plain compiled code of a view, the file the report analyses. */
    public function analysisPathOf(string $cacheKey): string
    {
        return $this->cache()->analysisPath($cacheKey);
    }

    /**
     * The run files of a directory, by the number of the process that saved each: the processes of
     * a run start in that order (but for the rare wrap of the numbers), a parent before the children
     * of its isolated tests, so the tests come merged in the order they ran, as PHPUnit's own
     * coverage lists them. By name, the child of process 13 would come before its parent, process 9.
     * Listed and picked by name, not with glob(), which would read a directory such as `runs [ci]`
     * as a pattern and find no runs in it.
     *
     * @return list<string>
     */
    private static function runFilesIn(string $directory): array
    {
        // Listing a missing directory would warn: the check leaves it with no runs.
        $names = is_dir($directory) ? scandir($directory) : false;
        $files = [];

        foreach ($names ?: [] as $name) {
            if (str_starts_with($name, 'run-') && str_ends_with($name, '.ser')) {
                $files[] = $directory . '/' . $name;
            }
        }

        // The number of the process starts every name (run-<process>-<random>.ser).
        sort($files, SORT_NATURAL);

        return $files;
    }

    private function cache(): InstrumentationCache
    {
        return new InstrumentationCache($this->cacheDirectory);
    }
}
