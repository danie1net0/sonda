<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Sonda\{Hits, Instrumenter, InstrumentingAutoloader, Run, Scope, Settings};
use SebastianBergmann\GlobalState\Snapshot;

/**
 * A project with one class in the target directory and one outside it, under a namespace
 * unique to the test (classes cannot be declared twice in the test process).
 *
 * @return array{directory: string, namespace: string, loader: ClassLoader}
 */
function fixtureProject(): array
{
    $directory = TemporaryDirectory::create();
    $namespace = 'Fixture' . bin2hex(random_bytes(6));
    mkdir($directory . '/app');
    mkdir($directory . '/lib');

    file_put_contents($directory . '/app/Order.php', <<<PHP
    <?php

    namespace {$namespace}\\App;

    final class Order
    {
        public function total(int \$quantity): int
        {
            return \$quantity * 2;
        }

        public function file(): string
        {
            return __FILE__;
        }
    }
    PHP);
    file_put_contents($directory . '/lib/Helper.php', "<?php\n\nnamespace {$namespace}\\Lib;\n\nfinal class Helper\n{\n}\n");

    $loader = new ClassLoader();
    $loader->addPsr4($namespace . '\\App\\', $directory . '/app');
    $loader->addPsr4($namespace . '\\Lib\\', $directory . '/lib');

    $result = [];
    $result['directory'] = $directory;
    $result['namespace'] = $namespace;
    $result['loader'] = $loader;

    return $result;
}

beforeEach(function (): void {
    $this->autoloadersBefore = spl_autoload_functions();
});

afterEach(function (): void {
    foreach (spl_autoload_functions() as $autoloader) {
        if (! in_array($autoloader, $this->autoloadersBefore, true)) {
            spl_autoload_unregister($autoloader);
        }
    }
});

it('loads a class of the target directory from its instrumented copy', function (): void {
    ['directory' => $directory, 'namespace' => $namespace, 'loader' => $loader] = fixtureProject();
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());
    $class = $namespace . '\App\Order';

    $autoloader->load($loader, $class);
    $order = new $class();
    $total = $order->total(3);
    $filePath = $order->file();

    $run = $autoloader->run();
    $fileId = array_key_first($run->files);

    // A hash prefix made only of digits comes back from the array as an int key.
    expect((string) $fileId)->toBe(substr(sha1($directory . '/app/Order.php'), 0, 12))
        ->and($total)->toBe(6)
        ->and($filePath)->toBe($directory . '/app/Order.php')
        ->and(new ReflectionClass($class)->getFileName())->toBe($directory . '/app/Order.php')
        ->and($run->files)->toBe([$fileId => [$directory . '/app/Order.php', $run->files[$fileId][1]]])
        ->and(is_file($directory . '/cache/' . $run->files[$fileId][1] . '.php'))->toBeTrue()
        // The end of the file, which ends on the brace of the class, with no newline, runs when it loads.
        ->and(Hits::$current[$fileId])->toBe([2 => 1, 0 => 1, 1 => 1])
        ->and($run->hits)->toBe(Hits::collected())
        ->and($run->tests->records)->toBe([])
        ->and($run->cacheDirectory)->toBe($directory . '/cache');
});

it('loads a file targeted one by one from its instrumented copy, and no other', function (): void {
    ['directory' => $directory, 'namespace' => $namespace, 'loader' => $loader] = fixtureProject();
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app/Order.php']), $directory . '/cache', new Instrumenter());

    $autoloader->load($loader, $namespace . '\App\Order');
    $autoloader->load($loader, $namespace . '\Lib\Helper');

    $run = $autoloader->run();

    expect(array_column($run->files, 0))->toBe([$directory . '/app/Order.php']);
});

it('hands the tests recorded so far to the run', function (): void {
    ['directory' => $directory, 'loader' => $loader] = fixtureProject();
    Hits::finishTest('Tests\\OrderTest::test_total', '/tests/OrderTest.php', 'unknown');

    $run = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter())->run();

    expect($run->tests)->toBe(Hits::tests())
        ->and($run->tests->records)->toHaveKey('Tests\\OrderTest::test_total');

    Hits::$problems['broken'] = true;

    expect(new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter())->run()->problems)->toBe(['broken']);
});

