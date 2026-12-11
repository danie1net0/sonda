<?php

declare(strict_types=1);

use Fixture\Project\Retried\RetriedDiscountTest;
use Fixture\Project\Tests\{DiscountTest, ShippingTest};
use Sonda\{Run, Settings};
use PHPUnit\Event\Facade;
use PHPUnit\Framework\Attributes\Retry;

/**
 * Runs a command in the working directory of the test, or in another one: report.php runs from the
 * root of the project, which is this repository for the fixture, whose vendor it uses.
 *
 * @param list<string>          $command
 * @param array<string, string> $environment
 */
function runCommand(array $command, array $environment = [], ?string $directory = null): string
{
    [$status, $output] = commandStatusAndOutput($command, $directory ?? (string) getcwd(), [...inheritedEnvironment(), ...$environment]);

    expect($status)->toBe(0, $output);

    return $output;
}

/** What a result cache of PHPUnit holds, the times of the tests included; null when there is none. */
function resultCacheOf(string $path): ?string
{
    if (! is_file($path)) {
        return null;
    }

    return (string) file_get_contents($path);
}

/**
 * Measures the fixture project with a test runner, writes the report and reads it back.
 *
 * @param list<string>          $runner      the command, before the sonda options
 * @param array<string, string> $environment over the settings of sonda for the fixture
 *
 * @return array{output: string, runFiles: int, lines: array<string, array<int, bool>>, tests: array<string, array{passed: bool, files: list<string>}>, branches: array<string, list<bool>>}
 */
function measureFixtureProject(array $runner, array $environment = []): array
{
    $directory = TemporaryDirectory::create();
    $project = __DIR__ . '/../Fixtures/Project';
    $resultCache = $project . '/.phpunit.result.cache';
    $cachedBefore = resultCacheOf($resultCache);

    $output = runCommand(
        [...$runner, '-c', $project . '/phpunit.xml', '--bootstrap', dirname(__DIR__, 2) . '/bootstrap.php', '--cache-directory', $directory . '/phpunit'],
        [
            'SONDA_AUTOLOAD' => $project . '/autoload.php',
            'SONDA_TARGET' => Settings::listValue([$project . '/src']),
            'SONDA_EXCLUDE' => Settings::listValue([$project . '/src/Ignored']),
            'SONDA_ONLY' => '',
            'SONDA_CACHE' => $directory . '/cache',
            'SONDA_OUT' => $directory . '/runs',
            'SONDA_STRICT' => '1',
            'SONDA_CHAIN' => $project . '/chained.php',
            // As `sonda test` gives it: under self-coverage, this suite has the launcher of that run.
            'PHP_BINARY' => PHP_BINARY,
            ...$environment,
        ],
    );
    $report = runCommand([PHP_BINARY, 'report.php', $directory . '/runs', $project . '/src', $directory . '/coverage.cov', $project . '/src/Ignored'], [], dirname(__DIR__, 2));

    [$data] = coverageFile($directory . '/coverage.cov');
    $lines = [];
    $branches = [];

    foreach ($data->lineCoverage() as $file => $fileLines) {
        $statuses = array_map(static fn (?array $lineTests): bool => $lineTests !== [] && $lineTests !== null, $fileLines);
        ksort($statuses);
        $lines[basename($file)] = $statuses;
    }

    foreach ($data->functionCoverage() as $functions) {
        foreach ($functions as $name => $function) {
            $branches[$name] = array_map(
                static fn (array $branch): bool => $branch['hit'] !== [],
                branchesOf($function),
            );
        }
    }

    // Each run keeps its result cache: under pest --parallel, the runs would race to write the one of the fixture.
    expect($report)->toContain('report built in')
        ->and(resultCacheOf($resultCache))->toBe($cachedBefore);

    $result = [];
    $result['output'] = $output;
    $result['runFiles'] = count(glob($directory . '/runs/run-*.ser') ?: []);
    $result['lines'] = $lines;
    $result['tests'] = filesHitByEachTest(Run::loadDirectory($directory . '/runs'));
    $result['branches'] = $branches;

    return $result;
}

