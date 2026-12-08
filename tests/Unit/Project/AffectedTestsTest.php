<?php

declare(strict_types=1);

use Sonda\Project\{AffectedTests, TestMap};

/**
 * A project with two test files, a test support file and a smoke test listed alone, and the map
 * of what the two test files run.
 *
 * @return array{root: string, map: TestMap, sources: list<string>, testPaths: list<array{string, string, string, list<string>}>}
 */
function affectedProject(): array
{
    $root = TemporaryDirectory::create();
    mkdir($root . '/tests/Unit', 0777, true);
    mkdir($root . '/app');
    mkdir($root . '/config');
    mkdir($root . '/resources/views', 0777, true);

    foreach (['tests/Unit/OrderTest.php', 'tests/Unit/CartTest.php', 'tests/Unit/NewTest.php', 'tests/Unit/helpers.php', 'tests/UnitTest.php', 'tests/Pest.php', 'tests/smoke.php', 'app/Cart.php', 'app/Money.php', 'app/Order.php', 'app/Fresh.php', 'resources/views/home.blade.php', 'config/app.php'] as $file) {
        touch($root . '/' . $file);
    }

    $result = [];
    $result['root'] = $root;
    $result['map'] = new TestMap([
        $root . '/tests/Unit/CartTest.php' => [$root . '/app/Cart.php', $root . '/app/Money.php'],
        $root . '/tests/Unit/OrderTest.php' => [$root . '/app/Money.php', $root . '/app/Order.php'],
    ]);
    $result['sources'] = [$root . '/app/Cart.php', $root . '/app/Money.php', $root . '/app/Order.php', $root . '/app/Fresh.php', $root . '/resources/views/home.blade.php'];
    $result['testPaths'] = [[$root . '/tests/Unit', '', 'Test.php', []], [$root . '/tests/smoke.php', '', '', []]];

    return $result;
}

it('runs the test files whose tests ran a changed source file, once each, sorted', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testPaths' => $testPaths] = affectedProject();

    expect(AffectedTests::of([$root . '/app/Order.php'], $map, $sources, $testPaths, $root))
        ->tests->toBe([$root . '/tests/Unit/OrderTest.php'])
        ->reason->toBe('')
        ->and(AffectedTests::of([$root . '/app/Money.php', $root . '/app/Order.php'], $map, $sources, $testPaths, $root))
        ->toEqual(new AffectedTests([$root . '/tests/Unit/CartTest.php', $root . '/tests/Unit/OrderTest.php']));
});

it('runs the test files that changed, mapped or new, and skips the deleted ones', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testPaths' => $testPaths] = affectedProject();
    unlink($root . '/tests/Unit/CartTest.php');

    $affected = AffectedTests::of([$root . '/tests/Unit/OrderTest.php', $root . '/tests/Unit/NewTest.php', $root . '/tests/Unit/CartTest.php', $root . '/tests/Unit/GoneTest.php'], $map, $sources, $testPaths, $root);

    expect($affected->tests)->toBe([$root . '/tests/Unit/NewTest.php', $root . '/tests/Unit/OrderTest.php']);
});

it('runs a test file a suite lists alone when it changes', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources] = affectedProject();
    rename($root . '/tests/smoke.php', $root . '/tests/SmokeTest.php');

    expect(AffectedTests::of([$root . '/tests/SmokeTest.php'], $map, $sources, [[$root . '/tests/SmokeTest.php', '', '', []]], $root)->tests)->toBe([$root . '/tests/SmokeTest.php']);
});

it('tells the test files of a directory by the suffix its suite gives it', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources] = affectedProject();
    touch($root . '/tests/Unit/OrderSpec.php');
    $testPaths = [[$root . '/tests/Unit', '', 'Spec.php', []]];

    expect(AffectedTests::of([$root . '/tests/Unit/OrderSpec.php'], $map, $sources, $testPaths, $root)->tests)->toBe([$root . '/tests/Unit/OrderSpec.php'])
        ->and(AffectedTests::of([$root . '/tests/Unit/NewTest.php'], $map, $sources, $testPaths, $root))
        ->toEqual(new AffectedTests(null, "tests/Unit/NewTest.php changed and is neither a <source> file nor a test"));
});

