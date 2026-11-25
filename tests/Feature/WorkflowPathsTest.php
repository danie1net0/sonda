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

it('runs the tests on the same paths for a pull request and for a push', function (): void {
    $pullRequest = runTestsPaths('pull_request');

    expect($pullRequest)->toContain('**.php', 'tools/**', '.github/workflows/semantic-release.yml')
        ->and(runTestsPaths('push'))->toBe($pullRequest);
});

it('releases only after a run of the tests on every path they run on', function (): void {
    $pathspecs = array_map(asGitPathspec(...), runTestsPaths('push'));

    expect(releaseGatedPaths())->toContain('*.php', 'bin/sonda', '.husky')
        ->and(releaseGatedPaths())->toBe($pathspecs);
});

it('turns a path of a filter into the git pathspec of the same files', function (string $filterPath, string $pathspec): void {
    expect(asGitPathspec($filterPath))->toBe($pathspec);
})->with([
    'any file of a kind' => ['**.php', '*.php'],
    'a directory' => ['tests/Fixtures/**', 'tests/Fixtures'],
    'a file' => ['bin/sonda', 'bin/sonda'],
    'a file with a dot' => ['.github/workflows/run-tests.yml', '.github/workflows/run-tests.yml'],
]);
