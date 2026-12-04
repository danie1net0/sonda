<?php

declare(strict_types=1);

namespace Sonda\PhpUnit;

use Sonda\Hits;
use PHPUnit\Event\TestRunner\{ExecutionAborted, ExecutionAbortedSubscriber};

/** PHPUnit stopped the run before its last test, as the configuration asks (see Hits::abortRun()). */
final class AbortRunSubscriber implements ExecutionAbortedSubscriber
{
    public function notify(ExecutionAborted $event): void
    {
        Hits::abortRun();
    }
}
