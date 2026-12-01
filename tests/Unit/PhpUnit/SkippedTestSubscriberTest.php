<?php

declare(strict_types=1);

use Sonda\Hits;
use Sonda\PhpUnit\SkippedTestSubscriber;
use PHPUnit\Event\Test\Skipped;
use Tests\Fixtures\Sizes\UnsizedTest;

it('leaves out the coverage of a test skipped once it ran some code', function (): void {
    $test = testMethod(UnsizedTest::class);
    Hits::startTest($test->id());
    Hits::$current = ['abc' => [1 => 1]];

    new SkippedTestSubscriber()->notify(testEvent(Skipped::class, $test));
    Hits::finishTest($test->id(), '/tests/UnsizedTest.php', 'unknown');

    expect(Hits::collected())->toBe([])
        ->and(Hits::tests()->records[$test->id()][5])->toBeFalse();
});
