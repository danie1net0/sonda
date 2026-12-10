<?php

declare(strict_types=1);

use Sonda\{InstrumentationCache, InstrumentationResult, Probe, Run, Settings};
use Sonda\Project\TestMap;
use Sonda\Git\Git;
use Sonda\Cli\{Interrupted, SystemProcessRunner, TestCommand, TestOptions};

/**
 * Stands in for the test runner: records the call and, like the bootstrap would, saves a run
 * of the project's Order.php in SONDA_OUT.
 */
final class FakeRunner extends RecordingRunner
{
    public int $calls = 0;

    /** What the generated configuration held, read while it still existed. */
    public string $generatedConfiguration = '';

    /**
     * @param array<int, int>                                                                                    $hits  probes of Order.php to report as hit
     * @param array<string, array{0: string, 1: 'small'|'medium'|'large'|'unknown', 2: bool, 3: float, 4: array<string, string>}> $tests what each test hit
     * @param int|null          $interruptedBy a signal that cuts the run short, after the run is saved
     * @param (Closure(): mixed)|null $whileRunning what happens while the tests run, after the run is saved
     * @param bool              $aborted      whether PHPUnit stopped the run before its last test
     */
    public function __construct(int $status = 0, private readonly array $hits = [0 => 1, 1 => 1, 2 => 1], private readonly bool $savesRun = true, private readonly array $tests = [], private readonly array $problems = [], private readonly ?int $interruptedBy = null, private readonly ?Closure $whileRunning = null, private readonly bool $aborted = false)
    {
        parent::__construct($status);
    }

    public function run(array $command, array $environment, string $directory): int
    {
        foreach ($command as $argument) {
            if (str_starts_with($argument, '--configuration=' . $directory . '/.sonda-')) {
                $this->generatedConfiguration = (string) file_get_contents(substr($argument, strlen('--configuration=')));
            }
        }

        $status = parent::run($command, $environment, $directory);
        $this->calls++;

        if ($this->savesRun) {
            $order = $directory . '/app/Order.php';
            $probes = [0 => new Probe(7, true, 'Order->total', 7, 11), 1 => new Probe(8, true, 'Order->total', 8, 8), 2 => new Probe(11, false, 'Order->total', 0, 0)];
            new InstrumentationCache($environment['SONDA_CACHE'])->store('order', new InstrumentationResult('<?php', $probes));
            new Run($environment['SONDA_CACHE'], ['o' => [$order, 'order']], ['o' => $this->hits], testRecords($this->tests), $this->problems, $this->aborted)->saveIn($environment['SONDA_OUT']);
        }

        if ($this->whileRunning instanceof Closure) {
            ($this->whileRunning)();
        }

        if ($this->interruptedBy !== null) {
            throw new Interrupted($this->interruptedBy);
        }

        return $status;
    }
}

/** A Laravel-less project: vendor/bin/phpunit, phpunit.xml with <source>, app/Order.php and app/Providers. */
function fakeProject(string $configuration = ''): string
{
    $root = TemporaryDirectory::create();
    mkdir($root . '/vendor/bin', 0777, true);
    mkdir($root . '/app/Providers', 0777, true);
    file_put_contents($root . '/vendor/autoload.php', '<?php');
    file_put_contents($root . '/vendor/bin/phpunit', '');
    file_put_contents($root . '/app/Order.php', "<?php\n\nfinal class Order\n{\n    public function total(int \$quantity): int\n    {\n        if (\$quantity > 10) {\n            return 10;\n        }\n\n        return \$quantity;\n    }\n}\n");
    file_put_contents($root . '/app/Providers/AppProvider.php', "<?php\n\nfinal class AppProvider\n{\n}\n");
    file_put_contents($root . '/phpunit.xml', $configuration !== '' ? $configuration : <<<'XML'
    <phpunit bootstrap="vendor/autoload.php">
        <source>
            <include><directory>app</directory></include>
            <exclude><directory>app/Providers</directory></exclude>
        </source>
    </phpunit>
    XML);

    return $root;
}

/** @return array{0: int, 1: string} the exit code and the output */
function runTestCommand(FakeRunner $runner, string $root, TestOptions $options, string $temporaryRoot): array
{
    $output = memoryStream();
    $status = new TestCommand($runner, '/opt/sonda', ['XDG_CACHE_HOME' => $temporaryRoot])->run($options, $root, $output);

    $result = [];
    $result[] = $status;
    $result[] = streamContents($output);

    return $result;
}

it('runs the project tests instrumented and reports the coverage of its source', function (): void {
    $root = fakeProject();
    $temporary = TemporaryDirectory::create();
    $runner = new FakeRunner();

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse(['--filter=Order']), $temporary);

    $work = $temporary . '/sonda/' . substr(sha1($root), 0, 12);

    expect($status)->toBe(0)
        ->and($runner->command)->toBe([PHP_BINARY, 'vendor/bin/phpunit', '--no-coverage', '--bootstrap=/opt/sonda/bootstrap.php', '--filter=Order'])
        ->and($runner->directory)->toBe($root)
        ->and($runner->environment)->toBe([
            'SONDA_AUTOLOAD' => $root . '/vendor/autoload.php',
            'SONDA_TARGET' => '@' . $runner->environment['SONDA_OUT'] . '/target.json',
            'SONDA_VIEWS' => '@' . $runner->environment['SONDA_OUT'] . '/views.json',
            'SONDA_EXCLUDE' => '@' . $runner->environment['SONDA_OUT'] . '/exclude.json',
            'SONDA_ONLY' => '@' . $runner->environment['SONDA_OUT'] . '/only.json',
            'SONDA_CACHE' => $work . '/cache',
            'SONDA_OUT' => $runner->environment['SONDA_OUT'],
            'SONDA_STRICT' => '1',
            'SONDA_FAST' => '1',
            'SONDA_CHAIN' => '',
            'SONDA_INCLUDES' => '0',
            'PHP_BINARY' => PHP_BINARY,
        ])
        ->and($runner->lists)->toBe([
            'SONDA_TARGET' => Settings::listValue([$root . '/app']),
            'SONDA_VIEWS' => '[]',
            'SONDA_EXCLUDE' => Settings::listValue([$root . '/app/Providers']),
            'SONDA_ONLY' => '[]',
        ])
        ->and($runner->environment['SONDA_OUT'])->toMatch('#^' . preg_quote($work . '/runs-', '#') . '[0-9a-f]{8}$#')
        ->and(is_dir($runner->environment['SONDA_OUT']))->toBeFalse()
        ->and(glob($work . '/runs-*'))->toBe([])
        ->and(fileperms($temporary . '/sonda') & 0o777)->toBe(0o700)
        ->and(fileperms($work) & 0o777)->toBe(0o700)
        ->and($output)->toBe("The test map does not start from this run: the runner got arguments (--filter=Order), and a map starts only from a run of the whole suite with none but a configuration, so the next --affected runs the whole suite.\n\nCoverage: lines 3/3 (100.00%), branches 2/2 (100.00%)\n");
});

it('sweeps the runs a Sonda that ended before it removed them left', function (): void {
    $root = fakeProject();
    $temporary = TemporaryDirectory::create();
    $work = $temporary . '/sonda/' . substr(sha1($root), 0, 12);
    mkdir($work . '/runs-0000000a', 0o700, true);
    chmod($temporary . '/sonda', 0o700);
    touch($work . '/runs-0000000a/run-1.ser');

    [$status] = runTestCommand(new FakeRunner(), $root, TestOptions::parse([]), $temporary);

    expect($status)->toBe(0)
        ->and(glob($work . '/runs-*'))->toBe([]);
});

it('merges the runs with the memory_limit the project gives its tests', function (): void {
    $root = fakeProject('<phpunit><php><ini name="memory_limit" value="3G"/></php><source><include><directory>app</directory></include></source></phpunit>');
    $before = ini_get('memory_limit');
    ini_set('memory_limit', '2G');

    try {
        [$status] = runTestCommand(new FakeRunner(), $root, TestOptions::parse([]), TemporaryDirectory::create());
        $limit = ini_get('memory_limit');
    } finally {
        ini_set('memory_limit', $before);
    }

    expect($status)->toBe(0)
        ->and($limit)->toBe('3G');
});

it('chains the project bootstrap when it is not the autoload, and honours the flags', function (): void {
    $root = fakeProject('<phpunit bootstrap="tests/bootstrap.php"><source><include><directory>app</directory></include></source></phpunit>');
    mkdir($root . '/tests');
    file_put_contents($root . '/tests/bootstrap.php', '<?php');
    $runner = new FakeRunner();

    runTestCommand($runner, $root, TestOptions::parse(['--no-strict', '--no-fast', '--no-parallel']), TemporaryDirectory::create());

    expect($runner->environment)
        ->toHaveKey('SONDA_CHAIN', $root . '/tests/bootstrap.php')
        ->toHaveKey('SONDA_STRICT', '0')
        ->toHaveKey('SONDA_FAST', '0')
        ->and($runner->lists)->toHaveKey('SONDA_EXCLUDE', '[]');
});

it('chains the bootstrap given to the runner in place of the configuration one, and keeps it off the command', function (array $arguments): void {
    $root = fakeProject('<phpunit bootstrap="tests/bootstrap.php"><source><include><directory>app</directory></include></source></phpunit>');
    mkdir($root . '/tests');
    file_put_contents($root . '/tests/bootstrap.php', '<?php');
    file_put_contents($root . '/tests/ci.php', '<?php');
    $runner = new FakeRunner();

    runTestCommand($runner, $root, TestOptions::parse(['--no-parallel', ...$arguments]), TemporaryDirectory::create());

    expect($runner->environment)->toHaveKey('SONDA_CHAIN', $root . '/tests/ci.php')
        ->and($runner->command)->toBe([PHP_BINARY, 'vendor/bin/phpunit', '--no-coverage', '--bootstrap=/opt/sonda/bootstrap.php', '--filter=Order']);
})->with([
    'apart' => [['--bootstrap', 'tests/ci.php', '--filter=Order']],
    'after =' => [['--filter=Order', '--bootstrap=tests/ci.php']],
    'after the separator' => [['--', '--filter=Order', '--bootstrap', 'tests/ci.php']],
]);

it('chains no bootstrap of the configuration the runner leaves aside with --no-configuration, but the one given to it, or that of a configuration named or that php artisan test names', function (array $arguments, bool $artisan, string $chained): void {
    $root = fakeProject('<phpunit bootstrap="tests/bootstrap.php"><source><include><directory>app</directory></include></source></phpunit>');
    mkdir($root . '/tests');
    file_put_contents($root . '/tests/bootstrap.php', '<?php');
    file_put_contents($root . '/tests/ci.php', '<?php');

    if ($artisan) {
        file_put_contents($root . '/artisan', '<?php');
    }

    $runner = new FakeRunner();

    runTestCommand($runner, $root, TestOptions::parse(['--no-parallel', '--', '--no-configuration', ...$arguments]), TemporaryDirectory::create());

    expect($runner->environment)->toHaveKey('SONDA_CHAIN', $chained === '' ? '' : $root . '/' . $chained);
})->with([
    'none given' => [[], false, ''],
    'one given' => [['--bootstrap=tests/ci.php'], false, 'tests/ci.php'],
    // The runner reads a configuration named, --no-configuration or not.
    'a configuration named' => [['-c', 'phpunit.xml'], false, 'tests/bootstrap.php'],
    // Collision names the configuration to the runner under php artisan test, --no-configuration or not.
    'none given, under php artisan test' => [[], true, 'tests/bootstrap.php'],
]);

it('refuses a bootstrap to chain that does not exist, given or from the configuration, before running anything', function (array $arguments, string $bootstrap): void {
    $root = fakeProject('<phpunit bootstrap="tests/bootstrap.php"><source><include><directory>app</directory></include></source></phpunit>');
    mkdir($root . '/tests/bootstrap.php', 0777, true);
    $runner = new FakeRunner();

    expect(fn (): array => runTestCommand($runner, $root, TestOptions::parse(['--no-parallel', ...$arguments]), TemporaryDirectory::create()))
        ->toThrow(InvalidArgumentException::class, "The bootstrap {$bootstrap} does not exist.")
        ->and($runner->calls)->toBe(0);
})->with([
    'given' => [['--bootstrap=tests/missing.php'], 'tests/missing.php'],
    'from the configuration, a directory' => [[], 'tests/bootstrap.php'],
]);

