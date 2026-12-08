<?php

declare(strict_types=1);

use Sonda\Cli\{Interrupted, Signals, SystemProcessRunner};

/** @return resource */
function stream(string $path, string $mode)
{
    $stream = fopen($path, $mode);

    if ($stream === false) {
        throw new RuntimeException("Could not open {$path}.");
    }

    return $stream;
}

/** The signals of the system, or the test skipped where pcntl or posix is missing. */
function systemSignals(): Signals
{
    skipWithoutSignals();

    return inThisProcessOnly(static fn (): ?Signals => Signals::native(true)) ?? throw new LogicException('pcntl is installed');
}

/**
 * What proc_get_status() would say of a process, for a runner with the system's answers given.
 *
 * @return array{running: bool, pid: int, exitcode: int, signaled: bool, termsig: int}
 */
function processStatus(bool $running, int $exitCode = -1, int $signal = 0): array
{
    $status = [];
    $status['running'] = $running;
    $status['pid'] = 42;
    $status['exitcode'] = $exitCode;
    $status['signaled'] = $signal !== 0;
    $status['termsig'] = $signal;

    return $status;
}

/**
 * Runs a quick process with the answers of the system given: what proc_get_status() says, one
 * answer after the other, and what each wait gives.
 *
 * @param list<array{running: bool, pid: int, exitcode: int, signaled: bool, termsig: int}> $statuses
 * @param list<array{0: int, 1: int}>                                                    $waits
 */
function runWithAnswers(array $statuses, array $waits): int
{
    if (! function_exists('pcntl_signal')) {
        test()->markTestSkipped('pcntl is not installed.');
    }

    $system = new FakeSignalSystem();
    $system->waits = $waits;

    $statusOf = static function () use (&$statuses): array {
        return array_shift($statuses) ?? throw new LogicException('Asked once too often.');
    };

    return new SystemProcessRunner(STDIN, STDOUT, STDERR, $system->signals(), $statusOf)->run([PHP_BINARY, '-r', ''], [], TemporaryDirectory::create());
}

it('runs a command in a directory with the streams and environment given, and returns its exit code', function (bool $passesSignalsOn): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/input.txt', "typed\n");
    $runner = new SystemProcessRunner(stream($directory . '/input.txt', 'r'), stream($directory . '/output.txt', 'w'), stream($directory . '/error.txt', 'w'), $passesSignalsOn ? systemSignals() : null);

    $status = $runner->run(
        [PHP_BINARY, '-r', 'echo "out ", fgets(STDIN); fwrite(STDERR, "err"); exit(getenv("SONDA_PROBE") === "ok" && getenv("PATH") !== false && getcwd() === $argv[1] ? 3 : 9);', $directory],
        ['SONDA_PROBE' => 'ok'],
        $directory,
    );

    expect($status)->toBe(3)
        ->and(file_get_contents($directory . '/output.txt'))->toBe("out typed\n")
        ->and(file_get_contents($directory . '/error.txt'))->toBe('err');
})->with(['not passing signals on' => false, 'passing signals on' => true]);

/**
 * What a script writes to a file that takes both its output and its errors, as `> log 2>&1` gives
 * it: a line on its output, then a command run by the runner it builds that writes on both, then
 * another line.
 */
function sharedLog(string $runner): string
{
    $directory = TemporaryDirectory::create();
    $script = $directory . '/script.php';
    $code = "<?php\nrequire " . var_export(dirname(__DIR__, 3) . '/autoload.php', true) . ";\n"
        . "fwrite(STDOUT, \"before\\n\");\n"
        . "{$runner}->run(['/bin/sh', '-c', 'echo output; echo error >&2'], [], __DIR__);\n"
        . "fwrite(STDOUT, \"after\\n\");\n";
    file_put_contents($script, $code);
    $process = proc_open([PHP_BINARY, $script], [1 => ['file', $directory . '/log', 'w'], 2 => ['redirect', 1]], $pipes);
    proc_close($process);

    return (string) file_get_contents($directory . '/log');
}

it('runs the commands on the descriptors of this process opened anew, after what this process wrote to a file its output and errors share', function (string $signals): void {
    expect(sharedLog(SystemProcessRunner::class . '::onOwnDescriptors(' . $signals . ')'))->toBe("before\noutput\nerror\nafter\n");
})->with([
    'not holding signals' => ['null'],
    'holding signals, where PHP can' => ['\\' . Signals::class . '::native(\\' . Signals::class . '::available())'],
]);

it('reads the input of this process', function (): void {
    expect(new ReflectionProperty(SystemProcessRunner::class, 'input')->getValue(SystemProcessRunner::onOwnDescriptors(null)))->toBe(['file', 'php://fd/0', 'r']);
});

it('gives 128 plus the signal that ended the process, as the shells do', function (bool $passesSignalsOn): void {
    $directory = TemporaryDirectory::create();
    $runner = new SystemProcessRunner(STDIN, stream($directory . '/output.txt', 'w'), STDERR, $passesSignalsOn ? systemSignals() : null);

    // Still running at the first look, as a runner the system kills out of memory is.
    expect($runner->run(['/bin/sh', '-c', 'sleep 0.1; kill -9 $$'], [], $directory))->toBe(137);
})->with(['not passing signals on' => false, 'passing signals on' => true]);