/**
 * Whether each test passed, and the files of the probes it hit, as the runs of every process merged keep them.
 *
 * @return array<string, array{passed: bool, files: list<string>}> test id => outcome and file names
 */
function filesHitByEachTest(Run $run): array
{
    $tests = [];

    foreach ($run->tests->records as $testId => [, , $passed, , $packedPairIds]) {
        $files = array_map(static fn (array $pair): string => basename($run->files[$pair[0]][0]), $run->tests->pairsOf($packedPairIds));
        sort($files);
        $tests[$testId] = ['passed' => $passed, 'files' => $files];
    }

    ksort($tests);

    return $tests;
}

/**
 * What the fixture tests cover: code run only by the data provider does not count.
 *
 * @param array{lines: array<string, array<int, bool>>, branches: array<string, list<bool>>} $measured
 */
function expectFixtureCoverage(array $measured): void
{
    expect($measured['lines'])->toBe([
        'Discount.php' => [11 => true, 12 => true, 15 => false, 20 => false],
        'Shipping.php' => [11 => true],
    ])
        ->and($measured['branches']['Fixture\Project\Discount->rate'])->toBe([true, true, false])
        ->and($measured['branches']['Fixture\Project\Shipping->cost'])->toBe([true, false, true]);
}

it('runs the commands of the fixture without the token of the parallel worker that runs this test', function (): void {
    $token = getenv('TEST_TOKEN');
    putenv('TEST_TOKEN=7');

    try {
        // With the token, the bootstrap of sonda in the fixture's PHPUnit would take itself for a worker and never start again.
        $output = runCommand([PHP_BINARY, '-r', 'echo getenv("TEST_TOKEN") === false ? "no token" : "a token";']);
    } finally {
        putenv($token === false ? 'TEST_TOKEN' : 'TEST_TOKEN=' . $token);
    }

    expect($output)->toBe('no token');
});

it('measures a PHPUnit run of a project and writes its report', function (): void {
    $measured = measureFixtureProject([PHP_BINARY, dirname(__DIR__, 2) . '/vendor/bin/phpunit', '--no-coverage']);

    expect($measured['output'])->toContain('chained bootstrap ran')->toContain('OK (2 tests, 3 assertions)')
        ->and($measured['runFiles'])->toBe(1);

    expectFixtureCoverage($measured);
});

it('measures a parallel run, merging the run of each worker', function (): void {
    $measured = measureFixtureProject([PHP_BINARY, dirname(__DIR__, 2) . '/vendor/bin/paratest', '--processes', '2']);

    expect($measured['output'])->toContain('OK (2 tests, 3 assertions)')
        ->and($measured['runFiles'])->toBeGreaterThanOrEqual(2);

    expectFixtureCoverage($measured);
});

it('measures the tests that run each in a process of its own, with what each of them hit', function (): void {
    $measured = measureFixtureProject([PHP_BINARY, dirname(__DIR__, 2) . '/vendor/bin/phpunit', '--no-coverage', '--process-isolation']);

    expect($measured['output'])->toContain('OK (2 tests, 3 assertions)')
        ->and($measured['tests'])->toBe([
            DiscountTest::class . '::testLargeOrdersGetTheMaximumRate#0' => ['passed' => true, 'files' => ['Discount.php']],
            ShippingTest::class . '::testShortDistancesCostTheMinimum' => ['passed' => true, 'files' => ['Shipping.php']],
        ]);

    expectFixtureCoverage($measured);
});

it('instruments in the process of an isolated test only the files its parent loads instrumented, and not the test it requires by its path', function (): void {
    $project = __DIR__ . '/../Fixtures/Project';
    // The tests in the target: PHPUnit includes them by their paths, which the parent leaves without probes.
    $measured = measureFixtureProject(
        [PHP_BINARY, dirname(__DIR__, 2) . '/vendor/bin/phpunit', '--no-coverage', '--process-isolation'],
        ['SONDA_TARGET' => Settings::listValue([$project . '/src', $project . '/tests'])],
    );

    expect($measured['output'])->toContain('OK (2 tests, 3 assertions)')
        ->and($measured['tests'])->toBe([
            DiscountTest::class . '::testLargeOrdersGetTheMaximumRate#0' => ['passed' => true, 'files' => ['Discount.php']],
            ShippingTest::class . '::testShortDistancesCostTheMinimum' => ['passed' => true, 'files' => ['Shipping.php']],
        ]);

    expectFixtureCoverage($measured);
});

