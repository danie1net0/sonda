<?php

declare(strict_types=1);

namespace Sonda\PhpUnit;

use Illuminate\Container\Container;
use Sonda\Blade\Views;
use Sonda\Hits;
use PHPUnit\Event\Test\{Prepared, PreparedSubscriber as PreparedSubscriberContract};

/**
 * After a test's setUp, the Laravel application exists: the views are prepared then, once.
 * Without Laravel loaded, or before the first test that boots it, there is nothing to do. And a
 * test that starts before the prepared one finishes runs inside it (see Hits::startTest()).
 */
final class PreparedSubscriber implements PreparedSubscriberContract
{
    public function notify(Prepared $event): void
    {
        Hits::prepareTest($event->test()->id());
        Views::instance()?->prepareFromApplication(Container::class);
    }
}
