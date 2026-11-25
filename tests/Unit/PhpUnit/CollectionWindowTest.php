<?php

declare(strict_types=1);

use Sonda\PhpUnit\{CollectionWindow, ErroredTestSubscriber, FailedTestSubscriber, FinishTestSubscriber, PreparedSubscriber, StartRetriedTestSubscriber, StartTestSubscriber};
use PHPUnit\Event\Test\{Errored, Failed, Finished, Prepared, PreparationStarted};
use PHPUnit\Event\TestSuite\Started;
use PHPUnit\Event\Facade;
use PHPUnit\Event\Telemetry\HRTime;
use PHPUnit\Runner\DeprecationCollector\Facade as DeprecationCollector;

/**
 * The event facade of the running suite is sealed, so the window is opened on a fresh one, sealed
 * or not, swapped in for the duration of the call.
 *
 * @return array{0: bool, 1: array<class-string, list<object>>} whether the window opened, and the subscribers of the fresh facade then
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

        $opened = CollectionWindow::open(false, static function (): void {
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

    return $result;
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

it('subscribes to the start, the preparation, the failure and the end of each test, and to the start of the attempts of a retried one', function (): void {
    [$opened, $subscribers] = openingTheWindowOnAFreshFacade(false);

    expect($opened)->toBeTrue()
        ->and($subscribers)->toHaveKeys([Started::class, PreparationStarted::class, Prepared::class, Failed::class, Errored::class, Finished::class])
        ->and($subscribers[Started::class])->toHaveCount(1)
        ->and($subscribers[Started::class][0])->toBeInstanceOf(StartRetriedTestSubscriber::class)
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
    [$waitingBefore, $after, $stillWatching, $onTheFacade, $began] = subscribersOfAnIsolatedChild();

    // A class loaded before PHPUnit sets up the events of the child leaves the watch waiting.
    expect($waitingBefore)->toBeTrue()
        ->and($after)->toHaveKeys([Started::class, PreparationStarted::class, Prepared::class, Failed::class, Errored::class, Finished::class])
        ->and($after[Started::class][0])->toBeInstanceOf(StartRetriedTestSubscriber::class)
        ->and($after[PreparationStarted::class][0])->toBeInstanceOf(StartTestSubscriber::class)
        ->and($after[Prepared::class][0])->toBeInstanceOf(PreparedSubscriber::class)
        ->and($after[Failed::class][0])->toBeInstanceOf(FailedTestSubscriber::class)
        ->and($after[Errored::class][0])->toBeInstanceOf(ErroredTestSubscriber::class)
        ->and($after[Finished::class])->toHaveCount(1)
        ->and($after[Finished::class][0])->toBeInstanceOf(FinishTestSubscriber::class)
        ->and($stillWatching)->toBeFalse()
        ->and($onTheFacade)->not->toHaveKeys([PreparationStarted::class, Finished::class])
        ->and($began)->toBe([0, 1]);
});

it('counts nothing in a process whose events are already sealed, which runs no tests', function (): void {
    [$opened, $subscribers] = openingTheWindowOnAFreshFacade(true);

    // With no subscriber, no test of the process starts or finishes a window of its own.
    expect($opened)->toBeFalse()
        ->and($subscribers)->toBe([]);
});