it('tells the test files of a directory by the prefix its suite gives it, and none its suite excludes', function (string $file): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources] = affectedProject();
    mkdir($root . '/tests/Unit/Order');

    foreach (['OrderEditTest.php', 'OrderingTest.php', 'Order/OrderFailingTest.php', 'OrderLegacyTest.php'] as $testFile) {
        touch($root . '/tests/Unit/' . $testFile);
    }

    $testPaths = [[$root . '/tests/Unit', 'Order', 'Test.php', [$root . '/tests/Unit/Order', $root . '/tests/Unit/OrderLegacyTest.php']]];

    expect(AffectedTests::of([$root . '/tests/Unit/OrderEditTest.php', $root . '/tests/Unit/OrderingTest.php'], $map, $sources, $testPaths, $root)->tests)->toBe([$root . '/tests/Unit/OrderEditTest.php', $root . '/tests/Unit/OrderingTest.php'])
        ->and(AffectedTests::of([$root . '/' . $file], $map, $sources, $testPaths, $root))
        ->toEqual(new AffectedTests(null, "{$file} changed and is neither a <source> file nor a test"));
})->with([
    'without the prefix' => 'tests/Unit/NewTest.php',
    'under an excluded directory' => 'tests/Unit/Order/OrderFailingTest.php',
    'excluded by its path' => 'tests/Unit/OrderLegacyTest.php',
]);

it('runs the whole suite without a map', function (): void {
    ['root' => $root, 'sources' => $sources, 'testPaths' => $testPaths] = affectedProject();

    expect(AffectedTests::of([$root . '/app/Order.php'], new TestMap(), $sources, $testPaths, $root))
        ->toEqual(new AffectedTests(null, 'this project has no test map yet; a run of the whole suite that passes with no arguments for the runner creates it'));
});

it('runs the whole suite for a source file no test is known to run, view or class', function (string $file): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testPaths' => $testPaths] = affectedProject();

    expect(AffectedTests::of([$root . '/app/Order.php', $root . '/' . $file], $map, $sources, $testPaths, $root))
        ->toEqual(new AffectedTests(null, "no known test runs {$file}"));
})->with(['app/Fresh.php', 'resources/views/home.blade.php']);

it('runs the whole suite when a file that is neither source nor test changes', function (string $file): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testPaths' => $testPaths] = affectedProject();

    expect(AffectedTests::of([$root . '/' . $file], $map, $sources, $testPaths, $root))
        ->toEqual(new AffectedTests(null, "{$file} changed and is neither a <source> file nor a test"));
})->with([
    'configuration' => 'config/app.php',
    'a test support file' => 'tests/Pest.php',
    'a support file under a test directory' => 'tests/Unit/helpers.php',
    'a file beside a test directory with its name as prefix' => 'tests/UnitTest.php',
]);

it('runs the whole suite when a test file the map knows runs a changed source and is gone, renamed since', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testPaths' => $testPaths] = affectedProject();
    rename($root . '/tests/Unit/CartTest.php', $root . '/tests/Unit/BasketTest.php');

    expect(AffectedTests::of([$root . '/app/Order.php'], $map, $sources, $testPaths, $root)->tests)->toBe([$root . '/tests/Unit/OrderTest.php'])
        ->and(AffectedTests::of([$root . '/app/Money.php'], $map, $sources, $testPaths, $root))
        ->toEqual(new AffectedTests(null, "tests/Unit/CartTest.php, which ran app/Money.php, is gone"))
        ->and(AffectedTests::of([$root . '/app/Cart.php', $root . '/tests/Unit/BasketTest.php'], $map, $sources, $testPaths, $root))
        ->toEqual(new AffectedTests(null, "tests/Unit/CartTest.php, which ran app/Cart.php, is gone"));
});

