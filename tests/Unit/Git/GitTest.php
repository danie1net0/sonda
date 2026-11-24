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
    $git('init', '-q', '-b', 'master');
    $git('config', 'user.email', 'tests@example.com');
    $git('config', 'user.name', 'Tests');
    file_put_contents($repository . '/a.txt', 'one');
    $git('add', '-A');
    $git('commit', '-q', '-m', 'base');
    $git('checkout', '-q', ...($orphan ? ['--orphan', 'island'] : ['-b', 'feature']));
    file_put_contents($repository . '/a.txt', 'two');
    $git('add', '-A');
    $git('commit', '-q', '-m', 'change');

    return $repository;
}

it('takes the merge base of a reference and HEAD as the base', function (): void {
    $repository = repositoryWithBranch(orphan: false);
    $forkPoint = trim(Git::run($repository, ['rev-parse', 'master']));
    // master moves on after the branch left it: the base stays where the branch began.
    Git::run($repository, ['checkout', '-q', 'master']);
    file_put_contents($repository . '/b.txt', 'later');
    Git::run($repository, ['add', '-A']);
    Git::run($repository, ['commit', '-q', '-m', 'later']);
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
