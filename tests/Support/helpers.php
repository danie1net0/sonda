<?php

declare(strict_types=1);

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData;
use SebastianBergmann\CodeCoverage\Serialization\Unserializer;
use SebastianBergmann\CodeCoverage\StaticAnalysis\{Registry, SourceAnalyser};
use Sonda\Cli\{ProcessRunner, Signals};
use Sonda\Git\Git;
use Sonda\Report\Compat\CoverageApis;
use Sonda\{Filesystem, Hits, Instrumenter, Probe, TestRecords};
use PHPUnit\Event\Code\{Test, TestDox, TestMethod};
use PHPUnit\Event\TestData\TestDataCollection;
use PHPUnit\Metadata\MetadataCollection;
use SebastianBergmann\GlobalState\ExcludeList;

foreach (glob(__DIR__ . '/../Fixtures/Sizes/*.php') ?: [] as $sizedTest) {
    require_once $sizedTest;
}

require_once __DIR__ . '/../Fixtures/RevivalWitness.php';
require_once __DIR__ . '/compat.php';

/** Gives the runtime storage the state of a process that has run no test. */
function resetHits(): void
{
    Hits::$current = [];
    Hits::$failed = [];
    Hits::$problems = [];
    new ReflectionProperty(Hits::class, 'instance')->setValue(null, null);
}

/**
 * What a snapshot of the global state leaves out to take the static properties of one class alone,
 * as PHPUnit does with backupStaticProperties: every class declared but that one.
 */
function everyClassBut(string $className): ExcludeList
{
    $excludeList = new ExcludeList();

    foreach (get_declared_classes() as $declaredClass) {
        if ($declaredClass === $className) {
            continue;
        }

        $excludeList->addClass($declaredClass);
    }

    return $excludeList;
}

/** The object of the runtime storage that keeps what lasts from the first test of the process to its last. */
function hitsOfTheRun(): Hits
{
    return new ReflectionMethod(Hits::class, 'instance')->invoke(null);
}

/**
 * Starts and ends a test with PHP's own `file://` wrapper.
 *
 * Under `pest --mutate`, the plugin hands the mutated code of one file through a wrapper of its own,
 * which puts itself back after each file it opens. Sonda gives way to any other wrapper
 * (IncludeWrapper::includeWithCodeOf()): with the plugin's in place, the tests would see that
 * fallback and fail for every mutant. The mutated file is loaded first, through the plugin's
 * wrapper, which then gives way to PHP's, as in a run without mutants.
 */
function useNativeFileWrapper(): void
{
    $handle = fopen(__FILE__, 'r');
    $native = stream_get_meta_data($handle)['wrapper_type'] === 'plainfile';
    fclose($handle);

    if ($native) {
        return;
    }

    $mutated = getenv('PEST_MUTATION_TESTING');

    if ($mutated !== false) {
        require_once $mutated;
    }

    stream_wrapper_restore('file');
}

/**
 * A `file://` stream wrapper of the tests in place of PHP's own, which passes every operation it
 * does not change on to PHP's: a stream it opens reads and closes through PHP's handle. It writes
 * nothing unless a wrapper says how.
 */
abstract class PassThroughFileWrapper
{
    /** @var resource|null */
    public mixed $context = null;

    /** @var resource */
    protected mixed $handle;

    /** Puts PHP's own wrapper back. */
    public static function remove(): void
    {
        stream_wrapper_unregister('file');
        stream_wrapper_restore('file');
    }

    /** @param int<1, max> $count */
    public function stream_read(int $count): string|false
    {
        return fread($this->handle, $count);
    }

