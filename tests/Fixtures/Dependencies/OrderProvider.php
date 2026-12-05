<?php

declare(strict_types=1);

namespace Tests\Fixtures\Dependencies;

/** The data of the orders, which a test of another class takes as an external data provider. */
final class OrderProvider extends ProviderCase
{
    /** @return iterable<string, array{int}> */
    public static function orders(): iterable
    {
        yield 'one' => [1];
    }
}
