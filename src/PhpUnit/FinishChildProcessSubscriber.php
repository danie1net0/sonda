<?php

declare(strict_types=1);

namespace Sonda\PhpUnit;

use Sonda\Hits;
use PHPUnit\Event\TestRunner\{ChildProcessFinished, ChildProcessFinishedSubscriber};

/** A child process finished, and PHPUnit sent the events of the test it ran (see Hits::endsWithError()). */
final class FinishChildProcessSubscriber implements ChildProcessFinishedSubscriber
{
    public function notify(ChildProcessFinished $event): void
    {
        Hits::finishChildProcess();
    }
}
