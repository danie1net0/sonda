<?php

declare(strict_types=1);

use Fixture\Project\Tests\{DiscountTest, ShippingTest};
use Sonda\{Filesystem, Restart};

/**
 * A project in its own directory, built from the fixture: the sonda vendor stands in for its
 * vendor/, with the PHPUnit and ParaTest binaries linked in.
 */
function sondaProject(): string
{
    $root = TemporaryDirectory::create();
    $sonda = dirname(__DIR__, 2);
    $fixture = __DIR__ . '/../Fixtures/Project';
    mkdir($root . '/vendor/bin', 0777, true);

    foreach (['src', 'src/Ignored', 'tests'] as $directory) {
        if (! is_dir($root . '/' . $directory)) {
            mkdir($root . '/' . $directory);
        }

        foreach (glob($fixture . '/' . $directory . '/*.php') ?: [] as $file) {
            copy($file, $root . '/' . $directory . '/' . basename($file));
        }
    }

    // What Composer's own autoload.php does, once per process: it registers the class loader of this
    // vendor directory and then requires the `files` entries that are not marked as required.
    file_put_contents($root . '/vendor/autoload.php', <<<PHP
    <?php
    require '{$sonda}/vendor/autoload.php';

    if (isset(\$GLOBALS['fixtureClassLoader'])) {
        return \$GLOBALS['fixtureClassLoader'];
    }

    \$GLOBALS['fixtureClassLoader'] = new \\Composer\\Autoload\\ClassLoader(__DIR__);
    \$GLOBALS['fixtureClassLoader']->addPsr4('Fixture\\\\Project\\\\', __DIR__ . '/../src');
    \$GLOBALS['fixtureClassLoader']->addPsr4('Fixture\\\\Project\\\\Tests\\\\', __DIR__ . '/../tests');
    \$GLOBALS['fixtureClassLoader']->register(true);

    foreach (is_file(__DIR__ . '/composer/autoload_files.php') ? require __DIR__ . '/composer/autoload_files.php' : [] as \$identifier => \$file) {
        if (empty(\$GLOBALS['__composer_autoload_files'][\$identifier])) {
            \$GLOBALS['__composer_autoload_files'][\$identifier] = true;
            require \$file;
        }
    }

    return \$GLOBALS['fixtureClassLoader'];
    PHP);
    symlink($sonda . '/vendor/bin/phpunit', $root . '/vendor/bin/phpunit');
    symlink($sonda . '/vendor/bin/paratest', $root . '/vendor/bin/paratest');
    file_put_contents($root . '/phpunit.xml', <<<'XML'
    <?xml version="1.0" encoding="UTF-8"?>
    <phpunit bootstrap="vendor/autoload.php">
        <testsuites>
            <testsuite name="Project"><directory>tests</directory></testsuite>
        </testsuites>
        <source>
            <include><directory>src</directory></include>
            <exclude><directory>src/Ignored</directory></exclude>
        </source>
    </phpunit>
    XML);

    return $root;
}

/**
 * The project as a Laravel one: an artisan file, a Blade view, and a test that renders it the way
 * Laravel does, compiling it when it is missing, from a subdirectory per worker under parallel testing.
 */
function laravelLikeProject(): string
{
    $root = sondaProject();
    // Stands in for Laravel's artisan: `artisan test [--parallel]` runs ParaTest or PHPUnit with the other arguments.
    file_put_contents($root . '/artisan', <<<'ARTISAN'
    <?php
    $arguments = array_slice($argv, 2);
    $parallel = in_array('--parallel', $arguments, true);
    $runner = __DIR__ . '/vendor/bin/' . ($parallel ? 'paratest' : 'phpunit');
    $command = [PHP_BINARY, $runner, ...array_filter($arguments, static fn (string $argument): bool => $argument !== '--parallel')];
    passthru(implode(' ', array_map(escapeshellarg(...), $command)), $status);
    exit($status);
    ARTISAN);
    mkdir($root . '/resources/views', 0777, true);
    file_put_contents($root . '/resources/views/greeting.blade.php', "<p>Olá, {{ \$name }}</p>\n@if (\$loud)\n    <strong>!</strong>\n@endif\n");
    file_put_contents($root . '/tests/GreetingTest.php', <<<'GREETING'
    <?php

    declare(strict_types=1);

    namespace Fixture\Project\Tests;

    use Illuminate\Container\Container;
    use Illuminate\Filesystem\Filesystem;
    use Illuminate\View\Compilers\BladeCompiler;
    use PHPUnit\Framework\TestCase;

    final class GreetingTest extends TestCase
    {
        protected function setUp(): void
        {
            $token = getenv('TEST_TOKEN');
            $compiled = (getenv('VIEW_COMPILED_PATH') ?: dirname(__DIR__) . '/storage/views') . ($token === false ? '' : '/test_' . $token);
            $container = new Container();
            $container->instance('blade.compiler', new BladeCompiler(new Filesystem(), $compiled));
            Container::setInstance($container);
        }

        public function testGreets(): void
        {
            $compiler = Container::getInstance()->make('blade.compiler');
            $view = dirname(__DIR__) . '/resources/views/greeting.blade.php';

            if ($compiler->isExpired($view)) {
                $compiler->compile($view);
            }

            $name = 'Sonda';
            $loud = false;
            ob_start();
            include $compiler->getCompiledPath($view);

            self::assertSame("<p>Olá, Sonda</p>\n", ob_get_clean());
        }
    }
    GREETING);

    return $root;
}

