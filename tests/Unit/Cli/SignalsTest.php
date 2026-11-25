<?php

declare(strict_types=1);

use Sonda\Cli\{IgnoredSignals, Interrupted, Signals};

// Out of the skip below: a PHP without pcntl or posix is where available() must answer false.
describe('available()', function (): void {
    it('tells whether PHP has the pcntl and posix functions it holds the signals with', function (array $missing, bool $available): void {
        $exists = static fn (string $function): bool => ! in_array($function, $missing, true);

        expect(Signals::available($exists))->toBe($available);
    })->with([
        'all of them' => [[], true],
        'without pcntl_fork' => [['pcntl_fork'], false],
        'without pcntl_signal' => [['pcntl_signal'], false],
        'without pcntl_signal_dispatch' => [['pcntl_signal_dispatch'], false],
        'without pcntl_signal_get_handler' => [['pcntl_signal_get_handler'], false],
        'without pcntl_waitpid' => [['pcntl_waitpid'], false],
        'without pcntl_wexitstatus' => [['pcntl_wexitstatus'], false],
        'without pcntl_wifsignaled' => [['pcntl_wifsignaled'], false],
        'without pcntl_wtermsig' => [['pcntl_wtermsig'], false],
        'without posix_getpid' => [['posix_getpid'], false],
        'without posix_kill' => [['posix_kill'], false],
    ]);

    it('asks for every pcntl and posix function the holding of the signals calls, for a PHP that disables one to go without', function (): void {
        $called = [];

        foreach (['Signals', 'IgnoredSignals', 'SystemProcessRunner'] as $class) {
            foreach (token_get_all((string) file_get_contents(dirname(__DIR__, 3) . "/src/Cli/{$class}.php")) as $token) {
                if (is_array($token) && $token[0] === T_STRING && preg_match('/^(pcntl|posix)_/', $token[1]) === 1) {
                    $called[] = $token[1];
                }
            }
        }

        $asked = [];
        Signals::available(static function (string $function) use (&$asked): bool {
            $asked[] = $function;

            return true;
        });

        expect(array_values(array_unique($called)))->not->toBe([])
            ->and(array_diff($called, $asked))->toBe([]);
    });

    it('asks PHP itself whether it has the functions, unless told otherwise', function (): void {
        $functions = ['pcntl_fork', 'pcntl_signal', 'pcntl_signal_dispatch', 'pcntl_signal_get_handler', 'pcntl_waitpid', 'pcntl_wexitstatus', 'pcntl_wifsignaled', 'pcntl_wtermsig', 'posix_getpid', 'posix_kill'];

        expect(Signals::available())->toBe(array_all($functions, static fn (string $function): bool => function_exists($function)))
            ->and(Signals::available(static fn (): bool => false))->toBeFalse();
    });
});

