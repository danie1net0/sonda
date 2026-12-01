<?php

declare(strict_types=1);

use Sonda\Cli\RunsDirectory;

/**
 * The entries of a directory, by name.
 *
 * @return list<string>
 */
function entriesOf(string $directory): array
{
    return array_values(array_diff(scandir($directory) ?: [], ['.', '..']));
}

/** Holds the lock of a run in another process, as a live Sonda would, until the test lets it go. */
final class LiveRun
{
    /** @var resource */
    private readonly mixed $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    public function __construct(string $path)
    {
        $holder = '$lock = fopen($argv[1] . ".lock", "c"); flock($lock, LOCK_EX); echo "held\n"; fgets(STDIN);';
        $this->process = proc_open([PHP_BINARY, '-r', $holder, $path], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $this->pipes);
        // Blocks until the lock is held.
        fgets($this->pipes[1]);
    }

    public function end(): void
    {
        fclose($this->pipes[0]);
        fclose($this->pipes[1]);
        proc_close($this->process);
    }
}

/**
 * A `swept://` stream wrapper over the files of the system, where a sweep of another run gets in
 * at the worst time: as this process locks the lock of the run given, or the first lock it creates
 * for a run of its own, the sweep deletes it, and puts another in its place if it is told to.
 */
final class SweptLockWrapper
{
    /** The lock a sweep takes from under the lock() of this process: a run's name, or null for the first one created. */
    public static ?string $target = null;

    /** Whether, once the sweep deleted the lock, another takes its place, as the next sweep makes it. */
    public static bool $replaced = false;

    /** @var list<string> the locks the sweep deleted */
    public static array $deleted = [];

    /** @var resource|null */
    public mixed $context = null;

    /** @var resource */
    private mixed $handle;

    /** @var resource */
    private mixed $directory;

    private string $path = '';

    private string $mode = '';

    public static function install(?string $target, bool $replaced = false): void
    {
        self::$target = $target;
        self::$replaced = $replaced;
        self::$deleted = [];
        stream_wrapper_register('swept', self::class);
    }

    public static function remove(): void
    {
        stream_wrapper_unregister('swept');
    }

    public function stream_open(string $path, string $mode): bool
    {
        $this->path = $this->real($path);
        $this->mode = $mode;
        $handle = fopen($this->path, $mode);

        if ($handle === false) {
            return false;
        }

        $this->handle = $handle;

        return true;
    }

