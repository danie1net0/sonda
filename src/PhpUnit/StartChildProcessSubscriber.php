<?php

declare(strict_types=1);

namespace Sonda\PhpUnit;

use Sonda\Hits;
use PHPUnit\Event\TestRunner\{ChildProcessStarted, ChildProcessStartedSubscriber};

/** A child process starts: the events of the test it runs come later, before it finishes (see Hits::endsWithError()). */
final class StartChildProcessSubscriber implements ChildProcessStartedSubscriber
{
    public function notify(ChildProcessStarted $event): void
    {
        Hits::startChildProcess();
    }
}
