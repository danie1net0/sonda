<?php

declare(strict_types=1);

use Sonda\Cli\WorkDirectory;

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

it('prefers the XDG cache directory, as it is, with one slash before its name', function (string $cacheHome): void {
    expect(WorkDirectory::default(['XDG_CACHE_HOME' => $cacheHome, 'HOME' => '/home/user'], '/tmp'))->toBe('/xdg/sonda');
})->with(['/xdg', '/xdg/']);

it('falls back to the cache directory under HOME, made when it is missing', function (string $slash): void {
    $home = TemporaryDirectory::create();

    expect(WorkDirectory::default(['XDG_CACHE_HOME' => '', 'HOME' => $home . $slash], '/tmp'))->toBe($home . '/.cache/sonda')
        ->and(is_dir($home . '/.cache/sonda'))->toBeTrue()
        ->and(WorkDirectory::default(['HOME' => $home], '/tmp'))->toBe($home . '/.cache/sonda');
})->with(['without a trailing slash' => '', 'with a trailing slash' => '/']);

it('falls back to a temporary directory of the user the process runs as when the cache under HOME cannot be made', function (): void {
    $temporary = TemporaryDirectory::create();
    $home = $temporary . '/a-file';
    file_put_contents($home, 'x');

    expect(WorkDirectory::default(['HOME' => $home], $temporary))->toBe($temporary . '/sonda-' . userOfThisProcess())
        ->and(scandir($temporary))->toBe(['.', '..', 'a-file']);
});

it('falls back to a temporary directory of the user the process runs as when there is no HOME', function (): void {
    $temporary = TemporaryDirectory::create();

    expect(WorkDirectory::default(['HOME' => ''], $temporary))->toBe($temporary . '/sonda-' . userOfThisProcess());
});

it('falls back to the temporary directory of the user the process runs as without any environment', function (): void {
    expect(WorkDirectory::default([], sys_get_temp_dir()))->toBe(sys_get_temp_dir() . '/sonda-' . userOfThisProcess())
        ->and(WorkDirectory::default([], sys_get_temp_dir() . '/'))->toBe(sys_get_temp_dir() . '/sonda-' . userOfThisProcess());
});

it('takes the temporary directory PHP gives as nothing for TMPDIR=/ as the root', function (): void {
    expect(WorkDirectory::default([], ''))->toBe('/sonda-0')
        ->and(glob('/' . str_repeat('[0-9a-f]', 16)))->toBe([]);
})->skip(! function_exists('posix_geteuid') || posix_geteuid() !== 0, 'only root creates in /');

it('names the root, not nothing, when the process can create nothing in it for TMPDIR=/', function (): void {
    expect(static fn (): string => WorkDirectory::default([], ''))
        ->toThrow(RuntimeException::class, 'Nothing can be created in the directory /: ');
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root creates in /');

it('fails, naming the temporary directory and why, when the process can create nothing in it', function (string $slash): void {
    $temporary = TemporaryDirectory::create() . '/write-only';
    mkdir($temporary, 0o200);

    try {
        WorkDirectory::default([], $temporary . $slash);
        $failure = null;
    } catch (RuntimeException $runtimeException) {
        $failure = $runtimeException;
    } finally {
        chmod($temporary, 0o700);
    }

    expect($failure?->getMessage())->toBe("Nothing can be created in the directory {$temporary}: Permission denied. For the work directory, set XDG_CACHE_HOME or HOME to a directory of your own.")
        ->and($failure?->getPrevious()?->getMessage())->toBe("Nothing can be created in the directory {$temporary}: Permission denied.");
})->with(['without a trailing slash' => '', 'with a trailing slash' => '/'])->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root enters anything');
