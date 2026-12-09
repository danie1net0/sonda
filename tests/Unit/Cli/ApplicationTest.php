<?php

declare(strict_types=1);

use Sonda\Cli\{Application, CompareCommand, Interrupted, ProcessRunner, TestCommand};
use Sonda\Project\TestSelection;

/** @return array{0: Application, 1: resource, 2: resource, 3: RecordingRunner} */
function application(): array
{
    $processes = new RecordingRunner();
    $output = memoryStream();
    $error = memoryStream();
    $result = [];
    $result[] = new Application(new TestCommand($processes, '/sonda', ['XDG_CACHE_HOME' => TemporaryDirectory::create()]), new CompareCommand($processes, '/sonda'), '1.2.3');
    $result[] = $output;
    $result[] = $error;
    $result[] = $processes;

    return $result;
}

it('prints the usage for help', function (string $argument): void {
    [$application, $output, $error] = application();

    expect($application->run([$argument], '/project', $output, $error))->toBe(0)
        ->and(streamContents($output))->toBe(Application::USAGE . "\n")
        ->and(streamContents($error))->toBe('');
})->with(['help', '--help', '-h']);

it('names in the usage every option of the runner Sonda reads and refuses abbreviated', function (): void {
    $readBySonda = new ReflectionClassConstant(TestSelection::class, 'READ_BY_SONDA')->getValue();
    $sentence = (string) preg_replace('/\s+/', ' ', Application::USAGE);

    expect($readBySonda)->toBeArray()->not->toBeEmpty()
        ->and($sentence)->toContain('Sonda reads --bootstrap, --configuration, ' . implode(', ', array_slice($readBySonda, 0, -1)) . ' and ' . end($readBySonda) . ': write them in full, an abbreviation is refused.');
});

it('prints its version', function (string $argument): void {
    [$application, $output, $error] = application();

    expect($application->run([$argument], '/project', $output, $error))->toBe(0)
        ->and(streamContents($output))->toBe("sonda 1.2.3\n")
        ->and(streamContents($error))->toBe('');
})->with(['--version', '-V']);

it('prints the usage without a command', function (): void {
    [$application, $output, $error] = application();

    expect($application->run([], '/project', $output, $error))->toBe(0)
        ->and(streamContents($output))->toContain('usage: sonda test');
});

it('rejects an unknown command', function (): void {
    [$application, $output, $error] = application();

    expect($application->run(['measure'], '/project', $output, $error))->toBe(1)
        ->and(streamContents($error))->toBe("Unknown command: measure\n\n" . Application::USAGE . "\n")
        ->and(streamContents($output))->toBe('');
});

it('reports a failure of the test command on the error stream', function (): void {
    [$application, $output, $error] = application();
    $project = TemporaryDirectory::create();

    expect($application->run(['test'], $project, $output, $error))->toBe(1)
        ->and(streamContents($error))->toBe("No phpunit.xml, phpunit.dist.xml or phpunit.xml.dist in {$project}.\n");
});

it('reports a bad option on the error stream', function (): void {
    [$application, $output, $error] = application();

    expect($application->run(['test', '--changed='], '/project', $output, $error))->toBe(1)
        ->and(streamContents($error))->toBe("The option --changed needs a value.\n");
});

it('hands the arguments after the command to the test command', function (): void {
    [$application, $output, $error, $runner] = application();
    $project = TemporaryDirectory::create();
    mkdir($project . '/vendor/bin', 0777, true);
    mkdir($project . '/app');
    file_put_contents($project . '/vendor/bin/phpunit', '');
    file_put_contents($project . '/vendor/autoload.php', '<?php');
    file_put_contents($project . '/phpunit.xml', '<phpunit><source><include><directory>app</directory></include></source></phpunit>');

    $application->run(['test', '--no-parallel', '--filter=Order'], $project, $output, $error);

    expect($runner->command)->toBe([PHP_BINARY, 'vendor/bin/phpunit', '--no-coverage', '--bootstrap=/sonda/bootstrap.php', '--filter=Order']);
});

it('hands the compare command its output directory and options, and reports a missing one', function (): void {
    [$application, $output, $error, $processes] = application();

    $status = $application->run(['compare', 'build/compare', '--processes=4', '--filter=Order'], '/project', $output, $error);
    $missing = $application->run(['compare', '--batch=80'], '/project', $output, $error);

    expect($status)->toBe(0)
        ->and($processes->command)->toBe(['bash', '/sonda/tools/compare-with-xdebug.sh', 'build/compare', '--filter=Order'])
        ->and($processes->environment)->toBe(['PROCESSES' => '4'])
        ->and($missing)->toBe(1)
        ->and(streamContents($error))->toContain('The compare command needs the output directory: sonda compare <output>.');
});

it('ends as the signal that cut the run short asked, saying so', function (): void {
    $interrupting = new class() implements ProcessRunner {
        public function run(array $command, array $environment, string $directory): int
        {
            throw new Interrupted(15);
        }
    };
    $project = TemporaryDirectory::create();
    mkdir($project . '/vendor/bin', 0777, true);
    mkdir($project . '/app');
    file_put_contents($project . '/vendor/bin/phpunit', '');
    file_put_contents($project . '/vendor/autoload.php', '<?php');
    file_put_contents($project . '/phpunit.xml', '<phpunit><source><include><directory>app</directory></include></source></phpunit>');
    $output = memoryStream();
    $error = memoryStream();
    $application = new Application(new TestCommand($interrupting, '/sonda', ['XDG_CACHE_HOME' => TemporaryDirectory::create()]), new CompareCommand($interrupting, '/sonda'), '1.2.3');

    expect($application->run(['test', '--no-parallel'], $project, $output, $error))->toBe(143)
        ->and(streamContents($error))->toBe("Interrupted by signal 15.\n");
});
