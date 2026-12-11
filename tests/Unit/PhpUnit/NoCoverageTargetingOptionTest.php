<?php

declare(strict_types=1);

use PHPUnit\TextUI\Configuration\Registry;
use Sonda\PhpUnit\NoCoverageTargetingOption;

it('keeps the coverage metadata of every test, where PHPUnit has no --disable-coverage-targeting', function (): void {
    expect(NoCoverageTargetingOption::disabled(Registry::get()))->toBeFalse();
});
