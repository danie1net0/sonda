<?php

declare(strict_types=1);

namespace Tests\Fixtures\Inherited;

/** Tests that a test class takes from a trait. */
trait SharedTests
{
    public function test_shared(): void
    {
    }
}
