<?php

declare(strict_types=1);

// PHPUnit/Pest bootstrap, also with --parallel: --bootstrap <this file>
// Settings come from the environment (see Sonda\Settings::fromEnvironment).
// A process started again (see Sonda\Restart) keeps the -d, -c and -n of its PHP, but not an
// extension loaded with -d extension= or -d zend_extension=.

use Composer\Autoload\ClassLoader;
use Sonda\{BootstrapWarning, ComposerFiles, IncludeWrapper, InstrumentingAutoloader, Restart, Run, Settings};
use Sonda\Blade\Views;
use Sonda\PhpUnit\CollectionWindow;

require_once __DIR__ . '/autoload.php';

// PHPUnit requires this file in a method of its own, but at the top of the child that runs an
// isolated test, where a variable assigned here would be a global of the test and replace one of
// the project's, such as a <var> of its phpunit.xml: sonda's own steps run in a closure, which
// leaves only the path of the project's own bootstrap to this scope.
$__sondaChainedBootstrap = (static function (): ?string {
    // OPcache keeps compiled code by the path of the file: it would hand the original code of a file
    // of the scope to the include that asks for its instrumented copy under that path, and keep the
    // instrumented code for later processes, sonda's or not, that include the original. OPcache can
    // only be turned off for the rest of the process, from its first file of the scope on.
    ini_set('opcache.enable', '0');

    $settings = Settings::fromEnvironment(getenv());
    // The child that PHPUnit starts to run one test in a process of its own defines this function
    // before it runs the bootstrap.
    $inIsolation = function_exists('__phpunit_run_isolated_test');
    // Where this bootstrap is the first to require Composer's autoloader, the files of the scope in
    // its `files` load instrumented as Composer reaches them.
    ComposerFiles::intercept($settings);
    $composer = require $settings->autoloadPath;

    if (! $composer instanceof ClassLoader) {
        throw new RuntimeException("The autoload {$settings->autoloadPath} did not return Composer's ClassLoader.");
    }

    // Composer registers itself ahead of every other autoloader: sonda's own classes keep coming from this copy.
    ComposerFiles::keepOwnClassesFirst();

    $autoloader = InstrumentingAutoloader::shared($settings);
    // The test runner requires Composer's autoloader before it reaches this bootstrap: a helper of
    // Composer's `files` and the classes it loaded while starting are there without probes. Only a
    // process started again, with the prepend file, loads them instrumented.
    $uninstrumented = $autoloader->uninstrumented(get_included_files());
    $prepend = __DIR__ . '/prepend.php';
    $prepended = (string) ini_get('auto_prepend_file');
    // A parallel worker (TEST_TOKEN) has read its first command by now: started again, it would wait for it forever.
    $restartable = $uninstrumented !== [] && getenv('TEST_TOKEN') === false;
    /** @var list<string> $arguments */
    $arguments = $_SERVER['argv'] ?? [];
    // With the options of the interpreter too (-d, -c, -n), which $_SERVER['argv'] lacks.
    $restart = $restartable ? Restart::command([PHP_BINARY, ...Restart::interpreterOptions()], $prepend, $arguments, $prepended) : null;

    if ($restart !== null) {
        // The auto_prepend_file of the user's own configuration, which the prepend file requires in turn.
        putenv('SONDA_PREPEND_CHAIN=' . $prepended);
        // The parallel workers that this process starts come with the prepend file from their first line.
        putenv('PHP_BINARY=' . Restart::launcher($settings->cacheDirectory, PHP_BINARY, $prepend));
        // The second argument is whether PHP has what Signals::native() needs, as in bin/sonda.
        Restart::native(
            function_exists('pcntl_exec'),
            function_exists('pcntl_signal') && function_exists('pcntl_waitpid') && function_exists('pcntl_fork') && function_exists('posix_kill'),
        )->run($restart);
    }

    // PHPUnit 11 starts the child of an isolated test without the prepend file, which then loads the
    // helpers of Composer's `files` before this bootstrap (see Sonda\BootstrapWarning).
    if ($uninstrumented !== []) {
        BootstrapWarning::give("loaded before the instrumentation, in a process that cannot be started again, and not measured in it:\n  " . implode("\n  ", $uninstrumented), $inIsolation, STDERR);
    }

    // The child of an isolated test with #[PreserveGlobalState(true)] requires again the files the
    // parent had included, but for these (see Sonda\Restart::isolationExcludeList).
    $GLOBALS['__PHPUNIT_ISOLATION_EXCLUDE_LIST'] = Restart::isolationExcludeList((array) ($GLOBALS['__PHPUNIT_ISOLATION_EXCLUDE_LIST'] ?? []), get_included_files(), $prepend);

    $autoloader->register($composer);

    $views = Views::configure($settings, $autoloader->instrumenter());

    // What the autoloader never sees, a file of the scope included by its path, comes instrumented
    // too, when the scope has such files, in the processes that run tests. The parallel orchestrator
    // follows the output files of its workers as they grow, which a stream wrapper would see end at
    // the first end of file. The child of an isolated test with #[PreserveGlobalState(true)] requires,
    // by their paths and before the test, the files the parent had included, the classes of the scope
    // among them: the wrapper hands them instrumented there whatever the scope has, and leaves as the
    // test begins when the scope does not need it.
    $whenTestBegins = $settings->includes ? static fn (): null => null : IncludeWrapper::unregister(...);
    $runsTests = CollectionWindow::open($inIsolation, $whenTestBegins);
    $wrapsIncludes = $runsTests && ($settings->includes || $inIsolation);

    // Where the scope does not need the wrapper, the child of an isolated test copies only the files
    // that the parent lists as loaded instrumented. A file that the parent included without probes
    // (the test itself, what a bootstrap requires) stays without probes in the child too, and the test
    // measures the same files in a process of its own as in the parent.
    if ($runsTests && ! $inIsolation && ! $settings->includes) {
        putenv('SONDA_LOADED_LIST=' . $autoloader->listLoadedFilesIn($settings->outputDirectory));
    }

    if ($inIsolation && ! $settings->includes) {
        $autoloader->copyOnlyFilesListedIn((string) getenv('SONDA_LOADED_LIST'));
    }

    // Another stream wrapper for files keeps its place (see Sonda\IncludeWrapper::register).
    if ($wrapsIncludes && ! IncludeWrapper::register($autoloader->copyFor(...)) && $settings->includes) {
        BootstrapWarning::give('another stream wrapper answers for file://, so the files of the scope that the code includes by their path are not measured.', $inIsolation, STDERR);
    }

    // Each process (ParaTest worker included) saves its own run in the output directory.
    register_shutdown_function(static function () use ($autoloader, $settings, $views): void {
        $run = $autoloader->run();

        if ($views instanceof Views) {
            $run = new Run($run->cacheDirectory, $run->files + $views->files(), $run->hits, $run->tests, $run->problems);
        }

        $run->saveIn($settings->outputDirectory);
    });

    return $settings->chainedBootstrap;
})();

// The project's own bootstrap runs in the scope PHPUnit gives this file, as it would without sonda:
// a global it assigns in the child of an isolated test, `$app` for one, stays a global of the test.
if ($__sondaChainedBootstrap !== null) {
    require $__sondaChainedBootstrap;
}

unset($__sondaChainedBootstrap);
