<?php

declare(strict_types=1);

use Sonda\InstrumentationResult;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Sonda\Blade\{AnalysisCopy, Views};
use Sonda\{Hits, InstrumentationCache, Instrumenter, Settings};

/**
 * A project with two views, settings pointing at it, and the compiled-views directory the
 * bootstrap would hand Laravel through the environment.
 *
 * @return array{root: string, views: string, settings: Settings, compiled: string}
 */
function viewsProject(): array
{
    $root = TemporaryDirectory::create();
    mkdir($root . '/resources/views/nested', 0777, true);
    mkdir($root . '/runs');
    file_put_contents($root . '/resources/views/home.blade.php', "<h1>Home</h1>\n@if (\$show)\n    {{ \$title }}\n@endif\n");
    file_put_contents($root . '/resources/views/nested/item.blade.php', "<li>{{ \$item }}</li>\n");
    file_put_contents($root . '/resources/views/plain.php', "<?php echo 'not a blade view';\n");
    $settings = new Settings($root . '/vendor/autoload.php', [$root . '/resources/views'], [], [], $root . '/cache', $root . '/runs', true, true, null, [$root . '/resources/views']);

    $result = [];
    $result['root'] = $root;
    $result['views'] = $root . '/resources/views';
    $result['settings'] = $settings;
    $result['compiled'] = $root . '/runs/views-' . getmypid();

    return $result;
}

/** The Blade compiler Laravel would build after reading VIEW_COMPILED_PATH, inside a container. */
function laravelLike(string $compiledDirectory): Container
{
    $container = new Container();
    $container->instance('blade.compiler', new BladeCompiler(new Filesystem(), $compiledDirectory));

    return $container;
}

/** The cache key of a view: its path, its modification time, its compiled code without UUIDs, the instrumenter. */
function viewCacheKey(string $view, BladeCompiler $compiler, Instrumenter $instrumenter): string
{
    $compiled = serialize(preg_split('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', $compiler->compileString((string) file_get_contents($view))));

    return sha1($view . filemtime($view) . sha1($compiled) . $instrumenter->fingerprint() . 'blade');
}

afterEach(function (): void {
    putenv('VIEW_COMPILED_PATH');
    unset($_ENV['VIEW_COMPILED_PATH'], $_SERVER['VIEW_COMPILED_PATH']);
    Container::setInstance();
    new ReflectionProperty(Views::class, 'instance')->setValue(null, null);
});

it('points the compiled views of this process at the run directory, through the environment', function (): void {
    ['settings' => $settings, 'compiled' => $compiled] = viewsProject();

    $views = Views::configure($settings, new Instrumenter());

    expect($views)->toBeInstanceOf(Views::class)
        ->and(Views::instance())->toBe($views)
        ->and(fileperms($compiled) & 0o777)->toBe(0o700)
        ->and(getenv('VIEW_COMPILED_PATH'))->toBe($compiled)
        ->and($_ENV['VIEW_COMPILED_PATH'])->toBe($compiled)
        ->and($_SERVER['VIEW_COMPILED_PATH'])->toBe($compiled);
});

it('configures nothing without view directories', function (): void {
    ['settings' => $settings] = viewsProject();
    $withoutViews = new Settings($settings->autoloadPath, $settings->targetDirectories, [], [], $settings->cacheDirectory, $settings->outputDirectory, true, true, null);

    expect(Views::configure($withoutViews, new Instrumenter()))->toBeNull()
        ->and(Views::instance())->toBeNull()
        ->and(getenv('VIEW_COMPILED_PATH'))->toBeFalse();
});

