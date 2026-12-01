<?php

declare(strict_types=1);

use Sonda\Hits;
use Sonda\PhpUnit\StartChildProcessSubscriber;
use PHPUnit\Event\TestRunner\ChildProcessStarted;

it('records that a child process runs, which records the tests it runs on its own', function (): void {
    Hits::startTest('Tests\\OrderTest::test_total');
    $event = new ReflectionClass(ChildProcessStarted::class)->newInstanceWithoutConstructor();

    new StartChildProcessSubscriber()->notify($event);

    expect(Hits::endsWithError('Tests\\OrderTest::test_total'))->toBeFalse();
});
