<?php

declare(strict_types=1);

namespace Sonda\PhpUnit;

use Closure;
use ReflectionProperty;
use PHPUnit\Event\{DirectDispatcher, Emitter, EventFacadeIsSealedException, Facade, Subscriber};

use function in_array;

/**
 * Only counts probes hit while a test runs: the window PHPUnit gives Xdebug. Also prepares the
 * Blade views once a test has booted the Laravel application.
 *
 * Opened from the bootstrap, which PHPUnit and every ParaTest worker run before sealing their
 * event facade. An extension would not do: ParaTest does not pass `--extension` to its workers.
 * The event facade is internal to PHPUnit: sonda supports the PHPUnit 11 to 13 it is tested on.
 */
final class CollectionWindow
{
    /**
     * How the subscribers register, by whether PHPUnit tells of the events it collects as it
     * collects them. PHPUnit 13 holds back the events of each attempt of a retried test while the
     * attempt runs, and sends those of the last one once all ran; since 13.4.2 it also tells the
     * subscribers registered for collected events of each event of an attempt as the attempt runs.
     * Registered there too, they give each attempt a window of its own, as PHPUnit's own coverage
     * does, and prepare the views in time for the first attempt that renders one.
     */
    private const array REGISTRATIONS = [['registerSubscribers'], ['registerSubscribers', 'registerSubscribersForCollectedEvents']];

    /**
     * @param bool    $inIsolation    whether this process is the child that PHPUnit starts to run one
     *                                test in a process of its own (`processIsolation`, `#[RunInSeparateProcess]`)
     * @param Closure $whenTestBegins what the child of an isolated test does once PHPUnit is about
     *                                to run the test, after what it loads before it
     *
     * @return bool whether this process runs tests: the parallel orchestrator does not
     */
    public static function open(bool $inIsolation, Closure $whenTestBegins): bool
    {
        if ($inIsolation) {
            self::openInIsolation(Facade::emitter(), $whenTestBegins);

            return true;
        }

        $facade = Facade::instance();

        try {
            // A lookup, not a condition: each test run sees one version, and a branch would show one side
            // untested. The answer is the index, false 0 and true 1.
            foreach (self::REGISTRATIONS[in_array('registerSubscribersForCollectedEvents', get_class_methods($facade), true)] as $registration) {
                $facade->{$registration}(...self::subscribers());
            }
        } catch (EventFacadeIsSealedException) {
            // The parallel orchestrator loads the bootstrap after sealing, and runs no tests:
            // with the window never opened, nothing it executes counts as covered.
            return false;
        }

        return true;
    }

    /**
     * The child of an isolated test runs the bootstrap before PHPUnit sets up its events anew,
     * with a dispatcher that knows none of the subscribers registered before, and the events of
     * the test reach the parent only after the child is gone. The subscribers join the new
     * dispatcher at the first class the child loads once it exists, which comes before the test
     * starts: PHPUnit loads its test runner, at the latest, to run the test. By then the child
     * has loaded what it loads before the test: the files the parent had included, with
     * `#[PreserveGlobalState(true)]`.
     */
    private static function openInIsolation(Emitter $emitterOfTheBootstrap, Closure $whenTestBegins): void
    {
        $watch = null;
        $watch = static function () use ($emitterOfTheBootstrap, $whenTestBegins, &$watch): void {
            $emitter = Facade::emitter();

            if ($emitter === $emitterOfTheBootstrap) {
                return;
            }

            /** @var Closure(string): void $watch */
            spl_autoload_unregister($watch);
            self::subscribeTo($emitter);
            $whenTestBegins();
        };

        spl_autoload_register($watch, prepend: true);
    }

    /** Registers the subscribers with the dispatcher that the child of an isolated test sends its events to. */
    private static function subscribeTo(Emitter $emitter): void
    {
        /** @var object $collecting the CollectingDispatcher that PHPUnit\Event\Facade::initForIsolation() makes */
        $collecting = new ReflectionProperty($emitter, 'dispatcher')->getValue($emitter);

        /** @var DirectDispatcher $direct */
        $direct = new ReflectionProperty($collecting, 'isolatedDirectDispatcher')->getValue($collecting);

        foreach (self::subscribers() as $subscriber) {
            $direct->registerSubscriber($subscriber);
        }
    }

    /** @return list<Subscriber> */
    private static function subscribers(): array
    {
        $subscribers = [];
        $subscribers[] = new StartRetriedTestSubscriber();
        $subscribers[] = new StartTestSubscriber();
        $subscribers[] = new PreparedSubscriber();
        $subscribers[] = new FailedTestSubscriber();
        $subscribers[] = new ErroredTestSubscriber();
        $subscribers[] = new IncompleteTestSubscriber();
        $subscribers[] = new SkippedTestSubscriber();
        $subscribers[] = new RiskyTestSubscriber();
        $subscribers[] = new FinishTestSubscriber();
        $subscribers[] = new FinishRetriedTestSubscriber();
        $subscribers[] = new StartChildProcessSubscriber();
        $subscribers[] = new FinishChildProcessSubscriber();
        $subscribers[] = new AbortRunSubscriber();

        return $subscribers;
    }
}