/** The project with a helpers file in Composer's `files` autoload, and a test that uses it. */
function helpersProject(): string
{
    $root = sondaProject();
    mkdir($root . '/vendor/composer');
    file_put_contents($root . '/src/helpers.php', "<?php\n\nfunction fixture_discounted(int \$price, bool \$member): int\n{\n    if (\$member) {\n        return \$price - 1;\n    }\n\n    return \$price;\n}\n");
    file_put_contents($root . '/vendor/composer/autoload_files.php', "<?php\n\nreturn ['fixture-helpers' => dirname(__DIR__, 2) . '/src/helpers.php'];\n");
    file_put_contents($root . '/tests/HelpersTest.php', <<<'HELPERS'
    <?php

    declare(strict_types=1);

    namespace Fixture\Project\Tests;

    use PHPUnit\Framework\TestCase;

    final class HelpersTest extends TestCase
    {
        public function testMemberDiscount(): void
        {
            self::assertSame(9, fixture_discounted(10, true));
        }
    }
    HELPERS);

    return $root;
}

/**
 * The helpers project with runners that do what the real ones do: require the project's autoloader,
 * helpers included, and load a class of the source (as a Pest dataset does) before the bootstrap.
 */
function projectLoadedBeforeTheBootstrap(): string
{
    $root = helpersProject();
    $sonda = dirname(__DIR__, 2);
    $runners = [];
    $runners['phpunit'] = $sonda . '/vendor/phpunit/phpunit/phpunit';
    $runners['paratest'] = $sonda . '/vendor/brianium/paratest/bin/paratest';

    foreach ($runners as $name => $runner) {
        unlink($root . '/vendor/bin/' . $name);
        file_put_contents($root . '/vendor/bin/' . $name, "<?php\n\nrequire __DIR__ . '/../autoload.php';\nclass_exists(\\Fixture\\Project\\Shipping::class);\n\nrequire '{$runner}';\n");
    }

    return $root;
}

/**
 * The helpers project with PHPUnit as Composer installs it: the runner requires the project's
 * autoloader, helpers included, and so does the child of each isolated test, before the bootstrap.
 */
function projectRequiredByTheRunnerInEachProcess(): string
{
    $root = helpersProject();
    $runner = dirname(__DIR__, 2) . '/vendor/phpunit/phpunit/phpunit';
    unlink($root . '/vendor/bin/phpunit');
    file_put_contents($root . '/vendor/bin/phpunit', "<?php\n\n\$GLOBALS['_composer_autoload_path'] = __DIR__ . '/../autoload.php';\n\nrequire '{$runner}';\n");

    return $root;
}

/** @return array{0: int, 1: string} the exit code and everything the command printed */
function sonda(string $root, string ...$arguments): array
{
    return sondaIn($root, [], ...$arguments);
}

/**
 * The command in an environment of its own: this suite may run inside a parallel worker, whose
 * token would make the command take its own processes for workers.
 *
 * @param array<string, string> $environment what the command finds besides the environment of the suite
 *
 * @return array{0: int, 1: string} the exit code and everything the command printed
 */
function sondaIn(string $root, array $environment, string ...$arguments): array
{
    return commandStatusAndOutput(
        [PHP_BINARY, dirname(__DIR__, 2) . '/bin/sonda', ...$arguments],
        $root,
        [...inheritedEnvironment(), 'XDG_CACHE_HOME' => $root . '/.cache', ...$environment],
    );
}

function commitEverything(string $root): void
{
    gitRepository($root);
    commitAll($root);
}

it('measures a project in parallel with nothing installed in it', function (): void {
    [$status, $output] = sonda(sondaProject(), 'test');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('OK (2 tests, 3 assertions)')
        ->toContain("\nCoverage: lines 3/5 (60.00%), branches 4/7 (57.14%)\n");
});

it('starts the parallel workers with its own PHP inside a sonda run that was started again', function (): void {
    $root = sondaProject();
    $outer = TemporaryDirectory::create();
    // What the prepend file of another copy of sonda would do with the settings of this run.
    file_put_contents($outer . '/prepend.php', "<?php\n\nif (getenv('SONDA_AUTOLOAD') !== false) {\n    file_put_contents(__DIR__ . '/taken', getenv('SONDA_AUTOLOAD'));\n}\n");
    $launcher = Restart::launcher($outer, PHP_BINARY, $outer . '/prepend.php');

    [$status, $output] = sondaIn($root, ['PHP_BINARY' => $launcher], 'test');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('OK (2 tests, 3 assertions)')
        ->and($outer . '/taken')->not->toBeFile();
});

it('runs several test paths in parallel, through a configuration generated for them', function (): void {
    $root = sondaProject();

    [$status, $output] = sonda($root, 'test', 'tests/DiscountTest.php', 'tests/ShippingTest.php');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('Processes:')
        ->toContain('OK (2 tests, 3 assertions)')
        ->toContain('Coverage: lines 3/5 (60.00%), branches 4/7 (57.14%)')
        ->and(glob($root . '/.sonda-*'))->toBe([]);
});

it('passes separate option values to the parallel runner with one or several test paths', function (array $paths): void {
    $root = sondaProject();

    [$status, $output] = sonda($root, 'test', '--', '--filter', 'testLargeOrders', '--processes', '2', ...$paths);

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('Processes:')
        ->toContain('OK (1 test, 2 assertions)')
        ->and(glob($root . '/.sonda-*'))->toBe([]);
})->with([
    'one path' => [['tests/DiscountTest.php']],
    'several paths' => [['tests/DiscountTest.php', 'tests/ShippingTest.php']],
]);

