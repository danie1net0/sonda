<?php

declare(strict_types=1);

use Sonda\Git\Git;

/*
 * The hooks of Husky stop the commit or the push when the Composer script they run fails. A
 * composer of the test, first on the PATH, prints what it was asked and ends with the status given.
 * Each hook runs as Husky runs it, with sh -e, and as a plain script.
 */

dataset('hook shells', [
    'as Husky runs it' => [['sh', '-e']],
    'as a plain script' => [['sh']],
]);

/**
 * The environment of the suite with a composer that ends with the status first on the PATH.
 *
 * @return array<string, string>
 */
function environmentWithComposer(int $status): array
{
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/composer', "#!/bin/sh\necho \"composer \$*\"\nexit {$status}\n");
    chmod($directory . '/composer', 0o755);
    $environment = inheritedEnvironment();
    $environment['PATH'] = $directory . ':' . getenv('PATH');

    return $environment;
}

/**
 * The environment of the suite with a composer first on the PATH that formats as Pint would: it
 * rewrites every PHP file of the directory it runs in, here with the word formatted.
 *
 * @return array<string, string>
 */
function environmentWithFormattingComposer(): array
{
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/composer', "#!/bin/sh\necho \"composer \$*\"\nfor file in *.php; do printf formatted > \"\$file\"; done\n");
    chmod($directory . '/composer', 0o755);
    $environment = inheritedEnvironment();
    $environment['PATH'] = $directory . ':' . getenv('PATH');

    return $environment;
}

it('pushes only when the checks pass', function (int $composerStatus, int $expectedStatus, bool $passed, array $shell): void {
    $hook = dirname(__DIR__, 2) . '/.husky/pre-push';

    [$status, $output] = commandStatusAndOutput([...$shell, $hook], TemporaryDirectory::create(), environmentWithComposer($composerStatus));

    expect($status)->toBe($expectedStatus, $output)
        ->and($output)->toContain('composer run-script check --no-interaction')
        ->and(str_contains($output, 'All checks passed!'))->toBe($passed);
})->with([
    'passing checks' => [0, 0, true],
    'failing checks' => [1, 1, false],
])->with('hook shells');

it('commits only when the formatting passes', function (int $composerStatus, int $expectedStatus, bool $formatted, array $shell): void {
    $hook = dirname(__DIR__, 2) . '/.husky/pre-commit';
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    file_put_contents($repository . '/a.php', '<?php');
    commitAll($repository);
    file_put_contents($repository . '/b.php', '<?php');
    Git::run($repository, ['add', 'b.php']);

    [$status, $output] = commandStatusAndOutput([...$shell, $hook], $repository, environmentWithComposer($composerStatus));

    expect($status)->toBe($expectedStatus, $output)
        ->and($output)->toContain('composer run-script format --no-interaction')
        ->and(str_contains($output, 'Code formatted successfully!'))->toBe($formatted);
})->with([
    'passing formatting' => [0, 0, true],
    'failing formatting' => [1, 1, false],
])->with('hook shells');

it('commits the conclusion of a merge without formatting it', function (array $shell): void {
    $hook = dirname(__DIR__, 2) . '/.husky/pre-commit';
    // Two branches change a file each its own way: their merge stops on the conflict, which the test resolves.
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    file_put_contents($repository . '/a.php', 'base');
    commitAll($repository);
    Git::run($repository, ['checkout', '-q', '-b', 'other']);
    file_put_contents($repository . '/a.php', 'other');
    commitAll($repository, 'other');
    Git::run($repository, ['checkout', '-q', 'master']);
    file_put_contents($repository . '/a.php', 'master');
    commitAll($repository, 'master');
    [$mergeStatus] = commandStatusAndOutput(['git', 'merge', 'other'], $repository);
    file_put_contents($repository . '/a.php', 'merged');
    Git::run($repository, ['add', 'a.php']);

    [$status, $output] = commandStatusAndOutput([...$shell, $hook], $repository, environmentWithComposer(0));

    expect($mergeStatus)->toBe(1)
        ->and($status)->toBe(0, $output)
        ->and($output)->toBe('');
})->with('hook shells');

it('leaves ORIG_HEAD where a reset put it', function (array $shell): void {
    $hook = dirname(__DIR__, 2) . '/.husky/pre-commit';
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    file_put_contents($repository . '/a.php', 'first');
    commitAll($repository, 'first');
    file_put_contents($repository . '/a.php', 'second');
    commitAll($repository, 'second');
    $second = trim(Git::run($repository, ['rev-parse', 'HEAD']));
    Git::run($repository, ['reset', '-q', '--hard', 'HEAD~1']);
    file_put_contents($repository . '/b.php', '<?php');
    Git::run($repository, ['add', 'b.php']);

    [$status, $output] = commandStatusAndOutput([...$shell, $hook], $repository, environmentWithComposer(0));

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('Code formatted successfully!')
        ->and(trim(Git::run($repository, ['rev-parse', 'ORIG_HEAD'])))->toBe($second);
})->with('hook shells');

it('formats the conclusion of a cherry-pick, which is no merge', function (array $shell): void {
    $hook = dirname(__DIR__, 2) . '/.husky/pre-commit';
    // The pick stops on a conflict, as the merge does, but its conclusion is a commit of its own.
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    file_put_contents($repository . '/a.php', 'base');
    commitAll($repository);
    Git::run($repository, ['checkout', '-q', '-b', 'other']);
    file_put_contents($repository . '/a.php', 'other');
    commitAll($repository, 'other');
    Git::run($repository, ['checkout', '-q', 'master']);
    file_put_contents($repository . '/a.php', 'master');
    commitAll($repository, 'master');
    [$pickStatus] = commandStatusAndOutput(['git', 'cherry-pick', 'other'], $repository);
    file_put_contents($repository . '/a.php', 'picked');
    Git::run($repository, ['add', 'a.php']);

    [$status, $output] = commandStatusAndOutput([...$shell, $hook], $repository, environmentWithFormattingComposer());

    expect($pickStatus)->toBe(1)
        ->and($status)->toBe(0, $output)
        ->and($output)->toContain('Code formatted successfully!')
        ->and(Git::run($repository, ['show', ':a.php']))->toBe('formatted');
})->with('hook shells');
