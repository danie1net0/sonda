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

/**
 * The entries at the top of the archive, a directory by its first path.
 *
 * @return list<string>
 */
function archivedTopEntries(): array
{
    $entries = [];

    foreach (archivedPaths() as $path) {
        $entry = explode('/', $path)[0] . (str_contains($path, '/') ? '/' : '');
        $entries[$entry] = $entry;
    }

    return array_values($entries);
}

// What the archive leaves out, not the whole list of what it ships: a file added at the top that no
// path of run-tests looks at (a SECURITY.md, a docs/) would run no test and go out in a release, and
// the next change that runs them would fail here for it.
it('leaves out of the archive at its top what only develops Sonda', function (): void {
    $developmentEntries = ['.editorconfig', '.gitattributes', '.github/', '.gitignore', '.husky/', 'commitlint.config.js', 'package.json', 'phpstan.neon.dist', 'phpunit.xml.dist', 'pint.json', 'rector.php', 'scripts/', 'tests/', 'website/'];

    expect(array_values(array_intersect(archivedTopEntries(), $developmentEntries)))->toBe([]);
});

it('ships at its top what runs Sonda, with its license and readme', function (): void {
    expect(archivedTopEntries())->toContain('autoload.php', 'bin/', 'bootstrap.php', 'composer.json', 'prepend.php', 'report.php', 'src/', 'tools/', 'LICENSE.md', 'README.md');
});

it('ships of tools/ only what sonda compare runs, and not the site of the documentation', function (): void {
    $paths = archivedPaths();
    $tools = array_values(array_filter($paths, static fn (string $path): bool => str_starts_with($path, 'tools/') && $path !== 'tools/'));
    $site = array_values(array_filter($paths, static fn (string $path): bool => str_starts_with($path, 'website/')));

    expect($tools)->toBe(['tools/compare-with-xdebug.sh', 'tools/compare.php'])
        ->and($site)->toBe([])
        ->and($paths)->toContain('src/Instrumenter.php', 'bin/sonda');
});