it('measures a project with plain PHPUnit when asked not to run in parallel', function (): void {
    [$status, $output] = sonda(sondaProject(), 'test', '--no-parallel', '--html=build/html');

    expect($status)->toBe(0)
        ->and($output)->toContain('Coverage: lines 3/5 (60.00%), branches 4/7 (57.14%)')
        ->toContain('HTML report in ');
});

it('measures a project whose path has a colon in it', function (string ...$runner): void {
    // The project in a directory of its own inside another temporary one, which takes it away after the test.
    $root = TemporaryDirectory::create() . '/with:colon';
    rename(sondaProject(), $root);

    [$status, $output] = sonda($root, 'test', ...$runner);

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('OK (2 tests, 3 assertions)')
        ->toContain("\nCoverage: lines 3/5 (60.00%), branches 4/7 (57.14%)\n");
})->with([
    'in parallel' => [],
    'in series' => ['--no-parallel'],
]);

it('measures the tests whose static properties PHPUnit backs up, and puts back before they finish', function (string $where, string ...$arguments): void {
    $root = sondaProject();
    $test = $root . '/tests/DiscountTest.php';

    if ($where === 'attribute') {
        file_put_contents($test, str_replace('final class DiscountTest', "#[\\PHPUnit\\Framework\\Attributes\\BackupStaticProperties(true)]\nfinal class DiscountTest", (string) file_get_contents($test)));
    }

    if ($where === 'configuration') {
        file_put_contents($root . '/phpunit.xml', str_replace('<phpunit ', '<phpunit backupStaticProperties="true" ', (string) file_get_contents($root . '/phpunit.xml')));
    }

    [$status, $output] = sonda($root, 'test', ...$arguments);

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('OK (2 tests, 3 assertions)')
        ->toContain("\nCoverage: lines 3/5 (60.00%), branches 4/7 (57.14%)\n");
})->with([
    'the attribute, in parallel' => ['attribute'],
    'the attribute, in series' => ['attribute', '--no-parallel'],
    'the configuration, in parallel' => ['configuration'],
    'the option of PHPUnit, in series' => ['option', '--no-parallel', '--', '--static-backup'],
]);

it('uses the runner configuration after the separator for bootstrap, source and generated suites', function (array $configuration, array $paths): void {
    $root = sondaProject();
    $xml = (string) file_get_contents($root . '/phpunit.xml');
    $xml = str_replace('bootstrap="vendor/autoload.php"', 'bootstrap="tests/custom-bootstrap.php"', $xml);
    $xml = str_replace('</exclude>', '<file>src/Shipping.php</file></exclude>', $xml);
    file_put_contents($root . '/custom.xml', $xml);
    file_put_contents($root . '/tests/custom-bootstrap.php', '<?php require __DIR__ . "/../vendor/autoload.php"; echo "custom bootstrap ran\\n";');

    [$status, $output] = sonda($root, 'test', '--cov=report.cov', '--', ...$configuration, ...$paths);
    [$data] = coverageFile($root . '/report.cov');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('custom bootstrap ran')
        ->and(array_keys($data->lineCoverage()))->toBe([$root . '/src/Discount.php'])
        ->and(glob($root . '/.sonda-*'))->toBe([]);
})->with([
    'short configuration' => [['-c', 'custom.xml']],
    'long configuration' => [['--configuration', 'custom.xml']],
    'inline configuration' => [['--configuration=custom.xml']],
    'attached configuration' => [['-ccustom.xml']],
])->with([
    'one path' => [['tests/DiscountTest.php']],
    'several paths' => [['tests/DiscountTest.php', 'tests/ShippingTest.php']],
]);

it('rejects a missing runner configuration even when several paths are given', function (array $paths): void {
    [$status, $output] = sonda(sondaProject(), 'test', '--', '--configuration=missing.xml', ...$paths);

    expect($status)->toBe(1, $output)
        ->and($output)->toContain('missing.xml');
})->with([
    'one path' => [['tests/DiscountTest.php']],
    'several paths' => [['tests/DiscountTest.php', 'tests/ShippingTest.php']],
]);

it('passes optional values to the parallel runner without confusing them with paths', function (array $paths): void {
    $root = sondaProject();

    [$status, $output] = sonda($root, 'test', '--', '--colors', 'never', '--processes', '2', ...$paths);

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('OK (')
        ->toContain('Coverage: lines')
        ->and(glob($root . '/.sonda-*'))->toBe([]);
})->with([
    'one path' => [['tests/DiscountTest.php']],
    'several paths' => [['tests/DiscountTest.php', 'tests/ShippingTest.php']],
]);

it('keeps explicitly excluded source files out of instrumentation and reports', function (): void {
    $root = sondaProject();
    $configuration = $root . '/phpunit.xml';
    $xml = (string) file_get_contents($configuration);
    file_put_contents($configuration, str_replace('</exclude>', '<file>src/Discount.php</file></exclude>', $xml));

    [$status, $output] = sonda($root, 'test', '--no-parallel', '--cov=build/report.cov');
    [$data] = coverageFile($root . '/build/report.cov');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('OK (2 tests, 3 assertions)')
        ->toContain('Coverage: lines 1/1 (100.00%), branches 2/3 (66.67%)')
        ->and(array_keys($data->lineCoverage()))->toBe([$root . '/src/Shipping.php']);
});

