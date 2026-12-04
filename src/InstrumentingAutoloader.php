<?php

declare(strict_types=1);

namespace Sonda;

use Closure;
use Composer\Autoload\ClassLoader;
use PhpParser\Error;
use SplFileObject;

use function substr;

/**
 * Runs before Composer's autoloader: a class whose file is in scope is loaded from its
 * instrumented copy.
 */
final class InstrumentingAutoloader
{
    /**
     * The autoloader of the process, which the prepend file may need before the bootstrap does,
     * given by a closure, which PHPUnit leaves alone (see Hits::OUT_OF_BACKUP). With static
     * properties backed up, PHPUnit would walk, before and after every test, the autoloader, its
     * parser and each file it loaded.
     *
     * @var (Closure(): self)|null
     */
    private static ?Closure $shared = null;

    private readonly InstrumentationCache $cache;

    /** @var array<string, array{0: string, 1: string}> file id => [source path, cache key] */
    private array $loadedFiles = [];

    /** @var list<string> the real paths of the files of the scope that php-parser did not parse */
    private array $unparsed = [];

    /** The file where this process lists each file it loads instrumented, for the children of its isolated tests. */
    private ?SplFileObject $loadedList = null;

    /** @var array<string, int>|null real path => its place in the list, for the only files copyFor() gives copies of; null for all */
    private ?array $copiesOnlyFor = null;

    private bool $registered = false;

    public function __construct(
        private readonly Scope $scope,
        private readonly string $cacheDirectory,
        private readonly Instrumenter $instrumenter,
    ) {
        $this->cache = new InstrumentationCache($cacheDirectory);
    }

    /**
     * The one autoloader of the process, created the first time it is asked for. The cache is
     * where the included code comes from: it must be the current user's alone.
     */
    public static function shared(Settings $settings): self
    {
        if (self::$shared instanceof Closure) {
            return (self::$shared)();
        }

        Filesystem::privateDirectory($settings->cacheDirectory);

        $shared = new self($settings->scope(), $settings->cacheDirectory, new Instrumenter($settings->strict, $settings->fast));
        self::$shared = static fn (): self => $shared;

        return $shared;
    }

    /**
     * The cache is where the included code comes from: it must be the current user's alone. A
     * second call changes nothing: the prepend file may have registered it before the bootstrap.
     */
    public function register(ClassLoader $composer): void
    {
        if ($this->registered) {
            return;
        }

        Filesystem::privateDirectory($this->cacheDirectory);

        spl_autoload_register(fn (string $class) => $this->load($composer, $class), prepend: true);
        $this->registered = true;
    }

    public function load(ClassLoader $composer, string $class): void
    {
        $file = $composer->findFile($class);

        if ($file === false) {
            return;
        }

        $path = realpath($file);

        // A classmap can still list a deleted file: Composer reports it, as without sonda.
        if ($path === false || ! $this->scope->includes($path)) {
            return;
        }

        $this->loadFile($path);
    }

    /**
     * Loads a file of the scope with its instrumented code: a class file, or one of Composer's
     * `files`. PHP reads the code of the copy under the name of the original file; where another
     * stream wrapper stands in the way, the copy is included by its own path. A file that does not
     * parse is included as it is, for PHP to give its own ParseError.
     */
    public function loadFile(string $path): void
    {
        $copy = $this->copyOf($path);
        $include = Closure::bind(static function (string $file): void {
            include $file;
        }, null, null);

        if ($copy !== null && IncludeWrapper::includeWithCodeOf($copy, $path, $include)) {
            return;
        }

        $include($copy ?? $path);
    }

    /**
     * The instrumented copy of a PHP file of the scope that code includes by its path, outside
     * the autoloader; null for any other file, or one that does not parse, which is included as it
     * is. Blade templates are never included: their compiled code is, and the views are
     * instrumented apart.
     */
    public function copyFor(string $path): ?string
    {
        $sourcePath = $this->sourcePath($path);

        if ($sourcePath === null || ! $this->givesCopyOf($sourcePath)) {
            return null;
        }

        return $this->copyOf($sourcePath);
    }

    /**
     * Lists in a file of the directory each file this process loads instrumented, the ones so far
     * and each one after, and gives the path of that list. The child of an isolated test starts
     * at any moment of the run, and reads the list as it stands then (see copyOnlyFilesListedIn()).
     */
    public function listLoadedFilesIn(string $directory): string
    {
        Filesystem::privateDirectory($directory);

        // Kept open: the list grows by a write of its own for each file loaded, a few microseconds.
        $list = new SplFileObject($directory . '/loaded-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.list', 'x');
        $this->loadedList = $list;

        foreach ($this->loadedFiles as [$path]) {
            $this->addToLoadedList($path);
        }

        return $list->getPathname();
    }

