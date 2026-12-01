<?php

declare(strict_types=1);

use Sonda\Hits;
use Sonda\PhpUnit\RiskyTestSubscriber;
use PHPUnit\Event\Test\ConsideredRisky;
use Tests\Fixtures\Sizes\UnsizedTest;

/** PHPUnit considering a test risky, without the telemetry the subscriber never reads. */
function consideredRisky(string $message): ConsideredRisky
{
    $event = testEvent(ConsideredRisky::class, testMethod(UnsizedTest::class));
    new ReflectionProperty(ConsideredRisky::class, 'message')->setValue($event, $message);

    return $event;
}

it('leaves out the coverage of a test that PHPUnit considers risky before it stops collecting', function (string $message): void {
    $event = consideredRisky($message);
    Hits::startTest($event->test()->id());
    Hits::$current = ['abc' => [1 => 1]];

    new RiskyTestSubscriber()->notify($event);
    Hits::finishTest($event->test()->id(), '/tests/UnsizedTest.php', 'unknown');

    expect(Hits::collected())->toBe([])
        ->and(Hits::tests()->records[$event->test()->id()][5])->toBeFalse();
})->with([
    'no assertions' => ['This test did not perform any assertions'],
    'no coverage target' => ['This test does not define a code coverage target but is expected to do so'],
    'aborted at its time limit' => ['This test was aborted after 1 second'],
    'code outside its coverage targets' => ["This test executed code that is not listed as code to be covered or used:\n- App\\Order::total"],
]);

it('keeps the coverage of a test that PHPUnit considers risky for what it finds once it stopped collecting', function (string $message): void {
    $event = consideredRisky($message);
    Hits::startTest($event->test()->id());
    Hits::$current = ['abc' => [1 => 1]];

    new RiskyTestSubscriber()->notify($event);
    Hits::finishTest($event->test()->id(), '/tests/UnsizedTest.php', 'unknown');

    expect(Hits::collected())->toBe(['abc' => [1 => 1]])
        ->and(Hits::tests()->records[$event->test()->id()][5])->toBeTrue();
})->with([
    'output' => ['Test code or tested code printed unexpected output: done'],
    'assertions it was not expected to perform' => ['This test is not expected to perform assertions but performed 1 assertion'],
    // Only the start of a message tells.
    'a message that names another' => ['Risky: This test did not perform any assertions'],
]);
