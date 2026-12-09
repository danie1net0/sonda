<?php

declare(strict_types=1);

use Sonda\Project\{AffectedTests, TestMap};

/**
 * A project with three test files and a smoke test listed alone, the test files the whole suite
 * runs, beside a test support file, and the map of what they run, taught under its phpunit.xml as
 * it is: two of the test files run source files, the others none.
 *
 * @return array{root: string, map: TestMap, sources: list<string>, testFiles: list<string>}
 */
function affectedProject(): array
{
    $root = TemporaryDirectory::create();
    mkdir($root . '/tests/Unit', 0777, true);
    mkdir($root . '/app');
    mkdir($root . '/config');
    mkdir($root . '/resources/views', 0777, true);

    file_put_contents($root . '/phpunit.xml', '<phpunit><testsuites><testsuite name="Unit"><directory>tests</directory></testsuite></testsuites></phpunit>');

    foreach (['tests/Unit/OrderTest.php', 'tests/Unit/CartTest.php', 'tests/Unit/ItemTest.php', 'tests/Unit/helpers.php', 'tests/Pest.php', 'tests/smoke.php', 'app/Cart.php', 'app/Money.php', 'app/Order.php', 'app/Fresh.php', 'resources/views/home.blade.php', 'config/app.php'] as $file) {
        touch($root . '/' . $file);
    }

    $result = [];
    $result['root'] = $root;
    $result['map'] = new TestMap([
        $root . '/tests/Unit/CartTest.php' => [$root . '/app/Cart.php', $root . '/app/Money.php'],
        $root . '/tests/Unit/OrderTest.php' => [$root . '/app/Money.php', $root . '/app/Order.php'],
        $root . '/tests/Unit/ItemTest.php' => [],
        $root . '/tests/smoke.php' => [],
    ], fingerprint: TestMap::fingerprint($root . '/phpunit.xml'));
    $result['sources'] = [$root . '/app/Cart.php', $root . '/app/Money.php', $root . '/app/Order.php', $root . '/app/Fresh.php', $root . '/resources/views/home.blade.php'];
    $result['testFiles'] = [$root . '/tests/Unit/CartTest.php', $root . '/tests/Unit/ItemTest.php', $root . '/tests/Unit/OrderTest.php', $root . '/tests/smoke.php'];

    return $result;
}

