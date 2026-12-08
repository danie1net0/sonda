<?php

declare(strict_types=1);

namespace Tests\Fixtures\Dependencies;

use PHPUnit\Framework\Attributes\{DataProvider, DataProviderExternal};

/** A test class that depends on the files of its parents, of its traits and of its external data provider. */
final class BigOrderTest extends OrderCase
{
    use OrderTests;

    /** @return iterable<string, array{int}> */
    public static function quantities(): iterable
    {
        yield 'two' => [2];
    }

    #[DataProviderExternal(OrderProvider::class, 'orders')]
    #[DataProvider('quantities')]
    public function test_total(int $quantity): void
    {
    }
}
