<?php

declare(strict_types=1);

use Sonda\Restart;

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
    Sonda\Restart::native(false, true)->run(\$command);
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

it('runs a command on the streams of the process and gives its status', function (Closure $spawn): void {
    $witness = TemporaryDirectory::create() . '/ran';

    $status = $spawn([PHP_BINARY, '-r', 'touch($argv[1]); exit(3);', '--', $witness]);

    expect($status)->toBe(3)
        ->and(is_file($witness))->toBeTrue();
})->with([
    'without passing signals on' => [Restart::spawn(...)],
    'passing signals on' => [Restart::spawnPassingSignalsOn(...)],
]);

it('gives a failure for a command that cannot start', function (Closure $spawn): void {
    set_error_handler(static fn (): bool => true);

    try {
        $status = $spawn([TemporaryDirectory::create() . '/missing-php']);
    } finally {
        restore_error_handler();
    }

    expect($status)->toBe(1);
})->with([
    'without passing signals on' => [Restart::spawn(...)],
    'passing signals on' => [Restart::spawnPassingSignalsOn(...)],
]);

it('passes on to the command a signal that ends a command, and gives the status of the command it ended', function (int $signal): void {
    // A handler of this process's own, which keeps a signal that is not passed on from ending the suite.
    $handler = static function (): void {
    };

    foreach ([SIGHUP, SIGINT, SIGTERM] as $endingSignal) {
        pcntl_signal($endingSignal, $handler);
    }

    // The suite runs with them on: off, they show that the run leaves them as it found them.
    $asynchronousBefore = pcntl_async_signals(false);

    try {
        // The command sends the signal to this process, which passes it back on; not passed on, it would sleep and end with 0.
        $status = Restart::spawnPassingSignalsOn([PHP_BINARY, '-r', 'posix_kill(posix_getppid(), (int) $argv[1]); sleep(5); exit(0);', '--', (string) $signal]);
        $handlers = array_map(pcntl_signal_get_handler(...), [SIGHUP, SIGINT, SIGTERM]);
        $asynchronous = pcntl_async_signals();
    } finally {
        foreach ([SIGHUP, SIGINT, SIGTERM] as $endingSignal) {
            pcntl_signal($endingSignal, SIG_DFL);
        }

        pcntl_async_signals($asynchronousBefore);
    }

    expect($status)->toBe(128 + $signal)
        ->and($handlers)->toBe([$handler, $handler, $handler])
        ->and($asynchronous)->toBeFalse();
})->with([
    'SIGHUP' => [SIGHUP],
    'SIGINT' => [SIGINT],
    'SIGTERM' => [SIGTERM],
])->skip(! function_exists('posix_kill'), 'posix is not installed.');

it('leaves ignored a signal that this process ignores, by the command too, and passes on the ones after it', function (): void {
    pcntl_signal(SIGHUP, SIG_IGN);

    // A handler of this process's own, which keeps a signal that is not passed on from ending the suite.
    $handler = static function (): void {
    };
    pcntl_signal(SIGTERM, $handler);

    try {
        // Ignored, the SIGHUP the command sends itself leaves it running, until the SIGTERM it sends this process comes back.
        $status = Restart::spawnPassingSignalsOn([PHP_BINARY, '-r', 'posix_kill(getmypid(), SIGHUP); posix_kill(posix_getppid(), SIGTERM); sleep(5); exit(4);']);
        $handlers = array_map(pcntl_signal_get_handler(...), [SIGHUP, SIGTERM]);
    } finally {
        pcntl_signal(SIGHUP, SIG_DFL);
        pcntl_signal(SIGTERM, SIG_DFL);
    }

    expect($status)->toBe(128 + SIGTERM)
        ->and($handlers)->toBe([SIG_IGN, $handler]);
})->skip(! function_exists('posix_kill'), 'posix is not installed.');

it('replaces the process, and runs the command as a child when it could not', function (): void {
    $calls = [];
    $restart = new Restart(
        static function (string $binary, array $arguments) use (&$calls): bool {
            $calls[] = ['replace', $binary, $arguments];

            return false;
        },
        static function (array $command) use (&$calls): int {
            $calls[] = ['spawn', $command];

            return 5;
        },
        static function (int $status) use (&$calls): void {
            $calls[] = ['terminate', $status];
        },
    );

    $restart->run(['/usr/bin/php', '-d', 'x=1', 'runner.php']);

    expect($calls)->toBe([
        ['replace', '/usr/bin/php', ['-d', 'x=1', 'runner.php']],
        ['spawn', ['/usr/bin/php', '-d', 'x=1', 'runner.php']],
        ['terminate', 5],
    ]);
});

it('runs the command as a child where PHP cannot replace the process', function (): void {
    $calls = [];
    $restart = new Restart(
        null,
        static function (array $command) use (&$calls): int {
            $calls[] = ['spawn', $command];

            return 0;
        },
        static function (int $status) use (&$calls): void {
            $calls[] = ['terminate', $status];
        },
    );

    $restart->run(['/usr/bin/php', 'runner.php']);

    expect($calls)->toBe([['spawn', ['/usr/bin/php', 'runner.php']], ['terminate', 0]]);
});

/**
 * The names of the functions a restart replaces the process with, spawns a child with and exits
 * with, null for one it lacks.
 *
 * @return list<string|null>
 */
function restartFunctions(Restart $restart): array
{
    $names = [];

    foreach (['replace', 'spawn', 'terminate'] as $property) {
        $function = new ReflectionProperty($restart, $property)->getValue($restart);
        $names[] = $function instanceof Closure ? new ReflectionFunction($function)->getName() : null;
    }

    return $names;
}

it('uses the functions of PHP, without replacing the process or passing signals on where it cannot', function (): void {
    expect(restartFunctions(Restart::native(false, false)))->toBe([null, 'spawn', 'exit']);
});

it('passes signals on to the child where PHP can', function (): void {
    expect(restartFunctions(Restart::native(false, true)))->toBe([null, 'spawnPassingSignalsOn', 'exit']);
});

it('replaces the process with pcntl_exec where PHP has it', function (): void {
    expect(restartFunctions(Restart::native(true, false)))->toBe(['pcntl_exec', 'spawn', 'exit']);
})->skip(! function_exists('pcntl_exec'), 'pcntl is not installed.');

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
