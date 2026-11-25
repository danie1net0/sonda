<?php

declare(strict_types=1);

use Sonda\Cli\Version;
use Sonda\{Run, Settings};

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

    return commandStatusAndOutput($command, $directory, [...inheritedEnvironment(), 'XDEBUG_MODE' => 'off', ...$environment]);
}

it('stops the bootstrap with a message in English when the autoload gives no ClassLoader of Composer', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/src');
    file_put_contents($directory . '/autoload.php', '<?php return 1;');

    [$status, $output] = runEntryPoint('bootstrap.php', [], $directory, [
        'SONDA_AUTOLOAD' => $directory . '/autoload.php',
        'SONDA_TARGET' => Settings::listValue([$directory . '/src']),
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

it('says that the files included by their path are not measured where another stream wrapper answers for files', function (): void {
    $directory = TemporaryDirectory::create();
    $sonda = dirname(__DIR__, 2);
    mkdir($directory . '/src');
    // A wrapper that hands every operation on to PHP's own, as the one of dg/bypass-finals does.
    file_put_contents($directory . '/autoload.php', <<<PHP
    <?php
    \$loader = require '{$sonda}/vendor/autoload.php';

    final class ForeignWrapper
    {
        public \$context;
        private \$handle;
        private \$directory;

        public static function install(): void
        {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
        }

        private static function native(Closure \$operation): mixed
        {
            stream_wrapper_restore('file');

            try {
                return \$operation();
            } finally {
                self::install();
            }
        }

        public function stream_open(string \$path, string \$mode): bool
        {
            \$this->handle = self::native(fn () => fopen(\$path, \$mode));

            return \$this->handle !== false;
        }

        public function stream_read(int \$count): string|false { return fread(\$this->handle, \$count); }
        public function stream_write(string \$data): int|false { return fwrite(\$this->handle, \$data); }
        public function stream_eof(): bool { return feof(\$this->handle); }
        public function stream_stat(): array|false { return fstat(\$this->handle); }
        public function stream_close(): void { fclose(\$this->handle); }
        public function stream_set_option(): bool { return false; }
        public function stream_lock(int \$operation): bool { return \$operation === 0 || flock(\$this->handle, \$operation); }
        public function stream_metadata(string \$path, int \$option, mixed \$value): bool { return self::native(fn () => \$option === STREAM_META_ACCESS ? chmod(\$path, \$value) : touch(\$path)); }
        public function url_stat(string \$path): array|false { return self::native(fn () => file_exists(\$path) ? stat(\$path) : false); }
        public function unlink(string \$path): bool { return self::native(fn () => unlink(\$path)); }
        public function rename(string \$from, string \$to): bool { return self::native(fn () => rename(\$from, \$to)); }
        public function mkdir(string \$path, int \$mode, int \$options): bool { return self::native(fn () => mkdir(\$path, \$mode, true)); }
        public function dir_opendir(string \$path): bool { \$this->directory = self::native(fn () => opendir(\$path)); return \$this->directory !== false; }
        public function dir_readdir(): string|false { return readdir(\$this->directory); }
        public function dir_closedir(): void { closedir(\$this->directory); }
    }

    ForeignWrapper::install();

    return \$loader;
    PHP);

    [$status, $output] = runEntryPoint('bootstrap.php', [], $directory, [
        'SONDA_AUTOLOAD' => $directory . '/autoload.php',
        'SONDA_TARGET' => Settings::listValue([$directory . '/src']),
        'SONDA_CACHE' => $directory . '/cache',
        'SONDA_OUT' => $directory . '/runs',
        'SONDA_INCLUDES' => '1',
    ]);

    expect($output)->toBe("Sonda: another stream wrapper answers for file://, so the files of the scope that the code includes by their path are not measured.\n")
        ->and($status)->toBe(0)
        ->and(glob($directory . '/runs/run-*.ser'))->toHaveCount(1);

    // The child of an isolated test, which PHPUnit makes recognizable by a function of its own.
    file_put_contents($directory . '/child.php', '<?php function __phpunit_run_isolated_test(): void {}');
    $environment = [...inheritedEnvironment(), 'XDEBUG_MODE' => 'off', 'SONDA_AUTOLOAD' => $directory . '/autoload.php', 'SONDA_TARGET' => Settings::listValue([$directory . '/src']), 'SONDA_CACHE' => $directory . '/cache', 'SONDA_OUT' => $directory . '/child-runs', 'SONDA_INCLUDES' => '1'];

    [$childStatus, $childOutput] = commandStatusAndOutput([PHP_BINARY, '-d', 'auto_prepend_file=' . $directory . '/child.php', $sonda . '/bootstrap.php'], $directory, $environment);

    expect($childOutput)->toBe('')
        ->and($childStatus)->toBe(0)
        ->and(Run::loadDirectory($directory . '/child-runs')->problems)->toBe(['Sonda, in the process of an isolated test: another stream wrapper answers for file://, so the files of the scope that the code includes by their path are not measured.']);
});

it('registers the autoloader of the sonda classes once in a process that runs the prepend file and then the bootstrap', function (): void {
    $directory = TemporaryDirectory::create();
    $sonda = dirname(__DIR__, 2);
    mkdir($directory . '/src');
    file_put_contents($directory . '/autoload.php', "<?php\nreturn require '{$sonda}/vendor/autoload.php';\n");
    file_put_contents($directory . '/count.php', <<<PHP
    <?php
    \$own = array_filter(spl_autoload_functions(), static fn (mixed \$autoloader): bool => \$autoloader instanceof Closure && new ReflectionFunction(\$autoloader)->getFileName() === '{$sonda}/autoload.php');
    echo count(\$own), " autoloader of sonda\\n";
    PHP);

    [$status, $output] = commandStatusAndOutput(
        [PHP_BINARY, '-d', 'auto_prepend_file=' . $sonda . '/prepend.php', $sonda . '/bootstrap.php'],
        $directory,
        [...inheritedEnvironment(), 'XDEBUG_MODE' => 'off', 'SONDA_AUTOLOAD' => $directory . '/autoload.php', 'SONDA_TARGET' => Settings::listValue([$directory . '/src']), 'SONDA_CACHE' => $directory . '/cache', 'SONDA_OUT' => $directory . '/runs', 'SONDA_CHAIN' => $directory . '/count.php'],
    );

    expect($output)->toBe("1 autoloader of sonda\n")
        ->and($status)->toBe(0);
});

it("runs the project's own bootstrap where none of sonda's variables are, so that its own leave the run to save alone", function (): void {
    $directory = TemporaryDirectory::create();
    $sonda = dirname(__DIR__, 2);
    mkdir($directory . '/src');
    file_put_contents($directory . '/autoload.php', "<?php\nreturn require '{$sonda}/vendor/autoload.php';\n");
    // What a bootstrap often does, `$autoloader = require 'vendor/autoload.php'` for one, under the names that sonda's bootstrap uses.
    file_put_contents($directory . '/project-bootstrap.php', <<<'PHP'
    <?php
    echo isset($autoloader) || isset($settings) || isset($views) ? "the variables of sonda\n" : "none of the variables of sonda\n";

    $autoloader = require __DIR__ . '/autoload.php';
    $settings = 'the settings of the project';
    $views = 'the views of the project';
    PHP);

    [$status, $output] = runEntryPoint('bootstrap.php', [], $directory, [
        'SONDA_AUTOLOAD' => $directory . '/autoload.php',
        'SONDA_TARGET' => Settings::listValue([$directory . '/src']),
        'SONDA_CACHE' => $directory . '/cache',
        'SONDA_OUT' => $directory . '/runs',
        'SONDA_CHAIN' => $directory . '/project-bootstrap.php',
    ]);

    expect($output)->toBe("none of the variables of sonda\n")
        ->and($status)->toBe(0)
        ->and(glob($directory . '/runs/run-*.ser'))->toHaveCount(1);
});
