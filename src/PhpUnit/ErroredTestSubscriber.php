<?php

declare(strict_types=1);

namespace Sonda\PhpUnit;

use Sonda\Hits;
use PHPUnit\Event\Test\{Errored, ErroredSubscriber};

/**
 * A test that errored still covers what it ran, unless it performed no assertion (see
 * FinishTestSubscriber), and the report marks it as failed.
 */
final class ErroredTestSubscriber implements ErroredSubscriber
{
    public function notify(Errored $event): void
    {
        Hits::errorTest($event->test()->id());
    }
}
