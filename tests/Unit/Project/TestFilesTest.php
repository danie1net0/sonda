<?php

declare(strict_types=1);

use SebastianBergmann\FileIterator\Facade;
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

it('leaves out the test files under a hidden directory, as PHPUnit does', function (): void {
    $root = directoryWithFiles('tests/Unit/OrderTest.php', 'tests/Unit/.old/OldOrderTest.php', 'tests/Unit/.old/Deep/OlderOrderTest.php');

    expect(TestFiles::in([[$root . '/tests', '', 'Test.php', []]]))->toBe([$root . '/tests/Unit/OrderTest.php']);
});

it('lists the test files under a linked directory by their real paths, the ones PHP names them by once loaded', function (): void {
    // PHPUnit leaves out a file a link leads to outside the directory of the suite when a folder of
    // its real path is hidden, as one of a TMPDIR of /tmp/.cache would be.
    $root = TemporaryDirectory::visible();
    mkdir($root . '/tests');
    mkdir($root . '/shared');
    touch($root . '/tests/OrderTest.php');
    touch($root . '/shared/CartTest.php');
    symlink($root . '/shared', $root . '/tests/Shared');

    expect(TestFiles::in([[$root . '/tests', '', 'Test.php', []]]))->toBe([$root . '/shared/CartTest.php', $root . '/tests/OrderTest.php']);
});

/**
 * What a listing of files gives, or the class of what it throws.
 *
 * @param Closure(): list<string> $listing
 *
 * @return list<string>|string
 */
function listingOutcome(Closure $listing): array|string
{
    try {
        return $listing();
    } catch (UnexpectedValueException $unexpectedValueException) {
        return $unexpectedValueException::class;
    }
}

it('treats a directory that cannot be read as the file iterator of the PHPUnit of the project does', function (): void {
    $root = directoryWithFiles('tests/OrderTest.php', 'tests/Locked/CartTest.php');
    chmod($root . '/tests/Locked', 0o000);

    try {
        $listed = listingOutcome(static fn (): array => TestFiles::in([[$root . '/tests', '', 'Test.php', []]]));
        $listedByPhpUnit = listingOutcome(static fn (): array => new Facade()->getFilesAsArray($root . '/tests', 'Test.php'));
    } finally {
        chmod($root . '/tests/Locked', 0o755);
    }

    expect($listed)->toBe($listedByPhpUnit);
});

it('lists none for no suite', function (): void {
    expect(TestFiles::in([]))->toBe([]);
});

it('tells whether a test file declares tests the runner can run under it', function (string $code, bool $declaresTests): void {
    $path = TemporaryDirectory::create() . '/OrderTest.php';
    file_put_contents($path, $code);

    expect(TestFiles::declaresTests($path))->toBe($declaresTests);
})->with([
    'a class' => ['<?php namespace Tests; use PHPUnit\Framework\TestCase; final class OrderTest extends TestCase {}', true],
    'a class beside an abstract one' => ['<?php abstract class BaseTest {} class OrderTest extends BaseTest {}', true],
    'a class declared in a condition' => ['<?php if (! class_exists(OrderTest::class)) { class OrderTest {} }', true],
    'no class, as a Pest file' => ["<?php it('totals', function () { expect(1)->toBe(1); });", true],
    'only an anonymous class, as a Pest file may hold' => ["<?php it('totals', function () { \$order = new class {}; });", true],
    'nothing that parses, for the runner to report' => ['<?php final class OrderTest {', true],
    'an abstract class' => ['<?php abstract class OrderTest {}', false],
    'an abstract class that makes an anonymous one' => ['<?php abstract class OrderTest { protected function order(): object { return new class {}; } }', false],
    'a trait' => ['<?php trait OrderTest {}', false],
    'an interface' => ['<?php interface OrderTest {}', false],
    'an enum' => ['<?php enum OrderTest {}', false],
    'calls of a Pest file before an enum' => ["<?php it('opens', function () { expect(Status::Open)->not->toBeNull(); }); enum Status { case Open; }", true],
    'calls of a Pest file beside an enum' => ["<?php enum Status { case Open; } it('opens', function () { expect(Status::Open)->not->toBeNull(); });", true],
    'calls of a Pest file in a namespace, beside a trait and an interface' => ["<?php namespace Tests; trait Opens {} interface Opened {} test('opens', function () { expect(true)->toBeTrue(); });", true],
    'a call beside an abstract class' => ["<?php abstract class OrderTest {} uses(OrderTest::class);", true],
    'an abstract class in a namespace with only declarations around it' => ['<?php declare(strict_types=1); namespace Tests; use PHPUnit\Framework\TestCase; const LIMIT = 3; function helper(): void {} abstract class OrderTest extends TestCase {}', false],
    'an abstract class after a require' => ["<?php require_once __DIR__ . '/bootstrap.php'; abstract class OrderTest {}", false],
]);