it('measures the Blade views of a Laravel project, in the subdirectory per worker of its parallel testing', function (): void {
    [$status, $output] = sonda(laravelLikeProject(), 'test');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('OK (3 tests, 4 assertions)')
        ->toContain("\nCoverage: lines 5/8 (62.50%), branches 5/9 (55.56%)\n");
});

it('reports the Blade views next to the source, with plain PHPUnit', function (): void {
    $root = laravelLikeProject();

    [$status, $output] = sonda($root, 'test', '--no-parallel', '--html=build/html');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('Coverage: lines 5/8 (62.50%), branches 5/9 (55.56%)')
        ->and($root . '/build/html/resources/views/greeting.blade.php.html')->toBeFile()
        ->and($root . '/build/html/src/Discount.php.html')->toBeFile();
});

it('leaves the Blade views out when asked', function (): void {
    $root = laravelLikeProject();

    [$status, $output] = sonda($root, 'test', '--no-blade', '--html=build/html');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('OK (3 tests, 4 assertions)')
        ->toContain('Coverage: lines 3/5 (60.00%), branches 4/7 (57.14%)')
        ->and(is_dir($root . '/build/html/resources'))->toBeFalse();
});

it("measures the helpers of Composer's files autoload, in parallel and in series", function (): void {
    [$status, $output] = sonda(helpersProject(), 'test');
    [$seriesStatus, $seriesOutput] = sonda(helpersProject(), 'test', '--no-parallel');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('OK (3 tests, 4 assertions)')
        ->toContain("\nCoverage: lines 5/8 (62.50%), branches 6/10 (60.00%)\n")
        ->and($seriesStatus)->toBe(0, $seriesOutput)
        ->and($seriesOutput)->toContain('Coverage: lines 5/8 (62.50%), branches 6/10 (60.00%)');
});

it('measures what the runner loads before the bootstrap, starting the process again, in parallel and in series', function (): void {
    [$status, $output] = sonda(projectLoadedBeforeTheBootstrap(), 'test');
    [$seriesStatus, $seriesOutput] = sonda(projectLoadedBeforeTheBootstrap(), 'test', '--no-parallel');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('OK (3 tests, 4 assertions)')
        ->toContain("\nCoverage: lines 5/8 (62.50%), branches 6/10 (60.00%)\n")
        ->not->toContain('Sonda: loaded before the instrumentation')
        ->and($seriesStatus)->toBe(0, $seriesOutput)
        ->and($seriesOutput)->toContain('OK (3 tests, 4 assertions)')
        ->toContain("\nCoverage: lines 5/8 (62.50%), branches 6/10 (60.00%)\n")
        ->not->toContain('Sonda: loaded before the instrumentation');
});

it('starts the process again without the function that replaces it, as a child with the same streams and status', function (): void {
    $root = projectLoadedBeforeTheBootstrap();
    $configuration = TemporaryDirectory::create();
    file_put_contents($configuration . '/no-exec.ini', "disable_functions=pcntl_exec\n");
    file_put_contents($root . '/tests/HelpersTest.php', str_replace('assertSame(9,', 'assertSame(8,', (string) file_get_contents($root . '/tests/HelpersTest.php')));

    [$status, $output] = sondaIn($root, ['PHP_INI_SCAN_DIR' => getenv('PHP_INI_SCAN_DIR') . PATH_SEPARATOR . $configuration], 'test', '--no-parallel');

    expect($status)->toBe(1, $output)
        ->and($output)->toContain('Tests: 3, Assertions: 4, Failures: 1.')
        ->toContain("\nCoverage: lines 5/8 (62.50%), branches 6/10 (60.00%)\n");
});

it("keeps the auto_prepend_file of the user's configuration in the process started again", function (): void {
    $root = projectLoadedBeforeTheBootstrap();
    $configuration = TemporaryDirectory::create();
    file_put_contents($configuration . '/prepend.php', '<?php file_put_contents(__DIR__ . "/ran", ini_get("auto_prepend_file") . "\n", FILE_APPEND);');
    file_put_contents($configuration . '/prepend.ini', "auto_prepend_file={$configuration}/prepend.php\n");

    [$status, $output] = sondaIn($root, ['PHP_INI_SCAN_DIR' => getenv('PHP_INI_SCAN_DIR') . PATH_SEPARATOR . $configuration], 'test', '--no-parallel');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain("\nCoverage: lines 5/8 (62.50%), branches 6/10 (60.00%)\n")
        ->and(file($configuration . '/ran', FILE_IGNORE_NEW_LINES))->toContain(dirname(__DIR__, 2) . '/prepend.php');
});

it('warns, and declares nothing twice, in a process it cannot start again', function (): void {
    $root = projectLoadedBeforeTheBootstrap();

    [$status, $output] = sondaIn($root, ['TEST_TOKEN' => '1'], 'test', '--no-parallel');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('OK (3 tests, 4 assertions)')
        ->toContain("Sonda: loaded before the instrumentation, in a process that cannot be started again, and not measured in it:\n  {$root}/src/helpers.php\n  {$root}/src/Shipping.php\n")
        ->not->toContain('Cannot redeclare');
});