it('runs the whole suite when a file that is not a test was deleted, saying so', function (string $file): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testPaths' => $testPaths] = affectedProject();
    unlink($root . '/' . $file);
    // The source files are those of the scope on disk, which a deleted one is not among.
    $sources = array_values(array_diff($sources, [$root . '/' . $file]));

    expect(AffectedTests::of([$root . '/' . $file], $map, $sources, $testPaths, $root))
        ->toEqual(new AffectedTests(null, "{$file} was deleted"));
})->with([
    'a source file the map knows' => 'app/Order.php',
    'a source file no test is known to run' => 'app/Fresh.php',
    'configuration' => 'config/app.php',
    'a test support file' => 'tests/Pest.php',
]);

it('runs the whole suite for a source file whose code ran outside the tests, though tests are known to run it', function (string $file): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testPaths' => $testPaths] = affectedProject();
    $map = new TestMap($map->sources, ranOutside: [$root . '/' . $file]);

    expect(AffectedTests::of([$root . '/' . $file], $map, $sources, $testPaths, $root))
        ->toEqual(new AffectedTests(null, "{$file} ran outside the tests, in a setUpBeforeClass(), a data provider or the bootstrap"))
        ->and(AffectedTests::of([$root . '/app/Cart.php'], $map, $sources, $testPaths, $root)->tests)->toBe([$root . '/tests/Unit/CartTest.php']);
})->with(['app/Money.php', 'app/Fresh.php']);

it('runs every test file that depends on a changed test file, with the changed one, which declares tests', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testPaths' => $testPaths] = affectedProject();
    file_put_contents($root . '/tests/Unit/OrderTest.php', '<?php class OrderTest {}');
    $map = new TestMap($map->sources, dependencies: [$root . '/tests/Unit/NewTest.php' => [$root . '/tests/Unit/OrderTest.php'], $root . '/tests/Unit/CartTest.php' => [$root . '/tests/Unit/OrderTest.php']]);

    expect(AffectedTests::of([$root . '/tests/Unit/OrderTest.php'], $map, $sources, $testPaths, $root))
        ->toEqual(new AffectedTests([$root . '/tests/Unit/CartTest.php', $root . '/tests/Unit/NewTest.php', $root . '/tests/Unit/OrderTest.php']));
});

it('runs the test files that depend on a changed test file that declares no test the runner can run, and not that one', function (string $code): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testPaths' => $testPaths] = affectedProject();
    file_put_contents($root . '/tests/Unit/BaseTest.php', "<?php {$code}");
    $map = new TestMap($map->sources, dependencies: [$root . '/tests/Unit/OrderTest.php' => [$root . '/tests/Unit/BaseTest.php'], $root . '/tests/Unit/CartTest.php' => []]);

    expect(AffectedTests::of([$root . '/tests/Unit/BaseTest.php'], $map, $sources, $testPaths, $root))
        ->toEqual(new AffectedTests([$root . '/tests/Unit/OrderTest.php']));
})->with([
    'an abstract class' => 'abstract class BaseTest {}',
    'a trait' => 'trait BaseTest {}',
]);

it('runs the whole suite for a changed test file that declares no test the runner can run, on which no known test file depends', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testPaths' => $testPaths] = affectedProject();
    file_put_contents($root . '/tests/Unit/BaseTest.php', '<?php abstract class BaseTest {}');

    expect(AffectedTests::of([$root . '/tests/Unit/OrderTest.php', $root . '/tests/Unit/BaseTest.php'], $map, $sources, $testPaths, $root))
        ->toEqual(new AffectedTests(null, 'tests/Unit/BaseTest.php changed, declares no test the runner can run, and no known test file depends on it'));
});

it('runs the test files that depend on a deleted test file, those still there', function (): void {
    ['root' => $root, 'map' => $map, 'sources' => $sources, 'testPaths' => $testPaths] = affectedProject();
    $map = new TestMap($map->sources, dependencies: [$root . '/tests/Unit/OrderTest.php' => [$root . '/tests/Unit/BaseTest.php'], $root . '/tests/Unit/GoneTest.php' => [$root . '/tests/Unit/BaseTest.php']]);

    expect(AffectedTests::of([$root . '/tests/Unit/BaseTest.php', $root . '/tests/Unit/NewTest.php'], $map, $sources, $testPaths, $root))
        ->toEqual(new AffectedTests([$root . '/tests/Unit/NewTest.php', $root . '/tests/Unit/OrderTest.php']));
});