it('compiles and instruments the Blade views into the compiled directory, once, and registers them', function (): void {
    ['views' => $viewsDirectory, 'settings' => $settings, 'compiled' => $compiled] = viewsProject();
    $instrumenter = new Instrumenter();
    $views = Views::configure($settings, $instrumenter);
    $container = laravelLike($compiled);
    $compiler = $container->make('blade.compiler');
    $home = $viewsDirectory . '/home.blade.php';
    $item = $viewsDirectory . '/nested/item.blade.php';

    $key = viewCacheKey($home, $compiler, $instrumenter);
    $itemKey = viewCacheKey($item, $compiler, $instrumenter);
    $cache = new InstrumentationCache($settings->cacheDirectory);

    $views->prepare($container);
    $files = $views->files();
    unlink($item);
    $views->prepare(laravelLike($compiled));

    expect($files)->toBe([
        substr(sha1($home), 0, 12) => [$home, $key],
        substr(sha1($item), 0, 12) => [$item, $itemKey],
    ])
        ->and($views->files())->toBe($files)
        ->and(file_get_contents($compiler->getCompiledPath($home)))->toBe(file_get_contents($cache->codePath($key)))
        ->toContain('\\' . Hits::class . "::\$current['" . substr(sha1($home), 0, 12) . "']")
        ->and($cache->lineMap($key))->toBe([1 => 1, 2 => 2, 3 => 3, 4 => 3, 5 => 4, 6 => 4])
        ->and(file_get_contents($cache->analysisPath($key)))->toBe(AnalysisCopy::of($compiler->compileString((string) file_get_contents($home)), (string) file_get_contents($home)))
        ->and(fileperms($compiled) & 0o777)->toBe(0o700)
        ->and(filemtime($compiler->getCompiledPath($home)))->toBeGreaterThanOrEqual(filemtime($home));
});

it('prepares the views once per process, whatever container later tests bring', function (): void {
    ['views' => $viewsDirectory, 'settings' => $settings, 'compiled' => $compiled] = viewsProject();
    $views = Views::configure($settings, new Instrumenter());
    $container = laravelLike($compiled);
    $compiledHome = $container->make('blade.compiler')->getCompiledPath($viewsDirectory . '/home.blade.php');

    $views->prepare($container);
    unlink($compiledHome);
    $views->prepare(laravelLike($compiled));

    expect(is_file($compiledHome))->toBeFalse()
        ->and($views->files())->toHaveCount(2);
});

it('keeps the compiled view newer than its template, which Laravel would otherwise compile again without probes', function (): void {
    ['views' => $viewsDirectory, 'settings' => $settings, 'compiled' => $compiled] = viewsProject();
    $home = $viewsDirectory . '/home.blade.php';
    touch($home, time() + 30);
    $views = Views::configure($settings, new Instrumenter());
    $container = laravelLike($compiled);
    $compiler = $container->make('blade.compiler');

    $views->prepare($container);

    expect(filemtime($compiler->getCompiledPath($home)))->toBe(filemtime($home) + 1)
        ->and($compiler->isExpired($home))->toBeFalse();
});

it('reuses the cache of a view already instrumented', function (): void {
    ['views' => $viewsDirectory, 'settings' => $settings, 'compiled' => $compiled] = viewsProject();
    $instrumenter = new Instrumenter();
    $home = $viewsDirectory . '/home.blade.php';
    $container = laravelLike($compiled);
    $key = viewCacheKey($home, $container->make('blade.compiler'), $instrumenter);
    $cache = new InstrumentationCache($settings->cacheDirectory);
    $cache->store($key, new InstrumentationResult('<?php // cached', [], [1 => 1], '<?php // clean'));

    $views = Views::configure($settings, $instrumenter);

    $views->prepare($container);

    expect(file_get_contents($container->make('blade.compiler')->getCompiledPath($home)))->toBe('<?php // cached');
});

it('makes another copy of a view once the Blade compiler of the application compiles it otherwise', function (): void {
    ['views' => $viewsDirectory, 'settings' => $settings, 'compiled' => $compiled] = viewsProject();
    $greeting = $viewsDirectory . '/greeting.blade.php';
    file_put_contents($greeting, "<p>@greeting</p>\n");
    $instrumenter = new Instrumenter();
    $run = static function (string $word) use ($settings, $compiled, $instrumenter, $greeting): string {
        // Each run of the suite is a new process: a new Views, the same cache, and the directive as the application now has it.
        $container = laravelLike($compiled);
        $container->make('blade.compiler')->directive('greeting', static fn (): string => "<?php echo '{$word}'; ?>");
        new Views($settings->scope(), $settings->viewDirectories, new InstrumentationCache($settings->cacheDirectory), $compiled, $instrumenter)->prepare($container);

        return (string) file_get_contents($container->make('blade.compiler')->getCompiledPath($greeting));
    };

    expect($run('hello'))->toContain("echo 'hello'")
        ->and($run('bonjour'))->toContain("echo 'bonjour'")
        ->and($run('hello'))->toContain("echo 'hello'");
});