it('tells the window of the running test that it loaded a file of the scope, though the file has no probe', function (): void {
    ['directory' => $directory, 'namespace' => $namespace, 'loader' => $loader] = fixtureProject();
    file_put_contents($directory . '/app/Status.php', "<?php\n\nnamespace {$namespace}\\App;\n\nenum Status\n{\n    case Active;\n}\n");
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());
    $fileId = substr(sha1($directory . '/app/Status.php'), 0, 12);

    Hits::startTest('Tests\\StatusTest::test_active');
    $autoloader->load($loader, $namespace . '\App\Status');
    Hits::finishTest('Tests\\StatusTest::test_active', '/tests/StatusTest.php', 'unknown');

    expect(recordsOf(Hits::tests())['Tests\\StatusTest::test_active'][4])->toBe([$fileId => ''])
        ->and(Hits::collected())->toBe([]);
});

it('reuses the instrumented copy already in the cache', function (): void {
    ['directory' => $directory, 'namespace' => $namespace, 'loader' => $loader] = fixtureProject();
    $instrumenter = new Instrumenter();
    $path = $directory . '/app/Order.php';
    $key = sha1($path . hash_file('xxh128', $path) . $instrumenter->fingerprint());
    mkdir($directory . '/cache');
    file_put_contents($directory . "/cache/{$key}.php", "<?php\n\nnamespace {$namespace}\\App;\n\nfinal class Order\n{\n    public const CACHED = true;\n}\n");

    new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', $instrumenter)->load($loader, $namespace . '\App\Order');

    expect(constant($namespace . '\App\Order::CACHED'))->toBeTrue();
});

it('leaves classes outside the target directory to Composer', function (): void {
    ['directory' => $directory, 'namespace' => $namespace, 'loader' => $loader] = fixtureProject();
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());

    $autoloader->load($loader, $namespace . '\Lib\Helper');
    $autoloader->load($loader, $namespace . '\Missing\Thing');

    expect(class_exists($namespace . '\Lib\Helper', false))->toBeFalse()
        ->and($autoloader->run()->files)->toBe([])
        ->and(is_dir($directory . '/cache'))->toBeFalse();
});

it('registers itself before the other autoloaders', function (): void {
    ['directory' => $directory, 'loader' => $loader] = fixtureProject();
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());

    $autoloader->register($loader);

    $first = spl_autoload_functions()[0];
    spl_autoload_unregister($first);

    expect($first)->toBeInstanceOf(Closure::class)
        ->and(new ReflectionFunction($first)->getClosureThis())->toBe($autoloader)
        ->and(fileperms($directory . '/cache') & 0o777)->toBe(0o700);
});

it('refuses to register over a cache directory open to other users', function (): void {
    ['directory' => $directory, 'loader' => $loader] = fixtureProject();
    mkdir($directory . '/cache', 0o755);
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());

    expect(fn () => $autoloader->register($loader))
        ->toThrow(RuntimeException::class, "The directory {$directory}/cache is open to other users: chmod 700 on it fixes that.");
});

it('reports a run with the probes collected so far', function (): void {
    new ReflectionProperty(Hits::class, 'accumulated')->setValue(hitsOfTheRun(), ['abc' => [1 => 1]]);
    ['directory' => $directory, 'loader' => $loader] = fixtureProject();

    $run = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter())->run();

    expect($run)->toEqual(new Run($directory . '/cache', [], ['abc' => [1 => 1]]));
});

it('reports the files whose code ran outside the tests', function (): void {
    ['directory' => $directory] = fixtureProject();
    Hits::$current['abc'] = [1 => 1];

    expect(new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter())->run()->ranOutside)->toBe(['abc' => true]);
});

it('reports a run that PHPUnit stopped before its last test as stopped', function (): void {
    ['directory' => $directory] = fixtureProject();
    Hits::abortRun();

    expect(new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter())->run()->aborted)->toBeTrue();
});

it('does not take a directory that only shares a prefix with the target as part of it', function (): void {
    ['directory' => $directory, 'namespace' => $namespace, 'loader' => $loader] = fixtureProject();
    mkdir($directory . '/application');
    file_put_contents($directory . '/application/Invoice.php', "<?php\n\nnamespace {$namespace}\\Application;\n\nfinal class Invoice\n{\n}\n");
    $loader->addPsr4($namespace . '\\Application\\', $directory . '/application');
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());

    $autoloader->load($loader, $namespace . '\Application\Invoice');

    expect($autoloader->run()->files)->toBe([]);
});

