<?php

declare(strict_types=1);

namespace Tests\Fixtures\Inherited;

/** A test class whose test methods are all declared in other files. */
final class MemoryRepositoryTest extends RepositoryContract
{
    use SharedTests;
}
