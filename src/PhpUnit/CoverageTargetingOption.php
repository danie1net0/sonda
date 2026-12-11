<?php

declare(strict_types=1);

namespace Sonda\PhpUnit;

use PHPUnit\TextUI\Configuration\Configuration;

/**
 * PHPUnit 13, with `--disable-coverage-targeting`: whether the run collects the coverage of every
 * test whatever its coverage metadata says. NoCoverageTargetingOption answers for PHPUnit 11 and 12.
 */
final class CoverageTargetingOption
{
    public static function disabled(Configuration $configuration): bool
    {
        return $configuration->disableCoverageTargeting();
    }
}