it('chains no bootstrap when neither the runner nor the configuration names one', function (): void {
    $runner = new FakeRunner();

    runTestCommand($runner, fakeProject('<phpunit><source><include><directory>app</directory></include></source></phpunit>'), TestOptions::parse(['--no-parallel']), TemporaryDirectory::create());

    expect($runner->environment)->toHaveKey('SONDA_CHAIN', '');
});

it('chains no bootstrap given to the runner that is the autoload', function (): void {
    $root = fakeProject('<phpunit bootstrap="tests/bootstrap.php"><source><include><directory>app</directory></include></source></phpunit>');
    $runner = new FakeRunner();

    runTestCommand($runner, $root, TestOptions::parse(['--bootstrap=' . $root . '/vendor/autoload.php', '--no-parallel']), TemporaryDirectory::create());

    expect($runner->environment)->toHaveKey('SONDA_CHAIN', '');
});

it('uses the configuration file given, relative to the project', function (array $arguments, array $forRunner): void {
    $root = fakeProject();
    file_put_contents($root . '/phpunit.ci.xml', '<phpunit><source><include><directory>app/Providers</directory></include></source></phpunit>');
    $runner = new FakeRunner();

    runTestCommand($runner, $root, TestOptions::parse($arguments), TemporaryDirectory::create());

    expect($runner->lists)->toHaveKey('SONDA_TARGET', Settings::listValue([$root . '/app/Providers']))
        ->and(array_slice($runner->command, -count($forRunner)))->toBe($forRunner);
})->with([
    'before the separator' => [['-c', 'phpunit.ci.xml'], ['-c', 'phpunit.ci.xml']],
    'after the separator' => [['--', '-c', 'phpunit.ci.xml'], ['-c', 'phpunit.ci.xml']],
    'long' => [['--configuration', 'phpunit.ci.xml'], ['--configuration', 'phpunit.ci.xml']],
    'inline long' => [['--configuration=phpunit.ci.xml'], ['--configuration=phpunit.ci.xml']],
    'attached short' => [['-cphpunit.ci.xml'], ['-cphpunit.ci.xml']],
]);

it('reads the configuration file of a directory given as the configuration, as the runner does', function (array $arguments): void {
    $root = fakeProject();
    mkdir($root . '/conf');
    file_put_contents($root . '/conf/phpunit.xml.dist', '<phpunit><source><include><directory>../app/Providers</directory></include></source></phpunit>');
    $runner = new FakeRunner();

    runTestCommand($runner, $root, TestOptions::parse($arguments), TemporaryDirectory::create());

    expect($runner->lists)->toHaveKey('SONDA_TARGET', Settings::listValue([$root . '/conf/../app/Providers']));
})->with([
    'short' => [['-c', 'conf']],
    'long, with a slash' => [['--configuration', 'conf/']],
]);

it('refuses before running anything an abbreviation the runner would expand, taking its value for a test path', function (): void {
    $runner = new FakeRunner();

    expect(fn (): array => runTestCommand($runner, fakeProject(), TestOptions::parse(['--filt', 'Short']), TemporaryDirectory::create()))
        ->toThrow(InvalidArgumentException::class, 'The option --filt may stand for --filter, whose value Sonda must tell apart from the test paths: write the option in full.')
        ->and($runner->calls)->toBe(0);
});

it('refuses before running anything an inline abbreviation of a suite filter, which --affected would miss and run tests of another suite', function (): void {
    $runner = new FakeRunner();

    expect(fn (): array => runTestCommand($runner, fakeProject(), TestOptions::parse(['--files=app/Providers/AppServiceProvider.php', '--affected', '--testsu=Integration']), TemporaryDirectory::create()))
        ->toThrow(InvalidArgumentException::class, 'The option --testsu may stand for --testsuite, which Sonda reads before the runner does: write the option in full.')
        ->and($runner->calls)->toBe(0);
});

it('reads the configuration as the runner does when -c is the value of another option', function (): void {
    $root = fakeProject();
    file_put_contents($root . '/phpunit.ci.xml', '<phpunit><source><include><directory>app/Providers</directory></include></source></phpunit>');
    $runner = new FakeRunner();

    // PHPUnit takes -c as the filter and phpunit.ci.xml as a test path, keeping its own phpunit.xml.
    runTestCommand($runner, $root, TestOptions::parse(['--filter', '-c', 'phpunit.ci.xml']), TemporaryDirectory::create());

    expect($runner->lists)->toHaveKey('SONDA_TARGET', Settings::listValue([$root . '/app']))
        ->and(array_slice($runner->command, -3))->toBe(['--filter', '-c', 'phpunit.ci.xml']);
});

it('instruments, reports and judges a file the source includes one by one', function (): void {
    $root = fakeProject('<phpunit><source><include><directory>app/Providers</directory><file>app/Order.php</file><file>app/Missing.php</file></include></source></phpunit>');
    $whole = new FakeRunner();
    $named = new FakeRunner(hits: [0 => 1, 2 => 1]);

    [$wholeStatus, $wholeOutput] = runTestCommand($whole, $root, TestOptions::parse([]), TemporaryDirectory::create());
    [$namedStatus, $namedOutput] = runTestCommand($named, $root, TestOptions::parse(['--files=app/Order.php']), TemporaryDirectory::create());

    expect($wholeStatus)->toBe(0)
        ->and($whole->lists)->toHaveKey('SONDA_TARGET', Settings::listValue([$root . '/app/Providers', $root . '/app/Order.php']))
        ->and($wholeOutput)->toBe("\nCoverage: lines 3/3 (100.00%), branches 2/2 (100.00%)\n")
        ->and($namedStatus)->toBe(1)
        ->and($named->lists)->toHaveKey('SONDA_ONLY', Settings::listValue([$root . '/app/Order.php']))
        ->and($namedOutput)->toBe("\nCoverage: lines 2/3 (66.67%), branches 1/2 (50.00%)\nUncovered:\napp/Order.php: lines 8; branches 8\n");
});

it('measures only the given files and fails on what they leave uncovered', function (): void {
    $root = fakeProject();
    $runner = new FakeRunner(hits: [0 => 1, 2 => 1]);

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse(['--files=app/Order.php']), TemporaryDirectory::create());

    expect($status)->toBe(1)
        ->and($runner->lists)->toHaveKey('SONDA_ONLY', Settings::listValue([$root . '/app/Order.php']))
        ->and($output)->toBe("\nCoverage: lines 2/3 (66.67%), branches 1/2 (50.00%)\nUncovered:\napp/Order.php: lines 8; branches 8\n");
});

it('passes when the given files are fully covered', function (): void {
    $root = fakeProject();

    [$status, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--files=' . $root . '/app/Order.php']), TemporaryDirectory::create());

    expect($status)->toBe(0)
        ->and($output)->toEndWith("The changed files are 100% covered.\n");
});

it('runs nothing when none of the given files is in the source', function (): void {
    $root = fakeProject();
    mkdir($root . '/lib');
    file_put_contents($root . '/lib/Other.php', '<?php');
    $runner = new FakeRunner();

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse(['--files=app/Providers/AppProvider.php,lib/Other.php']), TemporaryDirectory::create());

    expect($status)->toBe(0)
        ->and($runner->calls)->toBe(0)
        ->and($output)->toBe("No changed file inside <source>: nothing to measure.\n");
});

it('runs nothing when what changed since the reference has no PHP file, only other files or deletions', function (string $change): void {
    $root = committedFakeProject();
    file_put_contents($root . '/README.md', "# Order\n");
    commitAll($root);
    match ($change) {
        'README' => file_put_contents($root . '/README.md', "# Orders\n"),
        'deletion' => unlink($root . '/app/Order.php'),
    };
    $runner = new FakeRunner();

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master']), TemporaryDirectory::create());

    expect($status)->toBe(0)
        ->and($runner->calls)->toBe(0)
        ->and($output)->toBe("No changed file inside <source>: nothing to measure.\n");
})->with(['README', 'deletion']);

it('refuses a file given that does not exist or is a directory, which would check nothing', function (string $file): void {
    $root = fakeProject();
    $runner = new FakeRunner();

    expect(fn (): array => runTestCommand($runner, $root, TestOptions::parse(['--files=app/Order.php,' . $file]), TemporaryDirectory::create()))
        ->toThrow(InvalidArgumentException::class, "The option --files takes files that exist, and {$file} is not one.")
        ->and($runner->calls)->toBe(0);
})->with(['app/Missing.php', 'app', 'app/Providers/']);

it('fails when the Code Quality report cannot be written, instead of saying it was', function (): void {
    $root = fakeProject();
    mkdir($root . '/gl.json');
    $output = memoryStream();

    expect(fn (): int => new TestCommand(new FakeRunner(hits: [0 => 1, 2 => 1]), '/opt/sonda', ['XDG_CACHE_HOME' => TemporaryDirectory::create()])->run(TestOptions::parse(['--code-quality=gl.json']), $root, $output))
        ->toThrow(RuntimeException::class, "The file {$root}/gl.json could not be put in place: is it a directory?")
        ->and(streamContents($output))->not->toContain('Code Quality report in');
});

it('still writes the reports asked for, empty, when there is nothing to measure', function (): void {
    $root = fakeProject();
    $runner = new FakeRunner();

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse(['--files=app/Providers/AppProvider.php', '--html=build/html', '--cobertura=build/cobertura.xml', '--clover=build/clover.xml', '--code-quality=build/quality/gl.json']), TemporaryDirectory::create());

    expect($status)->toBe(0)
        ->and($runner->calls)->toBe(0)
        ->and($output)->toBe("No changed file inside <source>: nothing to measure.\nHTML report in {$root}/build/html\nClover report in {$root}/build/clover.xml\nCobertura report in {$root}/build/cobertura.xml\nCode Quality report in {$root}/build/quality/gl.json\n")
        ->and((string) file_get_contents($root . '/build/quality/gl.json'))->toBe("[]\n")
        ->and($root . '/build/html/index.html')->toBeFile()
        ->and((string) file_get_contents($root . '/build/cobertura.xml'))->toContain('lines-valid="0"');
});

it('keeps the views in the whole-project run a floor asks for', function (): void {
    $root = laravelProject();
    $runner = new FakeRunner();

    runTestCommand($runner, $root, TestOptions::parse(['--files=app/Providers/AppProvider.php', '--min-lines=1']), TemporaryDirectory::create());

    expect($runner->calls)->toBe(1)
        ->and($runner->lists)->toHaveKey('SONDA_TARGET', Settings::listValue([$root . '/app', $root . '/resources/views']))
        ->toHaveKey('SONDA_VIEWS', Settings::listValue([$root . '/resources/views']));
});

it('measures the whole project when nothing in scope changed but a floor was asked for', function (): void {
    $root = fakeProject();
    $runner = new FakeRunner(hits: [0 => 1, 2 => 1]);

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse(['--files=app/Providers/AppProvider.php', '--min-lines=70', '--code-quality=gl.json']), TemporaryDirectory::create());

    expect($status)->toBe(1)
        ->and($runner->calls)->toBe(1)
        ->and($output)->toStartWith("No changed file inside <source>: with a coverage floor, the whole project is measured.\n")
        ->toContain("\nCoverage: lines 2/3 (66.67%), branches 1/2 (50.00%)\n")
        ->toContain("Coverage below the minimum: lines 66.67% < 70.00%\n")
        // The floor measured it all, but nothing changed for the merge request to point at.
        ->and((string) file_get_contents($root . '/gl.json'))->toBe("[]\n");
});

it('keeps the exit code of a failing test run', function (): void {
    $root = fakeProject();

    [$status] = runTestCommand(new FakeRunner(status: 2), $root, TestOptions::parse([]), TemporaryDirectory::create());

    expect($status)->toBe(2);
});

it('keeps the exit code of a failing test run over uncovered files', function (): void {
    $root = fakeProject();

    [$status, $output] = runTestCommand(new FakeRunner(status: 2, hits: []), $root, TestOptions::parse(['--files=app/Order.php']), TemporaryDirectory::create());

    expect($status)->toBe(2)
        ->and($output)->toContain('Uncovered:');
});

it('fails when the run left no coverage data', function (): void {
    $root = fakeProject();

    [$status, $output] = runTestCommand(new FakeRunner(savesRun: false), $root, TestOptions::parse([]), TemporaryDirectory::create());

    expect($status)->toBe(1)
        ->and($output)->toStartWith("\nNo coverage data: The directory ");

    [$status] = runTestCommand(new FakeRunner(status: 3, savesRun: false), $root, TestOptions::parse([]), TemporaryDirectory::create());

    expect($status)->toBe(3);
});