it('finds again the copy of a view whose compiled code draws a new UUID each time, as @once does', function (): void {
    ['views' => $viewsDirectory, 'settings' => $settings, 'compiled' => $compiled] = viewsProject();
    $once = $viewsDirectory . '/once.blade.php';
    file_put_contents($once, "<p>@fresh</p>\n");
    $instrumenter = new Instrumenter();
    $run = static function () use ($settings, $compiled, $instrumenter, $once): string {
        $container = laravelLike($compiled);
        $container->make('blade.compiler')->directive('fresh', static fn (): string => "<?php \$__env->markAsRenderedOnce('" . vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4)) . "'); ?>");
        new Views($settings->scope(), $settings->viewDirectories, new InstrumentationCache($settings->cacheDirectory), $compiled, $instrumenter)->prepare($container);

        return (string) file_get_contents($container->make('blade.compiler')->getCompiledPath($once));
    };

    $first = $run();

    expect($first)->toMatch("/markAsRenderedOnce\\('[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'\\)/")
        ->and($run())->toBe($first);
});

it('measures only the views in scope, as .blade.php files', function (): void {
    ['views' => $viewsDirectory, 'settings' => $settings, 'compiled' => $compiled] = viewsProject();
    $home = $viewsDirectory . '/home.blade.php';
    $narrowed = new Settings($settings->autoloadPath, $settings->targetDirectories, [], [$home], $settings->cacheDirectory, $settings->outputDirectory, true, true, null, $settings->viewDirectories);
    $views = Views::configure($narrowed, new Instrumenter());

    $views->prepare(laravelLike($compiled));

    expect(array_column($views->files(), 0))->toBe([$home]);
});

it('leaves out a view that does not compile, saying so', function (): void {
    ['views' => $viewsDirectory, 'settings' => $settings, 'compiled' => $compiled] = viewsProject();
    file_put_contents($viewsDirectory . '/nested/item.blade.php', "@boom\n");
    $errors = memoryStream();
    $views = new Views($settings->scope(), $settings->viewDirectories, new InstrumentationCache($settings->cacheDirectory), $compiled, new Instrumenter(), $errors);
    $container = laravelLike($compiled);
    $container->make('blade.compiler')->directive('boom', static fn (): string => throw new RuntimeException('boom'));

    $views->prepare($container);

    expect(array_column($views->files(), 0))->toBe([$viewsDirectory . '/home.blade.php'])
        ->and(streamContents($errors))->toBe("Sonda: the view {$viewsDirectory}/nested/item.blade.php did not compile and is not measured: boom\n");
});

it('compiles each view on a copy of the Blade compiler of the application, whose state a view it compiles does not change', function (): void {
    ['views' => $viewsDirectory, 'settings' => $settings, 'compiled' => $compiled] = viewsProject();
    // A draft with a stray @empty lowers the counter of @forelse of the compiler that compiles it.
    file_put_contents($viewsDirectory . '/a-draft.blade.php', "<p>Nothing here: @empty</p>\n");
    file_put_contents($viewsDirectory . '/b-list.blade.php', "<ul>\n@forelse (\$items as \$item)\n<li>{{ \$item }}</li>\n@empty\n<li>none</li>\n@endforelse\n</ul>\n");
    $errors = memoryStream();
    $views = new Views($settings->scope(), $settings->viewDirectories, new InstrumentationCache($settings->cacheDirectory), $compiled, new Instrumenter(), $errors);
    $container = laravelLike($compiled);
    $compiler = $container->make('blade.compiler');

    $views->prepare($container);

    expect(array_column($views->files(), 0))->toContain($viewsDirectory . '/b-list.blade.php')
        ->and(streamContents($errors))->toBe("Sonda: the view {$viewsDirectory}/a-draft.blade.php did not compile and is not measured: Syntax error, unexpected T_ENDFOREACH on line 1\n")
        ->and($compiler->compileString("@forelse (\$items as \$item)\n@empty\n@endforelse\n"))->toContain('$__empty_1 = true;');
});

