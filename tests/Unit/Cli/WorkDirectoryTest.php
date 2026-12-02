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

it('prefers the XDG cache directory', function (): void {
    expect(WorkDirectory::default(['XDG_CACHE_HOME' => '/xdg', 'HOME' => '/home/user'], '/tmp'))->toBe('/xdg/sonda');
});

it('falls back to the cache directory under HOME', function (): void {
    expect(WorkDirectory::default(['XDG_CACHE_HOME' => '', 'HOME' => '/home/user'], '/tmp'))->toBe('/home/user/.cache/sonda');
});

it('falls back to a temporary directory of the user the process runs as when there is no HOME', function (): void {
    $temporary = TemporaryDirectory::create();

    expect(WorkDirectory::default(['HOME' => ''], $temporary))->toBe($temporary . '/sonda-' . userOfThisProcess());
});

it('falls back to the temporary directory of the user the process runs as without any environment', function (): void {
    expect(WorkDirectory::default([], sys_get_temp_dir()))->toBe(sys_get_temp_dir() . '/sonda-' . userOfThisProcess());
});

it('fails, naming the temporary directory, when the process can create nothing in it', function (): void {
    $temporary = TemporaryDirectory::create() . '/write-only';
    mkdir($temporary, 0o200);

    try {
        expect(static fn (): string => WorkDirectory::default([], $temporary))
            ->toThrow(RuntimeException::class, "Nothing can be created in the directory {$temporary}: Permission denied. For the work directory, set XDG_CACHE_HOME or HOME to a directory of your own.");
    } finally {
        chmod($temporary, 0o700);
    }
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root enters anything');
