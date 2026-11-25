<?php

declare(strict_types=1);

use Sonda\Cli\Interrupted;

it('names the signal and ends the command with the exit code the shells give a command it ended', function (): void {
    $interrupted = new Interrupted(SIGINT);

    expect($interrupted->signal)->toBe(SIGINT)
        ->and($interrupted->getMessage())->toBe('Interrupted by signal 2.')
        ->and($interrupted->exitCode())->toBe(130)
        ->and(new Interrupted(SIGTERM)->exitCode())->toBe(143);
});
