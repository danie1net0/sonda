<?php

declare(strict_types=1);

namespace Tests\Fixtures\Inherited;

/** The tests every repository passes, declared once for the test classes that extend it. */
abstract class RepositoryContract
{
    public function test_find(): void
    {
    }
}