describe('with pcntl and posix', function (): void {
    beforeEach(function (): void {
        skipWithoutSignals();
    });

    it('runs the work with a handler that only takes note on each signal that ends a command, then gives the old ones back', function (): void {
        $previous = static function (): void {
        };
        $system = new FakeSignalSystem([2 => $previous]);

        $result = $system->signals()->held(function () use ($system): string {
            $system->calls[] = 'work';

            return 'done';
        });

        expect($result)->toBe('done')
            ->and($system->calls)->toBe(['set 1 handler', 'set 2 handler', 'set 15 handler', 'dispatch', 'work', 'dispatch', 'set 1 0 restarting', 'set 2 handler restarting', 'set 15 0 restarting'])
            ->and($system->handlers)->toBe([2 => $previous, 1 => 0, 15 => 0]);
    });

    it('leaves a signal the process ignores ignored, for the runner it starts to ignore it as well', function (): void {
        $system = new FakeSignalSystem([1 => 1]);

        $system->signals()->held(static fn (): null => null);

        expect($system->calls)->toBe(['set 2 handler', 'set 15 handler', 'dispatch', 'dispatch', 'set 2 0 restarting', 'set 15 0 restarting'])
            ->and($system->handlers[1])->toBe(1);
    });

    it('lets the work end, then throws as the first signal that came, with the old handlers back', function (int $signal): void {
        $system = new FakeSignalSystem();
        $finished = false;

        expect(function () use ($system, $signal, &$finished): void {
            $system->signals()->held(function () use ($system, $signal, &$finished): void {
                $system->send($signal);
                $system->send(15);

                $finished = true;
            });
        })->toThrow(new Interrupted($signal))
            ->and($finished)->toBeTrue()
            ->and($system->handlers)->toBe([1 => 0, 2 => 0, 15 => 0]);
    })->with(['SIGHUP' => 1, 'SIGINT' => 2]);

    it('does not start the work once a signal came', function (): void {
        $system = new FakeSignalSystem();
        $system->sendOnSet = [15];

        $started = false;

        expect(function () use ($system, &$started): void {
            $system->signals()->held(function () use (&$started): void {
                $started = true;
            });
        })->toThrow(new Interrupted(15))
            ->and($started)->toBeFalse()
            ->and($system->handlers)->toBe([1 => 0, 2 => 0, 15 => 0]);
    });

    it('shares the hold of the work it runs inside: the handlers are set once, and given back once the outer work ends', function (): void {
        $system = new FakeSignalSystem();
        $signals = $system->signals();

        $signals->held(function () use ($signals, $system): void {
            $signals->held(function () use ($system): void {
                $system->calls[] = 'inner';
            });
            $system->calls[] = 'outer';
        });

        expect($system->calls)->toBe(['set 1 handler', 'set 2 handler', 'set 15 handler', 'dispatch', 'dispatch', 'inner', 'dispatch', 'outer', 'dispatch', 'set 1 0 restarting', 'set 2 0 restarting', 'set 15 0 restarting']);
    });

    it('throws from the inner work as soon as it ends, and the outer work cleans up before the handlers go back', function (): void {
        $system = new FakeSignalSystem();
        $signals = $system->signals();

        expect(function () use ($signals, $system): void {
            $signals->held(function () use ($signals, $system): void {
                try {
                    $signals->held(static fn (): mixed => $system->send(15));
                    $system->calls[] = 'after the inner work';
                } finally {
                    $system->calls[] = 'clean up';
                }
            });
        })->toThrow(new Interrupted(15))
            ->and($system->calls)->toBe(['set 1 handler', 'set 2 handler', 'set 15 handler', 'dispatch', 'dispatch', 'signal 15', 'dispatch', 'clean up', 'dispatch', 'set 1 0 restarting', 'set 2 0 restarting', 'set 15 0 restarting']);
    });

    it('does not start inner work once a signal came in the outer work', function (): void {
        $system = new FakeSignalSystem();
        $signals = $system->signals();
        $started = false;

        expect(function () use ($signals, $system, &$started): void {
            $signals->held(function () use ($signals, $system, &$started): void {
                $system->send(1);
                $signals->held(function () use (&$started): void {
                    $started = true;
                });
            });
        })->toThrow(new Interrupted(1))
            ->and($started)->toBeFalse();
    });

    it('forgets the signal of a hold that is over', function (): void {
        $system = new FakeSignalSystem();
        $signals = $system->signals();

        expect(fn (): mixed => $signals->held(static fn (): mixed => $system->send(2)))->toThrow(new Interrupted(2))
            ->and($signals->held(static fn (): string => 'again'))->toBe('again');
    });

    it('waits for the process until the system gives its status', function (): void {
        $system = new FakeSignalSystem();
        $system->waits = [[42, 9]];

        expect($system->signals()->waitFor(42, static fn (int $signal): never => throw new LogicException("passed on {$signal}")))->toBe(9)
            ->and($system->calls)->toBe(['dispatch', 'wait 42']);
    });

    it('passes SIGTERM and SIGHUP on to the process, not SIGINT, which the terminal sent its whole group, and waits again', function (): void {
        $system = new FakeSignalSystem();
        $signals = $system->signals();
        $system->waits = [[-1, 0], [-1, 0], [42, 15]];
        $system->sendDuringWait = [0 => [2, 15], 1 => [1]];

        $passedOn = [];
        $status = null;

        expect(function () use ($signals, &$passedOn, &$status): void {
            $signals->held(function () use ($signals, &$passedOn, &$status): void {
                $status = $signals->waitFor(42, static function (int $signal) use (&$passedOn): void {
                    $passedOn[] = $signal;
                });
            });
        })->toThrow(new Interrupted(2))
            ->and($status)->toBe(15)
            ->and($passedOn)->toBe([15, 1]);
    });

    it('passes on a signal that came after the process started, before the wait began', function (): void {
        $system = new FakeSignalSystem();
        $signals = $system->signals();
        $system->waits = [[42, 0]];
        $passedOn = [];

        expect(function () use ($signals, $system, &$passedOn): void {
            $signals->held(function () use ($signals, $system, &$passedOn): int {
                $system->send(15);

                return $signals->waitFor(42, static function (int $signal) use (&$passedOn): void {
                    $passedOn[] = $signal;
                });
            });
        })->toThrow(new Interrupted(15))
            ->and($passedOn)->toBe([15]);
    });

    it('holds the signals of the system where PHP has pcntl, and none without', function (): void {
        $signals = inThisProcessOnly(static fn (): ?Signals => Signals::native(true));
        $handler = pcntl_signal_get_handler(15);
        $during = null;

        $signals?->held(static function () use (&$during): void {
            $during = pcntl_signal_get_handler(15);
        });

        expect($signals)->toBeInstanceOf(Signals::class)
            ->and($during)->toBeInstanceOf(Closure::class)
            ->and(pcntl_signal_get_handler(15))->toBe($handler)
            ->and(Signals::native(false))->toBeNull();
    });

    it('makes the signals the process ignores since it started known to PHP as ignored, before it holds them', function (): void {
        // What this process does with SIGHUP made known first, for the test to give back what it found.
        inThisProcessOnly(static fn (): null => IgnoredSignals::native()->keep([1]));
        $previous = pcntl_signal_get_handler(1);
        $mask = [];
        // Blocked, SIGHUP leaves alive the copy that tells, as one ignored does.
        pcntl_sigprocmask(SIG_BLOCK, [1], $mask);

        try {
            inThisProcessOnly(static fn (): ?Signals => Signals::native(true));
            $handler = pcntl_signal_get_handler(1);
        } finally {
            pcntl_signal(1, $previous);
            pcntl_sigprocmask(SIG_SETMASK, $mask);
        }

        expect($handler)->toBe(SIG_IGN);
    });

    it('puts SIGCHLD back to its default, for the system to leave the processes it starts to wait for', function (): void {
        $previous = pcntl_signal_get_handler(SIGCHLD);
        pcntl_signal(SIGCHLD, SIG_IGN);

        try {
            inThisProcessOnly(static fn (): ?Signals => Signals::native(true));
            $handler = pcntl_signal_get_handler(SIGCHLD);
        } finally {
            pcntl_signal(SIGCHLD, $previous);
        }

        expect($handler)->toBe(SIG_DFL);
    });

    it('leaves out of the hold the signals the process ignores since it started, which PHP takes for handled by default, ignored', function (): void {
        // The process ignores SIGHUP from its start, as under nohup.
        $code = '$handler = null; ' . Signals::class . '::native(true)?->held(static function () use (&$handler): void { $handler = pcntl_signal_get_handler(1); }); echo var_export($handler, true), " ", var_export(pcntl_signal_get_handler(15) === 0, true);';

        expect(phpWithSignalsIgnored([1], $code))->toBe('1 true');
    });
});