it('leaves a class whose mapped file was deleted to Composer', function (): void {
    ['directory' => $directory, 'namespace' => $namespace, 'loader' => $loader] = fixtureProject();
    $loader->addClassMap([$namespace . '\App\Deleted' => $directory . '/app/Deleted.php']);
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());

    $autoloader->load($loader, $namespace . '\App\Deleted');

    expect($autoloader->run()->files)->toBe([]);
});

it('leaves the excluded directories and the files out of a narrowed scope to Composer', function (): void {
    ['directory' => $directory, 'namespace' => $namespace, 'loader' => $loader] = fixtureProject();
    mkdir($directory . '/app/Providers');
    file_put_contents($directory . '/app/Providers/AppProvider.php', "<?php\n\nnamespace {$namespace}\\App\\Providers;\n\nfinal class AppProvider\n{\n}\n");
    $scope = new Scope([$directory . '/app'], [$directory . '/app/Providers'], [$directory . '/app/Providers/AppProvider.php']);
    $autoloader = new InstrumentingAutoloader($scope, $directory . '/cache', new Instrumenter());

    $autoloader->load($loader, $namespace . '\App\Providers\AppProvider');
    $autoloader->load($loader, $namespace . '\App\Order');

    expect($autoloader->run()->files)->toBe([]);
});

it("loads a file of the scope by its path from its instrumented copy, as one of Composer's files", function (): void {
    ['directory' => $directory, 'loader' => $loader] = fixtureProject();
    $function = 'helper' . bin2hex(random_bytes(6));
    file_put_contents($directory . '/app/helpers.php', "<?php\n\nfunction {$function}(int \$number): int\n{\n    return \$number + 1;\n}\n");
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());

    $autoloader->loadFile($directory . '/app/helpers.php');

    $result = $function(1);

    $run = $autoloader->run();
    $fileId = array_key_first($run->files);

    expect($result)->toBe(2)
        ->and($run->files)->toBe([$fileId => [$directory . '/app/helpers.php', $run->files[$fileId][1]]])
        ->and(Hits::$current[$fileId])->not->toBe([]);
});

it('hands the instrumented copy of a PHP file of the scope that code includes by its path, and counts it as loaded', function (): void {
    ['directory' => $directory, 'loader' => $loader] = fixtureProject();
    file_put_contents($directory . '/app/routes.php', "<?php\n\nreturn 'routes';\n");
    mkdir($directory . '/app/views');
    file_put_contents($directory . '/app/views/home.blade.php', '<h1>Home</h1>');
    file_put_contents($directory . '/app/notes.txt', 'notes');
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app'], [$directory . '/app/views']), $directory . '/cache', new Instrumenter());
    $autoloader->register($loader);

    $copy = $autoloader->copyFor($directory . '/app/../app/routes.php');
    $fileId = substr(sha1($directory . '/app/routes.php'), 0, 12);

    expect($copy)->toStartWith($directory . '/cache/')
        ->and(include $copy)->toBe('routes')
        ->and($autoloader->run()->files)->toBe([$fileId => [$directory . '/app/routes.php', basename((string) $copy, '.php')]])
        ->and($autoloader->copyFor($directory . '/lib/Helper.php'))->toBeNull()
        ->and($autoloader->copyFor($directory . '/app/notes.txt'))->toBeNull()
        ->and($autoloader->copyFor($directory . '/app/views/home.blade.php'))->toBeNull()
        ->and($autoloader->copyFor($directory . '/app/missing.php'))->toBeNull();
});

it('lists in a private directory the files it loads instrumented, the ones so far and each one after', function (): void {
    ['directory' => $directory, 'namespace' => $namespace, 'loader' => $loader] = fixtureProject();
    file_put_contents($directory . '/app/routes.php', "<?php\n\nreturn 'routes';\n");
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());
    $autoloader->load($loader, $namespace . '\App\Order');

    $list = $autoloader->listLoadedFilesIn($directory . '/runs');
    $before = file_get_contents($list);
    $autoloader->copyFor($directory . '/app/routes.php');

    expect(dirname($list))->toBe($directory . '/runs')
        ->and(basename($list))->toMatch('/^loaded-' . getmypid() . '-[0-9a-f]{8}\.list$/')
        ->and(fileperms($directory . '/runs') & 0o777)->toBe(0o700)
        ->and($before)->toBe($directory . "/app/Order.php\0")
        ->and(file_get_contents($list))->toBe($directory . "/app/Order.php\0" . $directory . "/app/routes.php\0")
        ->and($autoloader->listLoadedFilesIn($directory . '/runs'))->not->toBe($list);
});

