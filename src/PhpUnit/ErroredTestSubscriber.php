<?php

declare(strict_types=1);

namespace Sonda\PhpUnit;

use Sonda\Hits;
use PHPUnit\Framework\Assert;
use PHPUnit\Event\Test\{Errored, ErroredSubscriber};

/**
 * A test that errored still covers what it ran, unless it performed no assertion (see
 * FinishTestSubscriber), and the report marks it as failed. PHPUnit finishes no test it did not
 * prepare: a test whose setUp() errored ends with its error, with the assertions it performed by
 * then, and what its tearDown() runs after stays out. And a test that PHPUnit reports errored in the
 * parent of an isolated test, with none of the events of the child, covers nothing: PHPUnit
 * discarded what the child ran.
 */
final class ErroredTestSubscriber implements ErroredSubscriber
{
    public function notify(Errored $event): void
    {
        $test = $event->test();
        Hits::errorTest($test->id());

        if (Hits::discarded($test->id())) {
            Hits::leaveOut($test->id());
            new FinishTestSubscriber()->finish($test, 0);

            return;
        }

        if (Hits::endsWithError($test->id())) {
            new FinishTestSubscriber()->finish($test, Assert::getCount());
        }
    }
}
