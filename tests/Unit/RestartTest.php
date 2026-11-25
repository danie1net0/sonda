<?php

declare(strict_types=1);

use Sonda\Cli\ProcessRunner;
use Sonda\Cli\{Interrupted, Signals, SystemProcessRunner};
use Sonda\Restart;

/** A PHP script that runs the code given with Sonda's autoloader. */
function scriptWithSonda(string $code): string
{
    $script = TemporaryDirectory::create() . '/script.php';
    file_put_contents($script, "<?php\nrequire " . var_export(dirname(__DIR__, 2) . '/autoload.php', true) . ";\n" . $code);

    return $script;
}

/** Skips the test where PHP lacks what passes signals on, or what the processes that signal need. */
function skipWithoutSignals(): void
{
    if (! function_exists('pcntl_signal') || ! function_exists('posix_kill')) {
        test()->markTestSkipped('pcntl or posix is not installed.');
    }
}

it('starts the process again with the prepend file, keeping its arguments and the options of the interpreter', function (): void {
    $script = TemporaryDirectory::create() . '/runner.php';
    file_put_contents($script, '<?php');

    expect(Restart::command(['/usr/bin/php'], '/sonda/prepend.php', [$script, '--filter', 'Order'], ''))
        ->toBe(['/usr/bin/php', '-d', 'auto_prepend_file=/sonda/prepend.php', $script, '--filter', 'Order'])
        ->and(Restart::command(['/usr/bin/php', '-n', '-d', 'precision=11'], '/sonda/prepend.php', [$script], '/user/prepend.php'))
        ->toBe(['/usr/bin/php', '-n', '-d', 'precision=11', '-d', 'auto_prepend_file=/sonda/prepend.php', $script]);
});

it('does not start again a process that already runs with the prepend file', function (): void {
    $script = TemporaryDirectory::create() . '/runner.php';
    file_put_contents($script, '<?php');

    expect(Restart::command(['/usr/bin/php'], '/sonda/prepend.php', [$script], '/sonda/prepend.php'))->toBeNull();
});

it('does not start again a process whose code is not in a file', function (): void {
    expect(Restart::command(['/usr/bin/php'], '/sonda/prepend.php', ['Standard input code'], ''))->toBeNull()
        ->and(Restart::command(['/usr/bin/php'], '/sonda/prepend.php', [TemporaryDirectory::create()], ''))->toBeNull()
        ->and(Restart::command(['/usr/bin/php'], '/sonda/prepend.php', [], ''))->toBeNull();
});

it('gives without ini files every setting of the configuration, and no ini file to the PHP started again', function (): void {
    expect(Restart::optionsFor(false, false, ['precision' => '11', 'html_errors' => '0']))
        ->toBe(['-n', '-d', 'precision="11"', '-d', 'html_errors="0"']);
});

it('gives the settings of the configuration that the scanned files do not give, the later files over the earlier', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/10-first.ini', "precision = 9\nmemory_limit = 1G\n");
    file_put_contents($directory . '/20-second.ini', "[Date]\nprecision = 10\n");
    $configuration = [];
    $configuration['precision'] = '10';
    $configuration['memory_limit'] = '2G';
    $configuration['html_errors'] = '0';

    expect(Restart::optionsFor(false, "{$directory}/10-first.ini,\n{$directory}/20-second.ini\n", $configuration))
        ->toBe(['-d', 'memory_limit="2G"', '-d', 'html_errors="0"']);
});

it('gives the loaded ini file, which the scanned files override, and the settings that neither gives', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/php.ini', "precision = 9\nmemory_limit = 1G\n");
    file_put_contents($directory . '/scanned.ini', "precision = 10\n");
    $configuration = [];
    $configuration['precision'] = '9';
    $configuration['memory_limit'] = '1G';
    $configuration['date.timezone'] = 'UTC';

    expect(Restart::optionsFor($directory . '/php.ini', false, ['memory_limit' => '1G', 'date.timezone' => 'UTC']))
        ->toBe(['-c', $directory . '/php.ini', '-d', 'date.timezone="UTC"'])
        ->and(Restart::optionsFor($directory . '/php.ini', $directory . '/scanned.ini', $configuration))
        ->toBe(['-c', $directory . '/php.ini', '-d', 'precision="9"', '-d', 'date.timezone="UTC"']);
});

