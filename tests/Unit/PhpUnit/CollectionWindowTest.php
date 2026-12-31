<?php

declare(strict_types=1);

use Sonda\PhpUnit\{AbortRunSubscriber, CollectionWindow, ErroredTestSubscriber, FailedTestSubscriber, FinishChildProcessSubscriber, FinishRetriedTestSubscriber, FinishTestSubscriber, IncompleteTestSubscriber, PreparedSubscriber, RiskyTestSubscriber, SkippedTestSubscriber, StartChildProcessSubscriber, StartRetriedTestSubscriber, StartTestSubscriber};
use PHPUnit\Event\Test\{ConsideredRisky, Errored, Failed, Finished, MarkedIncomplete, Prepared, PreparationStarted, Skipped};
use PHPUnit\Event\TestSuite\{Finished as SuiteFinished, Started};
use PHPUnit\Event\TestRunner\{ChildProcessFinished, ChildProcessStarted, ExecutionAborted};
use PHPUnit\Event\Facade;
use PHPUnit\Event\Telemetry\HRTime;
use PHPUnit\Runner\DeprecationCollector\Facade as DeprecationCollector;

/**
 * The event facade of the running suite is sealed, so the window is opened on a fresh one, sealed
 * or not, swapped in for the duration of the call.
 *
 * @return array{0: bool, 1: array<class-string, list<object>>, 2: array<class-string, list<object>>} whether the window opened, the subscribers of the fresh facade then, and those it tells of the events it collects
 */
function openingTheWindowOnAFreshFacade(bool $sealed): array
{
    $instance = new ReflectionProperty(Facade::class, 'instance');
    $running = $instance->getValue();
    $fresh = new Facade();
    $instance->setValue(null, $fresh);

    try {
        if ($sealed) {
            $fresh->seal();
        }

        $opened = CollectionWindow::open(false, static function (): never {
            throw new LogicException('Only the child of an isolated test begins a test of its own.');
        });
    } finally {
        $instance->setValue(null, $running);
    }

    $deferring = new ReflectionProperty(Facade::class, 'deferringDispatcher')->getValue($fresh);
    $direct = new ReflectionProperty($deferring, 'dispatcher')->getValue($deferring);

    $result = [];
    $result[] = $opened;
    $result[] = new ReflectionProperty($direct, 'subscribers')->getValue($direct);
    $result[] = collectedEventsSubscribers($deferring);

    return $result;
}

/**
 * The subscribers told of the events PHPUnit collects, none before 13.4, whose deferring
 * dispatcher has no dispatcher of its own for them.
 *
 * @return array<class-string, list<object>>
 */
function collectedEventsSubscribers(object $deferring): array
{
    if (! property_exists($deferring, 'collectedEventsDispatcher')) {
        return [];
    }

    $collected = new ReflectionProperty($deferring, 'collectedEventsDispatcher')->getValue($deferring);

    return new ReflectionProperty($collected, 'subscribers')->getValue($collected);
}

/**
 * The kind of each subscriber of sonda's, by the event it is told of, as a dispatcher holds them:
 * PHPUnit registers some of its own in the child of an isolated test.
 *
 * @param array<class-string, list<object>> $subscribers
 *
 * @return array<class-string, list<class-string>>
 */
function subscriberClasses(array $subscribers): array
{
    $classes = [];

    foreach ($subscribers as $event => $ofTheEvent) {
        $ours = array_values(array_filter(array_map(get_class(...), $ofTheEvent), static fn (string $class): bool => str_starts_with($class, 'Sonda\\')));

        if ($ours !== []) {
            $classes[$event] = $ours;
        }
    }

    return $classes;
}

/** @return array<class-string, list<class-string>> the subscriber each event has */
function everySubscriber(): array
{
    $subscribers = [];
    $subscribers[Started::class] = [StartRetriedTestSubscriber::class];
    $subscribers[PreparationStarted::class] = [StartTestSubscriber::class];
    $subscribers[Prepared::class] = [PreparedSubscriber::class];
    $subscribers[Failed::class] = [FailedTestSubscriber::class];
    $subscribers[Errored::class] = [ErroredTestSubscriber::class];
    $subscribers[MarkedIncomplete::class] = [IncompleteTestSubscriber::class];
    $subscribers[Skipped::class] = [SkippedTestSubscriber::class];
    $subscribers[ConsideredRisky::class] = [RiskyTestSubscriber::class];
    $subscribers[Finished::class] = [FinishTestSubscriber::class];
    $subscribers[SuiteFinished::class] = [FinishRetriedTestSubscriber::class];
    $subscribers[ChildProcessStarted::class] = [StartChildProcessSubscriber::class];
    $subscribers[ChildProcessFinished::class] = [FinishChildProcessSubscriber::class];
    $subscribers[ExecutionAborted::class] = [AbortRunSubscriber::class];

    return $subscribers;
}

