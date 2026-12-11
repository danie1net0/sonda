<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\ClassMethod\InlineArrayReturnAssignRector;
use Rector\CodingStyle\Rector\Use_\SeparateMultiUseImportsRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\{RemoveEmptyClassMethodRector, RemoveUnusedPrivateMethodRector, RemoveUnusedPublicMethodParameterRector};
use Rector\Privatization\Rector\ClassMethod\PrivatizeFinalClassMethodRector;
use Rector\Set\ValueObject\SetList;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/autoload.php',
        __DIR__ . '/bootstrap.php',
        __DIR__ . '/report.php',
        __DIR__ . '/prepend.php',
        __DIR__ . '/bin/sonda',
        __DIR__ . '/tools',
    ])
    ->withSkip([
        __DIR__ . '/tests/Fixtures',
        InlineArrayReturnAssignRector::class,
        // Pint groups the imports: letting Rector split them again would never settle.
        SeparateMultiUseImportsRector::class,
        // The driver overrides methods only php-code-coverage 14 declares: under 11 or 12 they look unused.
        RemoveUnusedPrivateMethodRector::class => [__DIR__ . '/src/Report/CoverageDriver.php'],
        PrivatizeFinalClassMethodRector::class => [__DIR__ . '/src/Report/CoverageDriver.php'],
        // Both answers for --disable-coverage-targeting take the configuration, whichever the version asks.
        RemoveUnusedPublicMethodParameterRector::class => [__DIR__ . '/src/PhpUnit/NoCoverageTargetingOption.php'],
        // The empty test methods of the anonymous classes are the tests the subscriber looks at.
        RemoveEmptyClassMethodRector::class => [__DIR__ . '/tests/Unit/PhpUnit/FinishTestSubscriberTest.php'],
    ])
    ->withPhpSets(php84: true)
    ->withSets([
        SetList::DEAD_CODE,
        SetList::CODE_QUALITY,
        SetList::CODING_STYLE,
        SetList::TYPE_DECLARATION,
        SetList::PRIVATIZATION,
    ])
    ->withImportNames(
        removeUnusedImports: true,
    );