it('gives as options the settings of an ini file it cannot read, without a warning, and reads the ones after it', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/php.ini', "precision = \"9\n");
    file_put_contents($directory . '/scanned.ini', "memory_limit = 1G\n");
    $configuration = [];
    $configuration['precision'] = '9';
    $configuration['memory_limit'] = '1G';
    // A warning would reach PHP's own log: the suite reports only some errors.
    $log = $directory . '/errors.log';
    $logging = ini_set('log_errors', '1');
    $logFile = ini_set('error_log', $log);
    $reporting = error_reporting(E_ALL);

    try {
        $options = Restart::optionsFor($directory . '/php.ini', "{$directory}/missing.ini,{$directory}/scanned.ini", $configuration);
    } finally {
        error_reporting($reporting);
        ini_set('error_log', (string) $logFile);
        ini_set('log_errors', (string) $logging);
    }

    expect($options)->toBe(['-c', $directory . '/php.ini', '-d', 'precision="9"'])
        ->and(file_exists($log))->toBeFalse();
});

it('quotes each value, escaping its backslashes and double quotes, for the ini parser to read it as it is', function (): void {
    expect(Restart::optionsFor(false, false, ['user_agent' => 'Mozilla (X11); say "hi" C:\\dir\\']))
        ->toBe(['-n', '-d', 'user_agent="Mozilla (X11); say \\"hi\\" C:\\\\dir\\\\"']);
});

it('reads the options from the configuration of this process', function (): void {
    $configuration = [];

    foreach (array_keys(ini_get_all(null, false)) as $name) {
        $value = get_cfg_var($name);

        if (is_string($value)) {
            $configuration[$name] = $value;
        }
    }

    expect(Restart::interpreterOptions())->toBe(Restart::optionsFor(php_ini_loaded_file(), php_ini_scanned_files(), $configuration));
});

it('starts the process again with the settings its interpreter was given', function (array $options): void {
    $directory = TemporaryDirectory::create();
    $sonda = dirname(__DIR__, 2);
    file_put_contents($directory . '/prepend.php', '<?php');
    $report = 'echo ini_get("precision"), " ", ini_get("memory_limit"), " ", json_encode(ini_get("user_agent")), " ", var_export(php_ini_loaded_file(), true);';
    file_put_contents($directory . '/script.php', <<<PHP
    <?php
    require '{$sonda}/autoload.php';

    if (ini_get('auto_prepend_file') === __DIR__ . '/prepend.php') {
        {$report}
        exit(4);
    }

    \$command = Sonda\Restart::command([PHP_BINARY, ...Sonda\Restart::interpreterOptions()], __DIR__ . '/prepend.php', \$argv, (string) ini_get('auto_prepend_file'));
    // With -n, PHP may have no pcntl: a PHP where it is a shared extension loads none.
    Sonda\Restart::native(false, function_exists('pcntl_signal') && function_exists('posix_kill'))->run(\$command);
    PHP);
    $environment = [...getenv(), 'XDEBUG_MODE' => 'off'];

    [$status, $output] = commandStatusAndOutput([PHP_BINARY, ...$options, $directory . '/script.php'], $directory, $environment);
    [, $expected] = commandStatusAndOutput([PHP_BINARY, ...$options, '-r', $report], $directory, $environment);

    expect($output)->toBe($expected)
        ->and($output)->toStartWith('11 ')
        ->and($status)->toBe(4);
})->with([
    'with -d' => [['-d', 'precision=11', '-d', 'memory_limit=345M']],
    'without ini files' => [['-n', '-d', 'precision=11']],
    'with values the ini parser reads apart unquoted' => [['-n', '-d', 'precision=11', '-d', 'user_agent="Mozilla (X11); a;b say \\"hi\\" C:\\dir\\\\"']],
]);

it('writes a PHP that always runs with the prepend file, whatever the characters of its paths', function (): void {
    $directory = TemporaryDirectory::create() . "/it's a cache";
    mkdir($directory);
    $prepend = $directory . '/prepend.php';
    $script = $directory . '/script.php';
    file_put_contents($prepend, '<?php echo "prepended:";');
    file_put_contents($script, '<?php echo ini_get("auto_prepend_file"), ":", $argv[1], ":", PHP_BINARY; exit(7);');

    $launcher = Restart::launcher($directory, PHP_BINARY, $prepend);
    [$status, $output] = commandStatusAndOutput([$launcher, $script, 'two words']);
    $name = 'php-with-prepend-' . substr(sha1(PHP_BINARY . "\0" . $prepend), 0, 12);

    expect($launcher)->toBe($directory . '/' . $name)
        ->and(fileperms($launcher) & 0o777)->toBe(0o700)
        ->and(scandir($directory))->toBe(['.', '..', $name, 'prepend.php', 'script.php'])
        ->and(file_get_contents($launcher))->toBe("#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . ' -d ' . escapeshellarg('auto_prepend_file=' . $prepend) . " \"\$@\"\n")
        ->and($output)->toBe('prepended:' . $prepend . ':two words:' . PHP_BINARY)
        ->and($status)->toBe(7);
});

