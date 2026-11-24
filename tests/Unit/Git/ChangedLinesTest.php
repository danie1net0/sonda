<?php

declare(strict_types=1);

use Sonda\Filesystem;
use Sonda\Git\{ChangedLines, Git};
use Sonda\Report\SourceFiles;

/**
 * A repository with master and a branch whose changes replace one line, add two, drop one, create
 * files committed, staged and untracked, delete and rename others, and leave one alone.
 */
function repositoryWithLineChanges(): string
{
    $repository = TemporaryDirectory::create();
    $git = static fn (string ...$arguments): string => Git::run($repository, [...$arguments]);
    gitRepository($repository);
    mkdir($repository . '/app');
    file_put_contents($repository . '/.gitignore', "app/Ignored.php\n");
    $tenLines = implode("\n", array_map(static fn (int $line): string => "// line {$line}", range(1, 10))) . "\n";

    foreach (['app/Service.php', 'app/Modified.php', 'app/Shrunk.php', 'app/Deleted.php', 'app/Untouched.php', 'app/Renamed.php', 'notes.txt'] as $file) {
        file_put_contents($repository . '/' . $file, "<?php\n" . $tenLines);
    }

    commitAll($repository);
    $git('checkout', '-q', '-b', 'feature');
    // Service.php: line 3 replaced, two lines inserted after line 7 (so 8 and 9 are new).
    file_put_contents($repository . '/app/Service.php', "<?php\n// line 1\n// changed 2\n// line 3\n// line 4\n// line 5\n// line 6\n// new 7\n// new 8\n// line 7\n// line 8\n// line 9\n// line 10\n");
    file_put_contents($repository . '/app/Added.php', "<?php\n// one\n// two\n");
    commitAll($repository, 'feature');
    $git('checkout', '-q', 'master');
    file_put_contents($repository . '/app/Untouched.php', "<?php\n// master moved on\n" . $tenLines);
    $git('commit', '-q', '-am', 'master moves on');
    $git('checkout', '-q', 'feature');

    // Working tree: one line replaced, one line dropped, an untracked file, an ignored one, a deletion and a rename.
    file_put_contents($repository . '/app/Modified.php', "<?php\n// line 1\n// line 2\n// line 3\n// line 4\n// modified 5\n// line 6\n// line 7\n// line 8\n// line 9\n// line 10\n");
    file_put_contents($repository . '/app/Shrunk.php', "<?php\n// line 1\n// line 2\n// line 4\n// line 5\n// line 6\n// line 7\n// line 8\n// line 9\n// line 10\n");
    file_put_contents($repository . '/app/Brand.php', "<?php\n// untracked\n");
    file_put_contents($repository . '/app/Staged.php', "<?php\n// staged, not committed\n");
    $git('add', 'app/Staged.php');
    file_put_contents($repository . '/app/Ignored.php', "<?php\n// untracked and ignored\n");
    file_put_contents($repository . '/notes.txt', 'changed text');
    unlink($repository . '/app/Deleted.php');
    $git('mv', 'app/Renamed.php', 'app/Moved.php');

    return $repository;
}

/**
 * Sets in a repository what a user's configuration may, each of which changes what git diff prints:
 * other prefixes or none, paths from the subdirectory, colours, an external diff, no renames, more
 * context (merging nearby hunks, blank lines of it printed empty, a GIT_DIFF_OPTS in the
 * environment) and an attribute for PHP files: a text conversion or none at all, as binary.
 */
function configureGitDiffAgainstParsing(string $repository, string $attribute): void
{
    $settings = [];
    $settings['diff.mnemonicPrefix'] = 'true';
    $settings['diff.noprefix'] = 'true';
    $settings['diff.relative'] = 'true';
    $settings['color.diff'] = 'always';
    $settings['color.ui'] = 'always';
    $settings['diff.external'] = 'true';
    $settings['diff.renames'] = 'false';
    $settings['diff.context'] = '5';
    $settings['diff.interHunkContext'] = '10';
    $settings['diff.suppressBlankEmpty'] = 'true';
    $settings['diff.banner.textconv'] = "sh -c 'echo banner; cat \"\$0\"'";

    foreach ($settings as $key => $value) {
        Git::run($repository, ['config', $key, $value]);
    }

    // git takes GIT_DIFF_OPTS over the --unified of its command line; afterEach() clears it.
    putenv('GIT_DIFF_OPTS=--unified=2');
    Filesystem::ensureDirectory($repository . '/.git/info');
    file_put_contents($repository . '/.git/info/attributes', "*.php {$attribute}\n");
}

