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
    expect(WorkDirectory::default(['XDG_CACHE_HOME' => '/xdg', 'HOME' => '/home/user']))->toBe('/xdg/sonda');
});

it('falls back to the cache directory under HOME', function (): void {
    expect(WorkDirectory::default(['XDG_CACHE_HOME' => '', 'HOME' => '/home/user']))->toBe('/home/user/.cache/sonda');
});

it('falls back to a temporary directory of the user the process runs as when there is no HOME', function (): void {
    expect(WorkDirectory::default(['HOME' => '']))->toBe(sys_get_temp_dir() . '/sonda-' . userOfThisProcess());
});

it('falls back to the temporary directory of the user the process runs as without any environment', function (): void {
    expect(WorkDirectory::default([]))->toBe(sys_get_temp_dir() . '/sonda-' . userOfThisProcess());
});