it('keeps a PHP of its own for each PHP binary and prepend file, so concurrent runs of a project do not swap them', function (): void {
    $directory = TemporaryDirectory::create();

    $launchers = [];
    $launchers[] = Restart::launcher($directory, '/usr/bin/php', '/sonda/prepend.php');
    $launchers[] = Restart::launcher($directory, '/opt/php', '/sonda/prepend.php');
    $launchers[] = Restart::launcher($directory, '/usr/bin/php', '/other/sonda/prepend.php');
    // The separator keeps apart the binary and the prepend file that would join into the same text.
    $launchers[] = Restart::launcher($directory, '/usr/bin/php/', 'sonda/prepend.php');
    $launchers[] = Restart::launcher($directory, '/usr/bin/php', '/sonda/prepend.php');

    expect(array_unique($launchers))->toHaveCount(4)
        ->and($launchers[4])->toBe($launchers[0])
        ->and(file_get_contents($launchers[0]))->toContain("exec '/usr/bin/php' -d 'auto_prepend_file=/sonda/prepend.php'")
        ->and(file_get_contents($launchers[1]))->toContain("exec '/opt/php' -d 'auto_prepend_file=/sonda/prepend.php'")
        ->and(file_get_contents($launchers[2]))->toContain("exec '/usr/bin/php' -d 'auto_prepend_file=/other/sonda/prepend.php'");
});

it('replaces the process, and runs the command as a child when it could not', function (): void {
    $calls = [];
    $runner = new RecordingRunner(5);
    $restart = new Restart(
        static function (string $binary, array $arguments) use (&$calls): bool {
            $calls[] = ['replace', $binary, $arguments];

            return false;
        },
        $runner,
        static function (int $status) use (&$calls): void {
            $calls[] = ['terminate', $status];
        },
    );

    $restart->run(['/usr/bin/php', '-d', 'x=1', 'runner.php']);

    expect($calls)->toBe([['replace', '/usr/bin/php', ['-d', 'x=1', 'runner.php']], ['terminate', 5]])
        ->and($runner->command)->toBe(['/usr/bin/php', '-d', 'x=1', 'runner.php'])
        ->and($runner->environment)->toBe([])
        ->and($runner->directory)->toBe('.');
});

it('runs the command as a child where PHP cannot replace the process', function (): void {
    $statuses = [];
    $runner = new RecordingRunner();

    new Restart(null, $runner, static function (int $status) use (&$statuses): void {
        $statuses[] = $status;
    })->run(['/usr/bin/php', 'runner.php']);

    expect($runner->command)->toBe(['/usr/bin/php', 'runner.php'])
        ->and($statuses)->toBe([0]);
});

it('ends as interrupted by a signal that came while the command ran', function (): void {
    $statuses = [];
    $interrupting = new class() implements ProcessRunner {
        public function run(array $command, array $environment, string $directory): int
        {
            throw new Interrupted(15);
        }
    };

    new Restart(null, $interrupting, static function (int $status) use (&$statuses): void {
        $statuses[] = $status;
    })->run(['/usr/bin/php', 'runner.php']);

    expect($statuses)->toBe([143]);
});

/**
 * What a restart replaces the process with and exits with, by the names of the functions (null
 * for one it lacks), and the runner of its child: the streams, and whether it holds the signals.
 *
 * @return array{replace: string|null, terminate: string, streams: list<mixed>, signals: bool}
 */
function restartParts(Restart $restart): array
{
    $parts = [];

    foreach (['replace', 'terminate'] as $property) {
        $function = new ReflectionProperty($restart, $property)->getValue($restart);
        $parts[$property] = $function instanceof Closure ? new ReflectionFunction($function)->getName() : null;
    }

    $runner = new ReflectionProperty($restart, 'runner')->getValue($restart);
    $parts['streams'] = [];

    foreach (['input', 'output', 'error'] as $stream) {
        $parts['streams'][] = new ReflectionProperty(SystemProcessRunner::class, $stream)->getValue($runner);
    }

    $parts['signals'] = new ReflectionProperty(SystemProcessRunner::class, 'signals')->getValue($runner) instanceof Signals;

    return $parts;
}

it('runs the child on the descriptors of this process, without replacing the process or holding signals where it cannot', function (): void {
    expect(restartParts(Restart::native(false, false)))->toBe([
        'replace' => null,
        'terminate' => 'exit',
        'streams' => [['file', 'php://fd/0', 'r'], ['file', 'php://fd/1', 'w'], ['file', 'php://fd/2', 'w']],
        'signals' => false,
    ]);
});

it('holds the signals while the child runs where PHP can', function (): void {
    skipWithoutSignals();

    expect(restartParts(inThisProcessOnly(static fn (): Restart => Restart::native(false, true)))['signals'])->toBeTrue();
});