    /**
     * Gives copies, in copyFor(), only of the files that the list of the parent process names: the
     * child of an isolated test requires by their paths, before its test begins, files that the
     * parent may have loaded with or without probes (the test itself, what a bootstrap requires,
     * with `#[PreserveGlobalState(true)]` what the parent had included), and measures the ones the
     * parent measures. Every process that runs tests lists them, from its bootstrap on.
     */
    public function copyOnlyFilesListedIn(string $list): void
    {
        $this->copiesOnlyFor = array_flip(explode("\0", Filesystem::read($list)));
    }

    /**
     * The files of the scope among the ones PHP has included that this autoloader did not load:
     * they came without probes, before the instrumentation was there (a helper of Composer's
     * `files`, a class that the test runner loaded while it started). A file that php-parser did
     * not parse came without probes too, and the run already says that it is not measured.
     *
     * @param list<string> $includedFiles get_included_files()
     *
     * @return list<string> real paths
     */
    public function uninstrumented(array $includedFiles): array
    {
        // The paths as keys, for isset().
        $accountedFor = array_flip([...array_column($this->loadedFiles, 0), ...$this->unparsed]);
        $uninstrumented = [];

        foreach ($includedFiles as $file) {
            $sourcePath = $this->sourcePath($file);

            if ($sourcePath !== null && ! isset($accountedFor[$sourcePath])) {
                $uninstrumented[] = $sourcePath;
            }
        }

        return $uninstrumented;
    }

    /**
     * The instrumenter of the classes, for the views to share: each one reads and hashes the
     * sources of sonda as it is made, in every test process.
     */
    public function instrumenter(): Instrumenter
    {
        return $this->instrumenter;
    }

    public function run(): Run
    {
        return new Run($this->cacheDirectory, $this->loadedFiles, Hits::collected(), Hits::tests(), Hits::problems(), Hits::runAborted(), Hits::ranOutsideTests());
    }

    /**
     * The path of the instrumented copy of a file of the scope, which the run then counts as loaded,
     * and the window of the running test too.
     * The copy is the one of the code the file has now: its modification time would let an edit in
     * the same second, or a copy that keeps the time (cp -p, rsync -a), find the copy of the code
     * before it. xxh128 is the fastest of PHP's hashes: tens of microseconds a file, mostly the read.
     * The file is read once, for the key and for the copy: read twice, an edit saved between the
     * two reads would keep the copy of the new code under the key of the old one.
     */
    private function instrumented(string $path): string
    {
        $fileId = substr(sha1($path), 0, 12);
        $code = Filesystem::read($path);
        $key = sha1($path . hash('xxh128', $code) . $this->instrumenter->fingerprint());

        if (! $this->cache->has($key)) {
            $this->cache->store($key, $this->instrumenter->instrumentCode($code, $path, $fileId));
        }

        $this->loadedFiles[$fileId] = [$path, $key];
        $this->addToLoadedList($path);
        Hits::load($fileId);

        return $this->cache->codePath($key);
    }

    /**
     * The instrumented copy of a file of the scope, or null when it does not parse: PHP, given the
     * file itself, then raises its own ParseError, which the parser's error would stand in for. A
     * php-parser older than the PHP that runs the tests does not parse some code that PHP does
     * (the pipe operator of PHP 8.5 needs php-parser 5.5): the file then runs without probes, and
     * the run says that it is not measured, which its 0% alone would not.
     */
    private function copyOf(string $path): ?string
    {
        try {
            return $this->instrumented($path);
        } catch (Error $error) {
            $this->unparsed[] = $path;
            Hits::$problems["Sonda could not instrument {$path}, so it is not measured: {$error->getMessage()}"] = true;

            return null;
        }
    }

    /** Lists a file loaded instrumented, where this process keeps the list (see listLoadedFilesIn()); NUL ends each path, which no path has. */
    private function addToLoadedList(string $path): void
    {
        $this->loadedList?->fwrite($path . "\0");
    }

    /** Whether copyFor() gives a copy of a file of the scope: of any, or of the ones the parent of an isolated test listed. */
    private function givesCopyOf(string $sourcePath): bool
    {
        return $this->copiesOnlyFor === null || isset($this->copiesOnlyFor[$sourcePath]);
    }

    /** The real path of a PHP file of the scope that is not a Blade template; null for any other path. */
    private function sourcePath(string $path): ?string
    {
        $realPath = realpath($path);

        if ($realPath === false || ! str_ends_with($realPath, '.php') || str_ends_with($realPath, '.blade.php') || ! $this->scope->includes($realPath)) {
            return null;
        }

        return $realPath;
    }
}
