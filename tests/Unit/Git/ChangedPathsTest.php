<?php

declare(strict_types=1);

use Sonda\Git\{ChangedPaths, Git};
use Sonda\Report\SourceFiles;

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

it('names the paths git would quote, with a non-ASCII byte or a space, as they are', function (): void {
    $repository = TemporaryDirectory::create();
    $git = static fn (string ...$arguments): string => Git::run($repository, [...$arguments]);
    gitRepository($repository);
    $git('config', 'core.quotePath', 'true');
    file_put_contents($repository . '/relatório.md', 'one');
    commitAll($repository);
    file_put_contents($repository . '/relatório.md', 'two');
    file_put_contents($repository . '/nova nota.txt', 'new');
    file_put_contents($repository . '/Ação.php', 'new');

    expect(ChangedPaths::since($repository, 'master'))->toBe([
        $repository . '/Ação.php',
        $repository . '/nova nota.txt',
        $repository . '/relatório.md',
    ]);
});

it('spells a changed path that exists as its directory lists it, as the report finds the source files, whatever git lists', function (): void {
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    // Decomposed (NFD), as a directory of macOS may keep them: git lists them precomposed there.
    $tracked = "relato\u{0301}rios/Ac\u{0327}a\u{0303}o.php";
    $untracked = "relato\u{0301}rios/Nova\u{0303}.php";
    mkdir($repository . "/relato\u{0301}rios");
    file_put_contents($repository . '/' . $tracked, "<?php\n// one\n");
    commitAll($repository);
    file_put_contents($repository . '/' . $tracked, "<?php\n// two\n");
    file_put_contents($repository . '/' . $untracked, "<?php\n");

    $paths = ChangedPaths::since($repository, 'master');

    expect($paths)->toBe([$repository . '/' . $tracked, $repository . '/' . $untracked])
        ->and($paths)->toBe(SourceFiles::find($repository));
});

it('lists nothing when nothing changed', function (): void {
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    file_put_contents($repository . '/a.txt', 'a');
    commitAll($repository);

    expect(ChangedPaths::since($repository, 'master'))->toBe([]);
});

it('names the paths from the top level of the repository for a project in a subdirectory of it', function (bool $relative): void {
    $repository = TemporaryDirectory::create();
    mkdir($repository . '/project/app', 0777, true);
    mkdir($repository . '/shared');
    gitRepository($repository);
    // A user's diff.relative would name the paths from the subdirectory, and list only its own.
    Git::run($repository, ['config', 'diff.relative', $relative ? 'true' : 'false']);
    file_put_contents($repository . '/project/app/Order.php', 'one');
    commitAll($repository);
    file_put_contents($repository . '/project/app/Order.php', 'two');
    file_put_contents($repository . '/project/app/Fresh.php', 'new');
    file_put_contents($repository . '/outside.txt', 'new');
    Git::run($repository, ['add', 'outside.txt']);
    // Untracked outside the project: git ls-files run in the project would list only what is below it.
    file_put_contents($repository . '/shared/new.php', 'new');

    expect(ChangedPaths::since($repository . '/project', 'master'))->toBe([
        $repository . '/outside.txt',
        $repository . '/project/app/Fresh.php',
        $repository . '/project/app/Order.php',
        $repository . '/shared/new.php',
    ]);
})->with(['as git prints it by default' => [false], 'with diff.relative set' => [true]]);