it('replaces the process with pcntl_exec where PHP has it', function (): void {
    expect(restartParts(Restart::native(true, false))['replace'])->toBe('pcntl_exec');
})->skip(! function_exists('pcntl_exec'), 'pcntl is not installed.');

it('ends with 128 plus the signal that ended the command it ran as a child, as the shells do, with or without pcntl', function (string $holdsSignals): void {
    $script = scriptWithSonda(Restart::class . '::native(false, ' . $holdsSignals . ')->run(["/bin/sh", "-c", "sleep 0.1; kill -9 \\$\\$"]);');

    expect(commandStatusAndOutput([PHP_BINARY, $script])[0])->toBe(137);
})->with([
    'without pcntl' => ['false'],
    'with pcntl, where PHP has it' => ['\\' . Signals::class . '::available()'],
]);

describe('started again as a child', function (): void {
    beforeEach(function (): void {
        skipWithoutSignals();
    });

    it('passes SIGTERM on to the command, and ends as interrupted by it once the command ended', function (): void {
        $received = TemporaryDirectory::create() . '/received';
        // The command sends the signal to the process that runs it, and notes the one it gets back; not passed on, it would sleep and note none.
        $command = 'pcntl_async_signals(true); pcntl_signal(15, static function () use ($argv): void { file_put_contents($argv[1], "15"); exit(0); }); posix_kill(posix_getppid(), 15); sleep(5);';
        $script = scriptWithSonda(Restart::class . '::native(false, true)->run([PHP_BINARY, "-r", ' . var_export($command, true) . ', "--", ' . var_export($received, true) . ']);');

        expect(commandStatusAndOutput([PHP_BINARY, $script])[0])->toBe(143)
            ->and(file_get_contents($received))->toBe('15');
    });

    it('leaves to the command the SIGINT the terminal sent its whole group, and ends as interrupted once the command ended', function (): void {
        $count = TemporaryDirectory::create() . '/count';
        // The command counts the SIGINTs it gets, from the group it shares with the process that runs it, as Ctrl-C sends them.
        $command = 'pcntl_async_signals(true); $count = 0; pcntl_signal(2, static function () use (&$count): void { $count++; }); usleep(200000); posix_kill(0, 2); usleep(500000); file_put_contents($argv[1], (string) $count); exit(0);';
        // A group of its own, which the SIGINT of the command does not take this process out of.
        $script = scriptWithSonda('posix_setpgid(0, 0); ' . Restart::class . '::native(false, true)->run([PHP_BINARY, "-r", ' . var_export($command, true) . ', "--", ' . var_export($count, true) . ']);');

        [$status] = commandStatusAndOutput([PHP_BINARY, $script]);

        expect(file_get_contents($count))->toBe('1')
            ->and($status)->toBe(130);
    });

    it('waits for the command where SIGCHLD was ignored, which would have the system reap it unwaited', function (): void {
        $script = scriptWithSonda('pcntl_signal(SIGCHLD, SIG_IGN); ' . Restart::class . '::native(false, true)->run(["/bin/sh", "-c", "sleep 0.2; exit 3"]);');

        expect(commandStatusAndOutput([PHP_BINARY, $script])[0])->toBe(3);
    });

    it('keeps ignored for the command the signals this process ignores since it started, as under nohup', function (bool $canReplace): void {
        $code = Restart::class . '::native(' . var_export($canReplace, true) . ', true)->run(["/bin/sh", "-c", "kill -1 \\$\\$; echo alive"]);';

        expect(phpWithSignalsIgnored([1], $code))->toBe("alive\n");
    })->with([
        'replacing the process' => [true],
        'as a child' => [false],
    ]);
});

it('keeps the prepend file and the binary of PHPUnit out of what the child of an isolated test requires again', function (): void {
    // Started again, the process has the prepend file second, where PHPUnit only skips the binary.
    $includedFiles = [
        '/project/runner.php',
        '/sonda/prepend.php',
        '/project/vendor/phpunit/phpunit/phpunit',
        '/project/vendor/phpunit/phpunit/phpunit.xsd',
        '/project/vendor/myphpunit/phpunit/phpunit',
        'C:\project\vendor\phpunit\phpunit\phpunit',
        '/project/src/Order.php',
    ];

    expect(Restart::isolationExcludeList([], $includedFiles, '/sonda/prepend.php'))
        ->toBe(['/sonda/prepend.php', '/project/vendor/phpunit/phpunit/phpunit', 'C:\project\vendor\phpunit\phpunit\phpunit'])
        ->and(Restart::isolationExcludeList(['/project/vendor/phpunit/phpunit/phpunit'], ['/project/vendor/bin/phpunit', '/project/src/Order.php'], '/sonda/prepend.php'))
        ->toBe(['/project/vendor/phpunit/phpunit/phpunit']);
});
