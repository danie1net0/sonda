<?php

declare(strict_types=1);

/*
 * The jobs run code of others after they check the repository out: the plugins of a composer update
 * with no lock, the install scripts of npm. A checkout that persists its credentials leaves the token
 * in .git/config, where that code reads it; no job needs the remote after its checkout.
 */

/**
 * The lines below the action of each step of a workflow that checks the repository out.
 *
 * @return list<list<string>>
 */
function checkoutSteps(string $workflow): array
{
    $lines = file($workflow, FILE_IGNORE_NEW_LINES);
    $steps = [];

    foreach ($lines as $index => $line) {
        if (! str_contains($line, 'uses: actions/checkout@')) {
            continue;
        }

        $steps[] = stepLinesBelow($lines, $index, stepIndentation($lines, $index));
    }

    return $steps;
}

/**
 * The column of the dash that opens the step of a line.
 *
 * @param list<string> $lines
 */
function stepIndentation(array $lines, int $index): int
{
    while (! str_starts_with(ltrim($lines[$index]), '- ')) {
        $index--;
    }

    return indentationOf($lines[$index]);
}

/**
 * The lines of a step below one of its lines: those indented past the dash that opens it.
 *
 * @param list<string> $lines
 *
 * @return list<string>
 */
function stepLinesBelow(array $lines, int $index, int $indentation): array
{
    $stepLines = [];

    foreach (array_slice($lines, $index + 1) as $line) {
        if (indentationOf($line) <= $indentation) {
            break;
        }

        $stepLines[] = trim($line);
    }

    return $stepLines;
}

function indentationOf(string $line): int
{
    return strlen($line) - strlen(ltrim($line));
}

/**
 * The workflows of a directory, as GitHub takes them: every file named `.yml` or `.yaml`.
 *
 * @return list<string>
 */
function workflowsIn(string $directory): array
{
    $files = glob($directory . '/*') ?: [];

    return array_values(array_filter($files, static fn (string $file): bool => in_array(pathinfo($file, PATHINFO_EXTENSION), ['yml', 'yaml'], true)));
}

it('leaves the token out of the git config of every job that checks the repository out', function (string $workflow): void {
    expect(checkoutSteps($workflow))->not->toBeEmpty()
        ->each->toContain('persist-credentials: false');
})->with(function (): array {
    $workflows = [];

    foreach (workflowsIn(dirname(__DIR__, 2) . '/.github/workflows') as $workflow) {
        $workflows[basename($workflow)] = [$workflow];
    }

    return $workflows;
});

it('reads the lines of a checkout step, whether the action opens it or its name does', function (): void {
    $workflow = TemporaryDirectory::create() . '/workflow.yml';
    file_put_contents($workflow, "jobs:\n  build:\n    steps:\n      - uses: actions/checkout@v7\n        with:\n          fetch-depth: 0\n\n      - name: Checkout code\n        uses: actions/checkout@v7\n      - run: composer update\n");

    expect(checkoutSteps($workflow))->toBe([['with:', 'fetch-depth: 0'], []]);
});

it('holds every workflow of the directory, named .yml or .yaml, and no other file', function (): void {
    $directory = TemporaryDirectory::create();

    foreach (['build.yml', 'extra.yaml', 'notes.txt', 'yml'] as $file) {
        touch($directory . '/' . $file);
    }

    expect(workflowsIn($directory))->toBe([$directory . '/build.yml', $directory . '/extra.yaml']);
});