it('gives copies only of the files that the list of its parent names', function (): void {
    ['directory' => $directory] = fixtureProject();
    file_put_contents($directory . '/app/listed.php', "<?php\n\nreturn 'listed';\n");
    file_put_contents($directory . '/app/unlisted.php', "<?php\n\nreturn 'unlisted';\n");
    file_put_contents($directory . '/parent.list', $directory . "/app/listed.php\0" . $directory . "/lib/Helper.php\0");
    $child = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());
    $child->copyOnlyFilesListedIn($directory . '/parent.list');

    $copy = $child->copyFor($directory . '/app/../app/listed.php');

    expect($copy)->toStartWith($directory . '/cache/')
        ->and(include (string) $copy)->toBe('listed')
        ->and($child->copyFor($directory . '/app/unlisted.php'))->toBeNull()
        ->and($child->copyFor($directory . '/lib/Helper.php'))->toBeNull()
        ->and(array_column($child->run()->files, 0))->toBe([$directory . '/app/listed.php']);
});

it('instruments a file again when its code changes and its modification time does not', function (): void {
    ['directory' => $directory] = fixtureProject();
    $path = $directory . '/app/routes.php';
    file_put_contents($path, "<?php\n\nreturn 'before';\n");
    // The time cp -p and rsync -a keep, or that two edits within a second share.
    touch($path, 1_700_000_000);
    $before = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter())->copyFor($path);
    file_put_contents($path, "<?php\n\nreturn 'after';\n");
    touch($path, 1_700_000_000);
    clearstatcache();

    $after = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter())->copyFor($path);

    expect($after)->not->toBe($before)
        ->and(include (string) $after)->toBe('after')
        ->and(include (string) $before)->toBe('before');
});

it('leaves a file of the scope that does not parse to PHP, which gives its own ParseError, as without sonda', function (): void {
    ['directory' => $directory, 'loader' => $loader] = fixtureProject();
    $path = $directory . '/app/broken.php';
    file_put_contents($path, "<?php\n\nreturn [1, 2;\n");
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());
    $autoloader->register($loader);

    expect(fn () => $autoloader->loadFile($path))->toThrow(ParseError::class, 'syntax error, unexpected token ";", expecting "]"')
        ->and($autoloader->copyFor($path))->toBeNull()
        ->and($autoloader->run()->files)->toBe([]);
});

it('says that a file of the scope php-parser does not parse is not measured, for PHP may still run it', function (): void {
    ['directory' => $directory] = fixtureProject();
    $path = $directory . '/app/broken.php';
    // A php-parser older than PHP fails the same way on code that PHP runs, as on code that never parses.
    file_put_contents($path, "<?php\n\nreturn [1, 2;\n");
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());

    $copy = $autoloader->copyFor($path);

    $problems = $autoloader->run()->problems;

    // What the parser expects in its place varies between versions of php-parser.
    expect($copy)->toBeNull()
        ->and($problems)->toHaveCount(1)
        ->and(array_values(Hits::$problems))->toBe([true])
        ->and($problems[0])->toStartWith("Sonda could not instrument {$path}, so it is not measured: Syntax error, unexpected ';'")
        ->toEndWith(' on line 3');
});

it('does not take for uninstrumented a file php-parser does not parse, which the run already says is not measured', function (): void {
    ['directory' => $directory] = fixtureProject();
    $path = $directory . '/app/broken.php';
    file_put_contents($path, "<?php\n\nreturn [1, 2;\n");
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());

    $before = $autoloader->uninstrumented([$path, $directory . '/app/Order.php']);
    $autoloader->copyFor($path);

    expect($before)->toBe([$path, $directory . '/app/Order.php'])
        ->and($autoloader->uninstrumented([$path, $directory . '/app/Order.php']))->toBe([$directory . '/app/Order.php']);
});

it('leaves a Blade template of the scope to the views, which instrument its compiled code', function (): void {
    ['directory' => $directory, 'loader' => $loader] = fixtureProject();
    file_put_contents($directory . '/app/home.blade.php', '<?php echo 1;');
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());
    $autoloader->register($loader);

    expect($autoloader->copyFor($directory . '/app/home.blade.php'))->toBeNull();
});

it('registers itself once, however many times it is asked', function (): void {
    ['directory' => $directory, 'loader' => $loader] = fixtureProject();
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());
    $before = count(spl_autoload_functions());

    $autoloader->register($loader);
    $autoloader->register($loader);

    $registered = count(spl_autoload_functions()) - $before;
    spl_autoload_unregister(spl_autoload_functions()[0]);

    expect($registered)->toBe(1);
});

