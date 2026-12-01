<?php

declare(strict_types=1);

use Sonda\Hits;
use Sonda\PhpUnit\IncompleteTestSubscriber;
use PHPUnit\Event\Test\MarkedIncomplete;
use Tests\Fixtures\Sizes\UnsizedTest;

it('leaves out the coverage of a test marked incomplete', function (): void {
    $test = testMethod(UnsizedTest::class);
    Hits::startTest($test->id());
    Hits::$current = ['abc' => [1 => 1]];

    new IncompleteTestSubscriber()->notify(testEvent(MarkedIncomplete::class, $test));
    Hits::finishTest($test->id(), '/tests/UnsizedTest.php', 'unknown');

    expect(Hits::collected())->toBe([])
        ->and(Hits::tests()->records[$test->id()][5])->toBeFalse();
});