it('hands the runner a list of files longer than the environment takes in one variable', function (): void {
    // Linux takes 128 KiB in one variable, macOS 1 MiB in all of them: 1300 paths of some 900 bytes pass both.
    $root = fakeProject();
    $directory = $root . '/app/' . str_repeat('d', 200) . '/' . str_repeat('e', 200) . '/' . str_repeat('g', 200);
    mkdir($directory, 0o777, true);
    $files = [];

    foreach (range(1, 1300) as $number) {
        $file = $directory . '/' . str_repeat('f', 200) . $number . '.php';
        file_put_contents($file, '<?php');
        $files[] = realpath($file);
    }

    // The runner writes the files it was told to measure, as the bootstrap reads them.
    $script = "<?php\n\nrequire %s;\n\nfile_put_contents(getcwd() . '/received.json', json_encode(\\%s::fromEnvironment(getenv())->onlyFiles));\n";
    file_put_contents($root . '/vendor/bin/phpunit', sprintf($script, var_export(dirname(__DIR__, 3) . '/autoload.php', true), Settings::class));
    $temporary = TemporaryDirectory::create();
    $error = fopen($temporary . '/error.txt', 'w');
    $command = new TestCommand(new SystemProcessRunner(STDIN, $error, $error), dirname(__DIR__, 3), ['XDG_CACHE_HOME' => $temporary]);

    $status = $command->run(TestOptions::parse(['--files=' . implode(',', $files)]), $root, memoryStream());

    expect(strlen(Settings::listValue($files)))->toBeGreaterThan(1024 * 1024)
        ->and($status)->toBe(1)
        ->and(json_decode((string) file_get_contents($root . '/received.json'), true))->toEqualCanonicalizing($files);
});

