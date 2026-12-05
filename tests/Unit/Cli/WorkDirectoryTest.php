<?php

declare(strict_types=1);

use Sonda\Cli\WorkDirectory;
use Sonda\Filesystem;

/**
 * The user this process runs as, as the owner of a file it creates: getmyuid() gives the owner of
 * the script instead, which differs when root runs a sonda owned by another user.
 */
function userOfThisProcess(): int
{
    $probe = (string) tempnam(sys_get_temp_dir(), 'user');
    $owner = (int) fileowner($probe);
    unlink($probe);

    return $owner;
}

/**
 * The work directory, which it finds without a word: only a cache under HOME that is there and
 * passed over is worth one.
 *
 * @param array<string, string> $environment
 */
function quietWorkDirectory(array $environment, string $temporaryDirectory): string
{
    $output = memoryStream();
    $directory = WorkDirectory::default($environment, $temporaryDirectory, $output);

    expect(streamContents($output))->toBe('');

    return $directory;
}

it('prefers the XDG cache directory, as it is, with one slash before its name', function (string $cacheHome): void {
    expect(quietWorkDirectory(['XDG_CACHE_HOME' => $cacheHome, 'HOME' => '/home/user'], '/tmp'))->toBe('/xdg/sonda');
})->with(['/xdg', '/xdg/']);

it('falls back to the cache directory under HOME, made when it is missing', function (string $slash): void {
    $home = TemporaryDirectory::create();

    expect(quietWorkDirectory(['XDG_CACHE_HOME' => '', 'HOME' => $home . $slash], '/tmp'))->toBe($home . '/.cache/sonda')
        ->and(is_dir($home . '/.cache/sonda'))->toBeTrue()
        ->and(quietWorkDirectory(['HOME' => $home], '/tmp'))->toBe($home . '/.cache/sonda');
})->with(['without a trailing slash' => '', 'with a trailing slash' => '/']);

it('falls back to a temporary directory of the user the process runs as when the cache under HOME cannot be made', function (): void {
    $temporary = TemporaryDirectory::create();
    $home = $temporary . '/a-file';
    file_put_contents($home, 'x');

    expect(quietWorkDirectory(['HOME' => $home], $temporary))->toBe($temporary . '/sonda-' . userOfThisProcess())
        ->and(scandir($temporary))->toBe(['.', '..', 'a-file']);
});

it('falls back to a temporary directory of the user the process runs as when there is no HOME', function (): void {
    $temporary = TemporaryDirectory::create();

    expect(quietWorkDirectory(['HOME' => ''], $temporary))->toBe($temporary . '/sonda-' . userOfThisProcess());
});

it('falls back to the temporary directory of the user the process runs as without any environment', function (): void {
    expect(quietWorkDirectory([], sys_get_temp_dir()))->toBe(sys_get_temp_dir() . '/sonda-' . userOfThisProcess())
        ->and(quietWorkDirectory([], sys_get_temp_dir() . '/'))->toBe(sys_get_temp_dir() . '/sonda-' . userOfThisProcess());
});

it('takes the temporary directory PHP gives as nothing for TMPDIR=/ as the root', function (): void {
    expect(quietWorkDirectory([], ''))->toBe('/sonda-0')
        ->and(glob('/' . str_repeat('[0-9a-f]', 16)))->toBe([]);
})->skip(! function_exists('posix_geteuid') || posix_geteuid() !== 0, 'only root creates in /');

