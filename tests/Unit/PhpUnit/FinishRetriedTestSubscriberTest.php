<?php

declare(strict_types=1);

use Sonda\Hits;
use Sonda\PhpUnit\FinishRetriedTestSubscriber;
use PHPUnit\Event\Code\TestCollection;
use PHPUnit\Event\TestSuite\{Finished, TestSuite, TestSuiteForRetriedTestMethod, TestSuiteForTestClass};

/** The event of a suite that ends, without the telemetry the subscriber never reads. */
function suiteFinished(TestSuite $suite): Finished
{
    $event = new ReflectionClass(Finished::class)->newInstanceWithoutConstructor();
    new ReflectionProperty(Finished::class, 'testSuite')->setValue($event, $suite);

    return $event;
}

it('forgets the window of a retried test whose suite ends with no attempt started: the next test opens its own', function (): void {
    Hits::$current = ['abc' => []];
    Hits::startRetriedTest();
    Hits::$current['abc'][1] = 1;
    $suite = new TestSuiteForRetriedTestMethod('Tests\\OrderTest::test_total', 1, TestCollection::fromArray([]), 'Tests\\OrderTest', 'test_total', '/tests/OrderTest.php', 12, false, 2);

    new FinishRetriedTestSubscriber()->notify(suiteFinished($suite));
    Hits::startTest('Tests\\OtherTest::test_it');

    expect(Hits::$current['abc'])->toBe([]);
})->skip(! class_exists(TestSuiteForRetriedTestMethod::class), 'Only PHPUnit 13 retries a test.');

it('leaves the window alone as any other suite ends', function (): void {
    Hits::$current = ['abc' => []];
    Hits::startRetriedTest();
    Hits::$current['abc'][1] = 1;
    // Built without its constructor, whose parameters differ from PHPUnit 11 and 12 to 13: the subscriber reads its type alone.
    $suite = new ReflectionClass(TestSuiteForTestClass::class)->newInstanceWithoutConstructor();

    new FinishRetriedTestSubscriber()->notify(suiteFinished($suite));
    Hits::startTest('Tests\\OrderTest::test_total');

    expect(Hits::$current['abc'])->toBe([1 => 1]);
});