it('writes the reports asked for', function (): void {
    $root = fakeProject();

    [, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--html=build/html', '--clover=build/clover.xml', '--cov=' . $root . '/build/coverage.cov', '--cobertura=build/cobertura.xml']), TemporaryDirectory::create());

    expect(is_file($root . '/build/html/index.html'))->toBeTrue()
        ->and((string) file_get_contents($root . '/build/clover.xml'))->toMatch('/<project timestamp="\d+" name="Clover Coverage">/')
        ->and(is_file($root . '/build/coverage.cov'))->toBeTrue()
        ->and((string) file_get_contents($root . '/build/cobertura.xml'))->toContain('<coverage ')
        ->and($output)->toContain("HTML report in {$root}/build/html\n")
        ->toContain("Clover report in {$root}/build/clover.xml\n")
        ->toContain(".cov report in {$root}/build/coverage.cov\n")
        ->toContain("Cobertura report in {$root}/build/cobertura.xml\n");
});

it('measures the files changed since a reference together with the ones given', function (): void {
    $root = fakeProject();
    file_put_contents($root . '/app/Kept.php', "<?php\n");
    gitRepository($root);
    commitAll($root);
    file_put_contents($root . '/app/Order.php', "<?php\n\nfinal class Order\n{\n    public function total(int \$quantity): int\n    {\n        if (\$quantity > 10) {\n            return 10;\n        }\n\n        return \$quantity; // changed\n    }\n}\n");
    file_put_contents($root . '/app/Extra.php', "<?php\n");
    $runner = new FakeRunner(hits: [0 => 1, 2 => 1]);

    [$status] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master', '--files=app/Kept.php,app/Providers/AppProvider.php']), TemporaryDirectory::create());

    expect($status)->toBe(1)
        ->and($runner->lists)->toHaveKey('SONDA_ONLY', Settings::listValue([$root . '/app/Extra.php', $root . '/app/Kept.php', $root . '/app/Order.php']));
});

/** The fake project under git, with the base commit done. */
function committedFakeProject(): string
{
    $root = fakeProject();
    gitRepository($root);
    commitAll($root);

    return $root;
}

it('passes when what changed is fully covered, whatever else the file leaves uncovered', function (): void {
    $root = committedFakeProject();
    // The class line changes: outside every method, so line 8 staying uncovered does not matter.
    file_put_contents($root . '/app/Order.php', "<?php\n\nfinal class Order // changed\n{\n    public function total(int \$quantity): int\n    {\n        if (\$quantity > 10) {\n            return 10;\n        }\n\n        return \$quantity;\n    }\n}\n");
    $runner = new FakeRunner(hits: [0 => 1, 2 => 1]);

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master']), TemporaryDirectory::create());

    expect($status)->toBe(0)
        ->and($output)->toEndWith("Of what changed: lines 0/0 (100.00%), branches 0/0 (100.00%)\nWhat changed is 100% covered.\n");
});

it('checks the whole method a change falls in and says how much of what changed is covered', function (): void {
    $root = committedFakeProject();
    file_put_contents($root . '/app/Order.php', "<?php\n\nfinal class Order\n{\n    public function total(int \$quantity): int\n    {\n        if (\$quantity > 10) {\n            return 10;\n        }\n\n        return \$quantity; // changed\n    }\n}\n");

    [$status, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--changed=master']), TemporaryDirectory::create());

    expect($status)->toBe(0)
        ->and($output)->toEndWith("Coverage: lines 3/3 (100.00%), branches 2/2 (100.00%)\nOf what changed: lines 3/3 (100.00%), branches 2/2 (100.00%)\nWhat changed is 100% covered.\n");
});

it('checks a file named explicitly whole even when its change touches no method', function (): void {
    $root = committedFakeProject();
    file_put_contents($root . '/app/Order.php', "<?php\n\nfinal class Order // changed\n{\n    public function total(int \$quantity): int\n    {\n        if (\$quantity > 10) {\n            return 10;\n        }\n\n        return \$quantity;\n    }\n}\n");
    $runner = new FakeRunner(hits: [0 => 1, 2 => 1]);

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master', '--files=app/Order.php']), TemporaryDirectory::create());

    expect($status)->toBe(1)
        ->and($runner->lists)->toHaveKey('SONDA_ONLY', Settings::listValue([$root . '/app/Order.php']))
        ->and($output)->toEndWith("Coverage: lines 2/3 (66.67%), branches 1/2 (50.00%)\nOf what changed: lines 2/3 (66.67%), branches 1/2 (50.00%)\nUncovered:\napp/Order.php: lines 8; branches 8\n");
});

it('runs several test paths in parallel through a configuration generated beside the project one, and removes it', function (): void {
    $root = fakeProject();
    file_put_contents($root . '/vendor/bin/paratest', '');
    mkdir($root . '/tests/Unit', 0777, true);
    mkdir($root . '/tests/Feature');
    $one = new FakeRunner();
    $two = new FakeRunner();
    $configured = new FakeRunner();
    $series = new FakeRunner();

    runTestCommand($one, $root, TestOptions::parse(['tests/Unit']), TemporaryDirectory::create());
    runTestCommand($two, $root, TestOptions::parse(['--filter=x', 'tests/Unit', 'tests/Feature']), TemporaryDirectory::create());
    runTestCommand($configured, $root, TestOptions::parse(['-c', 'phpunit.xml', 'tests/Unit', 'tests/Feature']), TemporaryDirectory::create());
    runTestCommand($series, $root, TestOptions::parse(['--no-parallel', 'tests/Unit', 'tests/Feature']), TemporaryDirectory::create());

    $generated = array_values(array_filter($two->command, static fn (string $argument): bool => str_starts_with($argument, '--configuration=')));

    expect($one->command[1])->toBe('vendor/bin/paratest')
        ->and(array_slice($one->command, -1))->toBe(['tests/Unit'])
        ->and($two->command[1])->toBe('vendor/bin/paratest')
        ->and(array_slice($two->command, -2))->toEqual(['--filter=x', $generated[0] ?? ''])
        ->and($generated[0] ?? '')->toMatch('#^--configuration=' . preg_quote($root, '#') . '/\\.sonda-[0-9a-f]{8}\\.phpunit\\.xml$#')
        ->and($two->generatedConfiguration)->toContain('<directory suffix="Test.php">' . $root . '/tests/Unit</directory><directory suffix=".phpt">' . $root . '/tests/Unit</directory>')
        ->and(glob($root . '/.sonda-*'))->toBe([])
        ->and($configured->command[1])->toBe('vendor/bin/paratest')
        ->and(array_slice($configured->command, -1)[0])->toStartWith('--configuration=' . $root . '/.sonda-')
        ->and($series->command[1])->toBe('vendor/bin/phpunit')
        ->and(array_slice($series->command, -2))->toBe(['tests/Unit', 'tests/Feature']);
});

it('generates for several paths in parallel, when the runner leaves the configuration aside with --no-configuration, one with their suite alone, unless a configuration is named or php artisan test names one', function (array $arguments, bool $artisan, bool $copied): void {
    $root = projectWithGeneratedConfiguration();

    if ($artisan) {
        file_put_contents($root . '/artisan', '<?php');
    }

    $runner = new FakeRunner();

    runTestCommand($runner, $root, TestOptions::parse(['--', '--no-configuration', ...$arguments, 'tests/Unit', 'tests/Feature']), TemporaryDirectory::create());

    expect(str_contains($runner->generatedConfiguration, '<source>'))->toBe($copied)
        ->and($runner->generatedConfiguration)->toContain('<testsuites><testsuite name="sonda"><directory suffix="Test.php">' . $root . '/tests/Unit</directory>')
        ->and(array_slice($runner->command, -2, 1))->toBe(['--no-configuration']);
})->with([
    'none named' => [[], false, false],
    'one named' => [['-c', 'phpunit.xml'], false, true],
    'none named, under php artisan test' => [[], true, true],
]);

it('names the configuration it generates in the lock of the run, for a later run to remove it should a signal end this one first', function (): void {
    $root = projectWithGeneratedConfiguration();
    $named = '';
    $runner = null;
    $runner = new FakeRunner(whileRunning: static function () use (&$runner, &$named): void {
        $named = (string) file_get_contents($runner?->environment['SONDA_OUT'] . '.lock');
    });

    runTestCommand($runner, $root, TestOptions::parse(['tests/Unit', 'tests/Feature']), TemporaryDirectory::create());

    expect('--configuration=' . $named)->toBe(array_slice($runner->command, -1)[0])
        ->and($named)->toStartWith($root . '/.sonda-');
});

it('removes the generated configuration and the runs of a run a signal cuts short, measuring nothing', function (): void {
    $root = fakeProject();
    touch($root . '/vendor/bin/paratest');
    mkdir($root . '/tests/Unit', 0777, true);
    mkdir($root . '/tests/Feature');
    $runner = new FakeRunner(interruptedBy: 2);
    $output = memoryStream();

    expect(fn (): int => new TestCommand($runner, '/opt/sonda', ['XDG_CACHE_HOME' => TemporaryDirectory::create()])->run(TestOptions::parse(['tests/Unit', 'tests/Feature']), $root, $output))
        ->toThrow(new Interrupted(2))
        ->and($runner->generatedConfiguration)->not->toBe('')
        ->and(glob($root . '/.sonda-*'))->toBe([])
        ->and(is_dir($runner->environment['SONDA_OUT']))->toBeFalse()
        ->and(streamContents($output))->toBe('');
});

/** A project the runner gets a configuration generated for: two test directories, in parallel. */
function projectWithGeneratedConfiguration(): string
{
    $root = fakeProject();
    touch($root . '/vendor/bin/paratest');
    mkdir($root . '/tests/Unit', 0777, true);
    mkdir($root . '/tests/Feature');

    return $root;
}

it('holds off a signal while the tests run, then removes the generated configuration and the runs before it ends as the signal asked', function (): void {
    if (! function_exists('pcntl_signal')) {
        $this->markTestSkipped('pcntl is not installed.');
    }

    $root = projectWithGeneratedConfiguration();
    $system = new FakeSignalSystem();
    $handlers = [];
    // The runner gets the signal from the terminal too, and ends by itself, as PHPUnit does on Ctrl-C.
    $runner = new FakeRunner(status: 1, whileRunning: static function () use ($system, &$handlers): void {
        $handlers = $system->handlers;
        $system->send(2);
    });

    expect(fn (): int => new TestCommand($runner, '/opt/sonda', ['XDG_CACHE_HOME' => TemporaryDirectory::create()], $system->signals())->run(TestOptions::parse(['tests/Unit', 'tests/Feature']), $root, memoryStream()))
        ->toThrow(new Interrupted(2))
        ->and($runner->generatedConfiguration)->not->toBe('')
        ->and($handlers)->each->toBeInstanceOf(Closure::class)
        ->and(glob($root . '/.sonda-*'))->toBe([])
        ->and(is_dir($runner->environment['SONDA_OUT']))->toBeFalse()
        ->and($system->handlers)->toBe([1 => 0, 2 => 0, 15 => 0]);
});

it('generates no configuration and starts no runner once a signal came', function (): void {
    if (! function_exists('pcntl_signal')) {
        $this->markTestSkipped('pcntl is not installed.');
    }

    $root = projectWithGeneratedConfiguration();
    $system = new FakeSignalSystem();
    $system->sendOnSet = [15];

    $runner = new FakeRunner();

    expect(fn (): int => new TestCommand($runner, '/opt/sonda', ['XDG_CACHE_HOME' => TemporaryDirectory::create()], $system->signals())->run(TestOptions::parse(['tests/Unit', 'tests/Feature']), $root, memoryStream()))
        ->toThrow(new Interrupted(15))
        ->and($runner->calls)->toBe(0)
        ->and(glob($root . '/.sonda-*'))->toBe([]);
});

it('looks in the directories given in parallel for the test files of the suffixes given to the runner, as it would', function (): void {
    $root = fakeProject('<phpunit><testsuites><testsuite name="Unit"><directory suffix=".php">tests/Unit</directory></testsuite></testsuites><source><include><directory>app</directory></include></source></phpunit>');
    touch($root . '/vendor/bin/paratest');
    mkdir($root . '/tests/Unit', 0777, true);
    mkdir($root . '/tests/Feature');
    $runner = new FakeRunner();

    runTestCommand($runner, $root, TestOptions::parse(['--test-suffix', 'Spec.php', 'tests/Unit', 'tests/Feature']), TemporaryDirectory::create());

    expect($runner->generatedConfiguration)->toContain('<directory suffix="Spec.php">' . $root . '/tests/Unit</directory><directory suffix="Spec.php">' . $root . '/tests/Feature</directory></testsuite>')
        ->not->toContain('suffix=".php"');
});

it('runs every path given in parallel despite the default suite and the suite filters of the project', function (): void {
    $root = fakeProject('<phpunit defaultTestSuite="Unit"><testsuites><testsuite name="Unit"><directory>tests/Unit</directory></testsuite></testsuites><source><include><directory>app</directory></include></source></phpunit>');
    touch($root . '/vendor/bin/paratest');
    mkdir($root . '/tests/Unit', 0777, true);
    mkdir($root . '/tests/Feature');
    $runner = new FakeRunner();

    runTestCommand($runner, $root, TestOptions::parse(['--testsuite=Unit', 'tests/Unit', '--exclude-testsuite', 'Feature', 'tests/Feature', '--filter=x']), TemporaryDirectory::create());

    expect($runner->command[1])->toBe('vendor/bin/paratest')
        ->and(array_slice($runner->command, -2, 1))->toBe(['--filter=x'])
        ->and($runner->command)->not->toContain('--testsuite=Unit')
        ->not->toContain('--exclude-testsuite')
        ->not->toContain('Feature')
        ->and($runner->generatedConfiguration)->not->toContain('defaultTestSuite')
        ->toContain('<testsuite name="sonda">');
});

it('hands several paths in parallel to the runner as given beside a file of test files, which would take the place of a generated suite', function (): void {
    $root = fakeProject();
    mkdir($root . '/tests/Unit', 0777, true);
    mkdir($root . '/tests/Feature');
    $runner = new FakeRunner();

    runTestCommand($runner, $root, TestOptions::parse(['--test-files-file=tests.txt', 'tests/Unit', 'tests/Feature']), TemporaryDirectory::create());

    expect($runner->command[1])->toBe('vendor/bin/phpunit')
        ->and(array_slice($runner->command, -3))->toBe(['--test-files-file=tests.txt', 'tests/Unit', 'tests/Feature'])
        ->and($runner->generatedConfiguration)->toBe('');
});

it('recognizes Pest flags while building a suite for several paths', function (): void {
    $root = fakeProject();
    touch($root . '/vendor/bin/pest');
    touch($root . '/vendor/bin/paratest');
    mkdir($root . '/tests/Unit', 0777, true);
    mkdir($root . '/tests/Feature');
    $runner = new FakeRunner();

    runTestCommand($runner, $root, TestOptions::parse(['-p', 'tests/Unit', '--filter', 'orders edits', 'tests/Feature']), TemporaryDirectory::create());

    expect($runner->command[1])->toBe('vendor/bin/pest')
        ->and($runner->command)->toContain('-p', '--filter', 'orders edits')
        ->and($runner->generatedConfiguration)->toContain('<directory suffix="Test.php">' . $root . '/tests/Unit</directory>')
        ->toContain('<directory suffix="Test.php">' . $root . '/tests/Feature</directory>')
        ->and(glob($root . '/.sonda-*'))->toBe([]);
});

/** The fake project as a Laravel one: an artisan file and Blade views. */
function laravelProject(): string
{
    $root = fakeProject();
    mkdir($root . '/resources/views/mail', 0777, true);
    file_put_contents($root . '/artisan', '<?php');
    file_put_contents($root . '/resources/views/home.blade.php', "<h1>{{ \$title }}</h1>\n");
    file_put_contents($root . '/resources/views/mail/welcome.blade.php', "<p>{{ \$name }}</p>\n");
    file_put_contents($root . '/resources/views/plain.php', "<?php echo 'not blade';\n");

    return $root;
}

it('measures the Blade views of a Laravel project along with its source', function (): void {
    $root = laravelProject();
    $runner = new FakeRunner();

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse([]), TemporaryDirectory::create());

    expect($status)->toBe(0)
        ->and($runner->lists)->toHaveKey('SONDA_VIEWS', Settings::listValue([$root . '/resources/views']))
        ->toHaveKey('SONDA_TARGET', Settings::listValue([$root . '/app', $root . '/resources/views']))
        ->and($output)->toContain("Coverage: lines 3/3 (100.00%), branches 2/2 (100.00%)\n");
});

it('hands --without-tty to php artisan test right after test, where Collision looks for it, serial or parallel', function (bool $parallel, array $expected): void {
    $root = laravelProject();
    touch($root . '/vendor/bin/paratest');
    $runner = new FakeRunner();

    runTestCommand($runner, $root, new TestOptions(parallel: $parallel, blade: false, runnerArguments: ['--without-tty', 'tests/Unit']), TemporaryDirectory::create());

    expect(array_slice($runner->command, 1))->toBe($expected);
})->with([
    'serial' => [false, ['artisan', 'test', '--without-tty', '--no-coverage', '--bootstrap=/opt/sonda/bootstrap.php', 'tests/Unit']],
    'parallel' => [true, ['artisan', 'test', '--without-tty', '--parallel', '--no-coverage', '--bootstrap=/opt/sonda/bootstrap.php', 'tests/Unit']],
]);

it('narrows to a Blade view named explicitly, and not to a plain PHP file under the views', function (): void {
    $root = laravelProject();
    $runner = new FakeRunner();

    runTestCommand($runner, $root, TestOptions::parse(['--files=resources/views/home.blade.php,resources/views/plain.php']), TemporaryDirectory::create());

    expect($runner->lists)->toHaveKey('SONDA_ONLY', Settings::listValue([$root . '/resources/views/home.blade.php']));
});

it('fails on a checked view no test rendered, which it cannot measure, and names it', function (): void {
    $root = laravelProject();

    [$viewStatus, $viewOutput] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--files=resources/views/home.blade.php']), TemporaryDirectory::create());
    [$bothStatus, $bothOutput] = runTestCommand(new FakeRunner(hits: [0 => 1, 2 => 1]), $root, TestOptions::parse(['--files=app/Order.php,resources/views/home.blade.php']), TemporaryDirectory::create());

    expect($viewStatus)->toBe(1)
        ->and($viewOutput)->toEndWith("Not measured, as no test rendered them:\nresources/views/home.blade.php\n")
        ->and($bothStatus)->toBe(1)
        ->and($bothOutput)->toEndWith("Uncovered:\napp/Order.php: lines 8; branches 8\nNot measured, as no test rendered them:\nresources/views/home.blade.php\n");
});

it('fails on a checked file php-parser cannot read, which nothing measures, and names it apart from the views no test rendered', function (): void {
    $root = laravelProject();
    file_put_contents($root . '/app/Broken.php', "<?php\n\nfunction broken( {\n");

    [$status, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--files=app/Order.php,app/Broken.php,resources/views/home.blade.php']), TemporaryDirectory::create());

    expect($status)->toBe(1)
        ->and($output)->toMatch('#^\nCoverage: lines 3/3 \(100\.00%\), branches 2/2 \(100\.00%\)\nWarning: php-parser cannot read app/Broken\.php, so the report leaves it out: Syntax error, [^\n]+ on line 3\n#')
        ->and($output)->toEndWith("Not measured, as php-parser cannot read them:\napp/Broken.php\nNot measured, as no test rendered them:\nresources/views/home.blade.php\n");
});

it('leaves out of the whole-project report a file php-parser cannot read, saying so, as the analysis of the report cannot read it either', function (): void {
    $root = fakeProject();
    file_put_contents($root . '/app/Broken.php', "<?php\n\nfunction broken( {\n");

    [$status, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse([]), TemporaryDirectory::create());

    expect($status)->toBe(0)
        ->and($output)->toMatch('#^\nCoverage: lines 3/3 \(100\.00%\), branches 2/2 \(100\.00%\)\nWarning: php-parser cannot read app/Broken\.php, so the report leaves it out: Syntax error, [^\n]+ on line 3\n$#');
});

it('measures the views of the packages and modules kept in the project, not of its dependencies', function (): void {
    $root = laravelProject();
    mkdir($root . '/packages/ui/resources/views', 0777, true);
    mkdir($root . '/vendor/acme/pkg/resources/views', 0777, true);
    file_put_contents($root . '/packages/ui/resources/views/button.blade.php', "<button>{{ \$label }}</button>\n");
    file_put_contents($root . '/vendor/acme/pkg/resources/views/x.blade.php', "<p>{{ \$x }}</p>\n");
    $runner = new FakeRunner();

    runTestCommand($runner, $root, TestOptions::parse([]), TemporaryDirectory::create());

    expect($runner->lists)->toHaveKey('SONDA_VIEWS', Settings::listValue([$root . '/packages/ui/resources/views', $root . '/resources/views']))
        ->toHaveKey('SONDA_TARGET', Settings::listValue([$root . '/app', $root . '/packages/ui/resources/views', $root . '/resources/views']));
});

it('measures the views of the directories given with --views, relative to the project or absolute, each once', function (): void {
    $root = fakeProject();
    mkdir($root . '/app/views', 0777, true);
    file_put_contents($root . '/app/views/page.blade.php', "<p>{{ \$x }}</p>\n");
    // A source file whose name starts like the views directory is still a source file.
    file_put_contents($root . '/app/views.php', "<?php\n\necho 1;\n");
    $runner = new FakeRunner();

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse(['--views=app/views,' . $root . '/app/views']), TemporaryDirectory::create());

    expect($status)->toBe(0)
        ->and($runner->lists)->toHaveKey('SONDA_VIEWS', Settings::listValue([$root . '/app/views']))
        ->toHaveKey('SONDA_TARGET', Settings::listValue([$root . '/app', $root . '/app/views']))
        ->and($output)->toContain('Coverage: lines 3/4 (75.00%)');
});

it('refuses a --views directory that does not exist', function (): void {
    $root = fakeProject();

    expect(fn (): array => runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--views=themes/none']), TemporaryDirectory::create()))
        ->toThrow(InvalidArgumentException::class, 'The views directory themes/none does not exist.');
});

it('hands the workers real paths, even when the temporary root is reached through a symlink', function (): void {
    $root = laravelProject();
    $real = TemporaryDirectory::create();
    $link = TemporaryDirectory::create() . '/link';
    symlink($real, $link);
    $runner = new FakeRunner();

    runTestCommand($runner, $root, TestOptions::parse([]), $link);

    expect($runner->environment['SONDA_CACHE'])->toStartWith(realpath($real) . '/')
        ->and($runner->environment['SONDA_OUT'])->toStartWith(realpath($real) . '/');
});

it('leaves out of the check the views of the source when no view is measured, saying so once', function (array $options, bool $laravel): void {
    $root = laravelProject();
    file_put_contents($root . '/app/card.blade.php', "<p>{{ \$total }}</p>\n");
    file_put_contents($root . '/app/badge.blade.php', "<b>{{ \$total }}</b>\n");

    if (! $laravel) {
        unlink($root . '/artisan');
    }

    [$viewStatus, $viewOutput] = runTestCommand(new FakeRunner(), $root, TestOptions::parse([...$options, '--files=app/card.blade.php,app/badge.blade.php']), TemporaryDirectory::create());
    [$bothStatus, $bothOutput] = runTestCommand(new FakeRunner(), $root, TestOptions::parse([...$options, '--files=app/Order.php,app/card.blade.php']), TemporaryDirectory::create());

    $notMeasured = "Blade views are not measured here (--no-blade, or no artisan and no --views), so the check leaves out: ";

    expect($viewStatus)->toBe(0)
        ->and($viewOutput)->toBe($notMeasured . "app/badge.blade.php, app/card.blade.php\nNo changed file inside <source>: nothing to measure.\n")
        ->and($bothStatus)->toBe(0)
        ->and($bothOutput)->toStartWith($notMeasured . "app/card.blade.php\n\nCoverage: ")
        ->and($bothOutput)->toEndWith("The changed files are 100% covered.\n");
})->with([
    'with --no-blade' => [['--no-blade'], true],
    'without artisan nor --views' => [[], false],
]);

it('leaves the views out with --no-blade', function (): void {
    $root = laravelProject();
    $runner = new FakeRunner();

    runTestCommand($runner, $root, TestOptions::parse(['--no-blade']), TemporaryDirectory::create());

    expect($runner->lists)->toHaveKey('SONDA_VIEWS', '[]')
        ->toHaveKey('SONDA_TARGET', Settings::listValue([$root . '/app']));
});

it('refuses to work under a directory open to other users, before running anything', function (string $shared): void {
    $root = fakeProject();
    $temporary = TemporaryDirectory::create();
    $work = $temporary . '/sonda/' . substr(sha1($root), 0, 12);
    mkdir($temporary . '/sonda', $shared === 'root' ? 0o755 : 0o700);

    if ($shared === 'project') {
        mkdir($work, 0o755);
    }

    $runner = new FakeRunner();
    $refused = $shared === 'root' ? $temporary . '/sonda' : $work;

    expect(fn (): array => runTestCommand($runner, $root, TestOptions::parse([]), $temporary))
        ->toThrow(RuntimeException::class, "The directory {$refused} is open to other users: chmod 700 on it fixes that.")
        ->and($runner->calls)->toBe(0);
})->with(['root', 'project']);

it('lists the coverage of each file with --text', function (): void {
    $root = fakeProject();

    [$status, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--text']), TemporaryDirectory::create());

    expect($status)->toBe(0)
        ->and($output)->toContain("\nCoverage: lines 3/3 (100.00%), branches 2/2 (100.00%)\napp/Order.php: lines 3/3 (100.00%), branches 2/2 (100.00%)\n");
});

it('fails below the floors of --min-lines and --min-branches, saying which, and passes at them', function (): void {
    $root = fakeProject();

    [$below, $belowOutput] = runTestCommand(new FakeRunner(hits: [0 => 1, 2 => 1]), $root, TestOptions::parse(['--min-lines=70', '--min-branches=50', '--html=build/html']), TemporaryDirectory::create());
    [$at] = runTestCommand(new FakeRunner(hits: [0 => 1, 2 => 1]), $root, TestOptions::parse(['--min-lines=66.66', '--min-branches=50']), TemporaryDirectory::create());
    [$failedRun] = runTestCommand(new FakeRunner(status: 2, hits: [0 => 1, 2 => 1]), $root, TestOptions::parse(['--min-lines=70']), TemporaryDirectory::create());

    expect($below)->toBe(1)
        ->and($belowOutput)->toContain("Coverage below the minimum: lines 66.67% < 70.00%\n")
        ->toContain('HTML report in ')
        ->and($at)->toBe(0)
        ->and($failedRun)->toBe(2);
});

it('runs quietly when a file of the source requires another by its path, which is measured too', function (): void {
    $root = fakeProject();
    file_put_contents($root . '/app/helpers.php', "<?php\n\nfunction fake_helper(): int\n{\n    return 1;\n}\n");
    file_put_contents($root . '/app/Boot.php', "<?php\n\nrequire __DIR__ . '/helpers.php';\n");
    $runner = new FakeRunner();

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse([]), TemporaryDirectory::create());

    expect($status)->toBe(0)
        ->and($output)->toBe("\nCoverage: lines 3/5 (60.00%), branches 2/2 (100.00%)\n")
        ->and($runner->calls)->toBe(1);
});

it("refuses to run when a file of Composer's files autoload is also required directly, which would declare it twice", function (): void {
    $root = fakeProject();
    mkdir($root . '/vendor/composer');
    file_put_contents($root . '/app/helpers.php', "<?php\n\nfunction fake_helper(): int\n{\n    return 1;\n}\n");
    file_put_contents($root . '/app/Boot.php', "<?php\n\nrequire_once __DIR__ . '/helpers.php';\n");
    file_put_contents($root . '/vendor/composer/autoload_files.php', "<?php\n\nreturn ['h' => dirname(__DIR__, 2) . '/app/helpers.php'];\n");
    $runner = new FakeRunner();

    expect(fn (): array => runTestCommand($runner, $root, TestOptions::parse([]), TemporaryDirectory::create()))
        ->toThrow(RuntimeException::class, "app/helpers.php is in Composer's files key and is still loaded by a direct require in app/Boot.php:3: under Sonda it would be declared twice. Drop the require.")
        ->and($runner->calls)->toBe(0);
});

it('measures the whole project when a floor is asked for, and keeps the verdict on the files given', function (): void {
    $root = fakeProject();
    file_put_contents($root . '/app/Extra.php', "<?php\n\nfunction extra(): int\n{\n    return 1;\n}\n");
    $runner = new FakeRunner();

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse(['--files=app/Order.php', '--min-lines=50']), TemporaryDirectory::create());
    [$narrowStatus, $narrowOutput] = runTestCommand($narrow = new FakeRunner(), $root, TestOptions::parse(['--files=app/Order.php']), TemporaryDirectory::create());

    expect($status)->toBe(0)
        ->and($runner->lists['SONDA_ONLY'])->toBe('[]')
        ->and($output)->toContain("\nCoverage: lines 3/4 (75.00%), branches 2/2 (100.00%)\n")
        ->toContain("The changed files are 100% covered.\n")
        ->and($narrowStatus)->toBe(0)
        ->and($narrow->lists['SONDA_ONLY'])->toBe(Settings::listValue([$root . '/app/Order.php']))
        ->and($narrowOutput)->toContain("\nCoverage: lines 3/3 (100.00%), branches 2/2 (100.00%)\n");
});

it('fails the floor on the whole project even when the files given are all covered', function (): void {
    $root = fakeProject();
    file_put_contents($root . '/app/Extra.php', "<?php\n\nfunction extra(): int\n{\n    return 1;\n}\n");

    [$status, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--files=app/Order.php', '--min-lines=80']), TemporaryDirectory::create());

    expect($status)->toBe(1)
        ->and($output)->toContain("Coverage below the minimum: lines 75.00% < 80.00%\n")
        ->toContain("The changed files are 100% covered.\n");
});

/**
 * The fake project committed, with a test suite of tests/OrderTest.php and tests/OtherTest.php,
 * and Order.php changed since master.
 */
/** @param int $orderTests how many test files tests/Order{n}Test.php it has, beside OrderTest.php and OtherTest.php */
function affectedFakeProject(int $orderTests = 0, string $groups = '', string $suite = '<directory>tests</directory>'): string
{
    $root = fakeProject(<<<XML
    <phpunit bootstrap="vendor/autoload.php">
        <testsuites><testsuite name="Unit">{$suite}</testsuite></testsuites>{$groups}
        <source>
            <include><directory>app</directory></include>
            <exclude><directory>app/Providers</directory></exclude>
        </source>
    </phpunit>
    XML);
    mkdir($root . '/tests');
    touch($root . '/tests/OrderTest.php');
    touch($root . '/tests/OtherTest.php');

    for ($number = 1; $number <= $orderTests; $number++) {
        touch($root . "/tests/Order{$number}Test.php");
    }

    gitRepository($root);
    commitAll($root);
    file_put_contents($root . '/app/Order.php', str_replace('return $quantity;', 'return $quantity; // changed', (string) file_get_contents($root . '/app/Order.php')));

    return $root;
}

/** Where the command keeps the test map of a project, under a temporary root. */
function testMapPath(string $temporaryRoot, string $root): string
{
    $directory = $temporaryRoot . '/sonda/' . substr(sha1($root), 0, 12);
    mkdir($directory, 0o700, true);
    chmod($temporaryRoot . '/sonda', 0o700);

    return $directory . '/tests.map';
}

it('runs only the test files the map says run what changed', function (): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    $runner = new FakeRunner();

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel']), $temporaryRoot);

    expect($status)->toBe(0, $output)
        ->and($output)->toStartWith("Running only the affected tests: tests/OrderTest.php\n\nCoverage: ")
        ->and(array_slice($runner->command, -1))->toBe([$root . '/tests/OrderTest.php']);
});

it('runs the test files the configuration puts in the group arch whatever changed, but those that declare no test', function (): void {
    $root = fakeProject(<<<'XML'
    <phpunit bootstrap="vendor/autoload.php">
        <testsuites>
            <testsuite name="Unit"><directory>tests/Unit</directory></testsuite>
            <testsuite name="Arch"><directory groups="arch">tests/Arch</directory></testsuite>
        </testsuites>
        <source><include><directory>app</directory></include></source>
    </phpunit>
    XML);
    mkdir($root . '/tests/Unit', 0o777, true);
    mkdir($root . '/tests/Arch');
    touch($root . '/tests/Unit/OrderTest.php');
    touch($root . '/tests/Arch/LayersTest.php');
    file_put_contents($root . '/tests/Arch/BaseTest.php', '<?php abstract class BaseTest {}');
    gitRepository($root);
    commitAll($root);
    file_put_contents($root . '/app/Order.php', str_replace('return $quantity;', 'return $quantity; // changed', (string) file_get_contents($root . '/app/Order.php')));
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/Unit/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/Arch/LayersTest.php' => [$root . '/app/Rules.php']])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    $runner = new FakeRunner();

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel']), $temporaryRoot);

    expect($status)->toBe(0, $output)
        ->and($output)->toStartWith("Running only the affected tests: tests/Arch/LayersTest.php, tests/Unit/OrderTest.php\n")
        ->and(array_slice($runner->command, -2))->toBe([$root . '/tests/Arch/LayersTest.php', $root . '/tests/Unit/OrderTest.php']);
});

it('instruments the whole project for the affected tests, for the map to learn all they run, and reports only what changed', function (): void {
    $root = affectedFakeProject();
    file_put_contents($root . '/app/Invoice.php', "<?php\n\nfinal class Invoice\n{\n    public function total(): int\n    {\n        return 1;\n    }\n}\n");
    Git::run($root, ['add', 'app/Invoice.php']);
    Git::run($root, ['commit', '-q', '-m', 'invoice']);
    touch($root . '/tests/NewTest.php');
    $temporaryRoot = TemporaryDirectory::create();
    $mapPath = testMapPath($temporaryRoot, $root);
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save($mapPath, $root, $root . '/phpunit.xml');
    $runner = new FakeRunner(tests: ['OrderTest::test' => [$root . '/tests/OrderTest.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]], 'NewTest::test' => [$root . '/tests/NewTest.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]]]);

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel', '--text']), $temporaryRoot);

    expect($status)->toBe(0, $output)
        ->and($output)->toStartWith("Running only the affected tests: tests/NewTest.php, tests/OrderTest.php\n\nCoverage: lines 3/3 (100.00%), branches 2/2 (100.00%)\n")
        ->and($runner->lists['SONDA_ONLY'])->toBe('[]')
        ->and($output)->not->toContain('Invoice.php')
        ->and(TestMap::load($mapPath, $root, $root . '/phpunit.xml')->sources)->toBe([$root . '/tests/NewTest.php' => [$root . '/app/Order.php'], $root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []]);
});