it('warns after the suite of what the process of an isolated test could not measure, without making an error of the test', function (): void {
    $root = projectRequiredByTheRunnerInEachProcess();

    // A process that cannot start again gives its children no prepend file, as PHPUnit 11 gives none to them.
    [$status, $output] = sondaIn($root, ['TEST_TOKEN' => '1'], 'test', '--no-parallel', '--', '--process-isolation');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('OK (3 tests, 4 assertions)')
        ->toContain("Warning: Sonda, in the process of an isolated test: loaded before the instrumentation, in a process that cannot be started again, and not measured in it:\n  {$root}/src/helpers.php\n");
});

it('measures the isolated test that keeps the global state, whose process requires the classes the parent loaded by their paths', function (): void {
    $isolated = sondaProject();
    file_put_contents($isolated . '/src/Preserved.php', <<<'PRESERVED'
    <?php

    declare(strict_types=1);

    namespace Fixture\Project;

    final class Preserved
    {
        public static function double(int $value): int
        {
            return $value * 2;
        }
    }
    PRESERVED);
    file_put_contents($isolated . '/tests/PreservedTest.php', <<<'PRESERVED'
    <?php

    declare(strict_types=1);

    namespace Fixture\Project\Tests;

    use Fixture\Project\Preserved;
    use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunInSeparateProcess};
    use PHPUnit\Framework\TestCase;

    final class PreservedTest extends TestCase
    {
        public function testLoadsTheClass(): void
        {
            self::assertTrue(class_exists(Preserved::class));
        }

        #[RunInSeparateProcess]
        #[PreserveGlobalState(true)]
        public function testDoubles(): void
        {
            self::assertSame(6, Preserved::double(3));
        }
    }
    PRESERVED);
    $inOneProcess = sondaProject();
    copy($isolated . '/src/Preserved.php', $inOneProcess . '/src/Preserved.php');
    file_put_contents($inOneProcess . '/tests/PreservedTest.php', str_replace(['#[RunInSeparateProcess]', '#[PreserveGlobalState(true)]'], '', (string) file_get_contents($isolated . '/tests/PreservedTest.php')));

    [$status, $output] = sonda($isolated, 'test', '--no-parallel', '--no-includes');
    [, $expected] = sonda($inOneProcess, 'test', '--no-parallel', '--no-includes');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('OK (4 tests, 5 assertions)')
        ->and($expected)->toContain("\nCoverage: lines 4/6 (66.67%), branches 5/8 (62.50%)")
        ->and(strstr($output, "\nCoverage:"))->toBe(strstr($expected, "\nCoverage:"));
});

it('leaves an isolated test the globals it has under PHPUnit alone, those of the configuration and of the bootstrap of the project', function (): void {
    $root = sondaProject();
    file_put_contents($root . '/phpunit.xml', <<<'XML'
    <?xml version="1.0" encoding="UTF-8"?>
    <phpunit bootstrap="tests/bootstrap.php">
        <testsuites>
            <testsuite name="Project"><file>tests/GlobalsTest.php</file></testsuite>
        </testsuites>
        <source>
            <include><directory>src</directory></include>
        </source>
        <php>
            <var name="settings" value="the settings of the project"/>
        </php>
    </phpunit>
    XML);
    file_put_contents($root . '/tests/bootstrap.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    require __DIR__ . '/../vendor/autoload.php';

    $application = 'the application of the project';
    PHP);
    file_put_contents($root . '/tests/GlobalsTest.php', <<<'TEST'
    <?php

    declare(strict_types=1);

    namespace Fixture\Project\Tests;

    use Fixture\Project\Discount;
    use PHPUnit\Framework\Attributes\RunInSeparateProcess;
    use PHPUnit\Framework\TestCase;

    final class GlobalsTest extends TestCase
    {
        #[RunInSeparateProcess]
        public function testSeesTheGlobalsOfTheProject(): void
        {
            // In order of name: sonda requires the autoload of the project before its bootstrap does.
            $names = array_keys($GLOBALS);
            sort($names);
            file_put_contents(__DIR__ . '/../globals.txt', implode("\n", $names));

            self::assertSame('the settings of the project', $GLOBALS['settings']);
            self::assertSame('the application of the project', $GLOBALS['application']);
            self::assertSame(10, Discount::rate(10));
        }
    }
    TEST);

    [$plainStatus, $plainOutput] = commandStatusAndOutput([PHP_BINARY, $root . '/vendor/bin/phpunit'], $root, [...inheritedEnvironment(), 'XDEBUG_MODE' => 'off']);
    $plainGlobals = explode("\n", (string) file_get_contents($root . '/globals.txt'));
    [$status, $output] = sonda($root, 'test', '--no-parallel');
    // The one global that sonda sets on purpose: PHPUnit's own list of the files it does not require again.
    $globals = array_values(array_diff(explode("\n", (string) file_get_contents($root . '/globals.txt')), ['__PHPUNIT_ISOLATION_EXCLUDE_LIST']));

    expect($plainStatus)->toBe(0, $plainOutput)
        ->and($status)->toBe(0, $output)
        ->and($output)->toContain('OK (1 test, 3 assertions)')
        ->and($globals)->toBe($plainGlobals)
        ->and($globals)->toContain('settings', 'application');
});

