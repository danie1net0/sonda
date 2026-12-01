<?php

declare(strict_types=1);

namespace Sonda\PhpUnit;

use Sonda\Hits;
use PHPUnit\Event\TestSuite\{Started, StartedSubscriber, TestSuiteForRetriedTestMethod};

/**
 * A test that PHPUnit 13 retries (`#[Retry]`, `--retry`) runs its attempts in a suite of their
 * own, before PHPUnit tells that the test started: its window opens as that suite starts. PHPUnit 11
 * and 12 retry no test, and have no such suite.
 */
final class StartRetriedTestSubscriber implements StartedSubscriber
{
    public function notify(Started $event): void
    {
        if (! $event->testSuite() instanceof TestSuiteForRetriedTestMethod) {
            return;
        }

        Hits::startRetriedTest();
    }
}
