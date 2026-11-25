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

it('removes without a warning a lock another sweep deleted first', function (): void {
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
})->skip(getmyuid() === 0, 'root writes anywhere');