it('shows the classes of the source under their own files, to reflection and to the code that reads their variables', function (): void {
    $root = sondaProject();
    file_put_contents($root . '/src/Located.php', <<<'LOCATED'
    <?php

    declare(strict_types=1);

    namespace Fixture\Project;

    final class Located
    {
        /** @return list<string> */
        public function variables(int $first): array
        {
            $second = $first + 1;

            return array_keys(get_defined_vars());
        }

        public function directory(): string
        {
            return dirname((string) new \ReflectionClass($this)->getFileName());
        }
    }
    LOCATED);
    file_put_contents($root . '/tests/LocatedTest.php', <<<'LOCATED'
    <?php

    declare(strict_types=1);

    namespace Fixture\Project\Tests;

    use Fixture\Project\Located;
    use PHPUnit\Framework\TestCase;

    final class LocatedTest extends TestCase
    {
        public function testReportsItsOwnFile(): void
        {
            self::assertSame(dirname(__DIR__) . '/src', new Located()->directory());
            self::assertSame(['first', 'second'], new Located()->variables(1));
        }
    }
    LOCATED);

    [$status, $output] = sonda($root, 'test');
    [$seriesStatus, $seriesOutput] = sonda($root, 'test', '--no-parallel');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('OK (3 tests, 5 assertions)')
        ->and($seriesStatus)->toBe(0, $seriesOutput)
        ->and($seriesOutput)->toContain('OK (3 tests, 5 assertions)');
});

it('fails on the uncovered parts of the methods changed since a reference', function (): void {
    $root = sondaProject();
    commitEverything($root);
    file_put_contents($root . '/src/Shipping.php', str_replace('? 30 : 10;', '? 30 : 10; // changed', (string) file_get_contents($root . '/src/Shipping.php')));

    [$status, $output] = sonda($root, 'test', '--changed=master');

    expect($status)->toBe(1)
        ->and($output)->toContain("Coverage: lines 1/1 (100.00%), branches 2/3 (66.67%)\nOf what changed: lines 1/1 (100.00%), branches 2/3 (66.67%)\nUncovered:\nsrc/Shipping.php: branches 11\n");
});

it('finds the changes of a project in a subdirectory of the repository', function (): void {
    $repository = TemporaryDirectory::create();
    $root = $repository . '/project';
    rename(sondaProject(), $root);
    commitEverything($repository);
    file_put_contents($root . '/src/Shipping.php', str_replace('? 30 : 10;', '? 30 : 10; // changed', (string) file_get_contents($root . '/src/Shipping.php')));

    [$status, $output] = sonda($root, 'test', '--changed=master');

    expect($status)->toBe(1)
        ->and($output)->toContain("Of what changed: lines 1/1 (100.00%), branches 2/3 (66.67%)\nUncovered:\nsrc/Shipping.php: branches 11\n");
});

it('passes a change that touches no method, whatever the file leaves uncovered', function (): void {
    $root = sondaProject();
    commitEverything($root);
    file_put_contents($root . '/src/Shipping.php', str_replace('final class', "/** changed */\nfinal class", (string) file_get_contents($root . '/src/Shipping.php')));

    [$status, $output] = sonda($root, 'test', '--changed=master');

    expect($status)->toBe(0)
        ->and($output)->toContain("Coverage: lines 1/1 (100.00%), branches 2/3 (66.67%)\nOf what changed: lines 0/0 (100.00%), branches 0/0 (100.00%)\nWhat changed is 100% covered.\n");
});

