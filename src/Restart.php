<?php

declare(strict_types=1);

namespace Sonda;

use Closure;
use ReflectionExtension;

use function strtr, substr, trim;

/**
 * Starts the process again with a prepend file: the only way to run code before the test runner
 * requires Composer's autoloader, which is when a helper of Composer's `files` and the classes
 * that the runner loads while it starts are still not loaded.
 */
final readonly class Restart
{
    /** The signals that end a command, which the process passes on to the command it runs as a child. */
    private const array SIGNALS = [SIGHUP, SIGINT, SIGTERM];

    /**
     * @param (Closure(string, list<string>): mixed)|null $replace   pcntl_exec(), where PHP has it: the same process, with its pipes
     * @param Closure(non-empty-list<string>): int        $spawn     runs the command on this process's streams and gives its status
     * @param Closure(int): mixed                         $terminate exit()
     */
    public function __construct(private ?Closure $replace, private Closure $spawn, private Closure $terminate)
    {
    }

    /**
     * @param bool $canReplace      whether PHP has pcntl_exec()
     * @param bool $passesSignalsOn whether PHP has the pcntl functions that pass a signal on to a child
     */
    public static function native(bool $canReplace, bool $passesSignalsOn): self
    {
        return new self($canReplace ? pcntl_exec(...) : null, $passesSignalsOn ? self::spawnPassingSignalsOn(...) : self::spawn(...), exit(...));
    }

    /**
     * The command that starts this process again with the prepend file, or null when it cannot be
     * started again: its code came from the standard input, or it already runs with that file.
     *
     * @param non-empty-list<string> $interpreter the PHP binary, with the options that make it the PHP of this process
     * @param list<string>           $arguments   $_SERVER['argv']
     * @param string                 $prepended   the auto_prepend_file this process runs with
     *
     * @return non-empty-list<string>|null
     */
    public static function command(array $interpreter, string $prepend, array $arguments, string $prepended): ?array
    {
        $script = $arguments[0] ?? null;

        if ($script === null || ! is_file($script) || $prepended === $prepend) {
            return null;
        }

        $command = $interpreter;
        $command[] = '-d';
        $command[] = 'auto_prepend_file=' . $prepend;
        array_push($command, ...$arguments);

        return $command;
    }

    /**
     * The options of the interpreter that started this process, which $_SERVER['argv'] lacks: the
     * settings given with -d (or by a file given with -c, or left at their defaults with -n) are
     * lost to a process started again without them.
     *
     * @return list<string>
     */
    public static function interpreterOptions(): array
    {
        return self::optionsFor(php_ini_loaded_file(), php_ini_scanned_files(), self::configuration());
    }

    /**
     * The options that give a PHP the configuration of this process: the ini file it loaded (-c),
     * or none (-n), and then each setting of the configuration that those files do not give (-d),
     * the ones of -d and the ones the CLI fixes itself. A file that cannot be read gives nothing,
     * so its settings come as options too.
     *
     * @param string|false          $loadedFile    php_ini_loaded_file()
     * @param string|false          $scannedFiles  php_ini_scanned_files()
     * @param array<string, string> $configuration the configuration value of each setting
     *
     * @return list<string>
     */
    public static function optionsFor(string|false $loadedFile, string|false $scannedFiles, array $configuration): array
    {
        $options = [];

        if ($loadedFile === false && $scannedFiles === false) {
            $options[] = '-n';
        }

        if ($loadedFile !== false) {
            $options[] = '-c';
            $options[] = $loadedFile;
        }

        $files = explode(',', (string) $scannedFiles);
        array_unshift($files, (string) $loadedFile);
        $fromFiles = self::settingsIn($files);

        foreach ($configuration as $name => $value) {
            if (($fromFiles[$name] ?? null) === $value) {
                continue;
            }

            // Unquoted, the ini parser reads a `;` as a comment and a `(` as an expression: in double
            // quotes it reads the value as it is, but for a backslash or a double quote, escaped here.
            $options[] = '-d';
            $options[] = $name . '="' . strtr($value, ['\\' => '\\\\', '"' => '\\"']) . '"';
        }

        return $options;
    }

    /**
     * The files that the child of an isolated test with `#[PreserveGlobalState(true)]` must not
     * require again among the ones the parent had included: PHPUnit leaves out the script of the
     * process and, second, PHPUnit's binary, but a process started again has the prepend file
     * second. Required again, the binary runs the suite once more in the child, whose isolated test
     * starts a child of its own, without end; a Composer proxy lists the binary, a runner of its own
     * may not.
     *
     * @param array<mixed> $excludeList   $GLOBALS['__PHPUNIT_ISOLATION_EXCLUDE_LIST'], the exact paths PHPUnit leaves out
     * @param list<string> $includedFiles get_included_files()
     *
     * @return array<mixed>
     */
    public static function isolationExcludeList(array $excludeList, array $includedFiles, string $prepend): array
    {
        foreach ($includedFiles as $file) {
            // As PHPUnit recognizes its binary, with the separators of Windows too.
            if ($file === $prepend || str_ends_with(strtr($file, '\\', '/'), '/phpunit/phpunit/phpunit')) {
                $excludeList[] = $file;
            }
        }

        return $excludeList;
    }

    /**
     * A PHP that always runs with the prepend file, written in the directory: the path for the
     * PHP_BINARY environment variable, where Symfony's PhpExecutableFinder (ParaTest, and so Pest
     * and Laravel in parallel) looks for the PHP of the workers. A worker cannot be started
     * again: by the time it loads the bootstrap it has read its first command.
     *
     * Named after what it runs: two runs of one project at the same time, with another PHP or another
     * copy of sonda, would otherwise start their workers with each other's.
     */
    public static function launcher(string $directory, string $phpBinary, string $prepend): string
    {
        $launcher = $directory . '/php-with-prepend-' . substr(sha1($phpBinary . "\0" . $prepend), 0, 12);
        $script = "#!/bin/sh\nexec " . escapeshellarg($phpBinary) . ' -d ' . escapeshellarg('auto_prepend_file=' . $prepend) . " \"\$@\"\n";

        // Parallel processes may write it at the same time.
        Filesystem::writeAtomically($launcher, $script, 0o700);

        return $launcher;
    }

    /**
     * Runs the command in place of this process, which ends with the status of the command.
     *
     * @param non-empty-list<string> $command
     */
    public function run(array $command): void
    {
        if ($this->replace instanceof Closure) {
            // Returns only when the command could not replace the process: then it runs as a child.
            ($this->replace)($command[0], array_slice($command, 1));
        }

        ($this->terminate)(($this->spawn)($command));
    }

    /**
     * Runs the command on the streams of this process and waits for it.
     *
     * @param non-empty-list<string> $command
     */
    public static function spawn(array $command): int
    {
        $process = self::open($command);

        if ($process === false) {
            return 1;
        }

        return proc_close($process);
    }

    /**
     * Runs the command as spawn() does, with each signal that ends a command passed on to it: the
     * command line ends the test runner with SIGTERM, say, which would otherwise end this process
     * and leave the command running on its own. A signal this process ignores, as under nohup,
     * stays ignored, by the command too.
     *
     * @param non-empty-list<string> $command
     */
    public static function spawnPassingSignalsOn(array $command): int
    {
        $received = null;
        $handlers = [];
        $asynchronous = pcntl_async_signals(true);

        // The handler only takes note of the signal; with the wait not restarted, the signal ends it.
        foreach (self::SIGNALS as $signal) {
            $handler = pcntl_signal_get_handler($signal);

            if ($handler === SIG_IGN) {
                continue;
            }

            $handlers[$signal] = $handler;
            pcntl_signal($signal, static function (int $signal) use (&$received): void {
                $received = $signal;
            }, false);
        }

        try {
            $process = self::open($command);

            if ($process === false) {
                return 1;
            }

            return self::waitPassingSignalsOn($process, $received);
        } finally {
            foreach ($handlers as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }

            pcntl_async_signals($asynchronous);
        }
    }

    /**
     * Starts the command on the descriptors of this process themselves, opened anew: the test
     * runner may have put a filter on STDOUT, and PHP refuses to hand a filtered stream to another
     * process.
     *
     * @param non-empty-list<string> $command
     *
     * @return resource|false
     */
    private static function open(array $command): mixed
    {
        $streams = [];
        $streams[] = ['file', 'php://fd/0', 'r'];
        $streams[] = ['file', 'php://fd/1', 'w'];
        $streams[] = ['file', 'php://fd/2', 'w'];

        return proc_open($command, $streams, $pipes);
    }

    /**
     * Waits for the process, passing on to it each signal that ends the wait early; then its exit
     * code, or for a process a signal ended, 128 plus the signal, as the shells give it.
     *
     * @param resource $process
     */
    private static function waitPassingSignalsOn(mixed $process, ?int &$received): int
    {
        $pid = proc_get_status($process)['pid'];

        while (pcntl_waitpid($pid, $status) === -1) {
            /** @var int $received the wait ends early only on a signal, of which the handler took note */
            proc_terminate($process, $received);
        }

        // Reaped here, the process leaves its resource nothing to wait for: it goes with the variable.
        /** @var int $status what the wait that reaped the process set */
        if (pcntl_wifsignaled($status)) {
            return 128 + pcntl_wtermsig($status);
        }

        /** @phpstan-ignore return.type (false only on a system without WEXITSTATUS, which POSIX requires) */
        return pcntl_wexitstatus($status);
    }

    /**
     * The configuration value of each setting this process has: what php.ini, the scanned files,
     * -d and the CLI set, before any ini_set() of the test runner.
     *
     * @return array<string, string>
     */
    private static function configuration(): array
    {
        $configuration = [];

        foreach (get_loaded_extensions() as $extension) {
            foreach (array_keys(new ReflectionExtension($extension)->getINIEntries()) as $name) {
                $value = get_cfg_var($name);

                if (is_string($value)) {
                    $configuration[$name] = $value;
                }
            }
        }

        return $configuration;
    }

    /**
     * What the ini files set, the later ones over the earlier, as PHP reads them.
     *
     * @param list<string> $files with blanks around the paths, and empty ones
     *
     * @return array<array-key, mixed>
     */
    private static function settingsIn(array $files): array
    {
        $settings = [];

        foreach ($files as $file) {
            $path = trim($file);

            if ($path === '') {
                continue;
            }

            // PHP warned of a file it could not read when it started.
            set_error_handler(static fn (): bool => true);

            try {
                $read = parse_ini_file($path);
            } finally {
                restore_error_handler();
            }

            if ($read === false) {
                continue;
            }

            $settings = array_replace($settings, $read);
        }

        return $settings;
    }
}