it('measures a run that retries each test that fails, as PHPUnit runs it before telling that the test started, also with static properties backed up', function (): void {
    $measured = measureFixtureProject([PHP_BINARY, dirname(__DIR__, 2) . '/vendor/bin/phpunit', '--no-coverage', '--retry', '2', '--static-backup']);

    expect($measured['output'])->toContain('OK (2 tests, 3 assertions)');

    expectFixtureCoverage($measured);
})->skip(! class_exists(Retry::class), 'Only PHPUnit 13 retries a test.');

it('counts every attempt of a test that #[Retry] runs again, each for itself where PHPUnit tells of it as it runs', function (): void {
    $measured = measureFixtureProject([PHP_BINARY, dirname(__DIR__, 2) . '/vendor/bin/phpunit', '--no-coverage', __DIR__ . '/../Fixtures/Project/retried/RetriedDiscountTest.php']);
    $test = RetriedDiscountTest::class . '::testRatesSmallOrdersAtTheSecondAttempt';
    // Before 13.4.2, PHPUnit tells of the last attempt only, once all ran: it takes what every attempt hit.
    $onlyTheLast = [];
    $onlyTheLast["{$test} (attempt 2 of 2)"] = ['passed' => true, 'files' => ['Discount.php']];
    $each = [];
    $each[$test] = ['passed' => false, 'files' => ['Discount.php']];
    $each["{$test} (attempt 2 of 2)"] = ['passed' => true, 'files' => ['Discount.php']];

    expect($measured['output'])->toContain('1 retried test')
        ->and($measured['lines']['Discount.php'])->toBe([11 => true, 12 => true, 15 => true, 20 => false])
        ->and($measured['tests'])->toBe([$onlyTheLast, $each][(int) method_exists(Facade::class, 'registerSubscribersForCollectedEvents')]);
})->skip(! class_exists(Retry::class), 'Only PHPUnit 13 retries a test.');

it("keeps the instrumented code out of OPcache, which would give it to a later include of the original file", function (): void {
    $fileCache = TemporaryDirectory::create();
    // Without the JIT, which a coverage extension like PCOV turns off with a warning on stderr.
    $opcache = [PHP_BINARY, '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable', '-d', 'opcache.file_cache=' . $fileCache, '-d', 'opcache.validate_timestamps=0', '-d', 'opcache.file_update_protection=0'];
    $sources = realpath(__DIR__ . '/../Fixtures/Project/src');
    $costOfShipping = [...$opcache, '-r', "require '{$sources}/Shipping.php'; echo Fixture\\Project\\Shipping::cost(5);"];
    $rateOfDiscount = [...$opcache, '-r', "require '{$sources}/Discount.php'; echo Fixture\\Project\\Discount::rate(20);"];
    // Cached before sonda runs: the run must not get the original code from the cache.
    $before = runCommand($costOfShipping);

    $measured = measureFixtureProject([...$opcache, dirname(__DIR__, 2) . '/vendor/bin/phpunit', '--no-coverage']);

    // Cached by the run, the instrumented code would ask for the class of sonda's probes.
    expect($before)->toBe('10')
        ->and(runCommand($costOfShipping))->toBe('10')
        ->and(runCommand($rateOfDiscount))->toBe('10');

    expectFixtureCoverage($measured);
});

it('refuses to build a report without the required arguments', function (): void {
    [$status, $output] = commandStatusAndOutput([PHP_BINARY, 'report.php', '/runs'], dirname(__DIR__, 2));

    expect($status)->toBe(1)
        ->and($output)->toContain('usage: report.php');
});