/** @return array<string, array{string|null}> */
function gitConfigurations(): array
{
    $configurations = [];
    $configurations['as git prints it by default'] = [null];
    $configurations['whatever the configuration of git says'] = ['diff=banner'];
    $configurations['with PHP files diffed as binary'] = ['-diff'];

    return $configurations;
}

afterEach(function (): void {
    putenv('GIT_DIFF_OPTS');
});

it('maps each changed PHP file to the lines its change added or replaced, and an untracked file to null', function (?string $attribute): void {
    $repository = repositoryWithLineChanges();

    if ($attribute !== null) {
        configureGitDiffAgainstParsing($repository, $attribute);
    }

    $real = (string) realpath($repository);

    expect(ChangedLines::since($repository, 'master'))->toBe([
        $real . '/app/Added.php' => [1, 2, 3],
        $real . '/app/Brand.php' => null,
        $real . '/app/Modified.php' => [6],
        $real . '/app/Moved.php' => [],
        $real . '/app/Service.php' => [3, 8, 9],
        $real . '/app/Shrunk.php' => [],
        $real . '/app/Staged.php' => [1, 2],
    ]);
})->with(gitConfigurations());

it('reads an added line that starts with ++ as a line, not as the header of another file', function (): void {
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    file_put_contents($repository . '/Counter.php', "<?php\n\$count = 0;\n-- \$count;\n// keep\n// keep\n// keep\n// end\n");
    file_put_contents($repository . '/Second.php', "<?php\n// one\n");
    commitAll($repository);
    // The diff shows `-- $count;` as `--- $count;` and `++ $count;` as `+++ $count;`, then line 7 within the same hunk.
    file_put_contents($repository . '/Counter.php', "<?php\n\$count = 0;\n++ \$count;\n// keep\n// keep\n// keep\n// finish\n");
    file_put_contents($repository . '/Second.php', "<?php\n// two\n");

    expect(ChangedLines::since($repository, 'master'))->toBe([
        $repository . '/Counter.php' => [3, 7],
        $repository . '/Second.php' => [2],
    ]);
});

it('counts the lines of the new version through the context of the hunks, blank lines and a missing last newline included', function (?string $attribute): void {
    $repository = TemporaryDirectory::create();
    gitRepository($repository);

    if ($attribute !== null) {
        configureGitDiffAgainstParsing($repository, $attribute);
    }

    // Blank lines of context between the changes, and a last line without a newline, which git notes with `\\ No newline at end of file`.
    file_put_contents($repository . '/Spaced.php', "<?php\n\n// three\n\n// five\n\n// seven\n\n// nine\n\n// eleven");
    commitAll($repository);
    file_put_contents($repository . '/Spaced.php', "<?php\n\n// changed three\n\n// five\n\n// seven\n\n// nine\n\n// changed eleven");

    expect(ChangedLines::since($repository, 'master'))->toBe([$repository . '/Spaced.php' => [3, 11]]);
})->with(gitConfigurations());

it('leaves out a link, committed, untracked or a file turned into one, and keeps the lines of its target', function (): void {
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    mkdir($repository . '/src');
    $fiveLines = "<?php\n// line 2\n// line 3\n// line 4\n// line 5\n";

    foreach (['src/Real.php', 'B.php', 'C.php'] as $file) {
        file_put_contents($repository . '/' . $file, $fiveLines);
    }

    commitAll($repository);
    Git::run($repository, ['checkout', '-q', '-b', 'feature']);
    file_put_contents($repository . '/src/Real.php', str_replace('// line 4', '// changed 4', $fiveLines));
    file_put_contents($repository . '/B.php', str_replace('// line 2', '// changed 2', $fiveLines));
    // A link resolves to its target and its diff is the target's path, as line 1: sorted after the target, it would take its place.
    symlink('src/Real.php', $repository . '/zlink.php');
    commitAll($repository, 'feature');
    unlink($repository . '/C.php');
    symlink('B.php', $repository . '/C.php');
    symlink('src/Real.php', $repository . '/zuntracked.php');

    expect(ChangedLines::since($repository, 'master'))->toBe([
        $repository . '/B.php' => [2],
        $repository . '/src/Real.php' => [4],
    ]);
});

