<?php

declare(strict_types=1);

namespace Tests\Fixtures\Dependencies;

/** The class a test class of the orders extends, whose test methods run under that class. */
abstract class OrderCase extends RootCase
{
    public function test_placed(): void
    {
    }
}
