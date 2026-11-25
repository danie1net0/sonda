<?php

declare(strict_types=1);

use Sonda\Git\Git;

/**
 * The paths of the archive that Composer and GitHub build from a tag, here from HEAD with the
 * export-ignore of the work tree.
 *
 * @return list<string>
 */
function archivedPaths(): array
{
    $root = dirname(__DIR__, 2);
    $archive = TemporaryDirectory::create() . '/package.tar';
    Git::run($root, ['archive', '--worktree-attributes', '--format=tar', '-o', $archive, 'HEAD']);

    [$status, $listing] = commandStatusAndOutput(['tar', '-tf', $archive]);

    expect($status)->toBe(0, $listing);

    return array_values(array_filter(explode("\n", $listing), static fn (string $path): bool => $path !== ''));
}

it('ships of tools/ only what sonda compare runs, and not the site of the documentation', function (): void {
    $paths = archivedPaths();
    $tools = array_values(array_filter($paths, static fn (string $path): bool => str_starts_with($path, 'tools/') && $path !== 'tools/'));
    $site = array_values(array_filter($paths, static fn (string $path): bool => str_starts_with($path, 'website/')));

    expect($tools)->toBe(['tools/compare-with-xdebug.sh', 'tools/compare.php'])
        ->and($site)->toBe([])
        ->and($paths)->toContain('src/Instrumenter.php', 'bin/sonda');
});
