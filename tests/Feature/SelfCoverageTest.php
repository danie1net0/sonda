<?php

declare(strict_types=1);

use Sonda\Filesystem;

/*
 * The tool runs in a process with the environment of the suite but for the TEST_TOKEN of the
 * parallel worker (see inheritedEnvironment()), and keeps its caches in a temporary directory of
 * the test (SONDA_SELF_COVERAGE_CACHE), out of the build/self-coverage of the checkout.
 */

it('measures its own classes in isolation and propagates the coverage verdict', function (string $filter, int $expectedStatus, string $expectedOutput): void {
    $root = dirname(__DIR__, 2);
    $temporary = TemporaryDirectory::create();
    $command = [];
    $command[] = PHP_BINARY;
    $command[] = $root . '/tools/self-coverage.php';
    $command[] = '--no-parallel';
    $command[] = '--files=src/Edit.php';
    $command[] = '--';
    $command[] = 'tests/Unit/EditTest.php';
    $command[] = '--filter=' . $filter;
    $command[] = '--colors=never';
    $environment = inheritedEnvironment();
    $environment['TMPDIR'] = $temporary;
    $environment['SONDA_SELF_COVERAGE_CACHE'] = TemporaryDirectory::create();

    [$status, $text] = commandStatusAndOutput($command, $root, $environment);

    expect($status)->toBe($expectedStatus, $text)
        ->and($text)->toContain($expectedOutput)
        ->and(glob($temporary . '/sonda-self-coverage-*'))->toBe([]);
})->with([
    'all paths' => ['.*', 0, 'The changed files are 100% covered.'],
    'missing paths' => ['creates opening edits', 1, 'Uncovered:'],
]);

it('keeps a restricted self-coverage scope out of the fixture subprocesses', function (): void {
    $root = dirname(__DIR__, 2);
    $command = [];
    $command[] = PHP_BINARY;
    $command[] = $root . '/tools/self-coverage.php';
    $command[] = '--files=src/Edit.php';
    $command[] = '--';
    $command[] = 'tests/Unit/EditTest.php';
    $command[] = 'tests/Feature/EndToEndTest.php';
    $command[] = '--colors=never';
    $command[] = '--processes=2';
    $environment = inheritedEnvironment();
    $environment['SONDA_SELF_COVERAGE_CACHE'] = TemporaryDirectory::create();

    [$status, $text] = commandStatusAndOutput($command, $root, $environment);

    expect($status)->toBe(0, $text)
        ->and($text)->not->toContain('failed')
        ->toContain('The changed files are 100% covered.');
});

it('keeps the map of --affected and the instrumented files for the next run, and no launcher of the copy', function (): void {
    $root = dirname(__DIR__, 2);
    $cache = TemporaryDirectory::create();
    $command = [];
    $command[] = PHP_BINARY;
    $command[] = $root . '/tools/self-coverage.php';
    $command[] = '--no-parallel';
    $command[] = '--files=src/Edit.php';
    $command[] = '--affected';
    $command[] = '--';
    $command[] = 'tests/Unit/EditTest.php';
    $command[] = '--colors=never';
    $environment = inheritedEnvironment();
    $environment['SONDA_SELF_COVERAGE_CACHE'] = $cache;

    [$status, $text] = commandStatusAndOutput($command, $root, $environment);
    // The work directory of the project, as sonda names it from the real path of its root.
    $workDirectory = $cache . '/sonda/' . substr(sha1((string) realpath($root)), 0, 12);

    // The cache starts empty: what is in it, this run left. Started again (without the warning of
    // the classes loaded before the instrumentation), the run wrote a launcher in the cache, which
    // runs the PHP of the copy and goes with it.
    expect($status)->toBe(0, $text)
        ->and($text)->not->toContain('loaded before the instrumentation')
        ->and(Filesystem::read($workDirectory . '/tests.map'))->toContain('tests/Unit/EditTest.php')
        ->and(glob($workDirectory . '/cache/*.php'))->not->toBe([])
        ->and(glob($workDirectory . '/cache/php-with-prepend-*'))->toBe([]);
});
