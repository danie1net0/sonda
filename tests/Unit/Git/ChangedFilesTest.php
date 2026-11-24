<?php

declare(strict_types=1);

use Sonda\Git\{ChangedFiles, Git};

it('lists from the top level what the diff names and the untracked files, for a project in a subdirectory of the repository', function (bool $relative): void {
    $repository = TemporaryDirectory::create();
    mkdir($repository . '/project/app', 0777, true);
    mkdir($repository . '/shared');
    gitRepository($repository);
    // A user's diff.relative would name the paths from the subdirectory, and list only its own.
    Git::run($repository, ['config', 'diff.relative', $relative ? 'true' : 'false']);
    file_put_contents($repository . '/.gitignore', "shared/ignored.php\n");
    file_put_contents($repository . '/project/app/Order.php', 'one');
    file_put_contents($repository . '/shared/old.php', 'one');
    file_put_contents($repository . '/shared/Renamed.php', 'same');
    commitAll($repository);
    $base = trim(Git::run($repository, ['rev-parse', 'HEAD']));
    file_put_contents($repository . '/project/app/Order.php', 'two');
    file_put_contents($repository . '/shared/old.php', 'two');
    Git::run($repository, ['mv', 'shared/Renamed.php', 'shared/Moved.php']);
    // Untracked outside the project: git ls-files run in the project would list only what is below it.
    file_put_contents($repository . '/shared/new.php', 'new');
    file_put_contents($repository . '/shared/ignored.php', 'ignored');
    file_put_contents($repository . '/project/app/Fresh.php', 'new');

    $changes = ChangedFiles::since($repository . '/project', 'master');

    expect($changes->root)->toBe($repository)
        ->and($changes->base)->toBe($base)
        ->and($changes->changed)->toBe(['project/app/Order.php', 'shared/Moved.php', 'shared/Renamed.php', 'shared/old.php'])
        ->and($changes->untracked)->toBe(['project/app/Fresh.php', 'shared/new.php']);
})->with(['as git prints it by default' => [false], 'with diff.relative set' => [true]]);

it('names the paths git would quote, with a non-ASCII byte or a space, as they are', function (): void {
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    Git::run($repository, ['config', 'core.quotePath', 'true']);
    file_put_contents($repository . '/relatório.md', 'one');
    commitAll($repository);
    file_put_contents($repository . '/relatório.md', 'two');
    file_put_contents($repository . '/nova ação.txt', 'new');

    $changes = ChangedFiles::since($repository, 'master');

    expect($changes->changed)->toBe(['relatório.md'])
        ->and($changes->untracked)->toBe(['nova ação.txt']);
});

it('lists nothing when nothing changed', function (): void {
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    file_put_contents($repository . '/a.txt', 'a');
    commitAll($repository);

    $changes = ChangedFiles::since($repository, 'master');

    expect($changes->changed)->toBe([])
        ->and($changes->untracked)->toBe([]);
});
