<?php

declare(strict_types=1);

namespace Tests\Fixtures\Dependencies;

/** Tests that a test class takes from a trait, which takes more from another. */
trait OrderTests
{
    use MoneyTests;
}