it('names the files of the scope that PHP included without probes', function (): void {
    ['directory' => $directory] = fixtureProject();
    file_put_contents($directory . '/app/home.blade.php', '<h1>Home</h1>');
    file_put_contents($directory . '/app/notes.txt', 'notes');
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());

    $uninstrumented = $autoloader->uninstrumented([
        $directory . '/lib/Helper.php',
        $directory . '/app/../app/Order.php',
        $directory . '/app/home.blade.php',
        $directory . '/app/notes.txt',
        $directory . '/app/Missing.php',
    ]);

    expect($uninstrumented)->toBe([$directory . '/app/Order.php'])
        ->and($autoloader->uninstrumented([]))->toBe([])
        ->and($autoloader->run()->files)->toBe([]);
});

it('does not take for uninstrumented the files it loaded itself, which PHP lists under their own names', function (): void {
    ['directory' => $directory, 'namespace' => $namespace, 'loader' => $loader] = fixtureProject();
    file_put_contents($directory . '/app/Other.php', "<?php\n\nnamespace {$namespace}\\App;\n\nfinal class Other\n{\n}\n");
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());

    $autoloader->load($loader, $namespace . '\App\Order');
    require $directory . '/app/Other.php';

    expect(get_included_files())->toContain($directory . '/app/Order.php')
        ->and($autoloader->uninstrumented(get_included_files()))->toBe([$directory . '/app/Other.php']);
});

it('includes the copy by its own path where the stream wrapper of somebody else answers for files', function (): void {
    ['directory' => $directory, 'namespace' => $namespace, 'loader' => $loader] = fixtureProject();
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());
    $class = $namespace . '\App\Order';
    // Instrumented beforehand: the wrapper of the test only reads files.
    $autoloader->copyFor($directory . '/app/Order.php');
    ForeignFileWrapper::install();

    try {
        $autoloader->load($loader, $class);
    } finally {
        ForeignFileWrapper::remove();
    }

    expect(new $class()->file())->toBe($directory . '/app/Order.php')
        ->and(new ReflectionClass($class)->getFileName())->toStartWith($directory . '/cache/')
        ->and(array_column($autoloader->run()->files, 0))->toBe([$directory . '/app/Order.php']);
});

it('shares one autoloader in the process, made from the settings the first time, over a private cache', function (): void {
    ['directory' => $directory, 'namespace' => $namespace, 'loader' => $loader] = fixtureProject();
    $shared = new ReflectionProperty(InstrumentingAutoloader::class, 'shared');
    $settings = new Settings($directory . '/vendor/autoload.php', [$directory . '/app'], [$directory . '/app/Providers'], [], $directory . '/cache', $directory . '/runs', true, true, null);
    $otherSettings = new Settings($directory . '/vendor/autoload.php', [$directory . '/lib'], [], [], $directory . '/other-cache', $directory . '/runs', false, false, null);
    mkdir($directory . '/app/Providers');
    file_put_contents($directory . '/app/Providers/AppProvider.php', "<?php\n\nnamespace {$namespace}\\App\\Providers;\n\nfinal class AppProvider\n{\n}\n");
    $loader->addPsr4($namespace . '\\App\\Providers\\', $directory . '/app/Providers');

    try {
        $autoloader = InstrumentingAutoloader::shared($settings);
        $permissions = fileperms($directory . '/cache') & 0o777;
        $again = InstrumentingAutoloader::shared($otherSettings);
        $autoloader->load($loader, $namespace . '\App\Order');
        $autoloader->load($loader, $namespace . '\App\Providers\AppProvider');
        $files = $autoloader->run()->files;
        $copy = (string) file_get_contents($directory . '/cache/' . array_values($files)[0][1] . '.php');
    } finally {
        $shared->setValue(null, null);
    }

    expect($again)->toBe($autoloader)
        ->and($autoloader->instrumenter()->fingerprint())->toBe(new Instrumenter(strict: true, fast: true)->fingerprint())
        ->and($permissions)->toBe(0o700)
        ->and(is_dir($directory . '/other-cache'))->toBeFalse()
        ->and(array_column($files, 0))->toBe([$directory . '/app/Order.php'])
        ->and($copy)->toContain('$__sonda = &\\' . Hits::class . '::$current[');
});