    public function stream_eof(): bool
    {
        return feof($this->handle);
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    public function stream_set_option(): bool
    {
        return false;
    }

    public function stream_close(): void
    {
        fclose($this->handle);
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path): array|false
    {
        return static::natively(static fn (): array|false => file_exists($path) ? stat($path) : false);
    }

    /** Puts the wrapper in place of PHP's own. */
    protected static function register(): void
    {
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', static::class);
    }

    /** Puts the wrapper back after an operation that PHP's own wrapper made. */
    protected static function reinstall(): void
    {
        static::register();
    }

    /**
     * What an operation gives with PHP's own wrapper, this one put back after it.
     *
     * @template TResult
     *
     * @param Closure(): TResult $operation
     *
     * @return TResult
     */
    protected static function natively(Closure $operation): mixed
    {
        self::remove();

        try {
            return $operation();
        } finally {
            static::reinstall();
        }
    }
}

/**
 * A `file://` stream wrapper of somebody else (dg/bypass-finals registers one): it opens files with
 * PHP's own wrapper, or refuses to open any.
 */
final class ForeignFileWrapper extends PassThroughFileWrapper
{
    public static bool $refuses = false;

    public static function install(bool $refuses = false): void
    {
        self::$refuses = $refuses;
        self::register();
    }

    public function stream_open(string $path, string $mode): bool
    {
        if (self::$refuses) {
            return false;
        }

        $handle = self::natively(static fn (): mixed => fopen($path, $mode));

        if ($handle === false) {
            return false;
        }

        $this->handle = $handle;

        return true;
    }
}

/**
 * The environment of the suite, for a process it starts, without the TEST_TOKEN of the parallel
 * worker that runs the test: the bootstrap of sonda in that process would take itself for a
 * worker, which has read its first command, and would not start again.
 *
 * @return array<string, string>
 */
function inheritedEnvironment(): array
{
    $environment = getenv();
    unset($environment['TEST_TOKEN']);

    return $environment;
}

/**
 * Runs a command and gives its exit code and everything it printed, its error output merged into
 * its output: reading one pipe to the end before the other would hang once the command filled the
 * second one.
 *
 * @param list<string>               $command
 * @param array<string, string>|null $environment the whole environment of the command, or null for the one of the suite
 *
 * @return array{0: int, 1: string}
 */
function commandStatusAndOutput(array $command, ?string $directory = null, ?array $environment = null): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $directory, $environment);

    if (! is_resource($process)) {
        throw new RuntimeException('Could not start ' . implode(' ', $command) . '.');
    }

    $output = (string) stream_get_contents($pipes[1]);

    $result = [];
    $result[] = proc_close($process);
    $result[] = $output;

    return $result;
}

/**
 * A stream in memory, for what a command writes.
 *
 * @return resource
 */
function memoryStream(): mixed
{
    $stream = fopen('php://memory', 'w+');

    if ($stream === false) {
        throw new RuntimeException('Could not open a memory stream.');
    }

    return $stream;
}

/**
 * All that was written to a stream, from its start.
 *
 * @param resource $stream
 */
function streamContents($stream): string
{
    rewind($stream);

    return (string) stream_get_contents($stream);
}

/** Stands in for a process runner: records the last command it was given and ends it with a status. */
class RecordingRunner implements ProcessRunner
{
    /** @var list<string> */
    public array $command = [];

    /** @var array<string, string> */
    public array $environment = [];

    /**
     * The lists of paths that the environment names by their files, as the files held them while
     * the runner ran: they go away with the runs.
     *
     * @var array<string, string>
     */
    public array $lists = [];

    public string $directory = '';

    public function __construct(private readonly int $status = 0)
    {
    }

    public function run(array $command, array $environment, string $directory): int
    {
        $this->command = $command;
        $this->environment = $environment;
        $this->directory = $directory;

        foreach ($environment as $name => $value) {
            if (str_starts_with($value, '@')) {
                $this->lists[$name] = (string) file_get_contents(substr($value, 1));
            }
        }

        return $this->status;
    }
}

/**
 * What the work gives, in this process only. The work forks copies of this process that end at
 * once (Sonda\Cli\IgnoredSignals), but a mutant of that code may leave one alive, which would
 * come back here and run the rest of the suite beside this process: it ends here instead.
 *
 * @template TResult
 *
 * @param Closure(): TResult $work
 *
 * @return TResult
 */