it('teaches the map nothing from a run that instruments only some files', function (): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    $mapPath = testMapPath($temporaryRoot, $root);
    $runner = new FakeRunner(tests: ['OrderTest::test' => [$root . '/tests/OrderTest.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]]]);

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master', '--no-parallel']), $temporaryRoot);

    expect($status)->toBe(0, $output)
        ->and($runner->lists['SONDA_ONLY'])->toBe(Settings::listValue([$root . '/app/Order.php']))
        ->and(is_file($mapPath))->toBeFalse();
});

it('recognizes explicit test paths after Pest flags when deciding whether to use affected tests', function (): void {
    $root = affectedFakeProject();
    touch($root . '/vendor/bin/pest');
    $runner = new FakeRunner();

    [, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master', '--affected', '--retry', 'tests/OrderTest.php']), TemporaryDirectory::create());

    expect($output)->toStartWith("--affected ignored: the tests to run were given.\n")
        ->and(array_slice($runner->command, -2))->toBe(['--retry', 'tests/OrderTest.php']);
});

it('leaves the choice of the tests to the suites given to the runner, which test files beside them would override', function (string ...$suites): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    $runner = new FakeRunner();

    [, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel', '--', ...$suites]), $temporaryRoot);

    expect($output)->toStartWith("--affected ignored: the test suites to run were given.\n")
        ->and(array_slice($runner->command, -count($suites)))->toBe($suites);
})->with([
    'a suite, its name apart' => ['--testsuite', 'integration'],
    'a suite left out, its name inline' => ['--exclude-testsuite=unit'],
]);

it('leaves the choice of the tests to a file of test files given to the runner, which would run beside the affected ones', function (string ...$testFilesFile): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    $runner = new FakeRunner();

    [, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel', ...$testFilesFile]), $temporaryRoot);

    expect($output)->toStartWith("--affected ignored: the tests to run were given in a file (--test-files-file).\n")
        ->and(array_slice($runner->command, -count($testFilesFile)))->toBe($testFilesFile);
})->with([
    'the file apart' => ['--test-files-file', 'tests.txt'],
    'the file inline' => ['--test-files-file=tests.txt'],
]);

it('leaves the choice of the tests to the groups given to the runner when the configuration chooses groups, whose other tests the map has not seen', function (string ...$groups): void {
    $root = affectedFakeProject(groups: '<groups><exclude><group>slow</group></exclude></groups>');
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    $runner = new FakeRunner();

    [, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel', ...$groups]), $temporaryRoot);

    expect($output)->toStartWith("--affected ignored: the groups to run were given, in place of those of the configuration, whose tests alone the map knows.\n")
        ->and(array_slice($runner->command, -count($groups)))->toBe($groups);
})->with([
    'a group, its name apart' => ['--group', 'slow'],
    'a group left out, its name inline' => ['--exclude-group=none'],
]);

it('leaves the choice of the tests to the groups when the configuration puts the tests of a directory or a file of its suites in groups, which the test files handed by their paths do not get', function (string $suite, string $groups, string ...$arguments): void {
    $root = affectedFakeProject(groups: $groups, suite: $suite);
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    $runner = new FakeRunner();

    [, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel', ...$arguments]), $temporaryRoot);

    expect($output)->toStartWith("--affected ignored: groups choose the tests to run, and the configuration puts the tests of a directory or a file of its suites in groups (groups=\"...\"), which the runner gives them only from its suites, not from the test files --affected would hand it.\n")
        ->and($runner->command)->not->toContain($root . '/tests/OrderTest.php');
})->with([
    'a group left out by the runner, of a directory' => ['<directory groups="feature">tests</directory>', '', '--exclude-group', 'feature'],
    'a group given to the runner, of a file' => ['<directory>tests</directory><file groups="smoke">tests/OtherTest.php</file>', '', '--group=default'],
    'groups chosen by the configuration alone' => ['<directory groups="unit">tests</directory>', '<groups><include><group>unit</group></include></groups>', '--filter', 'total'],
]);

it('runs the affected tests when the groups come from one side alone, which narrow the tests the map knows', function (string $groups, string ...$arguments): void {
    $root = affectedFakeProject(groups: $groups);
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    $runner = new FakeRunner();

    [, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel', ...$arguments]), $temporaryRoot);

    expect($output)->toStartWith("Running only the affected tests: tests/OrderTest.php\n")
        ->and(array_slice($runner->command, -count($arguments) - 1))->toBe([...$arguments, $root . '/tests/OrderTest.php']);
})->with([
    'given to the runner, the configuration choosing none' => ['', '--group', 'slow'],
    'chosen by the configuration alone, as in the run the map learned from' => ['<groups><exclude><group>slow</group></exclude></groups>', '--filter', 'total'],
]);

it('runs the affected tests when the configuration puts the tests of a directory in groups but no groups choose the tests', function (): void {
    $root = affectedFakeProject(suite: '<directory groups="feature">tests</directory>');
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    $runner = new FakeRunner();

    [, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel', '--filter', 'total']), $temporaryRoot);

    expect($output)->toStartWith("Running only the affected tests: tests/OrderTest.php\n")
        ->and(array_slice($runner->command, -3))->toBe(['--filter', 'total', $root . '/tests/OrderTest.php']);
});

it('leaves the choice of the tests to --no-configuration, which sets aside the configuration the map learned the tests from', function (): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    $runner = new FakeRunner();

    [, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel', '--', '--no-configuration']), $temporaryRoot);

    expect($output)->toStartWith("--affected ignored: --no-configuration sets aside the configuration, by whose suites and groups the map learned the tests to run.\n")
        ->and(array_slice($runner->command, -1))->toBe(['--no-configuration']);
});

it('leaves the choice of the tests to --all, which runs the tests the configuration leaves out', function (): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    $runner = new FakeRunner();

    [, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel', '--all']), $temporaryRoot);

    expect($output)->toStartWith("--affected ignored: --all sets aside the groups and the default suite of the configuration, whose tests alone the map knows.\n")
        ->and(array_slice($runner->command, -1))->toBe(['--all']);
});

it('uses the selected runner syntax for optional values when deciding whether tests were specified', function (bool $parallel, bool $hasParaTest, string $value, string $expectedOutput): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');

    if ($hasParaTest) {
        touch($root . '/vendor/bin/paratest');
    }

    $options = new TestOptions(files: ['app/Order.php'], parallel: $parallel, affected: true, runnerArguments: ['--colors', $value]);
    [, $output] = runTestCommand(new FakeRunner(), $root, $options, $temporaryRoot);

    expect($output)->toStartWith($expectedOutput);
})->with([
    'parallel with ParaTest' => [true, true, 'never', "Running only the affected tests: tests/OrderTest.php\n"],
    'serial despite ParaTest' => [false, true, 'tests/OrderTest.php', "--affected ignored: the tests to run were given.\n"],
    'parallel without ParaTest' => [true, false, 'tests/OrderTest.php', "--affected ignored: the tests to run were given.\n"],
]);

it('runs the whole suite and measures the whole project when the map cannot tell, and saves what the run learned', function (): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    $mapPath = testMapPath($temporaryRoot, $root);
    $runner = new FakeRunner(tests: ['OrderTest::test' => [$root . '/tests/OrderTest.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]], 'OtherTest::test' => [$root . '/tests/OtherTest.php', 'unknown', true, 0.0, []]]);

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel']), $temporaryRoot);

    expect($status)->toBe(0, $output)
        ->and($output)->toStartWith("Running the whole suite and measuring the whole project: this project has no test map yet; a run of the whole suite that passes with no arguments for the runner creates it.\n\nCoverage: ")
        ->and($runner->command)->not->toContain($root . '/tests/OrderTest.php')
        ->and($runner->lists['SONDA_ONLY'])->toBe('[]')
        ->and(TestMap::load($mapPath, $root, $root . '/phpunit.xml'))
        ->sources->toBe([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])
        ->fingerprint->toBe(TestMap::fingerprint($root . '/phpunit.xml'));
});

it('runs the whole suite when the configuration, git-ignored, changed since a run of its whole suite that passed taught the map, and holds the map to it after one', function (): void {
    $root = affectedFakeProject();
    // The project commits phpunit.xml.dist and keeps its own copy, phpunit.xml, out of git.
    copy($root . '/phpunit.xml', $root . '/phpunit.xml.dist');
    file_put_contents($root . '/.gitignore', "/phpunit.xml\n");
    Git::run($root, ['rm', '-q', '--cached', 'phpunit.xml']);
    Git::run($root, ['add', 'phpunit.xml.dist', '.gitignore']);
    Git::run($root, ['commit', '-q', '-m', 'ignored configuration']);
    $temporaryRoot = TemporaryDirectory::create();
    $mapPath = testMapPath($temporaryRoot, $root);
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save($mapPath, $root, $root . '/phpunit.xml');
    file_put_contents($root . '/phpunit.xml', str_replace('<source>', '<php><env name="ORDER_MODE" value="strict"/></php><source>', (string) file_get_contents($root . '/phpunit.xml')));
    $runner = new FakeRunner(tests: ['OrderTest::test' => [$root . '/tests/OrderTest.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]], 'OtherTest::test' => [$root . '/tests/OtherTest.php', 'unknown', true, 0.0, []]]);

    [$status, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=HEAD', '--affected', '--no-parallel']), $temporaryRoot);
    [, $next] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--changed=HEAD', '--affected', '--no-parallel']), $temporaryRoot);

    expect($status)->toBe(0, $output)
        ->and($output)->toStartWith("Running the whole suite and measuring the whole project: phpunit.xml changed since a run of its whole suite that passed last taught the test map.\n")
        ->and($runner->command)->not->toContain($root . '/tests/OrderTest.php')
        // OtherTest.php hit no probe in the run of the whole suite: the map runs it whatever changed.
        ->and($next)->toStartWith("Running only the affected tests: tests/OrderTest.php, tests/OtherTest.php\n");
});

it('starts no test map from a run that passed with no arguments but finished no test of some test file, saying so', function (int $orderTests, string $unrecorded): void {
    $root = affectedFakeProject($orderTests);
    $temporaryRoot = TemporaryDirectory::create();
    $mapPath = testMapPath($temporaryRoot, $root);
    $runner = new FakeRunner(tests: ['OtherTest::test' => [$root . '/tests/OtherTest.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]]]);

    [$status, $output] = runTestCommand($runner, $root, new TestOptions(parallel: false), $temporaryRoot);

    expect($status)->toBe(0, $output)
        ->and($output)->toStartWith("The test map does not start from this run: no test of {$unrecorded} finished, so the next --affected runs the whole suite.\n\nCoverage: ")
        ->and(is_file($mapPath))->toBeFalse();
})->with([
    'one test file' => [0, 'tests/OrderTest.php'],
    'ten test files, named' => [9, 'tests/Order1Test.php, tests/Order2Test.php, tests/Order3Test.php, tests/Order4Test.php, tests/Order5Test.php, tests/Order6Test.php, tests/Order7Test.php, tests/Order8Test.php, tests/Order9Test.php, tests/OrderTest.php'],
    'more than ten, counted' => [10, '11 test files'],
]);

it('starts the test map from a run of the suites PHPUnit runs with no arguments, those defaultTestSuite names', function (): void {
    $root = affectedFakeProject();
    file_put_contents($root . '/phpunit.xml', <<<'XML'
    <phpunit bootstrap="vendor/autoload.php" defaultTestSuite="Unit">
        <testsuites>
            <testsuite name="Unit"><directory>tests</directory></testsuite>
            <testsuite name="Integration"><directory>integration</directory></testsuite>
        </testsuites>
        <source><include><directory>app</directory></include></source>
    </phpunit>
    XML);
    mkdir($root . '/integration');
    touch($root . '/integration/OrderDatabaseTest.php');
    $temporaryRoot = TemporaryDirectory::create();
    $mapPath = testMapPath($temporaryRoot, $root);
    $tests = ['OrderTest::test' => [$root . '/tests/OrderTest.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]], 'OtherTest::test' => [$root . '/tests/OtherTest.php', 'unknown', true, 0.0, []]];

    [$status, $output] = runTestCommand(new FakeRunner(tests: $tests), $root, new TestOptions(parallel: false), $temporaryRoot);

    expect($status)->toBe(0, $output)
        ->and($output)->toStartWith("\nCoverage: ")
        ->and(TestMap::load($mapPath, $root, $root . '/phpunit.xml')->sources)->toBe([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []]);
});

it('starts no test map from a run that PHPUnit stopped before its last test, saying so', function (): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    $mapPath = testMapPath($temporaryRoot, $root);
    $tests = ['OrderTest::test' => [$root . '/tests/OrderTest.php', 'unknown', true, 0.0, []], 'OtherTest::test' => [$root . '/tests/OtherTest.php', 'unknown', true, 0.0, []]];

    [$status, $output] = runTestCommand(new FakeRunner(tests: $tests, aborted: true), $root, new TestOptions(parallel: false), $temporaryRoot);

    expect($status)->toBe(0, $output)
        ->and($output)->toStartWith("The test map does not start from this run: PHPUnit stopped it before its last test, as the configuration asks, so the next --affected runs the whole suite.\n\nCoverage: ")
        ->and(is_file($mapPath))->toBeFalse();
});

it('says that the tests run with the arguments for the runner when the map cannot tell, and not that the whole suite runs', function (): void {
    $root = affectedFakeProject();
    $runner = new FakeRunner(tests: ['OrderTest::test' => [$root . '/tests/OrderTest.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]]]);

    [, $output] = runTestCommand($runner, $root, new TestOptions(files: ['app/Order.php'], parallel: false, affected: true, runnerArguments: ['--filter', 'OrderTest']), TemporaryDirectory::create());

    expect($output)->toStartWith("Running the tests with the arguments for the runner and measuring the whole project: this project has no test map yet; a run of the whole suite that passes with no arguments for the runner creates it.\n")
        ->and(array_slice($runner->command, -2))->toBe(['--filter', 'OrderTest']);
});

it('says that the arguments for the runner keep a run from starting the test map when nothing else does', function (array $runnerArguments, string $named): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    $mapPath = testMapPath($temporaryRoot, $root);
    $tests = ['OrderTest::test' => [$root . '/tests/OrderTest.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]], 'OtherTest::test' => [$root . '/tests/OtherTest.php', 'unknown', true, 0.0, []]];

    [$status, $output] = runTestCommand(new FakeRunner(tests: $tests), $root, new TestOptions(files: ['app/Order.php'], parallel: false, affected: true, runnerArguments: $runnerArguments), $temporaryRoot);

    expect($status)->toBe(0, $output)
        ->and($output)->toStartWith("Running the tests with the arguments for the runner and measuring the whole project: this project has no test map yet; a run of the whole suite that passes with no arguments for the runner creates it.\nThe test map does not start from this run: the runner got arguments ({$named}), and a map starts only from a run of the whole suite with none but a configuration, so the next --affected runs the whole suite.\n\nCoverage: ")
        ->and(is_file($mapPath))->toBeFalse();
})->with([
    'a log' => [['--log-junit=/tmp/junit.xml'], '--log-junit=/tmp/junit.xml'],
    'several' => [['--colors=never', '--processes', '4'], '--colors=never --processes 4'],
    'a configuration and another' => [['-c', 'phpunit.xml', '--colors=never'], '-c phpunit.xml --colors=never'],
]);

it('starts no test map from a run that may have run only some tests, for a later --affected to leave none out', function (TestOptions $options, int $status): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    $mapPath = testMapPath($temporaryRoot, $root);
    file_put_contents($mapPath, 'not serialized');
    $runner = new FakeRunner($status, tests: ['OrderTest::test' => [$root . '/tests/OrderTest.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]]]);

    [, $output] = runTestCommand($runner, $root, $options, $temporaryRoot);

    expect($runner->calls)->toBe(1)
        ->and(file_get_contents($mapPath))->toBe('not serialized')
        ->and($output)->not->toContain('The test map does not start');
})->with([
    'a filter' => [new TestOptions(parallel: false, runnerArguments: ['--filter', 'OrderTest']), 0],
    'a filter with --affected and no map' => [new TestOptions(changed: 'master', parallel: false, affected: true, runnerArguments: ['--filter', 'OrderTest']), 0],
    'a configuration and a filter' => [new TestOptions(parallel: false, runnerArguments: ['-c', 'phpunit.xml', '--filter', 'OrderTest']), 0],
    'a test path' => [new TestOptions(parallel: false, runnerArguments: ['tests/OrderTest.php']), 0],
    'a suite' => [new TestOptions(parallel: false, runnerArguments: ['--testsuite', 'Unit']), 0],
    'a run that failed' => [new TestOptions(parallel: false), 1],
]);

/** The affected fake project with a second configuration, phpunit.unit.xml, whose only suite is tests/OrderTest.php. */
function projectWithUnitConfiguration(): string
{
    $root = affectedFakeProject();
    file_put_contents($root . '/phpunit.unit.xml', str_replace('<directory>tests</directory>', '<file>tests/OrderTest.php</file>', (string) file_get_contents($root . '/phpunit.xml')));
    Git::run($root, ['add', 'phpunit.unit.xml']);
    Git::run($root, ['commit', '-q', '-m', 'unit configuration']);

    return $root;
}

it('keeps the map of each configuration apart: a run of another neither prunes the map of the project nor learns from it, and starts its own', function (): void {
    $root = projectWithUnitConfiguration();
    $temporaryRoot = TemporaryDirectory::create();
    $mapPath = testMapPath($temporaryRoot, $root);
    $projectMap = new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => [$root . '/app/Order.php']], fingerprint: TestMap::fingerprint($root . '/phpunit.xml'));
    $projectMap->save($mapPath, $root, $root . '/phpunit.xml');

    $runner = new FakeRunner(tests: ['OrderTest::test' => [$root . '/tests/OrderTest.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]]]);

    [$status, $output] = runTestCommand($runner, $root, new TestOptions(parallel: false, runnerArguments: ['-c', 'phpunit.unit.xml']), $temporaryRoot);
    [, $affected] = runTestCommand($affectedRunner = new FakeRunner(), $root, new TestOptions(changed: 'master', parallel: false, affected: true, runnerArguments: ['--configuration=phpunit.unit.xml']), $temporaryRoot);
    [, $projectAffected] = runTestCommand(new FakeRunner(), $root, new TestOptions(changed: 'master', parallel: false, affected: true), $temporaryRoot);

    expect($status)->toBe(0, $output)
        ->and($output)->not->toContain('The test map does not start')
        ->and(TestMap::load($mapPath, $root, $root . '/phpunit.xml'))->toEqual($projectMap)
        ->and(TestMap::load($mapPath, $root, $root . '/phpunit.unit.xml')->sources)->toBe([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php']])
        ->and($affected)->toStartWith("Running only the affected tests: tests/OrderTest.php\n")
        ->and(array_slice($affectedRunner->command, -2))->toBe(['--configuration=phpunit.unit.xml', $root . '/tests/OrderTest.php'])
        ->and($projectAffected)->toStartWith("Running only the affected tests: tests/OrderTest.php, tests/OtherTest.php\n");
});

it('runs the whole suite of another configuration that has no map yet, whatever the map of the project knows', function (): void {
    $root = projectWithUnitConfiguration();
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php']])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    $runner = new FakeRunner();

    [, $output] = runTestCommand($runner, $root, new TestOptions(changed: 'master', parallel: false, affected: true, runnerArguments: ['-c', 'phpunit.unit.xml']), $temporaryRoot);

    expect($output)->toStartWith("Running the whole suite and measuring the whole project: this project has no test map yet; a run of the whole suite that passes with no arguments for the runner creates it.\n")
        ->and(array_slice($runner->command, -2))->toBe(['-c', 'phpunit.unit.xml']);
});

it('adds to a test map there is what a run of some tests ran', function (): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    $mapPath = testMapPath($temporaryRoot, $root);
    // Under a configuration that has changed since: a run of some tests does not tell the map its tests.
    new TestMap([$root . '/tests/OtherTest.php' => []], fingerprint: 'older')->save($mapPath, $root, $root . '/phpunit.xml');
    $runner = new FakeRunner(1, tests: ['OrderTest::test' => [$root . '/tests/OrderTest.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]]]);

    runTestCommand($runner, $root, new TestOptions(parallel: false, runnerArguments: ['--filter', 'OrderTest']), $temporaryRoot);

    expect(TestMap::load($mapPath, $root, $root . '/phpunit.xml'))
        ->sources->toBe([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])
        ->fingerprint->toBe('older');
});

it('holds a test map there is to the configuration as it is now only after a passing run of the whole suite that ran all its tests, saying why a passing run of it does not', function (int $status, bool $aborted, array $tests, array $arguments, bool $refreshed, array $said): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    $mapPath = testMapPath($temporaryRoot, $root);
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []], fingerprint: 'older')->save($mapPath, $root, $root . '/phpunit.xml');
    $records = [];
    $records['OrderTest::test'] = [$root . '/tests/OrderTest.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]];
    $records['OtherTest::test'] = [$root . '/tests/OtherTest.php', 'unknown', true, 0.0, []];
    $runner = new FakeRunner($status, tests: array_intersect_key($records, array_flip($tests)), aborted: $aborted);

    [, $output] = runTestCommand($runner, $root, new TestOptions(parallel: false, runnerArguments: $arguments), $temporaryRoot);

    expect(TestMap::load($mapPath, $root, $root . '/phpunit.xml')->fingerprint)->toBe($refreshed ? TestMap::fingerprint($root . '/phpunit.xml') : 'older', $output)
        ->and(array_values(preg_grep('/^The test map|^This run/', explode("\n", $output))))->toBe($said);
})->with([
    'a passing run of the whole suite' => [0, false, ['OrderTest::test', 'OtherTest::test'], [], true, []],
    'a passing run of the whole suite PHPUnit stopped' => [0, true, ['OrderTest::test', 'OtherTest::test'], [], false, ['This run does not hold the test map to phpunit.xml as it is now: PHPUnit stopped it before its last test, as the configuration asks, so the next --affected runs the whole suite.']],
    'a passing run of the whole suite that finished no test of a test file' => [0, false, ['OrderTest::test'], [], false, ['This run does not hold the test map to phpunit.xml as it is now: no test of tests/OtherTest.php finished, so the next --affected runs the whole suite.']],
    'a failing run of the whole suite' => [1, false, ['OrderTest::test', 'OtherTest::test'], [], false, []],
    'a failing run of the whole suite that finished no test of a test file' => [1, false, ['OrderTest::test'], [], false, []],
    'a passing filtered run of all the test files' => [0, false, ['OrderTest::test', 'OtherTest::test'], ['--filter', 'test'], false, []],
    'a passing filtered run of some test files' => [0, false, ['OrderTest::test'], ['--filter', 'OrderTest'], false, []],
]);

it('adds to a test map there is what a passing run of only some test files ran, which PHPUnit stopped, saying nothing of it', function (): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    $mapPath = testMapPath($temporaryRoot, $root);
    new TestMap([$root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save($mapPath, $root, $root . '/phpunit.xml');
    $runner = new FakeRunner(tests: ['OrderTest::test' => [$root . '/tests/OrderTest.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]]], aborted: true);

    [, $output] = runTestCommand($runner, $root, new TestOptions(parallel: false), $temporaryRoot);

    expect(TestMap::load($mapPath, $root, $root . '/phpunit.xml')->sources)->toBe([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])
        ->and($output)->not->toContain('The test map')
        ->and($output)->not->toContain('This run');
});

it('leaves --affected aside with a floor or with the tests to run given', function (): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    $floorRunner = new FakeRunner();
    $pathRunner = new FakeRunner();

    [, $withFloor] = runTestCommand($floorRunner, $root, TestOptions::parse(['--changed=master', '--affected', '--min-lines=1']), $temporaryRoot);
    [, $withPath] = runTestCommand($pathRunner, $root, TestOptions::parse(['--changed=master', '--affected', 'tests/OtherTest.php']), $temporaryRoot);

    expect($withFloor)->toStartWith("--affected ignored: with a coverage floor, the whole suite runs.\n")
        ->and($floorRunner->command)->not->toContain($root . '/tests/OrderTest.php')
        ->and($withPath)->toStartWith("--affected ignored: the tests to run were given.\n")
        ->and(array_slice($pathRunner->command, -1))->toBe(['tests/OtherTest.php']);
});

it('takes the files given as changed too when there is a reference', function (): void {
    $root = affectedFakeProject();
    file_put_contents($root . '/app/Invoice.php', "<?php\n\nfinal class Invoice\n{\n}\n");
    Git::run($root, ['add', 'app/Invoice.php']);
    Git::run($root, ['commit', '-q', '-m', 'invoice']);
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => [$root . '/app/Invoice.php']])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    $runner = new FakeRunner();

    [, $output] = runTestCommand($runner, $root, TestOptions::parse(['--changed=HEAD', '--files=app/Invoice.php', '--affected', '--no-parallel']), $temporaryRoot);

    expect($output)->toStartWith("Running only the affected tests: tests/OrderTest.php, tests/OtherTest.php\n")
        ->and(array_slice($runner->command, -2))->toBe([$root . '/tests/OrderTest.php', $root . '/tests/OtherTest.php']);
});

it('takes the files given as what changed when there is no reference', function (): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    $runner = new FakeRunner();

    [, $output] = runTestCommand($runner, $root, TestOptions::parse(['--files=app/Order.php', '--affected', '--no-parallel']), $temporaryRoot);

    expect($output)->toStartWith("Running only the affected tests: tests/OrderTest.php\n")
        ->and(array_slice($runner->command, -1))->toBe([$root . '/tests/OrderTest.php']);
});

it('counts the affected test files instead of naming them when they are more than ten', function (): void {
    $root = affectedFakeProject(12);
    $temporaryRoot = TemporaryDirectory::create();
    // The test files of the project the counts leave aside, which the map knows too.
    $sources = [$root . '/tests/OrderTest.php' => [], $root . '/tests/OtherTest.php' => []];

    foreach (range(1, 12) as $number) {
        $sources[$root . "/tests/Order{$number}Test.php"] = $number <= 11 ? [$root . '/app/Order.php'] : [];
    }

    new TestMap($sources)->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');

    [, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel']), $temporaryRoot);

    expect($output)->toStartWith("Running only the affected tests: 11 of 14 test files\n");
});

it('counts the affected test files against those of the map that still exist', function (): void {
    $root = affectedFakeProject(12);
    $temporaryRoot = TemporaryDirectory::create();
    // The test files of the project the counts leave aside, which the map knows too.
    $sources = [$root . '/tests/OrderTest.php' => [], $root . '/tests/OtherTest.php' => []];

    foreach (range(1, 12) as $number) {
        $sources[$root . "/tests/Order{$number}Test.php"] = $number <= 11 ? [$root . '/app/Order.php'] : [];
    }

    $sources[$root . '/tests/GoneTest.php'] = [];
    new TestMap($sources)->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');

    [, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel']), $temporaryRoot);

    expect($output)->toStartWith("Running only the affected tests: 11 of 14 test files\n");
});

it('counts the new test files among those the affected ones are counted against', function (): void {
    $root = affectedFakeProject(10);
    $temporaryRoot = TemporaryDirectory::create();
    // The test files of the project the counts leave aside, which the map knows too.
    $sources = [$root . '/tests/OrderTest.php' => [], $root . '/tests/OtherTest.php' => []];

    foreach (range(1, 10) as $number) {
        $sources[$root . "/tests/Order{$number}Test.php"] = [$root . '/app/Order.php'];
    }

    new TestMap($sources)->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    file_put_contents($root . '/tests/Order12Test.php', '<?php');
    file_put_contents($root . '/tests/Order13Test.php', '<?php');

    [, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel']), $temporaryRoot);

    expect($output)->toStartWith("Running only the affected tests: 12 of 14 test files\n");
});

it('names the affected test files when they are ten', function (): void {
    $root = affectedFakeProject(10);
    $temporaryRoot = TemporaryDirectory::create();
    // The test files of the project the counts leave aside, which the map knows too.
    $sources = [$root . '/tests/OrderTest.php' => [], $root . '/tests/OtherTest.php' => []];

    foreach (range(1, 10) as $number) {
        $sources[$root . "/tests/Order{$number}Test.php"] = [$root . '/app/Order.php'];
    }

    new TestMap($sources)->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');

    [, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel']), $temporaryRoot);

    expect($output)->toStartWith('Running only the affected tests: tests/Order10Test.php, ' . implode(', ', array_map(static fn (int $number): string => "tests/Order{$number}Test.php", range(1, 9))) . "\n");
});

it('reports the gaps of the whole project for GitLab Code Quality when nothing narrows the check', function (): void {
    $root = fakeProject();

    [, $output] = runTestCommand(new FakeRunner(hits: [0 => 1, 2 => 1]), $root, TestOptions::parse(['--code-quality=gl.json']), TemporaryDirectory::create());
    $issues = json_decode((string) file_get_contents($root . '/gl.json'), true);

    expect($output)->toEndWith("Code Quality report in {$root}/gl.json\n")
        ->and(array_column($issues, 'description'))->toBe(['Line 8 uncovered: no test runs it.', 'Branch at line 8 uncovered: some outcome of this decision was never tested.'])
        ->and($issues[0]['location']['path'])->toBe('app/Order.php')
        ->and(fileperms($root . '/gl.json') & 0o777)->toBe(0o644);
});

it('reports only the gaps of what changed, with paths from the root of the repository the project sits in', function (): void {
    $repository = TemporaryDirectory::create();
    $root = fakeProject();
    rename($root, $repository . '/project');
    $root = $repository . '/project';
    gitRepository($repository);
    commitAll($repository);
    file_put_contents($root . '/app/Order.php', str_replace('return $quantity;', 'return $quantity; // changed', (string) file_get_contents($root . '/app/Order.php')));

    [$status] = runTestCommand(new FakeRunner(hits: [0 => 1, 2 => 1]), $root, TestOptions::parse(['--changed=master', '--code-quality=gl.json']), TemporaryDirectory::create());
    $issues = json_decode((string) file_get_contents($root . '/gl.json'), true);

    expect($status)->toBe(1)
        ->and(array_column(array_column($issues, 'location'), 'path'))->toBe(['project/app/Order.php', 'project/app/Order.php']);
});

it('keeps the test map where --map says, relative to the project, and runs a test file whose test hit no probe whatever changed', function (): void {
    $root = affectedFakeProject();
    $runner = new FakeRunner(tests: ['OrderTest::test' => [$root . '/tests/OrderTest.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]], 'OtherTest::test' => [$root . '/tests/OtherTest.php', 'unknown', true, 0.0, []]]);

    runTestCommand($runner, $root, TestOptions::parse(['--map=.cache/sonda/tests.map']), TemporaryDirectory::create());
    [, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--changed=master', '--affected', '--map=.cache/sonda/tests.map', '--no-parallel']), TemporaryDirectory::create());

    expect(TestMap::load($root . '/.cache/sonda/tests.map', $root, $root . '/phpunit.xml'))
        ->sources->toBe([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])
        ->unseen->toBe([$root . '/tests/OtherTest.php'])
        ->and($output)->toStartWith("Running only the affected tests: tests/OrderTest.php, tests/OtherTest.php\n");
});

it('warns and still reports the coverage and the verdict when the test map cannot be saved', function (): void {
    $root = fakeProject();
    file_put_contents($root . '/blocker', '');

    [$status, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--map=blocker/tests.map', '--files=app/Order.php', '--affected']), TemporaryDirectory::create());

    expect($status)->toBe(0)
        ->and($output)->toBe("Running the whole suite and measuring the whole project: this project has no test map yet; a run of the whole suite that passes with no arguments for the runner creates it.\nWarning: Sonda could not save the test map, so the next --affected may run the whole suite: The directory {$root}/blocker could not be created.\n\nCoverage: lines 3/3 (100.00%), branches 2/2 (100.00%)\nThe changed files are 100% covered.\n");
});

it('leaves the map out of what changed even when --map reaches it through another path', function (): void {
    $root = affectedFakeProject();
    $runner = new FakeRunner(tests: ['OrderTest::test' => [$root . '/tests/OrderTest.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]], 'OtherTest::test' => [$root . '/tests/OtherTest.php', 'unknown', true, 0.0, []]]);

    runTestCommand($runner, $root, TestOptions::parse(['--map=.cache/sonda/tests.map']), TemporaryDirectory::create());
    [, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--changed=master', '--affected', '--map=tests/../.cache/sonda/tests.map', '--no-parallel']), TemporaryDirectory::create());

    expect($output)->toStartWith("Running only the affected tests: tests/OrderTest.php, tests/OtherTest.php\n");
});

it('leaves out of what changed the reports asked for and the configurations generated for ParaTest, which Sonda writes into the project', function (): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    mkdir($root . '/reports/html/js', 0777, true);

    foreach (['reports/cobertura.xml', 'reports/html/index.html', 'reports/html/js/file.js', 'clover.xml', 'coverage.cov', 'gl-code-quality.json', '.sonda-0123abcd.phpunit.xml', 'tests/.sonda-89abcdef.phpunit.xml'] as $report) {
        file_put_contents($root . '/' . $report, 'from the run before');
    }

    $reports = ['--cobertura=reports/cobertura.xml', '--html=reports/html', '--clover=clover.xml', '--cov=coverage.cov', '--code-quality=' . $root . '/gl-code-quality.json'];
    [$status, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel', ...$reports]), $temporaryRoot);

    expect($status)->toBe(0)
        ->and($output)->toStartWith("Running only the affected tests: tests/OrderTest.php\n");
});

it('leaves out of what changed each report asked for alone', function (string $option, string $report): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    file_put_contents($root . '/' . $report, 'from the run before');

    [, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel', $option . '=' . $report]), $temporaryRoot);

    expect($output)->toStartWith("Running only the affected tests: tests/OrderTest.php\n");
})->with([
    ['--clover', 'clover.xml'],
    ['--cov', 'coverage.cov'],
    ['--cobertura', 'cobertura.xml'],
    ['--code-quality', 'gl-code-quality.json'],
]);

it('still takes as changed a file beside a report, or a configuration of the project named like a generated one', function (string $changed): void {
    $root = affectedFakeProject();
    $temporaryRoot = TemporaryDirectory::create();
    new TestMap([$root . '/tests/OrderTest.php' => [$root . '/app/Order.php'], $root . '/tests/OtherTest.php' => []])->withFingerprint(TestMap::fingerprint($root . '/phpunit.xml'))->save(testMapPath($temporaryRoot, $root), $root, $root . '/phpunit.xml');
    file_put_contents($root . '/' . $changed, 'changed');

    [, $output] = runTestCommand(new FakeRunner(), $root, TestOptions::parse(['--changed=master', '--affected', '--no-parallel', '--html=reports', '--clover=clover.xml']), $temporaryRoot);

    expect($output)->toStartWith("Running the whole suite and measuring the whole project: {$changed} changed and is neither a <source> file nor a test file the whole suite runs.\n");
})->with(['reports.html', 'clover.xml.old', '.sonda-0123abcd.phpunit.xml.dist', 'sonda-0123abcd.phpunit.xml', '.sonda-0123abcg.phpunit.xml']);

it('warns when the details of some test could not be read, keeping the coverage', function (): void {
    [$status, $output] = runTestCommand(new FakeRunner(problems: ['Sonda could not read the file or the size of some test: Cannot access private property', 'Sonda could not instrument app/Order.php']), fakeProject(), new TestOptions(), TemporaryDirectory::create());

    expect($status)->toBe(0)
        ->and($output)->toContain("Coverage: lines 3/3 (100.00%), branches 2/2 (100.00%)\nWarning: Sonda could not read the file or the size of some test: Cannot access private property\nWarning: Sonda could not instrument app/Order.php\n");
});

it('points at nothing in Code Quality when what changed since the reference is outside the source', function (): void {
    $root = committedFakeProject();
    file_put_contents($root . '/app/Providers/AppProvider.php', "<?php\n\nfinal class AppProvider // changed\n{\n}\n");

    [, $output] = runTestCommand(new FakeRunner(hits: [0 => 1, 2 => 1]), $root, TestOptions::parse(['--changed=master', '--min-lines=1', '--code-quality=gl.json']), TemporaryDirectory::create());

    expect($output)->toStartWith("No changed file inside <source>: with a coverage floor, the whole project is measured.\n")
        ->and((string) file_get_contents($root . '/gl.json'))->toBe("[]\n");
});

it('instruments the files included by their path when the source has files the autoloader cannot load, or when asked', function (): void {
    $root = fakeProject();
    $automatic = new FakeRunner();
    runTestCommand($automatic, $root, new TestOptions(), TemporaryDirectory::create());
    file_put_contents($root . '/app/migration.php', "<?php\n\nreturn new class () {\n};\n");
    $detected = new FakeRunner();
    runTestCommand($detected, $root, new TestOptions(), TemporaryDirectory::create());
    $refused = new FakeRunner();
    runTestCommand($refused, $root, TestOptions::parse(['--no-includes']), TemporaryDirectory::create());
    unlink($root . '/app/migration.php');
    $asked = new FakeRunner();
    runTestCommand($asked, $root, TestOptions::parse(['--includes']), TemporaryDirectory::create());

    expect($automatic->environment['SONDA_INCLUDES'])->toBe('0')
        ->and($detected->environment['SONDA_INCLUDES'])->toBe('1')
        ->and($refused->environment['SONDA_INCLUDES'])->toBe('0')
        ->and($asked->environment['SONDA_INCLUDES'])->toBe('1');
});

it("leaves Composer's files out of what decides the includes, since the autoloader loads them", function (): void {
    $root = fakeProject();
    mkdir($root . '/vendor/composer');
    file_put_contents($root . '/app/helpers.php', "<?php\n\nfunction fake_helper(): int\n{\n    return 1;\n}\n");
    file_put_contents($root . '/vendor/composer/autoload_files.php', "<?php\n\nreturn ['h' => dirname(__DIR__, 2) . '/app/helpers.php'];\n");
    $runner = new FakeRunner();

    runTestCommand($runner, $root, new TestOptions(), TemporaryDirectory::create());

    expect($runner->environment['SONDA_INCLUDES'])->toBe('0');
});
