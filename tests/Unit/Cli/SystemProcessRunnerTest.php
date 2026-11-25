<?php

declare(strict_types=1);

use Sonda\Cli\{Interrupted, SystemProcessRunner};

/** @return resource */
function stream(string $path, string $mode)
{
    $stream = fopen($path, $mode);

    if ($stream === false) {
        throw new RuntimeException("Could not open {$path}.");
    }

    return $stream;
}

it('runs a command in a directory with the streams and environment given, and returns its exit code', function (bool $passesSignalsOn): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/input.txt', "typed\n");
    $runner = new SystemProcessRunner(stream($directory . '/input.txt', 'r'), stream($directory . '/output.txt', 'w'), stream($directory . '/error.txt', 'w'), $passesSignalsOn);

    $status = $runner->run(
        [PHP_BINARY, '-r', 'echo "out ", fgets(STDIN); fwrite(STDERR, "err"); exit(getenv("SONDA_PROBE") === "ok" && getenv("PATH") !== false && getcwd() === $argv[1] ? 3 : 9);', $directory],
        ['SONDA_PROBE' => 'ok'],
        $directory,
    );

    expect($status)->toBe(3)
        ->and(file_get_contents($directory . '/output.txt'))->toBe("out typed\n")
        ->and(file_get_contents($directory . '/error.txt'))->toBe('err');
})->with(['without pcntl' => false, 'with pcntl' => true]);

it('gives 128 plus the signal that ended the process, as the shells do', function (): void {
    $directory = TemporaryDirectory::create();
    $runner = new SystemProcessRunner(STDIN, stream($directory . '/output.txt', 'w'), STDERR, true);

    expect($runner->run([PHP_BINARY, '-r', 'posix_kill(getmypid(), SIGKILL);'], [], $directory))->toBe(137);
});

it('passes on a signal it gets while it waits, waits for the process to end and then says it was interrupted', function (int $signal): void {
    $directory = TemporaryDirectory::create();
    $runner = new SystemProcessRunner(STDIN, stream($directory . '/output.txt', 'w'), STDERR, true);
    $handlers = [SIGHUP => pcntl_signal_get_handler(SIGHUP), SIGINT => pcntl_signal_get_handler(SIGINT), SIGTERM => pcntl_signal_get_handler(SIGTERM)];
    $asynchronous = pcntl_async_signals(false);
    // The process signals its parent, Sonda here, and stops only if the signal is passed on to it. It
    // signals again and again, for one at least to come while the parent waits, however busy the machine.
    $child = 'file_put_contents($argv[1] . "/pid", getmypid()); for ($signals = 0; $signals < 40; $signals++) { posix_kill(posix_getppid(), (int) $argv[2]); usleep(50000); } file_put_contents($argv[1] . "/finished", "");';

    try {
        expect(fn (): int => $runner->run([PHP_BINARY, '-r', $child, $directory, (string) $signal], [], $directory))->toThrow(new Interrupted($signal));
        $asynchronousAfter = pcntl_async_signals();
    } finally {
        pcntl_async_signals($asynchronous);
    }

    $childStatus = 0;

    expect(file_exists($directory . '/finished'))->toBeFalse()
        ->and(pcntl_waitpid((int) file_get_contents($directory . '/pid'), $childStatus, WNOHANG))->toBe(-1)
        ->and($asynchronousAfter)->toBeFalse()
        ->and([SIGHUP => pcntl_signal_get_handler(SIGHUP), SIGINT => pcntl_signal_get_handler(SIGINT), SIGTERM => pcntl_signal_get_handler(SIGTERM)])->toBe($handlers);
})->with(['SIGHUP' => SIGHUP, 'SIGINT' => SIGINT, 'SIGTERM' => SIGTERM]);

it('leaves the handling of signals as it found it when the process cannot start', function (): void {
    $handler = pcntl_signal_get_handler(SIGTERM);
    $asynchronous = pcntl_async_signals(true);

    try {
        expect(fn (): int => new SystemProcessRunner(STDIN, STDOUT, STDERR, true)->run(['/no/such/binary'], [], TemporaryDirectory::create()))->toThrow(RuntimeException::class);
        $asynchronousAfter = pcntl_async_signals();
    } finally {
        pcntl_async_signals($asynchronous);
    }

    expect($asynchronousAfter)->toBeTrue()
        ->and(pcntl_signal_get_handler(SIGTERM))->toBe($handler);
});
