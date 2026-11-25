<?php

declare(strict_types=1);

use Sonda\Git\Git;

/*
 * The hooks of Husky stop the commit or the push when the Composer script they run fails. A
 * composer of the test, first on the PATH, prints what it was asked and ends with the status given.
 */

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

it('pushes only when the checks pass', function (int $composerStatus, int $expectedStatus, bool $passed): void {
    $hook = dirname(__DIR__, 2) . '/.husky/pre-push';

    [$status, $output] = commandStatusAndOutput(['sh', $hook], TemporaryDirectory::create(), environmentWithComposer($composerStatus));

    expect($status)->toBe($expectedStatus, $output)
        ->and($output)->toContain('composer run-script check --no-interaction')
        ->and(str_contains($output, 'All checks passed!'))->toBe($passed);
})->with([
    'passing checks' => [0, 0, true],
    'failing checks' => [1, 1, false],
]);

it('commits only when the formatting passes', function (int $composerStatus, int $expectedStatus, bool $formatted): void {
    $hook = dirname(__DIR__, 2) . '/.husky/pre-commit';
    // A commit first: in a repository without one, git merge HEAD fails, as it does in a merge, and the hook formats nothing.
    $repository = TemporaryDirectory::create();
    gitRepository($repository);
    file_put_contents($repository . '/a.php', '<?php');
    commitAll($repository);
    file_put_contents($repository . '/b.php', '<?php');
    Git::run($repository, ['add', 'b.php']);

    [$status, $output] = commandStatusAndOutput(['sh', $hook], $repository, environmentWithComposer($composerStatus));

    expect($status)->toBe($expectedStatus, $output)
        ->and($output)->toContain('composer run-script format --no-interaction')
        ->and(str_contains($output, 'Code formatted successfully!'))->toBe($formatted);
})->with([
    'passing formatting' => [0, 0, true],
    'failing formatting' => [1, 1, false],
]);