it('does nothing with a container that has no Blade compiler, and tries again later', function (): void {
    ['settings' => $settings, 'compiled' => $compiled] = viewsProject();
    $views = Views::configure($settings, new Instrumenter());

    $views->prepare(new Container());

    $none = $views->files();
    $views->prepare(laravelLike($compiled));

    expect($none)->toBe([])
        ->and($views->files())->toHaveCount(2);
});

it('creates the subdirectory per worker that Laravel compiles into under parallel testing', function (): void {
    ['views' => $viewsDirectory, 'settings' => $settings, 'compiled' => $compiled] = viewsProject();
    $views = Views::configure($settings, new Instrumenter());
    $container = laravelLike($compiled . '/test_1');

    $views->prepare($container);

    expect(is_dir($compiled . '/test_1'))->toBeTrue()
        ->and($container->make('blade.compiler')->getCompiledPath($viewsDirectory . '/home.blade.php'))->toStartWith($compiled . '/test_1/')
        ->toBeFile()
        ->and($views->files())->toHaveCount(2);
});

it('refuses compiled views outside its directory, which would reach the project cache with probes in them', function (): void {
    ['root' => $root, 'settings' => $settings, 'compiled' => $compiled] = viewsProject();
    $errors = memoryStream();
    $views = new Views($settings->scope(), $settings->viewDirectories, new InstrumentationCache($settings->cacheDirectory), $compiled, new Instrumenter(), $errors);

    $views->prepare(laravelLike($compiled . '-twin'));

    expect($views->files())->toBe([])
        ->and(streamContents($errors))->toBe("Sonda: the compiled views are not in {$compiled} (VIEW_COMPILED_PATH did not reach the configuration): views not measured.\n")
        ->and(is_dir($compiled))->toBeFalse();
});

it('leaves the views out when Laravel compiles them again at every render, with view.cache off, saying so', function (): void {
    ['settings' => $settings, 'compiled' => $compiled] = viewsProject();
    $errors = memoryStream();
    $views = new Views($settings->scope(), $settings->viewDirectories, new InstrumentationCache($settings->cacheDirectory), $compiled, new Instrumenter(), $errors);
    $container = new Container();
    $container->instance('blade.compiler', new BladeCompiler(new Filesystem(), $compiled, shouldCache: false));

    $views->prepare($container);

    expect($views->files())->toBe([])
        ->and(streamContents($errors))->toBe("Sonda: Laravel compiles the views again at every render (view.cache is false): views not measured.\n");
});

it('says nothing about view.cache when there is no view to prepare', function (): void {
    ['root' => $root, 'settings' => $settings, 'compiled' => $compiled] = viewsProject();
    $errors = memoryStream();
    $views = new Views($settings->scope(), [$root . '/runs'], new InstrumentationCache($settings->cacheDirectory), $compiled, new Instrumenter(), $errors);
    $container = new Container();
    $container->instance('blade.compiler', new BladeCompiler(new Filesystem(), $compiled, shouldCache: false));

    $views->prepare($container);

    expect($views->files())->toBe([])
        ->and(streamContents($errors))->toBe('');
});

it('prepares from the container class when it is loaded, and skips an unknown one', function (): void {
    ['settings' => $settings, 'compiled' => $compiled] = viewsProject();
    $views = Views::configure($settings, new Instrumenter());
    Container::setInstance(laravelLike($compiled));

    $views->prepareFromApplication('Sonda\\Nope\\Container');
    $none = $views->files();
    $views->prepareFromApplication(Container::class);

    expect($none)->toBe([])
        ->and($views->files())->toHaveCount(2);
});

it('never autoloads the container class: a process without Laravel loaded stays without it', function (): void {
    ['settings' => $settings] = viewsProject();
    $views = Views::configure($settings, new Instrumenter());
    $asked = [];
    $autoloader = static function (string $class) use (&$asked): void {
        $asked[] = $class;
    };
    spl_autoload_register($autoloader);

    try {
        $views->prepareFromApplication('Sonda\\Unloaded\\Container');
    } finally {
        spl_autoload_unregister($autoloader);
    }

    expect($asked)->toBe([]);
});

it('ignores a binding that is not a Blade compiler', function (): void {
    ['settings' => $settings] = viewsProject();
    $views = Views::configure($settings, new Instrumenter());
    $container = new Container();
    $container->instance('blade.compiler', new stdClass());

    $views->prepare($container);

    expect($views->files())->toBe([]);
});
