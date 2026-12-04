<?php

declare(strict_types=1);

use Sonda\Project\TestFiles;

/** A directory with the files given, made empty, under a fresh temporary root, which it gives. */
function directoryWithFiles(string ...$files): string
{
    $root = TemporaryDirectory::create();

    foreach ($files as $file) {
        if (! is_dir(dirname($root . '/' . $file))) {
            mkdir(dirname($root . '/' . $file), 0777, true);
        }

        touch($root . '/' . $file);
    }

    return $root;
}

it('lists the test files under the directories of the suites, by their prefix and suffix, sorted', function (): void {
    $root = directoryWithFiles('tests/Unit/OrderTest.php', 'tests/Unit/Deep/CartTest.php', 'tests/Unit/helpers.php', 'tests/Unit/OrderSpec.php', 'tests/Feature/ShopTest.php', 'tests/Feature/OrderShopTest.php');
    $testPaths = [[$root . '/tests/Unit', '', 'Test.php', []], [$root . '/tests/Feature', 'Order', 'Test.php', []]];

    expect(TestFiles::in($testPaths))->toBe([$root . '/tests/Feature/OrderShopTest.php', $root . '/tests/Unit/Deep/CartTest.php', $root . '/tests/Unit/OrderTest.php']);
});

it('lists the files a suite lists alone, and each test file once', function (): void {
    $root = directoryWithFiles('tests/smoke.php', 'tests/Unit/OrderTest.php');
    $testPaths = [[$root . '/tests/smoke.php', '', '', []], [$root . '/tests/Unit', '', 'Test.php', []], [$root . '/tests', '', 'Test.php', []]];

    expect(TestFiles::in($testPaths))->toBe([$root . '/tests/Unit/OrderTest.php', $root . '/tests/smoke.php']);
});

it('leaves out what a suite excludes, a directory or a file', function (): void {
    $root = directoryWithFiles('tests/OrderTest.php', 'tests/Legacy/CartTest.php', 'tests/OldTest.php');
    $testPaths = [[$root . '/tests', '', 'Test.php', [$root . '/tests/Legacy', $root . '/tests/OldTest.php']]];

    expect(TestFiles::in($testPaths))->toBe([$root . '/tests/OrderTest.php']);
});

it('lists none for no suite', function (): void {
    expect(TestFiles::in([]))->toBe([]);
});

it('tells whether a path is a test file of the suites', function (string $file, bool $isTest): void {
    $root = '/project';
    $testPaths = [[$root . '/tests/Unit', 'Order', 'Test.php', [$root . '/tests/Unit/Legacy', $root . '/tests/Unit/OrderOldTest.php']], [$root . '/tests/smoke.php', '', '', []]];

    expect(TestFiles::contains($root . '/' . $file, $testPaths))->toBe($isTest);
})->with([
    'with the prefix and the suffix' => ['tests/Unit/OrderEditTest.php', true],
    'deeper down' => ['tests/Unit/Deep/OrderEditTest.php', true],
    'listed alone' => ['tests/smoke.php', true],
    'without the prefix' => ['tests/Unit/CartTest.php', false],
    'without the suffix' => ['tests/Unit/OrderHelper.php', false],
    'the prefix only on its directory' => ['tests/Unit/Order/CartTest.php', false],
    'beside the directory, with its name as prefix' => ['tests/UnitOrderTest.php', false],
    'under an excluded directory' => ['tests/Unit/Legacy/OrderEditTest.php', false],
    'excluded by its path' => ['tests/Unit/OrderOldTest.php', false],
]);
