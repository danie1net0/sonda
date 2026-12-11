<?php

declare(strict_types=1);

namespace Sonda\Blade;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\View\Compilers\BladeCompiler;
use Sonda\{Filesystem, InstrumentationCache, Instrumenter, Scope, Settings};
use Sonda\Report\SourceFiles;
use Throwable;

use function class_exists, dirname, max, str_starts_with, substr;

/**
 * The Blade views of a test process: compiled and instrumented once the Laravel application
 * exists, into a compiled-views directory of this process alone.
 *
 * Laravel reads `VIEW_COMPILED_PATH` from the environment when its view configuration loads;
 * the bootstrap points it at that directory before any test boots the application. The views
 * are then compiled with the application's own Blade compiler (custom directives included),
 * instrumented, and written where Laravel will include them, newer than their templates.
 */
final class Views
{
    /** A UUID as `Str::uuid()` writes it. */
    private const string UUID = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/';

    private static ?self $instance = null;

    /** @var array<string, array{0: string, 1: string}> file id => [view path, cache key] */
    private array $files = [];

    private bool $prepared = false;

    private readonly ViewInstrumenter $viewInstrumenter;

    /**
     * @param list<string> $viewDirectories
     * @param resource     $errors          where a view left out is reported
     */
    public function __construct(
        private readonly Scope $scope,
        private readonly array $viewDirectories,
        private readonly InstrumentationCache $cache,
        private readonly string $compiledDirectory,
        private readonly Instrumenter $instrumenter,
        private readonly mixed $errors = STDERR,
    ) {
        $this->viewInstrumenter = new ViewInstrumenter($instrumenter);
    }

    /**
     * Points Laravel's compiled views at a directory of this process, through the environment
     * its configuration reads, and keeps the instance the test subscriber will prepare.
     */
    public static function configure(Settings $settings, Instrumenter $instrumenter): ?self
    {
        if ($settings->viewDirectories === []) {
            return self::$instance = null;
        }

        $directory = $settings->outputDirectory . '/views-' . getmypid();
        // Claimed before Laravel runs: a directory it created first would be open to other users.
        Filesystem::privateDirectory($directory);
        putenv('VIEW_COMPILED_PATH=' . $directory);
        $_ENV['VIEW_COMPILED_PATH'] = $directory;
        $_SERVER['VIEW_COMPILED_PATH'] = $directory;

        return self::$instance = new self($settings->scope(), $settings->viewDirectories, new InstrumentationCache($settings->cacheDirectory), $directory, $instrumenter);
    }

    public static function instance(): ?self
    {
        return self::$instance;
    }

    /**
     * Prepares the views with the application a container class holds, when that class is loaded:
     * without Laravel in the process there is nothing to prepare.
     *
     * @param class-string<\Illuminate\Container\Container> $containerClass
     */
    public function prepareFromApplication(string $containerClass): void
    {
        if (class_exists($containerClass, false)) {
            $this->prepare($containerClass::getInstance());
        }
    }

    /** Compiles and instruments the views once, with the Blade compiler of the application given. */
    public function prepare(Container $application): void
    {
        if ($this->prepared || ! $application->bound('blade.compiler')) {
            return;
        }

        $this->prepared = true;
        $compiler = $application->make('blade.compiler');

        if (! $compiler instanceof BladeCompiler) {
            return;
        }

        $compiledDirectory = dirname($compiler->getCompiledPath('/sonda'));

        // Compiled views outside this process's directory would reach the project's own cache, probes included.
        if (! str_starts_with($compiledDirectory . '/', $this->compiledDirectory . '/')) {
            fwrite($this->errors, "Sonda: the compiled views are not in {$this->compiledDirectory} (VIEW_COMPILED_PATH did not reach the configuration): views not measured.\n");

            return;
        }

        // Laravel's parallel testing compiles into a subdirectory per worker that it only creates on its first compile.
        Filesystem::ensureDirectory($compiledDirectory);

        foreach (SourceFiles::findAll($this->viewDirectories) as $view) {
            if (str_ends_with($view, '.blade.php') && $this->scope->includes($view)) {
                $this->prepareView($compiler, $view);
            }
        }

        $this->leaveOutIfRecompiled($compiler);
    }

    /** @return array<string, array{0: string, 1: string}> file id => [view path, cache key] */
    public function files(): array
    {
        return $this->files;
    }

    /**
     * Each compile of the view runs on a copy of the application's compiler: compiling changes its
     * state, as the counter of `@forelse` that a stray `@empty` lowers, which the next views it
     * compiles, Sonda's or the application's, would otherwise inherit.
     */
    private function prepareView(BladeCompiler $compiler, string $view): void
    {
        $fileId = substr(sha1($view), 0, 12);
        $compile = static fn (string $template): string => (clone $compiler)->compileString($template);
        $compiledPath = $compiler->getCompiledPath($view);

        try {
            $key = $this->cacheKey($view, $compile);

            if (! $this->cache->has($key)) {
                $this->cache->store($key, $this->viewInstrumenter->instrument($view, $compiledPath, $fileId, $compile));
            }
        } catch (Throwable $throwable) {
            // A view that does not compile fails the tests that render it, with Laravel's own message.
            fwrite($this->errors, "Sonda: the view {$view} did not compile and is not measured: {$throwable->getMessage()}\n");

            return;
        }

        copy($this->cache->codePath($key), $compiledPath);
        // Laravel compiles again, without probes, a view as new as its compiled file: a template saved this second stays older.
        touch($compiledPath, max(time(), filemtime($view) + 1));
        $this->files[$fileId] = [$view, $key];
    }

    /**
     * Leaves the views out when Laravel would compile them again, without probes, at their first
     * render: with `view.cache` off, its compiler takes every view as expired, the copy just
     * written included, and nothing would tell the views reported at 0% from views not measured.
     */
    private function leaveOutIfRecompiled(BladeCompiler $compiler): void
    {
        $expired = array_filter($this->files, static fn (array $file): bool => $compiler->isExpired($file[0]));

        if ($expired === []) {
            return;
        }

        fwrite($this->errors, "Sonda: Laravel compiles the views again at every render (view.cache is false): views not measured.\n");
        $this->files = [];
    }

    /**
     * The key of the instrumented copy of a view. Its compiled code depends on the application's
     * Blade compiler as much as on the template (custom directives, component namespaces, the
     * version of Laravel), so the key holds a hash of it: a compiler that changed makes another
     * copy, which `php artisan view:clear`, blind to this cache, would not. The UUIDs that `@once`,
     * `@pushOnce` and `@prependOnce` draw anew at each compile are left out of that hash, or no
     * copy of such a view would ever be found again.
     *
     * One plain compile per view and process is the cost: a fraction of instrumenting it.
     *
     * @param Closure(string): string $compile
     */
    private function cacheKey(string $view, Closure $compile): string
    {
        // What lies between the UUIDs. preg_split() cannot fail here: the pattern has no backtracking to exhaust, and no /u to refuse a subject.
        $compiled = serialize(preg_split(self::UUID, $compile(Filesystem::read($view))));

        return sha1($view . filemtime($view) . sha1($compiled) . $this->instrumenter->fingerprint() . 'blade');
    }
}
