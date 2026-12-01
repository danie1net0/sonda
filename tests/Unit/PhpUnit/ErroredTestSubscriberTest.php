<?php

declare(strict_types=1);

use Sonda\Hits;
use Sonda\PhpUnit\ErroredTestSubscriber;
use PHPUnit\Event\Test\Errored;
use PHPUnit\Framework\Assert;
use PHPUnit\Metadata\{Metadata, MetadataCollection};
use PHPUnit\Event\Code\{TestDox, TestMethod};
use PHPUnit\Event\TestData\TestDataCollection;
use Tests\Fixtures\Sizes\UnsizedTest;

/** A test method of UnsizedTest, with the metadata given. */
function erroringTest(Metadata ...$metadata): TestMethod
{
    return new TestMethod(UnsizedTest::class, 'test_it', '/project/tests/UnsizedTest.php', 1, new TestDox(UnsizedTest::class, 'test_it', 'test_it'), MetadataCollection::fromArray($metadata), TestDataCollection::fromArray([]));
}

it('marks a test that errored as failed, and as errored', function (): void {
    $test = testMethod(UnsizedTest::class);

    new ErroredTestSubscriber()->notify(testEvent(Errored::class, $test));

    expect(Hits::$failed)->toBe([$test->id() => true])
        ->and(Hits::errored($test->id()))->toBeTrue();
});

it('leaves the end of a prepared test that errored to PHPUnit, which finishes it', function (): void {
    $test = erroringTest();
    Hits::startTest($test->id());
    Hits::prepareTest($test->id());
    Hits::$current = ['abc' => [1 => 1]];

    new ErroredTestSubscriber()->notify(testEvent(Errored::class, $test));

    expect(Hits::tests()->records)->toBe([])
        ->and(Hits::$current)->toBe(['abc' => [1 => 1]]);
});

it('ends a test whose setUp() errored after an assertion, which PHPUnit never finishes, with what it ran counted', function (): void {
    $test = erroringTest();
    Hits::startTest($test->id());
    Hits::$current['abc'] = [1 => 1];
    // The assertion of its setUp(), which PHPUnit counts for the test.
    Assert::assertTrue(true);

    new ErroredTestSubscriber()->notify(testEvent(Errored::class, $test));

    expect(Hits::collected())->toBe(['abc' => [1 => 1]])
        ->and(Hits::tests()->records[$test->id()][2])->toBeFalse()
        ->and(Hits::tests()->records[$test->id()][5])->toBeTrue()
        ->and(recordsOf(Hits::tests())[$test->id()][0])->toBe(new ReflectionClass(UnsizedTest::class)->getFileName())
        ->and(recordsOf(Hits::tests())[$test->id()][4])->toBe(['abc' => pack('V', 1)]);
});

it('ends a test whose setUp() errored before any assertion with what it ran left out, which PHPUnit considers risky', function (): void {
    $test = erroringTest();
    Hits::startTest($test->id());
    Hits::$current['abc'] = [1 => 1];
    Assert::resetCount();

    new ErroredTestSubscriber()->notify(testEvent(Errored::class, $test));

    expect(Hits::collected())->toBe([])
        ->and(Hits::tests()->records[$test->id()][5])->toBeFalse()
        ->and(recordsOf(Hits::tests())[$test->id()][4])->toBe(['abc' => pack('V', 1)]);
});

it('counts what ran for a test whose setUp() errored before any assertion when it is not expected to perform any', function (): void {
    $test = erroringTest(Metadata::doesNotPerformAssertionsOnMethod());
    Hits::startTest($test->id());
    Hits::$current['abc'] = [1 => 1];
    Assert::resetCount();

    new ErroredTestSubscriber()->notify(testEvent(Errored::class, $test));

    expect(Hits::collected())->toBe(['abc' => [1 => 1]])
        ->and(Hits::tests()->records[$test->id()][5])->toBeTrue();
});

it('leaves to the child of an isolated test the end of the test whose setUp() errored there', function (): void {
    $test = erroringTest();
    Hits::startChildProcess();
    Hits::startTest($test->id());

    new ErroredTestSubscriber()->notify(testEvent(Errored::class, $test));

    expect(Hits::tests()->records)->toBe([]);
});

it('records as covering nothing a test that PHPUnit reports errored in the parent of an isolated test, with none of the events of the child', function (): void {
    $test = erroringTest();
    Hits::startChildProcess();
    Hits::$current['abc'] = [1 => 1];

    new ErroredTestSubscriber()->notify(testEvent(Errored::class, $test));

    expect(Hits::collected())->toBe([])
        ->and(Hits::tests()->records[$test->id()][2])->toBeFalse()
        ->and(Hits::tests()->records[$test->id()][5])->toBeFalse()
        ->and(recordsOf(Hits::tests())[$test->id()][4])->toBe([]);
});