    public function stream_lock(int $operation): bool
    {
        if ($this->isTarget()) {
            self::$deleted[] = $this->path;
            unlink($this->path);
            $this->replaceIfTold();
        }

        return flock($this->handle, $operation);
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    public function stream_close(): void
    {
        fclose($this->handle);
    }

    public function stream_set_option(): bool
    {
        return false;
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path): array|false
    {
        $real = $this->real($path);

        return file_exists($real) ? stat($real) : false;
    }

    public function unlink(string $path): bool
    {
        return unlink($this->real($path));
    }

    public function rmdir(string $path): bool
    {
        return rmdir($this->real($path));
    }

    public function dir_opendir(string $path): bool
    {
        $directory = opendir($this->real($path));

        if ($directory === false) {
            return false;
        }

        $this->directory = $directory;

        return true;
    }

    public function dir_readdir(): string|false
    {
        return readdir($this->directory);
    }

    public function dir_rewinddir(): bool
    {
        rewinddir($this->directory);

        return true;
    }

    public function dir_closedir(): bool
    {
        closedir($this->directory);

        return true;
    }

    private function real(string $path): string
    {
        return substr($path, strlen('swept://'));
    }

    /** The lock the sweep takes: the one of the run named, or the first this process creates. */
    private function isTarget(): bool
    {
        if (self::$deleted !== []) {
            return false;
        }

        if (self::$target === null) {
            return str_starts_with($this->mode, 'x');
        }

        return basename($this->path) === self::$target . '.lock';
    }

    private function replaceIfTold(): void
    {
        if (self::$replaced) {
            touch($this->path);
        }
    }
}

it('claims another directory when a sweep deleted the lock it made before it held it, which keeps nobody away', function (): void {
    $work = TemporaryDirectory::create();
    SweptLockWrapper::install(null);
    error_clear_last();

    try {
        $runs = RunsDirectory::claim('swept://' . $work);
        $error = error_get_last();
        $whileClaimed = entriesOf($work);
        // Another handle of the lock on disk, which gets no lock while the run holds it.
        $probe = fopen($work . '/' . basename($runs->path) . '.lock', 'r') ?: throw new RuntimeException('The lock is not on disk.');
        $free = flock($probe, LOCK_EX | LOCK_NB);
        $runs->remove();
    } finally {
        SweptLockWrapper::remove();
    }

    expect(SweptLockWrapper::$deleted)->toHaveCount(1)
        ->and(basename(SweptLockWrapper::$deleted[0]))->not->toBe(basename($runs->path) . '.lock')
        ->and($whileClaimed)->toBe([basename($runs->path) . '.lock'])
        ->and($free)->toBeFalse()
        ->and($error)->toBeNull()
        ->and(entriesOf($work))->toBe([]);
});

it('leaves to the sweep that made it a lock put in place of the one it waited for', function (): void {
    $work = TemporaryDirectory::create();
    touch($work . '/runs-0000000a.lock');
    SweptLockWrapper::install('runs-0000000a', replaced: true);

    try {
        $runs = RunsDirectory::claim('swept://' . $work);
        $left = entriesOf($work);
        $runs->remove();
    } finally {
        SweptLockWrapper::remove();
    }

    expect(SweptLockWrapper::$deleted)->toBe([$work . '/runs-0000000a.lock'])
        ->and($left)->toEqualCanonicalizing(['runs-0000000a.lock', basename($runs->path) . '.lock']);
});

it("sweeps past what it cannot open, someone else's to remove", function (): void {
    $work = TemporaryDirectory::create();
    touch($work . '/runs-0000000a.lock');
    chmod($work . '/runs-0000000a.lock', 0o000);

    try {
        $runs = RunsDirectory::claim($work);
        $left = entriesOf($work);
        $runs->remove();
    } finally {
        chmod($work . '/runs-0000000a.lock', 0o600);
    }

    expect($left)->toEqualCanonicalizing(['runs-0000000a.lock', basename($runs->path) . '.lock']);
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root opens anything');

it('claims a directory of its own in the work directory, held by its lock until it is removed', function (): void {
    $work = TemporaryDirectory::create();

    $runs = RunsDirectory::claim($work);
    $name = basename($runs->path);
    mkdir($runs->path);
    touch($runs->path . '/run-1.ser');
    $swept = RunsDirectory::claim($work);
    $whileClaimed = entriesOf($work);
    $runs->remove();
    $swept->remove();

    expect(dirname($runs->path))->toBe($work)
        ->and($name)->toMatch('/^runs-[0-9a-f]{8}$/')
        ->and($whileClaimed)->toContain($name, $name . '.lock', basename($swept->path) . '.lock')
        ->and(entriesOf($work))->toBe([]);
});

it('sweeps what runs that ended without removing their directory left, and what else is there stays', function (): void {
    $work = TemporaryDirectory::create();
    mkdir($work . '/runs-0000000a');
    touch($work . '/runs-0000000a/run-1.ser');
    touch($work . '/runs-0000000a.lock');
    mkdir($work . '/runs-0000000b');
    touch($work . '/runs-0000000c.lock');
    mkdir($work . '/cache');
    touch($work . '/tests.map');

    $runs = RunsDirectory::claim($work);
    $left = entriesOf($work);
    $runs->remove();

    expect($left)->toEqualCanonicalizing(['cache', 'tests.map', basename($runs->path) . '.lock']);
});

it('leaves the directory of a run whose lock a live Sonda holds', function (): void {
    $work = TemporaryDirectory::create();
    mkdir($work . '/runs-0000000a');
    $live = new LiveRun($work . '/runs-0000000a');

    try {
        $runs = RunsDirectory::claim($work);
        $left = entriesOf($work);
        $runs->remove();
    } finally {
        $live->end();
    }

    expect($left)->toContain('runs-0000000a', 'runs-0000000a.lock');
});

it('lets go of its lock as it removes the directory', function (): void {
    $runs = RunsDirectory::claim(TemporaryDirectory::create());

    $runs->remove();

    expect(is_resource(new ReflectionProperty(RunsDirectory::class, 'lock')->getValue($runs)))->toBeFalse();
});

it('removes without a warning a lock that is gone already', function (): void {
    $runs = RunsDirectory::claim(TemporaryDirectory::create());
    unlink($runs->path . '.lock');
    error_clear_last();

    $runs->remove();

    expect(error_get_last())->toBeNull();
});

it('says so when it cannot open the lock of a run', function (): void {
    $work = TemporaryDirectory::create();
    chmod($work, 0o500);

    try {
        expect(fn (): RunsDirectory => RunsDirectory::claim($work))->toThrow(RuntimeException::class, 'Could not open the lock of ' . $work . '/runs-');
    } finally {
        chmod($work, 0o700);
    }
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root writes anywhere');

it('names in its lock the file the run generates in the project, which the run removes itself', function (): void {
    $work = TemporaryDirectory::create();
    $project = TemporaryDirectory::create();
    touch($project . '/.sonda-0123abcd.phpunit.xml');

    $runs = RunsDirectory::claim($work);
    $runs->generates($project . '/.sonda-0123abcd.phpunit.xml');

    $named = file_get_contents($runs->path . '.lock');
    $runs->remove();

    expect($named)->toBe($project . '/.sonda-0123abcd.phpunit.xml')
        ->and(entriesOf($project))->toBe(['.sonda-0123abcd.phpunit.xml'])
        ->and(entriesOf($work))->toBe([]);
});

it('sweeps the file that a run a signal ended left in the project, named in its lock, without a warning for one gone already', function (): void {
    $work = TemporaryDirectory::create();
    $project = TemporaryDirectory::create();
    touch($project . '/phpunit.xml');
    touch($project . '/.sonda-0123abcd.phpunit.xml');
    mkdir($work . '/runs-0000000a');
    file_put_contents($work . '/runs-0000000a.lock', $project . '/.sonda-0123abcd.phpunit.xml');
    file_put_contents($work . '/runs-0000000b.lock', $project . '/.sonda-89abcdef.phpunit.xml');
    touch($work . '/runs-0000000c.lock');
    error_clear_last();

    $runs = RunsDirectory::claim($work);
    $error = error_get_last();
    $left = entriesOf($project);
    $runs->remove();

    expect($left)->toBe(['phpunit.xml'])
        ->and($error)->toBeNull()
        ->and(entriesOf($work))->toBe([]);
});

it('leaves the file of a run whose lock a live Sonda holds', function (): void {
    $work = TemporaryDirectory::create();
    $project = TemporaryDirectory::create();
    touch($project . '/.sonda-0123abcd.phpunit.xml');
    file_put_contents($work . '/runs-0000000a.lock', $project . '/.sonda-0123abcd.phpunit.xml');
    $live = new LiveRun($work . '/runs-0000000a');

    try {
        $runs = RunsDirectory::claim($work);
        $runs->remove();
    } finally {
        $live->end();
    }

    expect(entriesOf($project))->toBe(['.sonda-0123abcd.phpunit.xml']);
});