it('finds the files whose names git quotes or pads: with a non-ASCII byte, a quote, a space or both', function (): void {
    $repository = TemporaryDirectory::create();
    $git = static fn (string ...$arguments): string => Git::run($repository, [...$arguments]);
    gitRepository($repository);
    // Quoted in the listings and in the diff header, a quote escaped within; a space makes the header end with a tab.
    $git('config', 'core.quotePath', 'true');
    mkdir($repository . '/relatórios');

    foreach (['relatórios/Mensal.php', 'with space.php', 'relatório final.php', 'say "hi".php'] as $file) {
        file_put_contents($repository . '/' . $file, "<?php\n// one\n");
    }

    commitAll($repository);

    foreach (['relatórios/Mensal.php', 'with space.php', 'relatório final.php', 'say "hi".php'] as $file) {
        file_put_contents($repository . '/' . $file, "<?php\n// two\n");
    }

    file_put_contents($repository . '/Ação.php', "<?php\n");

    expect(ChangedLines::since($repository, 'master'))->toBe([
        $repository . '/Ação.php' => null,
        $repository . '/relatório final.php' => [2],
        $repository . '/relatórios/Mensal.php' => [2],
        $repository . '/say "hi".php' => [2],
        $repository . '/with space.php' => [2],
    ]);
});

it('spells a changed file as its directory lists it, as the report finds the source files, whatever git lists', function (): void {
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

    $changes = ChangedLines::since($repository, 'master');

    expect($changes)->toBe([$repository . '/' . $tracked => [2], $repository . '/' . $untracked => null])
        ->and(array_keys($changes))->toBe(SourceFiles::find($repository));
});

it('maps nothing when nothing changed', function (): void {
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    file_put_contents($repository . '/a.php', '<?php');
    commitAll($repository);

    expect(ChangedLines::since($repository, 'master'))->toBe([]);
});

it('takes the reference itself as the base when there is no merge base, as in a shallow clone', function (): void {
    $repository = TemporaryDirectory::create();
    $git = static fn (string ...$arguments): string => Git::run($repository, [...$arguments]);
    gitRepository($repository);
    file_put_contents($repository . '/a.php', "<?php\n// one\n");
    commitAll($repository);
    // An orphan branch shares no history with master: merge-base fails, as it does between the shallow commits of CI.
    $git('checkout', '-q', '--orphan', 'island');
    file_put_contents($repository . '/a.php', "<?php\n// two\n");
    commitAll($repository, 'island');
    $real = (string) realpath($repository);

    expect(ChangedLines::since($repository, 'master'))->toBe([$real . '/a.php' => [2]])
        ->and(fn (): array => ChangedLines::since($repository, 'nowhere'))->toThrow(RuntimeException::class);
});

it('finds the files and lines from the top level of the repository for a project in a subdirectory of it', function (?string $attribute): void {
    $repository = TemporaryDirectory::create();
    mkdir($repository . '/project/app', 0777, true);
    mkdir($repository . '/shared');
    gitRepository($repository);

    if ($attribute !== null) {
        configureGitDiffAgainstParsing($repository, $attribute);
    }

    file_put_contents($repository . '/project/app/Order.php', "<?php\n// one\n// two\n");
    file_put_contents($repository . '/shared/old.php', "<?php\n// one\n");
    commitAll($repository);
    file_put_contents($repository . '/project/app/Order.php', "<?php\n// one\n// changed\n");
    file_put_contents($repository . '/project/app/Fresh.php', "<?php\n");
    file_put_contents($repository . '/shared/old.php', "<?php\n// two\n");
    // Untracked outside the project: git ls-files run in the project would list only what is below it.
    file_put_contents($repository . '/shared/new.php', "<?php\n");

    expect(ChangedLines::since($repository . '/project', 'master'))->toBe([
        $repository . '/project/app/Fresh.php' => null,
        $repository . '/project/app/Order.php' => [3],
        $repository . '/shared/new.php' => null,
        $repository . '/shared/old.php' => [2],
    ]);
})->with(gitConfigurations());
