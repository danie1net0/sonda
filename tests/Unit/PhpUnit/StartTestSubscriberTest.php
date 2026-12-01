<?php

declare(strict_types=1);

use Sonda\Hits;
use Sonda\PhpUnit\StartTestSubscriber;
use PHPUnit\Event\Test\PreparationStarted;

it('opens an empty collection window when a test starts, for that test', function (): void {
    Hits::$current = ['abc' => [1 => 1]];
    $test = testMethod('Tests\\OrderTest');

    new StartTestSubscriber()->notify(testEvent(PreparationStarted::class, $test));
    $window = Hits::$current;
    Hits::$current['abc'][2] = 1;
    Hits::finishTest('Tests\\OtherTest::test_it', '/tests/OtherTest.php', 'unknown');
    Hits::finishTest($test->id(), '/tests/OrderTest.php', 'unknown');

    expect($window)->toHaveKeys(['abc', ''])->toHaveCount(2)
        ->and($window['abc'])->toBe([])
        ->and(recordsOf(Hits::tests())['Tests\\OtherTest::test_it'][4])->toBe([])
        ->and(recordsOf(Hits::tests())[$test->id()][4])->toBe(['abc' => pack('V', 2)]);
});