function inThisProcessOnly(Closure $work): mixed
{
    $process = getmypid();
    $result = $work();

    if (getmypid() !== $process) {
        posix_kill((int) getmypid(), 9);
    }

    return $result;
}

/**
 * Skips the test where PHP lacks one of the functions that bin/sonda looks for before it holds the
 * signals (Sonda\Cli\Signals::native()): pcntl for the handlers, the waits and the copies that
 * tell what a process ignores (Sonda\Cli\IgnoredSignals), posix for those copies to signal
 * themselves. A PHP may have pcntl without posix (Alpine).
 */
function skipWithoutSignals(): void
{
    if (Signals::available()) {
        return;
    }

    test()->markTestSkipped('pcntl or posix is not installed.');
}

/**
 * What a PHP says after the code given ran with the autoloader, started with the signals given
 * ignored, as nohup starts it, and the other signals that end a command (SIGHUP, SIGINT, SIGTERM)
 * with their default action, whatever this process does with them: a test that changes the
 * signals of this process could not tell what an ignore inherited is, and giving it back would
 * lose it.
 *
 * @param list<int> $ignored
 */
function phpWithSignalsIgnored(array $ignored, string $code): string
{
    // A shell that traps a signal with nothing to run ignores it, for the PHP it runs too.
    $traps = '';

    foreach ($ignored as $signal) {
        $traps .= "trap '' {$signal}; ";
    }

    // Set to its default by PHP code, a signal is: one the shell had inherited ignored would stay so.
    $defaults = '';

    foreach (array_diff([1, 2, 15], $ignored) as $signal) {
        $defaults .= "pcntl_signal({$signal}, SIG_DFL); ";
    }

    $php = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($defaults . 'require $argv[1]; ' . $code) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/vendor/autoload.php');

    return (string) shell_exec($traps . 'exec ' . $php);
}

/**
 * Stands in for the signals of the system, for Sonda\Cli\Signals: the test sends a signal with
 * send(), and says what each wait for a process gives. The numbers are those of the signals,
 * which pcntl may not be there to name.
 */
final class FakeSignalSystem
{
    /** @var list<string> the calls Signals made, in order */
    public array $calls = [];

    /** @var list<array{0: int, 1: int}> what each wait gives: its result (-1 when a signal ended it early), and the status it sets */
    public array $waits = [];

    /** @var array<int, list<int>> signals to send as the wait of that index begins */
    public array $sendDuringWait = [];

    /** @var list<int> signals that come as soon as Signals sets their handler */
    public array $sendOnSet = [];

    /** @param array<int, callable|int> $handlers */
    public function __construct(public array $handlers = [])
    {
    }

    public function signals(): Signals
    {
        return new Signals(
            [1, 2, 15],
            fn (int $signal): callable|int => $this->handlers[$signal] ?? 0,
            function (int $signal, callable|int $handler, bool $restartsCalls): bool {
                $this->calls[] = 'set ' . $signal . ' ' . (is_int($handler) ? (string) $handler : 'handler') . ($restartsCalls ? ' restarting' : '');
                $this->handlers[$signal] = $handler;
                $this->sendPendingOnSet($signal);

                return true;
            },
            function (): bool {
                $this->calls[] = 'dispatch';

                return true;
            },
            function (int $pid): array {
                $index = count(array_filter($this->calls, static fn (string $call): bool => str_starts_with($call, 'wait ')));
                $this->calls[] = 'wait ' . $pid;

                foreach ($this->sendDuringWait[$index] ?? [] as $signal) {
                    $this->send($signal);
                }

                return $this->waits[$index];
            },
        );
    }

    /** A signal coming: what handles it now gets it, as pcntl would give it. */
    public function send(int $signal): void
    {
        $this->calls[] = 'signal ' . $signal;
        $handler = $this->handlers[$signal] ?? 0;

        if (is_callable($handler)) {
            $handler($signal, ['signo' => $signal]);
        }
    }