it('checks a new file whole', function (): void {
    $root = sondaProject();
    commitEverything($root);
    file_put_contents($root . '/src/Fresh.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Fixture\\Project;\n\nfinal class Fresh\n{\n    public static function nothing(): int\n    {\n        return 1;\n    }\n}\n");

    [$status, $output] = sonda($root, 'test', '--changed=master');

    expect($status)->toBe(1)
        ->and($output)->toContain("Coverage: lines 0/1 (0.00%), branches 0/0 (100.00%)\nOf what changed: lines 0/1 (0.00%), branches 0/0 (100.00%)\nUncovered:\nsrc/Fresh.php: lines 11\n");
});

it('checks the files named explicitly whole, even when they also changed', function (): void {
    $root = sondaProject();
    commitEverything($root);
    file_put_contents($root . '/src/Shipping.php', str_replace('final class', "/** changed */\nfinal class", (string) file_get_contents($root . '/src/Shipping.php')));

    [$status, $output] = sonda($root, 'test', '--changed=master', '--files=src/Shipping.php');

    expect($status)->toBe(1)
        ->and($output)->toContain("Coverage: lines 1/1 (100.00%), branches 2/3 (66.67%)\nOf what changed: lines 1/1 (100.00%), branches 2/3 (66.67%)\nUncovered:\nsrc/Shipping.php: branches 12\n");
});

it('checks the files named explicitly whole, without a change summary', function (): void {
    [$status, $output] = sonda(sondaProject(), 'test', '--files=src/Shipping.php');

    expect($status)->toBe(1)
        ->and($output)->toContain("Coverage: lines 1/1 (100.00%), branches 2/3 (66.67%)\nUncovered:\nsrc/Shipping.php: branches 11\n")
        ->not->toContain('Of what changed');
});

it('measures the whole project, views included, when nothing changed in the source but a floor was asked for', function (): void {
    $root = laravelLikeProject();
    commitEverything($root);
    file_put_contents($root . '/src/Ignored/Legacy.php', "<?php\n// changed\n");

    [$status, $output] = sonda($root, 'test', '--changed=master', '--min-lines=50', '--cobertura=build/cobertura.xml');

    expect($status)->toBe(0, $output)
        ->and($output)->toStartWith("No changed file inside <source>: with a coverage floor, the whole project is measured.\n")
        ->toContain('Coverage: lines 5/8 (62.50%), branches 5/9 (55.56%)')
        ->and($root . '/build/cobertura.xml')->toBeFile();
});

it('writes the reports asked for even when nothing changed in the source', function (): void {
    $root = sondaProject();
    commitEverything($root);
    file_put_contents($root . '/src/Ignored/Legacy.php', "<?php\n// changed\n");

    [$status, $output] = sonda($root, 'test', '--changed=master', '--cobertura=build/cobertura.xml');

    expect($status)->toBe(0, $output)
        ->and($output)->toBe("No changed file inside <source>: nothing to measure.\nCobertura report in {$root}/build/cobertura.xml\n")
        ->and((string) file_get_contents($root . '/build/cobertura.xml'))->toContain('lines-valid="0"');
});

it('runs nothing when the changes are outside the source', function (): void {
    $root = sondaProject();
    commitEverything($root);
    file_put_contents($root . '/src/Ignored/Legacy.php', "<?php\n// changed\n");

    [$status, $output] = sonda($root, 'test', '--changed=master');

    expect($status)->toBe(0)
        ->and($output)->toBe("No changed file inside <source>: nothing to measure.\n");
});

it('refuses to run outside a project', function (): void {
    [$status, $output] = sonda(TemporaryDirectory::create(), 'test');

    expect($status)->toBe(1)
        ->and($output)->toBe("Run sonda from the root of a project with vendor/autoload.php.\n");
});

it('names the tests that ran each covered line when asked, in parallel and in series', function (string ...$runner): void {
    $root = sondaProject();

    [$status, $output] = sonda($root, 'test', '--covered-by', '--cov=coverage.cov', ...$runner);
    [$data, $tests] = coverageFile($root . '/coverage.cov');
    $coveredBy = [];

    foreach (lineTestsOf($data) as $file => $lines) {
        $coveredBy[basename($file)] = array_filter($lines, static fn (?array $tests): bool => $tests !== null && $tests !== []);
    }

    $discount = DiscountTest::class . '::testLargeOrdersGetTheMaximumRate#0';
    $shipping = ShippingTest::class . '::testShortDistancesCostTheMinimum';

    expect($status)->toBe(0, $output)
        ->and($coveredBy)->toBe([
            'Discount.php' => [11 => [$discount], 12 => [$discount]],
            'Shipping.php' => [11 => [$shipping]],
        ])
        ->and(array_keys($tests))->toEqualCanonicalizing([$discount, $shipping])
        ->and($tests[$discount]['status'])->toBe('success');
})->with([
    'in parallel' => [],
    'in series' => ['--no-parallel'],
]);

/** The fixture project committed, with Sonda's cache, kept inside it by the tests, and PHPUnit's, ignored. */
function committedSondaProject(): string
{
    $root = sondaProject();
    file_put_contents($root . '/.gitignore', ".cache/\n.phpunit.result.cache\n");
    commitEverything($root);

    return $root;
}

it('runs only the tests of the changed code once a run has mapped them, and the whole suite for code a data provider runs', function (): void {
    $root = committedSondaProject();
    file_put_contents($root . '/src/Shipping.php', str_replace('final class', "/** changed */\nfinal class", (string) file_get_contents($root . '/src/Shipping.php')));

    [$firstStatus, $first] = sonda($root, 'test', '--changed=master', '--affected');
    [$secondStatus, $second] = sonda($root, 'test', '--changed=master', '--affected', '--no-parallel');
    [$thirdStatus, $third] = sonda($root, 'test', '--files=src/Discount.php', '--affected');

    expect($firstStatus)->toBe(0, $first)
        ->and($first)->toStartWith("Running the whole suite and measuring the whole project: this project has no test map yet; a run of the whole suite that passes with no arguments for the runner creates it.\n")
        ->toContain('OK (2 tests, 3 assertions)')
        ->and($secondStatus)->toBe(0, $second)
        ->and($second)->toStartWith("Running only the affected tests: tests/ShippingTest.php\n")
        ->toContain('OK (1 test, 1 assertion)')
        ->and($thirdStatus)->toBe(1, $third)
        ->and($third)->toStartWith("Running the whole suite and measuring the whole project: src/Discount.php ran outside the tests, in a setUpBeforeClass(), a data provider or the bootstrap.\n")
        ->toContain('OK (2 tests, 3 assertions)');
});

it('keeps what it says before the run in a file that takes both its output and its errors, as `> log 2>&1` gives it', function (): void {
    $root = committedSondaProject();
    file_put_contents($root . '/src/Shipping.php', str_replace('final class', "/** changed */\nfinal class", (string) file_get_contents($root . '/src/Shipping.php')));
    $log = TemporaryDirectory::create() . '/log';
    $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/sonda', 'test', '--changed=master', '--affected', '--no-parallel'], [1 => ['file', $log, 'w'], 2 => ['redirect', 1]], $pipes, $root, [...inheritedEnvironment(), 'XDG_CACHE_HOME' => $root . '/.cache']);
    $status = proc_close($process);
    $output = (string) file_get_contents($log);

    expect($status)->toBe(0, $output)
        ->and($output)->toStartWith("Running the whole suite and measuring the whole project: this project has no test map yet; a run of the whole suite that passes with no arguments for the runner creates it.\n")
        ->toContain('OK (2 tests, 3 assertions)')
        ->toContain("\nCoverage: lines ");
});

it('keeps affected selection enabled when runner options have separate values', function (): void {
    $root = committedSondaProject();
    sonda($root, 'test');
    file_put_contents($root . '/src/Shipping.php', str_replace('final class', "/** changed */\nfinal class", (string) file_get_contents($root . '/src/Shipping.php')));

    [$status, $output] = sonda($root, 'test', '--changed=master', '--affected', '--', '--filter', 'testShortDistances', '--processes', '2');

    expect($status)->toBe(0, $output)
        ->and($output)->toStartWith("Running only the affected tests: tests/ShippingTest.php\n")
        ->toContain('OK (1 test, 1 assertion)');
});

it('runs the whole suite when a change reaches beyond the source and the tests', function (): void {
    $root = committedSondaProject();
    sonda($root, 'test');
    file_put_contents($root . '/src/Shipping.php', str_replace('final class', "/** changed */\nfinal class", (string) file_get_contents($root . '/src/Shipping.php')));
    file_put_contents($root . '/routes.php', "<?php\n");

    [$status, $output] = sonda($root, 'test', '--changed=master', '--affected');

    expect($status)->toBe(0, $output)
        ->and($output)->toStartWith("Running the whole suite and measuring the whole project: routes.php changed and is neither a <source> file nor a test file the whole suite runs.\n")
        ->toContain('OK (2 tests, 3 assertions)');
});

it('leaves --affected aside when a floor asks for the whole suite or the tests to run were given', function (): void {
    $root = committedSondaProject();
    file_put_contents($root . '/src/Shipping.php', str_replace('final class', "/** changed */\nfinal class", (string) file_get_contents($root . '/src/Shipping.php')));

    [, $withFloor] = sonda($root, 'test', '--changed=master', '--affected', '--min-lines=1');
    [, $withPath] = sonda($root, 'test', '--changed=master', '--affected', 'tests/DiscountTest.php');

    expect($withFloor)->toStartWith("--affected ignored: with a coverage floor, the whole suite runs.\n")
        ->toContain('OK (2 tests, 3 assertions)')
        ->and($withPath)->toStartWith("--affected ignored: the tests to run were given.\n")
        ->toContain('OK (1 test, 2 assertions)');
});

it('measures a file of the source that a test requires by its path, outside the autoloader', function (string ...$runner): void {
    $root = sondaProject();
    file_put_contents($root . '/src/migration.php', "<?php\n\nreturn new class () {\n    public function up(): int\n    {\n        return 7;\n    }\n};\n");
    file_put_contents($root . '/tests/MigrationTest.php', "<?php\n\nnamespace Fixture\\Project\\Tests;\n\nuse PHPUnit\\Framework\\TestCase;\n\nfinal class MigrationTest extends TestCase\n{\n    public function testItRuns(): void\n    {\n        \$this->assertSame(7, (require __DIR__ . '/../src/migration.php')->up());\n    }\n}\n");

    [$status, $output] = sonda($root, 'test', '--files=src/migration.php', ...$runner);

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('OK (3 tests, 4 assertions)')
        ->toContain("Coverage: lines 3/3 (100.00%), branches 0/0 (100.00%)")
        ->toContain('The changed files are 100% covered.');
})->with([
    'in parallel' => [],
    'in series' => ['--no-parallel'],
]);

it('says why it passes over an existing cache under HOME, and where it works instead', function (): void {
    $root = sondaProject();
    $home = TemporaryDirectory::create();
    mkdir($home . '/.cache/sonda', 0o755, true);
    chmod($home . '/.cache/sonda', 0o755);
    $temporary = TemporaryDirectory::create();
    $environment = inheritedEnvironment();
    unset($environment['XDG_CACHE_HOME']);
    $environment['HOME'] = $home;
    $environment['TMPDIR'] = $temporary;

    [$status, $output] = commandStatusAndOutput([PHP_BINARY, dirname(__DIR__, 2) . '/bin/sonda', 'test', '--no-parallel'], $root, $environment);

    expect($status)->toBe(0, $output)
        ->and($output)->toStartWith("Warning: The directory {$home}/.cache/sonda is open to other users: chmod 700 on it fixes that. Sonda works in {$temporary}/sonda-" . Filesystem::processOwner($temporary) . " instead.\n")
        ->and(is_dir($temporary . '/sonda-' . Filesystem::processOwner($temporary)))->toBeTrue();
});

it('answers --version, and refuses to test with a message, without HOME and in a temporary directory it can create nothing in', function (): void {
    $root = sondaProject();
    $temporary = TemporaryDirectory::create() . '/write-only';
    mkdir($temporary, 0o200);
    $environment = inheritedEnvironment();
    unset($environment['HOME'], $environment['XDG_CACHE_HOME']);
    $environment['TMPDIR'] = $temporary;

    try {
        [$versionStatus, $versionOutput] = commandStatusAndOutput([PHP_BINARY, dirname(__DIR__, 2) . '/bin/sonda', '--version'], $root, $environment);
        [$testStatus, $testOutput] = commandStatusAndOutput([PHP_BINARY, dirname(__DIR__, 2) . '/bin/sonda', 'test'], $root, $environment);
    } finally {
        chmod($temporary, 0o700);
    }

    expect($versionStatus)->toBe(0, $versionOutput)
        ->and($versionOutput)->toStartWith('sonda ')
        ->and($testStatus)->toBe(1, $testOutput)
        ->and($testOutput)->toBe("Nothing can be created in the directory {$temporary}, which belongs to uid " . fileowner($temporary) . ": Permission denied. For the work directory, set XDG_CACHE_HOME or HOME to a directory of your own.\n");
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root enters anything');
