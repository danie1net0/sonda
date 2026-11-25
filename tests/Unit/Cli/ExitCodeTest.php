<?php

declare(strict_types=1);

use Sonda\Cli\ExitCode;

it('gives 128 plus the signal that ended a command', function (): void {
    expect(ExitCode::ofSignal(2))->toBe(130)
        ->and(ExitCode::ofSignal(15))->toBe(143);
});

it('gives the code a command exited with, or 128 plus the signal for one a signal ended', function (): void {
    expect(ExitCode::of(false, 0, 3))->toBe(3)
        ->and(ExitCode::of(false, 9, 0))->toBe(0)
        ->and(ExitCode::of(true, 9, 0))->toBe(137)
        ->and(ExitCode::of(true, 15, 3))->toBe(143);
});
