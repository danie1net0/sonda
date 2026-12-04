<?php

declare(strict_types=1);

use Sonda\Hits;
use Sonda\PhpUnit\AbortRunSubscriber;
use PHPUnit\Event\TestRunner\ExecutionAborted;

it('records that PHPUnit stopped the run before its last test', function (): void {
    $event = new ReflectionClass(ExecutionAborted::class)->newInstanceWithoutConstructor();

    new AbortRunSubscriber()->notify($event);

    expect(Hits::runAborted())->toBeTrue();
});