it('keeps the autoloader it shares out of the backup of static properties that PHPUnit takes around each test', function (): void {
    ['directory' => $directory, 'namespace' => $namespace, 'loader' => $loader] = fixtureProject();
    $settings = new Settings($directory . '/vendor/autoload.php', [$directory . '/app'], [], [], $directory . '/cache', $directory . '/runs', false, false, null);
    // What PHPUnit does with backupStaticProperties, here to this class alone.
    $autoloaderAlone = everyClassBut(InstrumentingAutoloader::class);

    try {
        $autoloader = InstrumentingAutoloader::shared($settings);
        $autoloader->load($loader, $namespace . '\App\Order');
        $backup = new Snapshot($autoloaderAlone, false, true, false, false, false, false, false, false, false);
        // PHPUnit walks all that a property holds before it finds what it cannot serialize: a closure ends the walk at once.
        $held = new ReflectionProperty(InstrumentingAutoloader::class, 'shared')->getValue();
        $again = InstrumentingAutoloader::shared($settings);
    } finally {
        new ReflectionProperty(InstrumentingAutoloader::class, 'shared')->setValue(null, null);
    }

    expect($backup->staticProperties())->not->toHaveKey(InstrumentingAutoloader::class)
        ->and($held)->toBeInstanceOf(Closure::class)
        ->and($again)->toBe($autoloader);
});

it('refuses to share an autoloader over a cache directory open to other users', function (): void {
    ['directory' => $directory] = fixtureProject();
    mkdir($directory . '/cache', 0o755);
    $settings = new Settings($directory . '/vendor/autoload.php', [$directory . '/app'], [], [], $directory . '/cache', $directory . '/runs', false, false, null);

    expect(fn (): InstrumentingAutoloader => InstrumentingAutoloader::shared($settings))
        ->toThrow(RuntimeException::class, "The directory {$directory}/cache is open to other users: chmod 700 on it fixes that.")
        ->and(new ReflectionProperty(InstrumentingAutoloader::class, 'shared')->getValue())->toBeNull();
});

it('gives the instrumenter it was made with, for the views to share', function (): void {
    ['directory' => $directory] = fixtureProject();
    $instrumenter = new Instrumenter();

    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', $instrumenter);

    expect($autoloader->instrumenter())->toBe($instrumenter);
});

it('instruments the very code it hashed, though the file changes between the two', function (): void {
    ['directory' => $directory] = fixtureProject();
    $path = $directory . '/app/routes.php';
    $read = "<?php\n\nreturn 'read';\n";
    file_put_contents($path, $read);
    $autoloader = new InstrumentingAutoloader(new Scope([$directory . '/app']), $directory . '/cache', new Instrumenter());
    EditedOnReadFileWrapper::install($path, "<?php\n\nreturn 'edited';\n");

    try {
        $copy = (string) $autoloader->copyFor($path);
    } finally {
        EditedOnReadFileWrapper::remove();
    }

    expect(basename($copy, '.php'))->toBe(sha1($path . hash('xxh128', $read) . new Instrumenter()->fingerprint()))
        ->and(include $copy)->toBe('read')
        ->and(file_get_contents($path))->toBe("<?php\n\nreturn 'edited';\n");
});

/**
 * PHP's own `file://` wrapper, but the first read of one file gives its code and leaves another in
 * its place, as an edit saved right after it does; every operation after that goes to PHP's own.
 */
final class EditedOnReadFileWrapper extends PassThroughFileWrapper
{
    private static string $path = '';

    private static string $edited = '';

    public static function install(string $path, string $edited): void
    {
        self::$path = $path;
        self::$edited = $edited;

        // Once the file is edited, PHP's own wrapper stays.
        if ($path === '') {
            return;
        }

        self::register();
    }

    public static function remove(): void
    {
        self::$path = '';
        parent::remove();
    }

    public function stream_open(string $path, string $mode): bool
    {
        if ($path !== self::$path) {
            $this->handle = self::natively(static fn (): mixed => fopen($path, $mode));

            return true;
        }

        // From the edit on, PHP's own wrapper answers alone.
        parent::remove();
        self::$path = '';
        $this->handle = fopen('php://memory', 'r+');
        fwrite($this->handle, (string) file_get_contents($path));
        rewind($this->handle);
        file_put_contents($path, self::$edited);

        return true;
    }

    public function stream_write(string $data): int|false
    {
        return fwrite($this->handle, $data);
    }

    protected static function reinstall(): void
    {
        self::install(self::$path, self::$edited);
    }
}