    private function sendPendingOnSet(int $signal): void
    {
        if (! in_array($signal, $this->sendOnSet, true) || ! is_callable($this->handlers[$signal])) {
            return;
        }

        $this->sendOnSet = array_values(array_diff($this->sendOnSet, [$signal]));
        $this->send($signal);
    }
}

final class TemporaryDirectory
{
    /** @var list<string> */
    public static array $created = [];

    public static function create(): string
    {
        $directory = self::unlisted();

        self::$created[] = $directory;

        return $directory;
    }

    /** A new temporary directory, which the end of the test leaves for its caller to remove. */
    public static function unlisted(): string
    {
        return self::madeIn(sys_get_temp_dir());
    }

    /**
     * A new temporary directory none of whose folders is hidden, removed at the end of the test: one
     * in the temporary directory, or in the nearest folder above it that is not hidden (/tmp for a
     * TMPDIR of /tmp/.cache). The file iterator of PHPUnit leaves out a file that a symbolic link
     * leads to when a folder of its real path is hidden, and only one made here lists as PHPUnit
     * lists it wherever the temporary directory is.
     */
    public static function visible(): string
    {
        $directory = self::madeIn((string) preg_replace('=/\.[^/]*(/.*)?$=', '', (string) realpath(sys_get_temp_dir())));

        self::$created[] = $directory;

        return $directory;
    }

    public static function remove(string $directory): void
    {
        Filesystem::removeDirectory($directory);
    }

    private static function madeIn(string $parent): string
    {
        $directory = $parent . '/sonda-test-' . bin2hex(random_bytes(8));
        mkdir($directory, 0o700, true);

        return (string) realpath($directory);
    }
}

/**
 * Runs each test in a directory of its own, made for it and removed after it, as its working
 * directory: a relative path the code under test writes to (a mutant that drops the directory of a
 * cache, a run or a lock file from its path) lands there, and not in the repository the suite runs
 * from. A test that needs a file of the repository names it from __DIR__. The working directory goes
 * back to what it was after each test.
 */
final class IsolatedWorkingDirectory
{
    private static string $previous = '';

    private static string $directory = '';

    public static function begin(): void
    {
        self::$previous = (string) getcwd();
        self::$directory = TemporaryDirectory::unlisted();
        chdir(self::$directory);
    }

    public static function end(): void
    {
        chdir(self::$previous);

        // Left empty, as almost every test leaves it, the directory goes without Filesystem: its lines
        // would count as covered by every test of the suite, and the filter of the tests that run each
        // of their mutants would outgrow the length of one argument of a command.
        if (scandir(self::$directory) === ['.', '..']) {
            rmdir(self::$directory);

            return;
        }

        TemporaryDirectory::remove(self::$directory);
    }
}

/**
 * Fails a test that leaves an error handler of its own behind, as PHPUnit 12 and 13 do and 11 does
 * not: under PHPUnit 11, code that forgot its restore_error_handler() would pass, and so would the
 * mutant that removes it.
 */
final class ErrorHandlers
{
    private static mixed $before = null;

    public static function begin(): void
    {
        self::$before = self::current();
    }

    public static function end(): void
    {
        expect(self::current())->toBe(self::$before, 'The test left an error handler of its own behind.');
    }

    private static function current(): mixed
    {
        $handler = set_error_handler(null);
        restore_error_handler();

        return $handler;
    }
}

/**
 * Keeps the git of the tests away from the configuration of the machine that runs them: a global
 * commit.gpgsign or core.hooksPath (a signing key, a commit-msg hook) would fail every commit the
 * suite makes, and the ignore and attributes files git reads by default
 * ($XDG_CONFIG_HOME/git/ignore and git/attributes, which no GIT_CONFIG_GLOBAL turns off) would hide
 * a new file of a test or take the diff of its lines. gitRepository() gives each repository the
 * author its commits need. It also keeps them away from the repository the suite runs from: git
 * exports GIT_DIR, GIT_WORK_TREE and GIT_INDEX_FILE to the hooks of a linked worktree and to each
 * command of git rebase -x, and with them every git of the suite would commit, branch and configure
 * there. And it keeps them away from a repository around the temporary directory (a TMPDIR inside a
 * work tree): git stops looking for one at that directory, where every repository of the suite is
 * made. And it lets git work on the repository of the suite when another user owns its checkout
 * (root on a mounted tree, or a user on one of root): git refuses it as of dubious ownership, and
 * the safe.directory of the user's global configuration, which the suite turns off, cannot let it
 * in. Every GIT_ variable goes away but the ones of environment(). The environment reaches the
 * git processes the tests start, and goes back to what it was after each test.
 */
