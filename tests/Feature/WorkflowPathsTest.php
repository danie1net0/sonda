<?php

declare(strict_types=1);

/*
 * The paths run-tests looks at are written three times: the filter of its pull requests, the one of
 * its pushes, and the list semantic-release compares with the runs that passed. A path added to the
 * filters alone would release what no run of the tests passed on.
 */

/**
 * The paths of the filter of an event of run-tests.yml, as the workflow lists them.
 *
 * @return list<string>
 */
function runTestsPaths(string $event): array
{
    $lines = file(dirname(__DIR__, 2) . '/.github/workflows/run-tests.yml', FILE_IGNORE_NEW_LINES);
    $afterEvent = array_slice($lines, (int) array_search('  ' . $event . ':', $lines, true));
    $paths = [];

    foreach (array_slice($afterEvent, (int) array_search('    paths:', $afterEvent, true) + 1) as $line) {
        if (str_starts_with(ltrim($line), '#')) {
            continue;
        }

        if (preg_match("/^      - '(.+)'$/", $line, $match) !== 1) {
            break;
        }

        $paths[] = $match[1];
    }

    return $paths;
}

/**
 * The paths of the gate of semantic-release.yml, as git pathspecs.
 *
 * @return list<string>
 */
function releaseGatedPaths(): array
{
    preg_match('/gated=\((.*?)\)/s', (string) file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/semantic-release.yml'), $match);

    return array_map(static fn (string $path): string => trim($path, "'"), preg_split('/\s+/', trim($match[1])));
}

/**
 * A path of a filter of GitHub as the git pathspec of the same files: a * of git crosses
 * directories, and a directory holds what is under it.
 */
function asGitPathspec(string $filterPath): string
{
    return preg_replace(['#^\*\*#', '#/\*\*$#'], ['*', ''], $filterPath);
}

/** Whether a path of a filter of GitHub takes a file: a * stops at a slash, a ** does not. */
function filterTakes(string $filterPath, string $file): bool
{
    $pattern = strtr(preg_quote($filterPath, '#'), ['\*\*' => '.*', '\*' => '[^/]*']);

    return preg_match('#^' . $pattern . '$#', $file) === 1;
}

/** Whether a git pathspec takes a file: the file itself, what is under it, or what its * spans. */
function pathspecTakes(string $pathspec, string $file): bool
{
    return $file === $pathspec || str_starts_with($file, $pathspec . '/') || fnmatch($pathspec, $file);
}

/**
 * Whether one of the paths takes the file.
 *
 * @param list<string>                  $paths
 * @param Closure(string, string): bool $takes
 */
function anyTakes(array $paths, Closure $takes, string $file): bool
{
    return array_filter($paths, static fn (string $path): bool => $takes($path, $file)) !== [];
}

it('runs the tests on the same paths for a pull request and for a push', function (): void {
    $pullRequest = runTestsPaths('pull_request');

    expect($pullRequest)->toContain('**.php', 'tools/**', '.github/workflows/**')
        ->and(runTestsPaths('push'))->toBe($pullRequest);
});

it('releases only after a run of the tests on every path they run on', function (): void {
    $pathspecs = array_map(asGitPathspec(...), runTestsPaths('push'));

    expect(releaseGatedPaths())->toContain('*.php', 'bin/sonda', '.husky', '.github/workflows')
        ->and(releaseGatedPaths())->toBe($pathspecs);
});

it('turns a path of a filter into the git pathspec of the same files', function (string $filterPath, string $pathspec): void {
    expect(asGitPathspec($filterPath))->toBe($pathspec);
})->with([
    'any file of a kind' => ['**.php', '*.php'],
    'a directory' => ['tests/Fixtures/**', 'tests/Fixtures'],
    'a file' => ['bin/sonda', 'bin/sonda'],
    'a file with a dot' => ['.github/workflows/run-tests.yml', '.github/workflows/run-tests.yml'],
    'a directory with a dot' => ['.github/workflows/**', '.github/workflows'],
]);

/*
 * WorkflowCheckoutsTest holds every workflow to its checkouts, but only runs when a filter takes
 * the change: a workflow added to the directory, and missing from the filters, would reach master
 * with no run of the tests, and with no say in the gate of the release.
 */
it('runs the tests, and holds the release, on every workflow, a workflow added later too', function (string $workflow): void {
    expect(anyTakes(runTestsPaths('pull_request'), filterTakes(...), $workflow))->toBeTrue()
        ->and(anyTakes(runTestsPaths('push'), filterTakes(...), $workflow))->toBeTrue()
        ->and(anyTakes(releaseGatedPaths(), pathspecTakes(...), $workflow))->toBeTrue();
})->with(function (): array {
    $workflows = [];
    $workflows['a workflow added later'] = ['.github/workflows/a-workflow-added-later.yml'];

    foreach (glob(dirname(__DIR__, 2) . '/.github/workflows/*') as $workflow) {
        $workflows[basename($workflow)] = ['.github/workflows/' . basename($workflow)];
    }

    return $workflows;
});

it('takes a file by a path of a filter as GitHub does, and by a pathspec as git does', function (string $path, string $file, bool $byFilter, bool $byPathspec): void {
    expect(filterTakes($path, $file))->toBe($byFilter)
        ->and(pathspecTakes(asGitPathspec($path), $file))->toBe($byPathspec);
})->with([
    'any file of a kind, at the root' => ['**.php', 'bootstrap.php', true, true],
    'any file of a kind, in a directory' => ['**.php', 'src/Cli/Run.php', true, true],
    'a file of another kind' => ['**.php', 'composer.json', false, false],
    'what a directory holds, however deep' => ['tests/Fixtures/**', 'tests/Fixtures/project/composer.json', true, true],
    'a directory of a similar name' => ['tests/Fixtures/**', 'tests/FixturesOld/a.php', false, false],
    'the file itself' => ['bin/sonda', 'bin/sonda', true, true],
    'a file whose name starts the same' => ['bin/sonda', 'bin/sonda-dev', false, false],
    'a * of a filter stops at a slash, one of git does not' => ['scripts/*.sh', 'scripts/ci/check.sh', false, true],
]);
