<?php

declare(strict_types=1);

use Sonda\Hits;
use Sonda\PhpUnit\FinishChildProcessSubscriber;
use PHPUnit\Event\TestRunner\ChildProcessFinished;

it('records that the child process finished, after the events of its test', function (): void {
    Hits::startChildProcess();
    Hits::startTest('Tests\\OrderTest::test_total');
    $event = new ReflectionClass(ChildProcessFinished::class)->newInstanceWithoutConstructor();

    new FinishChildProcessSubscriber()->notify($event);

    expect(Hits::endsWithError('Tests\\OrderTest::test_total'))->toBeTrue();
});
