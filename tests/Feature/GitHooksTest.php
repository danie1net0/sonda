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

it('stages the formatted copy of each staged file, whatever its name', function (array $shell): void {
    $hook = dirname(__DIR__, 2) . '/.husky/pre-commit';
    // A space, a quote, an accent and a glob: xargs splits on the first and stops on the second, git quotes the
    // third, and as a pathspec the fourth matches a.php, which is not staged.
    $names = ['my file.php', "it's.php", 'ação.php', '[a].php'];
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    file_put_contents($repository . '/a.php', 'base');
    commitAll($repository);

    foreach ($names as $name) {
        file_put_contents($repository . '/' . $name, 'raw');
        Git::run($repository, ['add', '--', $name]);
    }

    [$status, $output] = commandStatusAndOutput([...$shell, $hook], $repository, environmentWithFormattingComposer());

    $staged = [];

    foreach ($names as $name) {
        $staged[$name] = Git::run($repository, ['show', ':' . $name]);
    }

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('Code formatted successfully!')
        ->and($staged)->toBe(['my file.php' => 'formatted', "it's.php" => 'formatted', 'ação.php' => 'formatted', '[a].php' => 'formatted'])
        ->and(Git::run($repository, ['show', ':a.php']))->toBe('base');
})->with('hook shells');

it('stops the commit when the formatted copy cannot go back to the stage', function (array $shell): void {
    $hook = dirname(__DIR__, 2) . '/.husky/pre-commit';
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    file_put_contents($repository . '/a.php', 'base');
    commitAll($repository);
    file_put_contents($repository . '/b.php', 'raw');
    Git::run($repository, ['add', 'b.php']);
    // Another git holds the index while the formatting runs: git add cannot write it.
    $environment = environmentWithFormattingComposer();
    file_put_contents($repository . '/.git/index.lock', '');

    [$status, $output] = commandStatusAndOutput([...$shell, $hook], $repository, $environment);

    expect($status)->not->toBe(0, $output)
        ->and($output)->toContain('index.lock')
        ->and($output)->not->toContain('Code formatted successfully!');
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

it('leaves out of the stage what the user did not stage of a file, formatted or not', function (array $shell): void {
    $hook = dirname(__DIR__, 2) . '/.husky/pre-commit';
    // [a].php is staged in part, as git add -p leaves it; as a pathspec it would match a.php, staged in full.
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    file_put_contents($repository . '/a.php', 'base');
    file_put_contents($repository . '/[a].php', 'base');
    commitAll($repository);
    file_put_contents($repository . '/a.php', 'raw');
    file_put_contents($repository . '/[a].php', 'staged');
    Git::run($repository, ['add', '--', 'a.php', '[a].php']);
    file_put_contents($repository . '/[a].php', "staged\nnot staged");

    [$status, $output] = commandStatusAndOutput([...$shell, $hook], $repository, environmentWithFormattingComposer());

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('Code formatted successfully!')
        ->and(Git::run($repository, ['show', ':[a].php']))->toBe('staged')
        ->and(Git::run($repository, ['show', ':a.php']))->toBe('formatted')
        ->and(file_get_contents($repository . '/[a].php'))->toBe('formatted')
        ->and($output)->toContain('[a].php has changes left out of the stage: its formatting stays in the working copy.');
})->with('hook shells');

it('stages nothing of a file the formatting leaves as it was, staged in part', function (array $shell): void {
    $hook = dirname(__DIR__, 2) . '/.husky/pre-commit';
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    file_put_contents($repository . '/a.php', 'base');
    commitAll($repository);
    file_put_contents($repository . '/a.php', 'staged');
    Git::run($repository, ['add', 'a.php']);
    file_put_contents($repository . '/a.php', "staged\nnot staged");

    [$status, $output] = commandStatusAndOutput([...$shell, $hook], $repository, environmentWithComposer(0));

    expect($status)->toBe(0, $output)
        ->and(Git::run($repository, ['show', ':a.php']))->toBe('staged')
        ->and(file_get_contents($repository . '/a.php'))->toBe("staged\nnot staged")
        ->and($output)->toContain('a.php has changes left out of the stage');
})->with('hook shells');
