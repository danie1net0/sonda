<?php

declare(strict_types=1);

namespace Sonda\PhpUnit;

use Sonda\Hits;
use PHPUnit\Event\TestSuite\{Finished, FinishedSubscriber, TestSuiteForRetriedTestMethod};

/**
 * The suite of the attempts of a test that PHPUnit 13 retries ends: a window still waiting for the
 * first attempt to start is for none (see Hits::finishRetriedTest()). PHPUnit 11 and 12 retry no
 * test, and have no such suite.
 */
final class FinishRetriedTestSubscriber implements FinishedSubscriber
{
    public function notify(Finished $event): void
    {
        if (! $event->testSuite() instanceof TestSuiteForRetriedTestMethod) {
            return;
        }

        Hits::finishRetriedTest();
    }
}
