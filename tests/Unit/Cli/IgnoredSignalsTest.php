<?php

declare(strict_types=1);

use Sonda\Cli\IgnoredSignals;

beforeEach(function (): void {
    if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('pcntl or posix is not installed.');
    }
});

/**
 * What a PHP started with the signals given ignored, as nohup starts it, says after the code
 * given ran with the autoloader.
 *
 * @param list<int> $ignored
 */
function runIgnoring(array $ignored, string $code): string
{
    $previous = [];

    foreach ($ignored as $signal) {
        $previous[$signal] = pcntl_signal_get_handler($signal);
        pcntl_signal($signal, SIG_IGN);
    }

    try {
        // The shell between them passes the ignore on, which a PHP that knows it ignores the signal does too.
        return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require $argv[1]; ' . $code) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/vendor/autoload.php'));
    } finally {
        foreach ($previous as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }
    }
}

it('makes the signals the process ignores since it started known to PHP as ignored, and to the processes it starts', function (): void {
    $code = '$before = pcntl_signal_get_handler(1); ' . IgnoredSignals::class . '::kept([1, 15]); $shell = proc_open(["/bin/sh", "-c", "kill -1 \$\$"], [], $pipes); echo $before, " ", pcntl_signal_get_handler(1), " ", pcntl_signal_get_handler(15), " ", proc_close($shell);';

    expect(runIgnoring([1], $code))->toBe('0 1 0 0');
});

it('leaves the signals the process does not ignore with their default action', function (): void {
    $code = IgnoredSignals::class . '::kept([1]); echo pcntl_signal_get_handler(1); posix_kill(getmypid(), 1); echo " alive";';

    expect(runIgnoring([], $code))->toBe('0');
});

it('leaves alone a signal PHP code handles, or set to be ignored', function (): void {
    $handler = static function (): void {
    };
    $previous = [1 => pcntl_signal_get_handler(1), 15 => pcntl_signal_get_handler(15)];
    pcntl_signal(1, SIG_IGN);
    pcntl_signal(15, $handler);

    try {
        IgnoredSignals::kept([1, 15]);
        $kept = [1 => pcntl_signal_get_handler(1), 15 => pcntl_signal_get_handler(15)];
    } finally {
        pcntl_signal(1, $previous[1]);
        pcntl_signal(15, $previous[15]);
    }

    expect($kept)->toBe([1 => SIG_IGN, 15 => $handler]);
});

it('finds a signal handled by default not ignored, in this process too', function (): void {
    $previous = pcntl_signal_get_handler(1);

    try {
        IgnoredSignals::kept([1]);
        $kept = pcntl_signal_get_handler(1);
    } finally {
        pcntl_signal(1, $previous);
    }

    expect($kept)->toBe(SIG_DFL);
});

it('takes a signal that does not end a copy of the process, as one blocked does not, for one it ignores', function (): void {
    $previous = pcntl_signal_get_handler(1);
    $mask = [];
    pcntl_sigprocmask(SIG_BLOCK, [1], $mask);

    try {
        $kept = IgnoredSignals::kept([1]);
        $handler = pcntl_signal_get_handler(1);
    } finally {
        pcntl_signal(1, $previous);
        pcntl_sigprocmask(SIG_SETMASK, $mask);
    }

    expect($kept)->toBe([1])
        ->and($handler)->toBe(SIG_IGN);
});
