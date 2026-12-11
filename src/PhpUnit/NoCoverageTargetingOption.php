<?php

declare(strict_types=1);

namespace Sonda\PhpUnit;

use PHPUnit\TextUI\Configuration\Configuration;

/**
 * PHPUnit 11 and 12, which have no `--disable-coverage-targeting`: the coverage metadata of a test
 * always counts. CoverageTargetingOption answers for PHPUnit 13.
 */
final class NoCoverageTargetingOption
{
    public static function disabled(Configuration $configuration): bool
    {
        return false;
    }
}
