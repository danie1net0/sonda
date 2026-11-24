<?php

declare(strict_types=1);

use Sonda\Git\{ChangedPaths, Git};

it('lists every path changed since the merge base: committed, modified, deleted, renamed and new, of any kind', function (): void {
    $repository = TemporaryDirectory::create();
    $git = static fn (string ...$arguments): string => Git::run($repository, [...$arguments]);
    gitRepository($repository);
    mkdir($repository . '/app');
    file_put_contents($repository . '/.gitignore', "ignored.txt\n");

    foreach (['app/Committed.php', 'app/Modified.php', 'app/Deleted.php', 'app/Renamed.php', 'app/Untouched.php', 'config.yml'] as $file) {
        file_put_contents($repository . '/' . $file, "content of {$file}\n");
    }

    commitAll($repository);
    $git('checkout', '-q', '-b', 'feature');
    file_put_contents($repository . '/app/Committed.php', 'changed');
    $git('commit', '-q', '-am', 'feature');
    file_put_contents($repository . '/app/Modified.php', 'changed');
    file_put_contents($repository . '/config.yml', 'changed');
    file_put_contents($repository . '/notes.md', 'new');
    file_put_contents($repository . '/app/Brand.php', 'new');
    file_put_contents($repository . '/ignored.txt', 'ignored');
    unlink($repository . '/app/Deleted.php');
    $git('mv', 'app/Renamed.php', 'app/Moved.php');
    $real = (string) realpath($repository);

    expect(ChangedPaths::since($repository, 'master'))->toBe([
        $real . '/app/Brand.php',
        $real . '/app/Committed.php',
        $real . '/app/Deleted.php',
        $real . '/app/Modified.php',
        $real . '/app/Moved.php',
        $real . '/app/Renamed.php',
        $real . '/config.yml',
        $real . '/notes.md',
    ]);
});

it('lists nothing when nothing changed', function (): void {
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    file_put_contents($repository . '/a.txt', 'a');
    commitAll($repository);

    expect(ChangedPaths::since($repository, 'master'))->toBe([]);
});

it('names the paths from the top level of the repository for a project in a subdirectory of it', function (): void {
    $repository = TemporaryDirectory::create();
    mkdir($repository . '/project/app', 0777, true);
    gitRepository($repository);
    file_put_contents($repository . '/project/app/Order.php', 'one');
    commitAll($repository);
    file_put_contents($repository . '/project/app/Order.php', 'two');
    file_put_contents($repository . '/project/app/Fresh.php', 'new');

    expect(ChangedPaths::since($repository . '/project', 'master'))->toBe([
        $repository . '/project/app/Fresh.php',
        $repository . '/project/app/Order.php',
    ]);
});
