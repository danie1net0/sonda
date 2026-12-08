<?php

declare(strict_types=1);

use Sonda\Filesystem;
use Sonda\Project\{TestConfiguration, TestMap};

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

it('keeps the map of --affected and the instrumented files for the next run, and no launcher of the copy', function (string $cacheName): void {
    $root = dirname(__DIR__, 2);
    $cache = TemporaryDirectory::create() . $cacheName;
    Filesystem::privateDirectory($cache);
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
    // The work directory of the project, as sonda names it from the real path of its root, with a
    // map there already: a run of one test file adds to a map, but starts none.
    $workDirectory = $cache . '/sonda/' . substr(sha1((string) realpath($root)), 0, 12);
    Filesystem::privateDirectory($cache . '/sonda');
    Filesystem::privateDirectory($workDirectory);
    new TestMap([$root . '/tests/Unit/HitsTest.php' => []])->save($workDirectory . '/tests.map', (string) realpath($root), TestConfiguration::find((string) realpath($root)));

    [$status, $text] = commandStatusAndOutput($command, $root, $environment);
    // Its cache listed, not globbed: the path may hold [, * or ?.
    $cached = scandir($workDirectory . '/cache') ?: [];

    // The cache starts empty: what is in it, this run left. Started again (without the warning of
    // the classes loaded before the instrumentation), the run wrote a launcher in the cache, which
    // runs the PHP of the copy and goes with it.
    expect($status)->toBe(0, $text)
        ->and($text)->not->toContain('loaded before the instrumentation')
        ->and(Filesystem::read($workDirectory . '/tests.map'))->toContain('tests/Unit/EditTest.php')->toContain('src/Edit.php')->toContain('tests/Unit/HitsTest.php')
        ->and(array_filter($cached, static fn (string $name): bool => str_ends_with($name, '.php')))->not->toBe([])
        ->and(array_filter($cached, static fn (string $name): bool => str_starts_with($name, 'php-with-prepend-')))->toBe([]);
})->with([
    'in a plain directory' => [''],
    // As a pattern, the path of the cache would match nothing: the launcher would stay.
    'in a directory a glob reads as a pattern' => ['/cache [ci]*?'],
]);
