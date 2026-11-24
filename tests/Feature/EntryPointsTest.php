<?php

declare(strict_types=1);

use Sonda\Cli\Version;

/**
 * Runs an entry point of sonda (bootstrap.php, report.php) in a process of its own.
 *
 * @param list<string>          $arguments   after the script
 * @param array<string, string> $environment added to the one of the suite
 *
 * @return array{0: int, 1: string} the exit code and the output, the error output included
 */
function runEntryPoint(string $script, array $arguments, string $directory, array $environment = []): array
{
    $command = [PHP_BINARY, dirname(__DIR__, 2) . '/' . $script, ...$arguments];

    return commandStatusAndOutput($command, $directory, [...getenv(), 'XDEBUG_MODE' => 'off', ...$environment]);
}

it('stops the bootstrap with a message in English when the autoload gives no ClassLoader of Composer', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/src');
    file_put_contents($directory . '/autoload.php', '<?php return 1;');

    [$status, $output] = runEntryPoint('bootstrap.php', [], $directory, [
        'SONDA_AUTOLOAD' => $directory . '/autoload.php',
        'SONDA_TARGET' => $directory . '/src',
        'SONDA_CACHE' => $directory . '/cache',
        'SONDA_OUT' => $directory . '/runs',
    ]);

    expect($status)->toBe(255)
        ->and($output)->toContain("The autoload {$directory}/autoload.php did not return Composer's ClassLoader.");
});

it('builds no report outside the root of a project with vendor/autoload.php', function (): void {
    [$status, $output] = runEntryPoint('report.php', ['/runs', 'src', '/coverage.cov'], TemporaryDirectory::create());

    expect($status)->toBe(1)
        ->and($output)->toBe("Run report.php from the root of a project with vendor/autoload.php.\n");
});

it('ends the report with the message of a run directory it cannot read', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/runs');

    [$status, $output] = runEntryPoint('report.php', [$directory . '/runs', 'src', $directory . '/coverage.cov'], dirname(__DIR__, 2));

    expect($status)->toBe(1)
        ->and($output)->toBe("The directory {$directory}/runs has no sonda runs.\n");
});

it("runs the sonda classes of its own copy where the project's Composer maps the Sonda namespace elsewhere", function (): void {
    $root = TemporaryDirectory::create();
    $sonda = dirname(__DIR__, 2);
    mkdir($root . '/vendor');
    mkdir($root . '/decoy/Cli', 0o777, true);
    // What Composer's autoload.php does: its class loader goes ahead of the ones already registered.
    file_put_contents($root . '/vendor/autoload.php', <<<PHP
    <?php
    require '{$sonda}/vendor/autoload.php';

    \$loader = new \\Composer\\Autoload\\ClassLoader(__DIR__);
    \$loader->addPsr4('Sonda\\\\', __DIR__ . '/../decoy');
    \$loader->register(true);

    return \$loader;
    PHP);
    file_put_contents($root . '/decoy/Cli/Application.php', <<<'PHP'
    <?php
    namespace Sonda\Cli;

    final class Application
    {
        public function __construct(mixed ...$parts)
        {
        }

        public function run(mixed ...$parts): int
        {
            echo "the decoy ran\n";

            return 9;
        }
    }
    PHP);

    [$status, $output] = runEntryPoint('bin/sonda', ['--version'], $root);

    expect($output)->toBe('sonda ' . Version::of($sonda) . "\n")
        ->and($status)->toBe(0);
});

it("lets a PHP started with an environment of its own run under the prepend file, without sonda's settings", function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/script.php', '<?php echo "the script ran\n";');

    [$status, $output] = commandStatusAndOutput(
        [PHP_BINARY, '-d', 'auto_prepend_file=' . dirname(__DIR__, 2) . '/prepend.php', $directory . '/script.php'],
        $directory,
        ['XDEBUG_MODE' => 'off'],
    );

    expect($output)->toBe("the script ran\n")
        ->and($status)->toBe(0);
});

it("still requires the user's own prepend file in a PHP started without sonda's settings", function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/user-prepend.php', '<?php echo "the user prepend ran\n";');
    file_put_contents($directory . '/script.php', '<?php echo "the script ran\n";');

    [$status, $output] = commandStatusAndOutput(
        [PHP_BINARY, '-d', 'auto_prepend_file=' . dirname(__DIR__, 2) . '/prepend.php', $directory . '/script.php'],
        $directory,
        ['XDEBUG_MODE' => 'off', 'SONDA_PREPEND_CHAIN' => $directory . '/user-prepend.php'],
    );

    expect($output)->toBe("the user prepend ran\nthe script ran\n")
        ->and($status)->toBe(0);
});