final class IsolatedGit
{
    /** @var array<string, false|string> */
    private static array $previous = [];

    public static function begin(): void
    {
        $environment = self::environment();

        foreach ([...self::gitVariables(), ...array_keys($environment)] as $name) {
            self::$previous[$name] = getenv($name);
            putenv($name);
        }

        foreach ($environment as $name => $value) {
            putenv($name . '=' . $value);
        }
    }

    public static function end(): void
    {
        foreach (self::$previous as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }

        self::$previous = [];
    }

    /**
     * The variables every git of the suite runs with.
     *
     * @return array<string, string>
     */
    private static function environment(): array
    {
        $environment = [];
        $environment['GIT_CONFIG_GLOBAL'] = '/dev/null';
        $environment['GIT_CONFIG_NOSYSTEM'] = '1';
        $environment['GIT_CONFIG_COUNT'] = '3';
        $environment['GIT_CONFIG_KEY_0'] = 'core.excludesFile';
        $environment['GIT_CONFIG_VALUE_0'] = '/dev/null';
        $environment['GIT_CONFIG_KEY_1'] = 'core.attributesFile';
        $environment['GIT_CONFIG_VALUE_1'] = '/dev/null';
        $environment['GIT_CONFIG_KEY_2'] = 'safe.directory';
        $environment['GIT_CONFIG_VALUE_2'] = (string) realpath(dirname(__DIR__, 2));
        $environment['GIT_CEILING_DIRECTORIES'] = (string) realpath(sys_get_temp_dir());

        return $environment;
    }

    /**
     * The names of the GIT_ variables of the environment.
     *
     * @return list<string>
     */
    private static function gitVariables(): array
    {
        return array_values(array_filter(array_map(strval(...), array_keys(getenv())), static fn (string $name): bool => str_starts_with($name, 'GIT_')));
    }
}

/** Makes a directory a git repository on master, with an author for its commits. */
function gitRepository(string $directory): void
{
    Git::run($directory, ['init', '-q', '-b', 'master']);
    Git::run($directory, ['config', 'user.email', 'tests@example.com']);
    Git::run($directory, ['config', 'user.name', 'Tests']);
}

/** Commits everything in the working tree of a repository, new files included. */
function commitAll(string $directory, string $message = 'base'): void
{
    Git::run($directory, ['add', '-A']);
    Git::run($directory, ['commit', '-q', '-m', $message]);
}

/**
 * Instruments a piece of code as the file `f`, checking that every line stays where it was.
 *
 * @return array{0: string, 1: array<int, Probe>}
 */
function instrumentCode(string $code, bool $strict = false, bool $fast = false, string $path = '/project/src/File.php', string $mainScope = '{main}'): array
{
    $result = new Instrumenter($strict, $fast)->instrumentCode($code, $path, 'f', $mainScope);
    $lineBreaks = static fn (string $text): int => (int) preg_match_all('/\r\n|\r|\n/', $text);

    expect($lineBreaks($result->code))->toBe($lineBreaks($code), "The instrumented code has lines the original has not:\n{$result->code}");

    $instrumented = [];
    $instrumented[] = $result->code;
    $instrumented[] = $result->probes;

    return $instrumented;
}

/**
 * The lines the branch probes start on, each once, in order.
 *
 * @param array<int, Probe> $probes
 *
 * @return list<int>
 */