it('names the root, not nothing, when the process can create nothing in it for TMPDIR=/', function (): void {
    expect(static fn (): string => WorkDirectory::default([], '', memoryStream()))
        ->toThrow(RuntimeException::class, 'Nothing can be created in the directory /, which belongs to uid 0: ');
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root creates in /');

it('fails, naming the temporary directory and why, when the process can create nothing in it', function (string $slash): void {
    $temporary = TemporaryDirectory::create() . '/write-only';
    mkdir($temporary, 0o200);

    try {
        WorkDirectory::default([], $temporary . $slash, memoryStream());
        $failure = null;
    } catch (RuntimeException $runtimeException) {
        $failure = $runtimeException;
    } finally {
        chmod($temporary, 0o700);
    }

    $user = userOfThisProcess();

    expect($failure?->getMessage())->toBe("Nothing can be created in the directory {$temporary}, which belongs to uid {$user}: Permission denied. For the work directory, set XDG_CACHE_HOME or HOME to a directory of your own.")
        ->and($failure?->getPrevious()?->getMessage())->toBe("Nothing can be created in the directory {$temporary}, which belongs to uid {$user}: Permission denied.");
})->with(['without a trailing slash' => '', 'with a trailing slash' => '/'])->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root enters anything');

it('makes nothing under a HOME that is not there, not even HOME itself', function (): void {
    $temporary = TemporaryDirectory::create();
    $home = $temporary . '/missing/home';

    expect(quietWorkDirectory(['HOME' => $home], $temporary))->toBe($temporary . '/sonda-' . userOfThisProcess())
        ->and(scandir($temporary))->toBe(['.', '..']);
});

it('makes nothing under a HOME of another user it can write in, taking its own temporary directory', function (): void {
    $temporary = TemporaryDirectory::create();

    try {
        expect(quietWorkDirectory(['HOME' => '/tmp'], $temporary))->toBe($temporary . '/sonda-' . userOfThisProcess())
            ->and(file_exists('/tmp/.cache'))->toBeFalse();
    } finally {
        Filesystem::removeDirectory('/tmp/.cache');
    }
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root owns /tmp')
    ->skip(file_exists('/tmp/.cache'), 'another program keeps its cache in /tmp')
    ->skip(! is_writable('/tmp'), 'the process cannot write in /tmp');

it('makes nothing, not even a probe, as root, under the HOME of another user, whose directories keep their times', function (bool $withCacheDirectory): void {
    $temporary = TemporaryDirectory::create();
    $home = TemporaryDirectory::create();
    chown($home, 1234);

    if ($withCacheDirectory) {
        mkdir($home . '/.cache', 0o755);
        chown($home . '/.cache', 1234);
        touch($home . '/.cache', 1_000_000_000);
    }

    // A file made and removed in a directory leaves its time changed.
    touch($home, 1_000_000_000);

    expect(quietWorkDirectory(['HOME' => $home], $temporary))->toBe($temporary . '/sonda-0');

    clearstatcache();

    expect(file_exists($home . '/.cache/sonda'))->toBeFalse()
        ->and(file_exists($home . '/.cache'))->toBe($withCacheDirectory)
        ->and(filemtime($home))->toBe(1_000_000_000)
        ->and($withCacheDirectory ? filemtime($home . '/.cache') : 1_000_000_000)->toBe(1_000_000_000);
})->with(['without .cache' => false, 'with .cache' => true])
    ->skip(! function_exists('posix_geteuid') || posix_geteuid() !== 0, 'only root gives a directory away');

it('passes over, as root, the cache under HOME of another user, without a probe in it, saying so', function (): void {
    $temporary = TemporaryDirectory::create();
    $home = TemporaryDirectory::create();
    mkdir($home . '/.cache/sonda', 0o700, true);
    chown($home . '/.cache/sonda', 1234);
    touch($home . '/.cache/sonda', 1_000_000_000);
    $output = memoryStream();

    expect(WorkDirectory::default(['HOME' => $home], $temporary, $output))->toBe($temporary . '/sonda-0')
        ->and(streamContents($output))->toBe("Warning: The directory {$home}/.cache/sonda belongs to uid 1234, and sonda runs as uid 0: use a directory of your own, or chown it to uid 0 if it is meant to be that user's. Sonda works in {$temporary}/sonda-0 instead.\n");

    clearstatcache();

    expect(fileowner($home . '/.cache/sonda'))->toBe(1234)
        ->and(filemtime($home . '/.cache/sonda'))->toBe(1_000_000_000);
})->skip(! function_exists('posix_geteuid') || posix_geteuid() !== 0, 'only root gives a directory away');

it('fails, as root, naming the cache under HOME of another user, when the temporary directory fails too', function (): void {
    $home = TemporaryDirectory::create();
    mkdir($home . '/.cache/sonda', 0o700, true);
    chown($home . '/.cache/sonda', 1234);
    $temporary = TemporaryDirectory::create() . '/missing';

    expect(static fn (): string => WorkDirectory::default(['HOME' => $home], $temporary, memoryStream()))
        ->toThrow(RuntimeException::class, "Nothing can be created in the directory {$temporary}: No such file or directory. Nor can the cache under HOME be used: The directory {$home}/.cache/sonda belongs to uid 1234, and sonda runs as uid 0: use a directory of your own, or chown it to uid 0 if it is meant to be that user's.");
})->skip(! function_exists('posix_geteuid') || posix_geteuid() !== 0, 'only root gives a directory away');

it('passes over a cache under HOME it cannot write in, rather than failing, saying why', function (): void {
    $temporary = TemporaryDirectory::create();
    $home = TemporaryDirectory::create();
    mkdir($home . '/.cache/sonda', 0o700, true);
    chmod($home . '/.cache/sonda', 0o500);
    $output = memoryStream();
    $user = userOfThisProcess();

    try {
        expect(WorkDirectory::default(['HOME' => $home], $temporary, $output))->toBe("{$temporary}/sonda-{$user}")
            ->and(scandir($home . '/.cache/sonda'))->toBe(['.', '..'])
            ->and(streamContents($output))->toBe("Warning: Nothing can be created in the directory {$home}/.cache/sonda, which belongs to uid {$user}: Permission denied. Sonda works in {$temporary}/sonda-{$user} instead.\n");
    } finally {
        chmod($home . '/.cache/sonda', 0o700);
    }
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root writes anywhere');

it('passes over a cache under HOME open to other users, rather than failing, saying why and where it works instead', function (): void {
    $temporary = TemporaryDirectory::create();
    $home = TemporaryDirectory::create();
    mkdir($home . '/.cache/sonda', 0o700, true);
    chmod($home . '/.cache/sonda', 0o755);
    $output = memoryStream();
    $user = userOfThisProcess();

    expect(WorkDirectory::default(['HOME' => $home], $temporary, $output))->toBe("{$temporary}/sonda-{$user}")
        ->and(fileperms($home . '/.cache/sonda') & 0o777)->toBe(0o755)
        ->and(streamContents($output))->toBe("Warning: The directory {$home}/.cache/sonda is open to other users: chmod 700 on it fixes that. Sonda works in {$temporary}/sonda-{$user} instead.\n");
});

it('fails, naming the cache under HOME it passed over and why, not HOME, when the temporary directory fails too', function (): void {
    $home = TemporaryDirectory::create();
    mkdir($home . '/.cache/sonda', 0o700, true);
    chmod($home . '/.cache/sonda', 0o755);
    $temporary = TemporaryDirectory::create() . '/write-only';
    mkdir($temporary, 0o200);
    $output = memoryStream();

    try {
        WorkDirectory::default(['HOME' => $home], $temporary, $output);
        $failure = null;
    } catch (RuntimeException $runtimeException) {
        $failure = $runtimeException;
    } finally {
        chmod($temporary, 0o700);
    }

    $user = userOfThisProcess();

    expect($failure?->getMessage())->toBe("Nothing can be created in the directory {$temporary}, which belongs to uid {$user}: Permission denied. Nor can the cache under HOME be used: The directory {$home}/.cache/sonda is open to other users: chmod 700 on it fixes that.")
        ->and($failure?->getPrevious()?->getMessage())->toBe("Nothing can be created in the directory {$temporary}, which belongs to uid {$user}: Permission denied.")
        ->and(streamContents($output))->toBe('');
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root enters anything');

it('fails advising to set HOME when the cache under HOME it could not make was not there', function (): void {
    $temporary = TemporaryDirectory::create();
    $home = $temporary . '/home';
    mkdir($home);
    file_put_contents($home . '/.cache', 'x');
    $write = $temporary . '/write-only';
    mkdir($write, 0o200);

    try {
        expect(static fn (): string => WorkDirectory::default(['HOME' => $home], $write, memoryStream()))
            ->toThrow(RuntimeException::class, "Nothing can be created in the directory {$write}, which belongs to uid " . userOfThisProcess() . ': Permission denied. For the work directory, set XDG_CACHE_HOME or HOME to a directory of your own.');
    } finally {
        chmod($write, 0o700);
    }
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root enters anything');

it('takes the cache under HOME made under a .cache directory of its own', function (): void {
    $home = TemporaryDirectory::create();
    mkdir($home . '/.cache', 0o755);

    expect(quietWorkDirectory(['HOME' => $home], '/tmp'))->toBe($home . '/.cache/sonda')
        ->and(fileperms($home . '/.cache/sonda') & 0o777)->toBe(0o700);
});
