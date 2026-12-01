<?php

declare(strict_types=1);

namespace Sonda\PhpUnit;

use Sonda\Hits;
use PHPUnit\Event\Test\{Skipped, SkippedSubscriber};

/** PHPUnit leaves out the coverage of a test it skips, also once the test ran some code. */
final class SkippedTestSubscriber implements SkippedSubscriber
{
    public function notify(Skipped $event): void
    {
        Hits::leaveOut($event->test()->id());
    }
}
