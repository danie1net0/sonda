<?php

declare(strict_types=1);

use Sonda\Cli\IgnoredSignals;

// The signals, by name, come with pcntl, and the copy signals itself with posix.
beforeEach(function (): void {
    if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('pcntl or posix is not installed.');
    }
});

/**
 * Signals looked for in a system that answers as given: the handler PHP code set for each signal
 * (0 for the default, 1 for an ignore), what the fork gives and what ended the copy it waits for.
 *
 * @param list<string>               $calls    each call made to the system, in order
 * @param array<int, callable|int>   $handlers
 */
function ignoredSignalsWith(array &$calls, array $handlers, int $copy, int $endedBy): IgnoredSignals
{
    return new IgnoredSignals(
        static fn (int $signal): callable|int => $handlers[$signal] ?? 0,
        static function (int $signal, int $handler) use (&$calls): bool {
            $calls[] = "set {$signal} {$handler}";

            return true;
        },
        static function () use (&$calls, $copy): int {
            $calls[] = 'fork';

            return $copy;
        },
        static function (int $process, int $signal) use (&$calls): bool {
            $calls[] = "kill {$process} {$signal}";

            return true;
        },
        static function (int $process) use (&$calls, $endedBy): int {
            $calls[] = "wait {$process}";

            return $endedBy;
        },
    );
}

it('makes a signal known to PHP as ignored when the copy of the process lives on after it, to end by SIGKILL', function (): void {
    $calls = [];

    ignoredSignalsWith($calls, [], 42, 9)->keep([1, 15]);

    expect($calls)->toBe(['fork', 'wait 42', 'set 1 1', 'fork', 'wait 42', 'set 15 1']);
});

it('leaves with its default action a signal that ends the copy of the process', function (): void {
    $calls = [];

    ignoredSignalsWith($calls, [], 42, 1)->keep([1]);

    expect($calls)->toBe(['fork', 'wait 42']);
});

it('sends the copy the signal and then SIGKILL, from the copy itself', function (): void {
    $calls = [];
    $copy = posix_getpid();

    ignoredSignalsWith($calls, [], 0, 0)->keep([1]);

    expect($calls)->toBe(['fork', "kill {$copy} 1", "kill {$copy} 9", 'wait 0']);
});

it('leaves a signal with its default action when no copy could be forked, and waits for none', function (): void {
    $calls = [];

    ignoredSignalsWith($calls, [], -1, 9)->keep([1]);

    expect($calls)->toBe(['fork']);
});

it('leaves alone a signal PHP code handles, or set to be ignored', function (): void {
    $calls = [];
    $handler = static function (): void {
    };

    ignoredSignalsWith($calls, [1 => 1, 15 => $handler], 42, 9)->keep([1, 15]);

    expect($calls)->toBe([]);
});

it('waits for the copy, which it gives the signal that ended', function (): void {
    // A process the test starts stands in for the copy, which this process does not fork.
    $process = proc_open([PHP_BINARY, '-r', 'usleep(200000); posix_kill(getmypid(), 9);'], [], $pipes);
    $copy = proc_get_status($process)['pid'];
    $endedBy = new ReflectionProperty(IgnoredSignals::class, 'endedBy')->getValue(IgnoredSignals::native());
    $set = [];

    new IgnoredSignals(
        static fn (): int => 0,
        static function (int $signal, int $handler) use (&$set): bool {
            $set[] = [$signal, $handler];

            return true;
        },
        static fn (): int => $copy,
        static fn (): never => throw new LogicException('Only the copy signals itself.'),
        $endedBy,
    )->keep([1]);

    expect($set)->toBe([[1, 1]]);
});

describe('in a PHP of its own', function (): void {
    it('makes the signals the process ignores since it started known to PHP as ignored, and to the processes it starts', function (): void {
        $code = '$before = pcntl_signal_get_handler(1); ' . IgnoredSignals::class . '::native()->keep([1, 15]); $shell = proc_open(["/bin/sh", "-c", "kill -1 \$\$"], [], $pipes); echo $before, " ", pcntl_signal_get_handler(1), " ", pcntl_signal_get_handler(15), " ", proc_close($shell);';

        expect(phpWithSignalsIgnored([1], $code))->toBe('0 1 0 0');
    });

    it('leaves the signals the process does not ignore with their default action', function (): void {
        $code = IgnoredSignals::class . '::native()->keep([1]); echo pcntl_signal_get_handler(1); posix_kill(getmypid(), 1); echo " alive";';

        expect(phpWithSignalsIgnored([], $code))->toBe('0');
    });

    it('takes a signal that does not end a copy of the process, as one blocked does not, for one it ignores', function (): void {
        $code = 'pcntl_sigprocmask(SIG_BLOCK, [1]); ' . IgnoredSignals::class . '::native()->keep([1]); echo pcntl_signal_get_handler(1);';

        expect(phpWithSignalsIgnored([], $code))->toBe('1');
    });
});
