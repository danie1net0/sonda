<?php

declare(strict_types=1);

use Sonda\Hits;
use Sonda\PhpUnit\{CollectionWindow, ErroredTestSubscriber, FailedTestSubscriber, FinishTestSubscriber, PreparedSubscriber, StartTestSubscriber};
use PHPUnit\Event\Test\{Errored, Failed, Finished, Prepared, PreparationStarted};
use PHPUnit\Event\Facade;
use PHPUnit\Event\Telemetry\HRTime;
use PHPUnit\Runner\DeprecationCollector\Facade as DeprecationCollector;

/**
 * The event facade of the running suite is sealed, so the window is opened on a fresh one,
 * swapped in for the duration of the call.
 *
 * @return array<class-string, list<object>>
 */
function subscribersRegisteredByOpeningTheWindow(): array
{
    $instance = new ReflectionProperty(Facade::class, 'instance');
    $running = $instance->getValue();
    $fresh = new Facade();
    $instance->setValue(null, $fresh);

    try {
        expect(CollectionWindow::open(false))->toBeTrue();
    } finally {
        $instance->setValue(null, $running);
    }

    $deferring = new ReflectionProperty(Facade::class, 'deferringDispatcher')->getValue($fresh);
    $direct = new ReflectionProperty($deferring, 'dispatcher')->getValue($deferring);

    return new ReflectionProperty($direct, 'subscribers')->getValue($direct);
}

/**
 * Opens the window as the child of an isolated test does, on a fresh event facade, loads a class
 * before and after PHPUnit sets up the events of the child, and gives the subscribers of the
 * dispatcher the child sends its events to, at each of those times.
 *
 * @return array{0: array<class-string, list<object>>, 1: array<class-string, list<object>>, 2: bool} before, after, whether the watch is still registered
 */
function subscribersOfAnIsolatedChild(): array
{
    $instance = new ReflectionProperty(Facade::class, 'instance');
    $running = $instance->getValue();
    $isolation = new ReflectionProperty(DeprecationCollector::class, 'inIsolation');
    $inIsolation = $isolation->getValue();
    $fresh = new Facade();
    $instance->setValue(null, $fresh);

    try {
        expect(CollectionWindow::open(true))->toBeTrue();
        // The watch goes ahead of every other autoloader.
        $watch = spl_autoload_functions()[0];

        class_exists('Sonda\\Missing\\BeforeIsolation');
        $collecting = $fresh->initForIsolation(HRTime::fromSecondsAndNanoseconds(0, 0));
        $before = isolatedSubscribers($collecting);

        class_exists('Sonda\\Missing\\AfterIsolation');
        $after = isolatedSubscribers($collecting);
        $stillWatching = in_array($watch, spl_autoload_functions(), true);
    } finally {
        $instance->setValue(null, $running);
        $isolation->setValue(null, $inIsolation);
    }

    $result = [];
    $result[] = $before;
    $result[] = $after;
    $result[] = $stillWatching;

    return $result;
}

/** @return array<class-string, list<object>> */
function isolatedSubscribers(object $collecting): array
{
    $direct = new ReflectionProperty($collecting, 'isolatedDirectDispatcher')->getValue($collecting);

    return new ReflectionProperty($direct, 'subscribers')->getValue($direct);
}

it('collects per test and subscribes to the start, the preparation, the failure and the end of each test', function (): void {
    $subscribers = subscribersRegisteredByOpeningTheWindow();

    expect(Hits::$perTest)->toBeTrue()
        ->and($subscribers)->toHaveKeys([PreparationStarted::class, Prepared::class, Failed::class, Errored::class, Finished::class])
        ->and($subscribers[Failed::class])->toHaveCount(1)
        ->and($subscribers[Failed::class][0])->toBeInstanceOf(FailedTestSubscriber::class)
        ->and($subscribers[Errored::class])->toHaveCount(1)
        ->and($subscribers[Errored::class][0])->toBeInstanceOf(ErroredTestSubscriber::class)
        ->and($subscribers[PreparationStarted::class])->toHaveCount(1)
        ->and($subscribers[PreparationStarted::class][0])->toBeInstanceOf(StartTestSubscriber::class)
        ->and($subscribers[Prepared::class])->toHaveCount(1)
        ->and($subscribers[Prepared::class][0])->toBeInstanceOf(PreparedSubscriber::class)
        ->and($subscribers[Finished::class])->toHaveCount(1)
        ->and($subscribers[Finished::class][0])->toBeInstanceOf(FinishTestSubscriber::class);
});

it('subscribes, in the child of an isolated test, to the events PHPUnit sets up there, at the first class loaded after them', function (): void {
    [$before, $after, $stillWatching] = subscribersOfAnIsolatedChild();

    expect(Hits::$perTest)->toBeTrue()
        ->and($before)->not->toHaveKeys([PreparationStarted::class, Finished::class])
        ->and($after)->toHaveKeys([PreparationStarted::class, Prepared::class, Failed::class, Errored::class, Finished::class])
        ->and($after[PreparationStarted::class][0])->toBeInstanceOf(StartTestSubscriber::class)
        ->and($after[Prepared::class][0])->toBeInstanceOf(PreparedSubscriber::class)
        ->and($after[Failed::class][0])->toBeInstanceOf(FailedTestSubscriber::class)
        ->and($after[Errored::class][0])->toBeInstanceOf(ErroredTestSubscriber::class)
        ->and($after[Finished::class])->toHaveCount(1)
        ->and($after[Finished::class][0])->toBeInstanceOf(FinishTestSubscriber::class)
        ->and($stillWatching)->toBeFalse();
});

it('counts nothing in a process whose events are already sealed, which runs no tests', function (): void {
    // Hit before the window: outside a test, it must not count.
    Hits::$current['f'] = [0 => 1];

    expect(CollectionWindow::open(false))->toBeFalse()
        ->and(Hits::$perTest)->toBeTrue()
        ->and(Hits::collected())->toBe([]);
});
