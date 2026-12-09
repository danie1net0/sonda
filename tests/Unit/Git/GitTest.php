<?php

declare(strict_types=1);

use Sonda\Git\Git;

it('returns what a git command prints', function (): void {
    $repository = TemporaryDirectory::create();
    Git::run($repository, ['init', '-q', '-b', 'master']);

    expect(Git::run($repository, ['symbolic-ref', '--short', 'HEAD']))->toBe("master\n")
        ->and(Git::run($repository, ['status', '--porcelain']))->toBe('');
});

/** A repository with a commit on master and a branch that adds one, or an orphan branch that shares no history with it. */
function repositoryWithBranch(bool $orphan): string
{
    $repository = TemporaryDirectory::create();
    $git = static fn (string ...$arguments): string => Git::run($repository, [...$arguments]);
    gitRepository($repository);
    file_put_contents($repository . '/a.txt', 'one');
    commitAll($repository);
    $git('checkout', '-q', ...($orphan ? ['--orphan', 'island'] : ['-b', 'feature']));
    file_put_contents($repository . '/a.txt', 'two');
    commitAll($repository, 'change');

    return $repository;
}

it('takes the merge base of a reference and HEAD as the base', function (): void {
    $repository = repositoryWithBranch(orphan: false);
    $forkPoint = trim(Git::run($repository, ['rev-parse', 'master']));
    // master moves on after the branch left it: the base stays where the branch began.
    Git::run($repository, ['checkout', '-q', 'master']);
    file_put_contents($repository . '/b.txt', 'later');
    commitAll($repository, 'later');
    Git::run($repository, ['checkout', '-q', 'feature']);

    expect(Git::base($repository, 'master'))->toBe($forkPoint)
        ->and(trim(Git::run($repository, ['rev-parse', 'master'])))->not->toBe($forkPoint);
});

it('takes the reference itself as the base when there is no merge base, as in a shallow clone', function (): void {
    $repository = repositoryWithBranch(orphan: true);

    expect(Git::base($repository, 'master'))->toBe(trim(Git::run($repository, ['rev-parse', 'master'])))
        ->and(fn (): string => Git::base($repository, 'nowhere'))->toThrow(RuntimeException::class)
        // A file of the work tree is no revision, though git rev-parse alone would print its name back.
        ->and(fn (): string => Git::base($repository, 'a.txt'))->toThrow(RuntimeException::class);
});

it('fails with what git said when the command fails', function (): void {
    $directory = TemporaryDirectory::create();

    try {
        Git::run($directory, ['rev-parse', 'HEAD']);
    } catch (RuntimeException $runtimeException) {
        expect($runtimeException->getMessage())->toStartWith('git rev-parse HEAD failed: fatal:')
            ->not->toEndWith("\n");

        return;
    }

    throw new LogicException('O git deveria ter falhado.');
});

it('fails with an empty reason when git fails without a word', function (): void {
    // git config exits with 1 and prints nothing for a key it does not have.
    expect(fn (): string => Git::run(TemporaryDirectory::create(), ['config', '--get', 'sonda.missing']))
        ->toThrow(function (RuntimeException $runtimeException): void {
            expect($runtimeException->getMessage())->toBe('git config --get sonda.missing failed: ');
        });
});

/**
 * The arguments of a git that warns about each of many files, far more than a pipe holds, after a
 * first word on its standard output, and then ends as told: a shell alias stands for it.
 *
 * @return list<string>
 */
function noisyGitArguments(string $ending): array
{
    $arguments = [];
    $arguments[] = '-c';
    $arguments[] = "alias.noisy=!printf out && yes warning | head -n 100000 >&2 && {$ending}";
    $arguments[] = 'noisy';

    return $arguments;
}

it('reads what git prints while it fills its standard error, instead of waiting on it forever', function (): void {
    expect(Git::run(TemporaryDirectory::create(), noisyGitArguments('printf " and more"')))->toBe('out and more')
        ->and(fn (): string => Git::run(TemporaryDirectory::create(), noisyGitArguments('echo gave up >&2 && false')))
        ->toThrow(function (RuntimeException $runtimeException): void {
            expect($runtimeException->getMessage())->toEndWith("warning\nwarning\ngave up")
                ->and(substr_count($runtimeException->getMessage(), "warning\n"))->toBe(100000);
        });
});

it('runs git in the tests without the global and system configuration of the machine', function (): void {
    $repository = TemporaryDirectory::create();
    gitRepository($repository);

    $origins = collectOrigins(Git::run($repository, ['config', '--list', '--show-origin']));

    // A global commit.gpgsign or core.hooksPath (a signing key, a commit-msg hook) would fail every commit of the suite.
    // The command line is the one of environment(): the ignore and attributes files of the machine turned off.
    expect($origins)->toBe(['file:.git/config', 'command line:'])
        ->and(getenv('GIT_CONFIG_GLOBAL'))->toBe('/dev/null')
        ->and(getenv('GIT_CONFIG_NOSYSTEM'))->toBe('1');
});

