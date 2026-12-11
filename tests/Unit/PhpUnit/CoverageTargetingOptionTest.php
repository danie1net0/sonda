<?php

declare(strict_types=1);

use PHPUnit\TextUI\Configuration\{Configuration, Registry};
use Sonda\PhpUnit\CoverageTargetingOption;

it('tells whether the run collects the coverage of every test, as --disable-coverage-targeting asks', function (bool $disabled): void {
    $running = serialize(Registry::get());
    $option = 'disableCoverageTargeting";b:';
    $configuration = unserialize(str_replace([$option . '0;', $option . '1;'], $option . (int) $disabled . ';', $running));

    expect($configuration)->toBeInstanceOf(Configuration::class)
        ->and(CoverageTargetingOption::disabled($configuration))->toBe($disabled);
})->with([
    'asked' => [true],
    'not asked' => [false],
])->skip(! method_exists(Configuration::class, 'disableCoverageTargeting'), 'PHPUnit 11 and 12 have no --disable-coverage-targeting');
