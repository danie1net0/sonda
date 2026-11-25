<?php

declare(strict_types=1);

namespace Fixture\Project\Retried;

use Fixture\Project\Discount;
use PHPUnit\Framework\Attributes\Retry;
use PHPUnit\Framework\TestCase;

/** Outside the suite of the fixture: its runs name this file. */
final class RetriedDiscountTest extends TestCase
{
    private static int $attempts = 0;

    /** Fails its first attempt, which covers the large orders, and passes the second, which covers the small ones. */
    #[Retry(2)]
    public function testRatesSmallOrdersAtTheSecondAttempt(): void
    {
        self::$attempts++;
        $quantity = self::$attempts === 1 ? 20 : 1;

        $this->assertSame(0, Discount::rate($quantity));
    }
}