/**
 * Opens the window as the child of an isolated test does, on a fresh event facade, loads a class
 * before and after PHPUnit sets up the events of the child, and gives whether the watch is still
 * registered after the first, the subscribers of the dispatcher the child sends its events to after
 * the second, and whether the watch is still registered then.
 *
 * @return array{0: bool, 1: array<class-string, list<object>>, 2: bool, 3: array<class-string, list<object>>, 4: array{0: int, 1: int}} whether the watch waits through a class loaded before, the subscribers after, whether the watch is still registered, the subscribers of the facade the child replaces, how many times the test began before and after
 */
function subscribersOfAnIsolatedChild(): array
{
    $instance = new ReflectionProperty(Facade::class, 'instance');
    $running = $instance->getValue();
    $isolation = new ReflectionProperty(DeprecationCollector::class, 'inIsolation');
    $inIsolation = $isolation->getValue();
    $fresh = new Facade();
    $instance->setValue(null, $fresh);
    $autoloaders = spl_autoload_functions();
    $began = 0;

    try {
        expect(CollectionWindow::open(true, static function () use (&$began): void {
            $began++;
        }))->toBeTrue();
        // The watch goes ahead of every other autoloader.
        $watch = spl_autoload_functions()[0];

        class_exists('Sonda\\Missing\\BeforeIsolation');
        $waitingBefore = in_array($watch, spl_autoload_functions(), true);
        $collecting = $fresh->initForIsolation(HRTime::fromSecondsAndNanoseconds(0, 0));
        $beganBefore = $began;

        class_exists('Sonda\\Missing\\AfterIsolation');
        class_exists('Sonda\\Missing\\LaterStill');
        $after = isolatedSubscribers($collecting);
        $stillWatching = in_array($watch, spl_autoload_functions(), true);
        $deferring = new ReflectionProperty(Facade::class, 'deferringDispatcher')->getValue($fresh);
        $direct = new ReflectionProperty($deferring, 'dispatcher')->getValue($deferring);
        $onTheFacade = new ReflectionProperty($direct, 'subscribers')->getValue($direct);
    } finally {
        $instance->setValue(null, $running);
        $isolation->setValue(null, $inIsolation);

        // A watch left behind would answer every class the suite loads next, against its events.
        foreach (spl_autoload_functions() as $autoloader) {
            if (! in_array($autoloader, $autoloaders, true)) {
                spl_autoload_unregister($autoloader);
            }
        }
    }

    $result = [];
    $result[] = $waitingBefore;
    $result[] = $after;
    $result[] = $stillWatching;
    $result[] = $onTheFacade;
    $result[] = [$beganBefore, $began];

    return $result;
}

/** @return array<class-string, list<object>> */
function isolatedSubscribers(object $collecting): array
{
    $direct = new ReflectionProperty($collecting, 'isolatedDirectDispatcher')->getValue($collecting);

    return new ReflectionProperty($direct, 'subscribers')->getValue($direct);
}

it('subscribes to the start, the preparation, the outcome and the end of each test, to the start and the end of the attempts of a retried one, and to those of each child process', function (): void {
    [$opened, $subscribers] = openingTheWindowOnAFreshFacade(false);

    expect($opened)->toBeTrue()
        ->and(subscriberClasses($subscribers))->toBe(everySubscriber());
});

it('subscribes to the events of each attempt of a retried test as PHPUnit collects them, where PHPUnit tells of them', function (): void {
    [, , $collected] = openingTheWindowOnAFreshFacade(false);

    expect(subscriberClasses($collected))->toBe(everySubscriber());
})->skip(! method_exists(Facade::class, 'registerSubscribersForCollectedEvents'), 'Only PHPUnit 13.4.2 and later tell of the events they collect.');

it('subscribes, in the child of an isolated test, to the events PHPUnit sets up there, at the first class loaded after them', function (): void {
    [$waitingBefore, $after, $stillWatching, $onTheFacade, $began] = subscribersOfAnIsolatedChild();

    // A class loaded before PHPUnit sets up the events of the child leaves the watch waiting.
    expect($waitingBefore)->toBeTrue()
        ->and(subscriberClasses($after))->toBe(everySubscriber())
        ->and($stillWatching)->toBeFalse()
        ->and($onTheFacade)->not->toHaveKeys([PreparationStarted::class, Finished::class])
        ->and($began)->toBe([0, 1]);
});

it('counts nothing in a process whose events are already sealed, which runs no tests', function (): void {
    [$opened, $subscribers, $collected] = openingTheWindowOnAFreshFacade(true);

    // With no subscriber, no test of the process starts or finishes a window of its own.
    expect($opened)->toBeFalse()
        ->and($subscribers)->toBe([])
        ->and($collected)->toBe([]);
});