function branchLinesOf(array $probes): array
{
    $lines = [];

    foreach ($probes as $probe) {
        if ($probe->isBranch) {
            $lines[$probe->lineStart] = $probe->lineStart;
        }
    }

    ksort($lines);

    return array_values($lines);
}

/**
 * Expands probe placeholders of an expected instrumented source:
 * {pN} statement probe, {oN} opening of a wrapped expression, {c} its closing,
 * {a} opening of an expression with a probe after it, {zN} its closing with that probe,
 * {sN:true} or {sN:false} the opening of a short-circuit pass-through (closed by a plain `)`),
 * {rN:$value,$other} the condition of a variable compared with the one of the subject, read after it,
 * and {wN:$other} that read, where the comparison leads to,
 * {lN} statement probe through the local reference, {LN} wrap opening through it,
 * {ZN} closing of a probe after an expression through it, {ref} the local reference binding.
 */
function expected(string $template): string
{
    $template = (string) preg_replace_callback(
        '/\{r(\d+):(\$\w+),(\$\w+)\}/',
        static fn (array $match): string => "{o{$match[1]}}isset({$match[2]}) || isset({$match[3]}) ? {$match[3]} : \\" . Hits::class . "::putOffRead('f', {$match[1]}){c}",
        $template,
    );
    $template = (string) preg_replace('/\{w(\d+):(\$\w+)\}/', '\\\\' . str_replace('\\', '\\\\', Hits::class) . "::isReadPutOff('f', $1) && $2", $template);

    return (string) preg_replace_callback(
        '/\{(p|o|l|L|z|Z)(\d+)\}|\{s(\d+):(true|false)\}|\{c\}|\{a\}|\{ref\}/',
        static fn (array $match): string => match ($match[0]) {
            '{c}' => '))',
            '{a}' => '(null ?? [',
            '{ref}' => '$__sonda = &\\' . Hits::class . '::$current[\'f\'];',
            default => match ($match[1]) {
                '' => '\\' . Hits::class . "::shortCircuit('f', " . $match[3] . ', ' . $match[4] . ', ',
                'p' => '\\' . Hits::class . '::$current[\'f\'][' . $match[2] . ']=1;',
                'o' => '(!(\\' . Hits::class . '::$current[\'f\'][' . $match[2] . ']=1) ? null : (',
                'z' => ', \\' . Hits::class . '::$current[\'f\'][' . $match[2] . ']=1][0])',
                'l' => '$__sonda[' . $match[2] . ']=1;',
                'Z' => ', $__sonda[' . $match[2] . ']=1][0])',
                default => '(!($__sonda[' . $match[2] . ']=1) ? null : (',
            },
        },
        $template,
    );
}

/** A test method as PHPUnit's events describe it. */
function testMethod(string $className, string $methodName = 'test_it', string $file = '/project/tests/ATest.php'): TestMethod
{
    return new TestMethod($className, $methodName, $file, 1, new TestDox($className, $methodName, $methodName), MetadataCollection::fromArray([]), TestDataCollection::fromArray([]));
}

/**
 * A PHPUnit test event about a test, without the telemetry the subscribers never read.
 *
 * @template TEvent of object
 *
 * @param class-string<TEvent> $eventClass
 *
 * @return TEvent
 */
function testEvent(string $eventClass, Test $test): object
{
    $event = new ReflectionClass($eventClass)->newInstanceWithoutConstructor();
    new ReflectionProperty($eventClass, 'test')->setValue($event, $test);

    return $event;
}

/**
 * Whether the installed php-code-coverage is 12 (PHPUnit 12, Pest 4) or later, which keeps its data
 * in objects, not 11 (PHPUnit 11, Pest 3).
 */
function onCoverage12(): bool
{
    return interface_exists(SourceAnalyser::class);
}

/** Whether the installed php-code-coverage is 14 (PHPUnit 13, Pest 5). */
function onCoverage14(): bool
{
    return class_exists(Registry::class);
}