it('runs the test files whose tests ran a changed source file, once each, sorted', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();

    expect(AffectedTests::of([$root . '/app/Order.php'], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->tests->toBe([$root . '/tests/Unit/OrderTest.php'])
        ->reason->toBe('')
        ->and(AffectedTests::of([$root . '/app/Money.php', $root . '/app/Order.php'], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests([$root . '/tests/Unit/CartTest.php', $root . '/tests/Unit/OrderTest.php']));
});

it('runs the test files that changed, mapped or new, and skips the deleted ones the map knows', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();
    unlink($root . '/tests/Unit/CartTest.php');
    $testFiles = array_values(array_diff($testFiles, [$root . '/tests/Unit/CartTest.php']));

    touch($root . '/tests/Unit/AddedTest.php');
    $testFiles[] = $root . '/tests/Unit/AddedTest.php';

    $affected = AffectedTests::of([$root . '/tests/Unit/OrderTest.php', $root . '/tests/Unit/AddedTest.php', $root . '/tests/Unit/CartTest.php', $root . '/tests/smoke.php'], $map, $sources, $testFiles, $root, $root . '/phpunit.xml');

    expect($affected->tests)->toBe([$root . '/tests/Unit/AddedTest.php', $root . '/tests/Unit/OrderTest.php', $root . '/tests/smoke.php']);
});

it('runs the whole suite when a test file the map does not know was deleted, which a test may have depended on unknown to it', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();

    expect(AffectedTests::of([$root . '/tests/Unit/OrderTest.php', $root . '/tests/Unit/GoneTest.php'], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests(null, 'tests/Unit/GoneTest.php was deleted'));
});

it('runs the whole suite when a test file the whole suite does not run changes, never handing it to the runner', function (string $file): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();
    mkdir(dirname($root . '/' . $file), 0777, true);
    file_put_contents($root . '/' . $file, '<?php final class OldOrderTest {}');

    expect(AffectedTests::of([$root . '/app/Order.php', $root . '/' . $file], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests(null, "{$file} changed and is neither a <source> file nor a test file the whole suite runs"));
})->with([
    'under a hidden directory, which PHPUnit passes over' => 'tests/Unit/.old/OldOrderTest.php',
    'of a suite a run with no arguments leaves out' => 'tests/Integration/OldOrderTest.php',
]);

it('runs the whole suite without a map', function (): void {
    ['root' => $root, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();

    expect(AffectedTests::of([$root . '/app/Order.php'], new TestMap(), $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests(null, 'this project has no test map yet; a run of the whole suite that passes with no arguments for the runner creates it'));
});

it('runs the whole suite for a source file no test is known to run, view or class', function (string $file): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();

    expect(AffectedTests::of([$root . '/app/Order.php', $root . '/' . $file], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests(null, "no known test runs {$file}"));
})->with(['app/Fresh.php', 'resources/views/home.blade.php']);

it('runs the whole suite when a file that is neither source nor test changes', function (string $file): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();

    expect(AffectedTests::of([$root . '/' . $file], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests(null, "{$file} changed and is neither a <source> file nor a test file the whole suite runs"));
})->with([
    'configuration' => 'config/app.php',
    'a test support file' => 'tests/Pest.php',
    'a support file under a test directory' => 'tests/Unit/helpers.php',
]);

it('runs the whole suite when a test file the map knows runs a changed source and is gone, renamed since', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources] = affectedProject();
    rename($root . '/tests/Unit/CartTest.php', $root . '/tests/Unit/BasketTest.php');
    $testFiles = [$root . '/tests/Unit/BasketTest.php', $root . '/tests/Unit/ItemTest.php', $root . '/tests/Unit/OrderTest.php'];

    // Under its new name, the map does not know what it runs either.
    expect(AffectedTests::of([$root . '/app/Order.php'], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests(null, 'no run that taught the test map ran tests/Unit/BasketTest.php, a test file the whole suite runs'))
        ->and(AffectedTests::of([$root . '/app/Money.php'], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests(null, 'tests/Unit/CartTest.php, which ran app/Money.php, is gone'))
        ->and(AffectedTests::of([$root . '/app/Cart.php', $root . '/tests/Unit/BasketTest.php'], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests(null, 'tests/Unit/CartTest.php, which ran app/Cart.php, is gone'));
});

it('runs the whole suite when a test file the map knows runs a changed source and the whole suite no longer runs it, never handing it to the runner', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources] = affectedProject();
    $testFiles = [$root . '/tests/Unit/ItemTest.php', $root . '/tests/Unit/OrderTest.php'];

    expect(AffectedTests::of([$root . '/app/Order.php'], $map, $sources, $testFiles, $root, $root . '/phpunit.xml')->tests)->toBe([$root . '/tests/Unit/OrderTest.php'])
        ->and(AffectedTests::of([$root . '/app/Cart.php'], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests(null, 'tests/Unit/CartTest.php, which ran app/Cart.php, is no longer a test file the whole suite runs'));
});

it('runs the whole suite when a file that is not a test was deleted, saying so', function (string $file): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();
    unlink($root . '/' . $file);
    // The source files are those of the scope on disk, which a deleted one is not among.
    $sources = array_values(array_diff($sources, [$root . '/' . $file]));

    expect(AffectedTests::of([$root . '/' . $file], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests(null, "{$file} was deleted"));
})->with([
    'a source file the map knows' => 'app/Order.php',
    'a source file no test is known to run' => 'app/Fresh.php',
    'configuration' => 'config/app.php',
    'a test support file' => 'tests/Pest.php',
]);

it('runs the whole suite for a source file whose code ran outside the tests, though tests are known to run it', function (string $file): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();
    $map = new TestMap($map->sources, ranOutside: [$root . '/' . $file], fingerprint: $map->fingerprint);

    expect(AffectedTests::of([$root . '/' . $file], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests(null, "{$file} ran outside the tests, in a setUpBeforeClass(), a data provider or the bootstrap"))
        ->and(AffectedTests::of([$root . '/app/Cart.php'], $map, $sources, $testFiles, $root, $root . '/phpunit.xml')->tests)->toBe([$root . '/tests/Unit/CartTest.php']);
})->with(['app/Money.php', 'app/Fresh.php']);

it('runs every test file that depends on a changed test file, with the changed one, which declares tests, and none the whole suite no longer runs', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();
    file_put_contents($root . '/tests/Unit/OrderTest.php', '<?php class OrderTest {}');
    $map = new TestMap($map->sources, dependencies: [$root . '/tests/Unit/ItemTest.php' => [$root . '/tests/Unit/OrderTest.php'], $root . '/tests/Unit/CartTest.php' => [$root . '/tests/Unit/OrderTest.php'], $root . '/tests/Unit/LeftOutTest.php' => [$root . '/tests/Unit/OrderTest.php']], fingerprint: $map->fingerprint);
    touch($root . '/tests/Unit/LeftOutTest.php');

    expect(AffectedTests::of([$root . '/tests/Unit/OrderTest.php'], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests([$root . '/tests/Unit/CartTest.php', $root . '/tests/Unit/ItemTest.php', $root . '/tests/Unit/OrderTest.php']));
});

it('runs the test files that depend on a changed test file that declares no test the runner can run, and not that one', function (string $code): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();
    file_put_contents($root . '/tests/Unit/BaseTest.php', "<?php {$code}");
    $map = new TestMap($map->sources, dependencies: [$root . '/tests/Unit/OrderTest.php' => [$root . '/tests/Unit/BaseTest.php'], $root . '/tests/Unit/CartTest.php' => []], fingerprint: $map->fingerprint);

    expect(AffectedTests::of([$root . '/tests/Unit/BaseTest.php'], $map, $sources, [...$testFiles, $root . '/tests/Unit/BaseTest.php'], $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests([$root . '/tests/Unit/OrderTest.php']));
})->with([
    'an abstract class' => 'abstract class BaseTest {}',
    'a trait' => 'trait BaseTest {}',
]);

it('runs the whole suite for a changed test file that declares no test the runner can run, on which no test file the whole suite runs is known to depend', function (bool $dependedOnFromOutside): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();
    file_put_contents($root . '/tests/Unit/BaseTest.php', '<?php abstract class BaseTest {}');
    touch($root . '/tests/Unit/LeftOutTest.php');
    $dependencies = $dependedOnFromOutside ? [$root . '/tests/Unit/LeftOutTest.php' => [$root . '/tests/Unit/BaseTest.php']] : [];
    $map = new TestMap($map->sources, dependencies: $dependencies, fingerprint: $map->fingerprint);

    expect(AffectedTests::of([$root . '/tests/Unit/OrderTest.php', $root . '/tests/Unit/BaseTest.php'], $map, $sources, [...$testFiles, $root . '/tests/Unit/BaseTest.php'], $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests(null, 'tests/Unit/BaseTest.php changed, declares no test the runner can run, and no known test file depends on it'));
})->with([
    'none' => [false],
    'only one the whole suite no longer runs' => [true],
]);

it('runs the test files that depend on a deleted test file the map knows, those the whole suite runs', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();
    $map = new TestMap($map->sources, dependencies: [$root . '/tests/Unit/OrderTest.php' => [$root . '/tests/Unit/BaseTest.php'], $root . '/tests/Unit/GoneTest.php' => [$root . '/tests/Unit/BaseTest.php']], fingerprint: $map->fingerprint);

    expect(AffectedTests::of([$root . '/tests/Unit/BaseTest.php', $root . '/tests/Unit/ItemTest.php'], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests([$root . '/tests/Unit/ItemTest.php', $root . '/tests/Unit/OrderTest.php']));
});

it('runs the test files whose dependencies the map cannot see whatever changed, those the whole suite runs', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();
    touch($root . '/tests/Unit/LeftOutTest.php');
    $map = new TestMap($map->sources, unseen: [$root . '/tests/smoke.php', $root . '/tests/Unit/LeftOutTest.php', $root . '/tests/Unit/OrderTest.php'], fingerprint: $map->fingerprint);

    expect(AffectedTests::of([$root . '/app/Order.php'], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests([$root . '/tests/Unit/OrderTest.php', $root . '/tests/smoke.php']));
});

it('runs the whole suite when a test file the whole suite runs declares tests no run that taught the map ran, and did not change', function (string $file): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();
    mkdir(dirname($root . '/' . $file), 0777, true);
    // One that declares no test the runner can run, before it, is no test file the map has to know.
    file_put_contents($root . '/tests/Unit/BaseTest.php', '<?php abstract class BaseTest {}');
    file_put_contents($root . '/' . $file, '<?php final class OrderExactTest extends BaseTest {}');
    $testFiles = [...$testFiles, $root . '/tests/Unit/BaseTest.php', $root . '/' . $file];
    $affected = [$root . '/tests/Unit/OrderTest.php', $root . '/' . $file];
    sort($affected);

    expect(AffectedTests::of([$root . '/app/Order.php'], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests(null, "no run that taught the test map ran {$file}, a test file the whole suite runs"))
        ->and(AffectedTests::of([$root . '/app/Order.php', $root . '/' . $file], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests($affected));
})->with([
    'committed after the runs that taught the map' => 'tests/Unit/Exact/OrderExactTest.php',
    'under a phpVersion the PHP of those runs did not meet' => 'tests/Unit/Php85/OrderExactTest.php',
]);

it('runs the test files the map always runs, without running the whole suite for them though no run ran them', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();
    mkdir($root . '/tests/Arch');
    touch($root . '/tests/Arch/LayersTest.php');
    $map = new TestMap($map->sources, unseen: [$root . '/tests/Arch/LayersTest.php'], fingerprint: $map->fingerprint);

    expect(AffectedTests::of([$root . '/app/Order.php'], $map, $sources, [...$testFiles, $root . '/tests/Arch/LayersTest.php'], $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests([$root . '/tests/Arch/LayersTest.php', $root . '/tests/Unit/OrderTest.php']));
});

it('runs the whole suite when the configuration changed since a run of its whole suite that passed last taught the map, which no change may list', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testFiles' => $testFiles] = affectedProject();
    // A copy of phpunit.xml.dist the project's .gitignore keeps out of git, with a variable more.
    file_put_contents($root . '/phpunit.xml', '<phpunit><php><env name="ORDER_MODE" value="strict"/></php></phpunit>');

    expect(AffectedTests::of([$root . '/app/Order.php'], $map, $sources, $testFiles, $root, $root . '/phpunit.xml'))
        ->toEqual(new AffectedTests(null, 'phpunit.xml changed since a run of its whole suite that passed last taught the test map'));
});
