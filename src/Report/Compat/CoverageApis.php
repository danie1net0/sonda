<?php

declare(strict_types=1);

namespace Sonda\Report\Compat;

use SebastianBergmann\CodeCoverage\StaticAnalysis\{Registry, SourceAnalyser};

use function class_exists;

/**
 * The php-code-coverage the project has installed: 12 has the SourceAnalyser that 11 lacks, and 14
 * the Registry that 12 lacks.
 */
final class CoverageApis
{
    /**
     * By whether the analyser interface of 12 exists, then whether the registry of 14 does. 14 has
     * both; 11 has neither, and no version has the registry alone.
     *
     * @var array<int, array<int, class-string<CoverageApi>>>
     */
    private const array APIS = [[V11CoverageApi::class, V11CoverageApi::class], [V12CoverageApi::class, V14CoverageApi::class]];

    public static function current(): CoverageApi
    {
        // A lookup, not a condition: each test run sees one version, and a branch would show one side untested.
        $api = self::APIS[interface_exists(SourceAnalyser::class)][class_exists(Registry::class)];

        return new $api();
    }
}
