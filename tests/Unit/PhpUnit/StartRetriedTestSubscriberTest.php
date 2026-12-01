<?php

declare(strict_types=1);

use Sonda\Hits;
use Sonda\PhpUnit\StartRetriedTestSubscriber;
use PHPUnit\Event\Code\TestCollection;
use PHPUnit\Event\TestSuite\{Started, TestSuite, TestSuiteForRetriedTestMethod, TestSuiteForTestClass};

/** The event of a suite that starts, without the telemetry the subscriber never reads. */
function suiteStarted(TestSuite $suite): Started
{
    $event = new ReflectionClass(Started::class)->newInstanceWithoutConstructor();
    new ReflectionProperty(Started::class, 'testSuite')->setValue($event, $suite);

    return $event;
}

it('opens the window of a test that PHPUnit retries as the suite of its attempts starts, for the test that starts after them', function (): void {
    Hits::$current = ['abc' => [1 => 1]];
    $suite = new TestSuiteForRetriedTestMethod('Tests\\OrderTest::test_total', 1, TestCollection::fromArray([]), 'Tests\\OrderTest', 'test_total', '/tests/OrderTest.php', 12, false, 2);

    new StartRetriedTestSubscriber()->notify(suiteStarted($suite));
    $window = Hits::$current['abc'];
    // The attempts, then the events of the last one.
    Hits::$current['abc'][2] = 1;
    Hits::startTest('Tests\\OrderTest::test_total (attempt 2 of 2)');
    Hits::finishTest('Tests\\OrderTest::test_total (attempt 2 of 2)', '/tests/OrderTest.php', 'unknown');

    expect($window)->toBe([])
        ->and(recordsOf(Hits::tests())['Tests\\OrderTest::test_total (attempt 2 of 2)'][4])->toBe(['abc' => pack('V', 2)]);
})->skip(! class_exists(TestSuiteForRetriedTestMethod::class), 'Only PHPUnit 13 retries a test.');

it('leaves the window alone as any other suite starts', function (): void {
    Hits::$current = ['abc' => [1 => 1]];
    // Built without its constructor, whose parameters differ from PHPUnit 11 and 12 to 13: the subscriber reads its type alone.
    $suite = new ReflectionClass(TestSuiteForTestClass::class)->newInstanceWithoutConstructor();

    new StartRetriedTestSubscriber()->notify(suiteStarted($suite));

    expect(Hits::$current)->toBe(['abc' => [1 => 1]]);
});