it('runs git in the tests on the repository of the suite, though another user owns its checkout', function (): void {
    $repository = (string) realpath(dirname(__DIR__, 3));

    // Root on a mounted tree, or a user on a tree of root: git refuses the checkout as of dubious
    // ownership, and no safe.directory of the machine reaches the git of the suite.
    expect(Git::run($repository, ['config', '--show-scope', '--get-all', 'safe.directory']))->toBe("command\t" . $repository . "\n");
});

it('runs git in the tests without the ignore and attributes files of the machine', function (): void {
    // A configuration home stands for the one of the machine, whose git/ignore and git/attributes git reads by default.
    $home = TemporaryDirectory::create();
    mkdir($home . '/git');
    file_put_contents($home . '/git/ignore', "new.php\n");
    file_put_contents($home . '/git/attributes', "*.php binary\n");
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    file_put_contents($repository . '/new.php', '<?php');
    $previous = getenv('XDG_CONFIG_HOME');
    putenv('XDG_CONFIG_HOME=' . $home);

    try {
        $status = Git::run($repository, ['status', '--porcelain', '--untracked-files=all']);
        $attributes = Git::run($repository, ['check-attr', '--all', 'new.php']);
    } finally {
        putenv($previous === false ? 'XDG_CONFIG_HOME' : 'XDG_CONFIG_HOME=' . $previous);
    }

    // Ignored, a new file would leave every change of the suite that adds one; marked binary, its lines would have no diff.
    expect($status)->toBe("?? new.php\n")
        ->and($attributes)->toBe('');
});

it('runs git in the tests without the repository the temporary directory sits in', function (): void {
    // A repository stands for one that TMPDIR sits in, a directory of it for TMPDIR, and one of that for a test's.
    $outer = TemporaryDirectory::create();
    gitRepository($outer);
    $temporary = $outer . '/tmp';
    $directory = $temporary . '/test';
    mkdir($directory, 0o700, true);
    $command = ['git', 'rev-parse', '--show-toplevel'];

    [$statusAbove, $found] = commandStatusAndOutput($command, $directory, getenv());
    [$statusBelow] = commandStatusAndOutput($command, $directory, [...getenv(), 'GIT_CEILING_DIRECTORIES' => (string) realpath($temporary)]);

    // With TMPDIR inside a work tree, a directory of the suite that is no repository would be part of that one.
    expect(getenv('GIT_CEILING_DIRECTORIES'))->toBe(realpath(sys_get_temp_dir()))
        ->and($statusAbove)->toBe(0, $found)
        ->and($found)->toBe(realpath($outer) . "\n")
        ->and($statusBelow)->toBe(128);
});

it('runs git in the tests on their own repositories, though the suite runs from a hook of another repository', function (): void {
    // A throwaway repository stands for the one whose hook (or git rebase -x) runs the suite.
    $outer = TemporaryDirectory::create();
    gitRepository($outer);
    Git::run($outer, ['config', 'user.name', 'Outer']);
    file_put_contents($outer . '/a.txt', 'outer');
    commitAll($outer);
    $outerHead = Git::run($outer, ['rev-parse', 'HEAD']);
    $repository = TemporaryDirectory::create();

    // git exports these to the hooks it runs from a linked worktree, and to each command of git rebase -x.
    IsolatedGit::end();
    putenv('GIT_DIR=' . $outer . '/.git');
    putenv('GIT_WORK_TREE=' . $outer);
    putenv('GIT_INDEX_FILE=' . $outer . '/.git/index');
    IsolatedGit::begin();

    try {
        gitRepository($repository);
        file_put_contents($repository . '/b.txt', 'inner');
        commitAll($repository, 'inner');
        $isolated = getenv('GIT_DIR');
    } finally {
        IsolatedGit::end();
        $restored = getenv('GIT_DIR');
        putenv('GIT_DIR');
        putenv('GIT_WORK_TREE');
        putenv('GIT_INDEX_FILE');
        IsolatedGit::begin();
    }

    expect(Git::run($outer, ['rev-parse', 'HEAD']))->toBe($outerHead)
        ->and(Git::run($outer, ['config', 'user.name']))->toBe("Outer\n")
        ->and(Git::run($outer, ['branch', '--format=%(refname:short)']))->toBe("master\n")
        ->and(Git::run($outer, ['status', '--porcelain']))->toBe('')
        ->and(Git::run($repository, ['log', '--format=%s']))->toBe("inner\n")
        ->and($isolated)->toBeFalse()
        ->and($restored)->toBe($outer . '/.git');
});

/**
 * The files that each entry of a git config --show-origin listing came from.
 *
 * @return list<string>
 */
function collectOrigins(string $listing): array
{
    $origins = [];

    foreach (explode("\n", trim($listing)) as $entry) {
        $origins[] = explode("\t", $entry)[0];
    }

    return array_values(array_unique($origins));
}