/**
 * The branches of the processed data of a function, whatever php-code-coverage keeps it in, each
 * with the ids of the tests that took it: php-code-coverage 14 keeps their indexes in the data.
 *
 * @return list<array{op_start: int, op_end: int, line_start: int, line_end: int, hit: list<string>, out: array<int, int>, out_hit: array<int, int>}>
 */
function branchesOf(mixed $function, ?ProcessedCodeCoverageData $data = null): array
{
    $branches = [];

    foreach (CoverageApis::current()->branches($function) as $branch) {
        $branch['hit'] = testIdsOf($branch['hit'], $data);
        $branches[] = $branch;
    }

    return $branches;
}

/**
 * The line data of a report, each executed line with the ids of the tests that ran it.
 *
 * @return array<string, array<int, list<string>|null>>
 */
function lineTestsOf(ProcessedCodeCoverageData $data): array
{
    $lines = [];

    foreach ($data->lineCoverage() as $file => $fileLines) {
        foreach ($fileLines as $line => $tests) {
            $lines[$file][$line] = $tests === null ? null : testIdsOf($tests, $data);
        }
    }

    return $lines;
}

/**
 * The ids of the tests of a line or a branch: php-code-coverage 11 and 12 keep the ids, 14 a map
 * of test index to hits.
 *
 * @param array<mixed> $tests
 *
 * @return list<string>
 */
function testIdsOf(array $tests, ?ProcessedCodeCoverageData $data): array
{
    if (! $data instanceof ProcessedCodeCoverageData || ! method_exists($data, 'testIds')) {
        /** @var list<string> $tests */
        return $tests;
    }

    $ids = $data->testIds();

    return array_map(static fn (int|string $index): string => $ids[$index], array_keys($tests));
}

/**
 * The data and the tests of a `.cov` file, whatever php-code-coverage wrote it.
 *
 * @return array{0: ProcessedCodeCoverageData, 1: array<string, array{size: string, status: string, time: float}>}
 */
function coverageFile(string $path): array
{
    if (class_exists(Unserializer::class)) {
        $serialized = new Unserializer()->unserialize($path);
        $data = $serialized['codeCoverage'];

        // The serializer keeps the paths relative to the directory they share.
        foreach ($data->coveredFiles() as $file) {
            $data->renameFile($file, rtrim($serialized['basePath'], '/') . '/' . $file);
        }

        $result = [];
        $result[] = $data;
        $result[] = $serialized['testResults'];

        return $result;
    }

    $coverage = require $path;

    if (! $coverage instanceof CodeCoverage) {
        throw new RuntimeException("The file {$path} does not hold a report.");
    }

    $result = [];
    $result[] = $coverage->getData();
    $result[] = $coverage->getTests();

    return $result;
}

/**
 * Test records built from what each test hit, as the tests of a suite leave them.
 *
 * @param array<string, array{0: string, 1: 'small'|'medium'|'large'|'unknown', 2: bool, 3: float, 4: array<string, string>}> $tests test id => [test file, size, passed, seconds, file id => probe ids packed]
 */
function testRecords(array $tests): TestRecords
{
    $records = new TestRecords();

    foreach ($tests as $testId => [$testFile, $size, $passed, $seconds, $packedHits]) {
        $records->add($testId, $testFile, $size, $passed, $seconds, $packedHits, true);
    }

    return $records;
}

/**
 * What each test hit, read back from test records in the shape testRecords() takes.
 *
 * @return array<string, array{0: string, 1: 'small'|'medium'|'large'|'unknown', 2: bool, 3: float, 4: array<string, string>}>
 */
function recordsOf(TestRecords $records): array
{
    $tests = [];

    foreach ($records->records as $testId => [$testFile, $size, $passed, $seconds, $packedPairIds]) {
        $packedHits = [];

        foreach ($records->pairsOf($packedPairIds) as [$fileId, $packed]) {
            $packedHits[$fileId] = $packed;
        }

        $tests[$testId] = [$testFile, $size, $passed, $seconds, $packedHits];
    }

    return $tests;
}
