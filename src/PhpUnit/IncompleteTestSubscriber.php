<?php

declare(strict_types=1);

namespace Sonda\PhpUnit;

use Sonda\Hits;
use PHPUnit\Event\Test\{MarkedIncomplete, MarkedIncompleteSubscriber};

/** PHPUnit leaves out the coverage of a test it marks incomplete. */
final class IncompleteTestSubscriber implements MarkedIncompleteSubscriber
{
    public function notify(MarkedIncomplete $event): void
    {
        Hits::leaveOut($event->test()->id());
    }
}