it('looks at a process without pcntl every hundredth of a second until it has ended, and gives its exit code or 128 plus its signal', function (array $statuses, int $exitCode): void {
    $statusOf = static function () use (&$statuses): array {
        return array_shift($statuses) ?? throw new LogicException('Asked once too often.');
    };
    $pauses = [];
    $pause = static function (int $microseconds) use (&$pauses): void {
        $pauses[] = $microseconds;
    };

    expect(new SystemProcessRunner(STDIN, STDOUT, STDERR, null, $statusOf, $pause)->run([PHP_BINARY, '-r', ''], [], TemporaryDirectory::create()))->toBe($exitCode)
        ->and($pauses)->toBe([10_000, 10_000])
        ->and($statuses)->toBe([]);
})->with([
    'an exit code' => [[processStatus(true), processStatus(true), processStatus(false, 9)], 9],
    'a signal' => [[processStatus(true), processStatus(true), processStatus(false, -1, 9)], 137],
]);

it('says, without pcntl, that the exit code of a process the system reaped itself is lost, as with SIGCHLD ignored', function (): void {
    $statuses = [processStatus(true), processStatus(false)];
    $statusOf = static function () use (&$statuses): array {
        return array_shift($statuses) ?? throw new LogicException('Asked once too often.');
    };

    expect(fn (): int => new SystemProcessRunner(STDIN, STDOUT, STDERR, null, $statusOf, static fn (): null => null)->run([PHP_BINARY, '-r', ''], [], TemporaryDirectory::create()))
        ->toThrow(new RuntimeException('The system reaped the process before Sonda could read its exit code: Sonda runs with SIGCHLD ignored, as a parent left it, and without pcntl cannot set it back to its default. Start sonda with SIGCHLD at its default, or with the pcntl and posix extensions of PHP.'));
});

it('passes SIGHUP and SIGTERM on to the process, waits for it to end and then says it was interrupted', function (int $signal): void {
    $directory = TemporaryDirectory::create();
    $runner = new SystemProcessRunner(STDIN, stream($directory . '/output.txt', 'w'), STDERR, systemSignals());

    // Under nohup the suite ignores SIGHUP, which Sonda then leaves ignored and does not pass on.
    if (pcntl_signal_get_handler($signal) === SIG_IGN) {
        $this->markTestSkipped('The suite ignores the signal.');
    }

    $handlers = [1 => pcntl_signal_get_handler(1), 2 => pcntl_signal_get_handler(2), 15 => pcntl_signal_get_handler(15)];
    // The process signals its parent, Sonda here, and ends before it finishes only if the signal is passed on to it.
    $child = 'file_put_contents($argv[1] . "/pid", getmypid()); posix_kill(posix_getppid(), (int) $argv[2]); sleep(20); file_put_contents($argv[1] . "/finished", "");';

    expect(fn (): int => $runner->run([PHP_BINARY, '-r', $child, $directory, (string) $signal], [], $directory))->toThrow(new Interrupted($signal));

    $childStatus = 0;

    expect(file_exists($directory . '/finished'))->toBeFalse()
        ->and(pcntl_waitpid((int) file_get_contents($directory . '/pid'), $childStatus, WNOHANG))->toBe(-1)
        ->and([1 => pcntl_signal_get_handler(1), 2 => pcntl_signal_get_handler(2), 15 => pcntl_signal_get_handler(15)])->toBe($handlers);
})->with(['SIGHUP' => 1, 'SIGTERM' => 15]);

it('leaves SIGINT to the process, which the terminal sent its whole group, waits for it to end and then says it was interrupted', function (): void {
    $directory = TemporaryDirectory::create();
    $runner = new SystemProcessRunner(STDIN, stream($directory . '/output.txt', 'w'), STDERR, systemSignals());
    $child = 'pcntl_async_signals(true); pcntl_signal(SIGINT, static function (): void { file_put_contents($GLOBALS["argv"][1] . "/interrupted", ""); }); posix_kill(posix_getppid(), SIGINT); usleep(300000); file_put_contents($argv[1] . "/finished", "");';

    expect(fn (): int => $runner->run([PHP_BINARY, '-r', $child, $directory], [], $directory))->toThrow(new Interrupted(2))
        ->and(file_exists($directory . '/finished'))->toBeTrue()
        ->and(file_exists($directory . '/interrupted'))->toBeFalse();
});

it('leaves the handling of signals as it found it when the process cannot start', function (): void {
    $runner = new SystemProcessRunner(STDIN, STDOUT, STDERR, systemSignals());
    $handler = pcntl_signal_get_handler(15);

    expect(fn (): int => $runner->run(['/no/such/binary'], [], TemporaryDirectory::create()))->toThrow(RuntimeException::class)
        ->and(pcntl_signal_get_handler(15))->toBe($handler);
});

it('gives what the first status of a process that ended before the wait says, since asking reaped it', function (array $status, int $exitCode): void {
    expect(runWithAnswers([$status], []))->toBe($exitCode);
})->with([
    'its exit code' => [processStatus(false, 7), 7],
    'the signal that ended it' => [processStatus(false, -1, 9), 137],
]);

it('gives the exit code of the status the wait got, or 128 plus the signal that ended the process', function (int $waitStatus, int $exitCode): void {
    expect(runWithAnswers([processStatus(true)], [[42, $waitStatus]]))->toBe($exitCode);
})->with([
    'an exit code' => [3 << 8, 3],
    'a signal' => [15, 143],
]);

it('gives the exit code of a process started with SIGCHLD ignored, which would have the system reap it unwaited', function (): void {
    systemSignals();
    $code = 'pcntl_signal(SIGCHLD, SIG_IGN); echo new ' . SystemProcessRunner::class . '(STDIN, STDOUT, STDERR, ' . Signals::class . '::native(true))->run(["/bin/sh", "-c", "sleep 0.2; exit 3"], [], "/");';

    expect(phpWithSignalsIgnored([], $code))->toBe('3');
});
