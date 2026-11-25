<?php

declare(strict_types=1);

namespace Sonda;

use Closure;
use ReflectionExtension;
use Sonda\Cli\{Interrupted, ProcessRunner, Signals, SystemProcessRunner};

use function strtr, substr, trim;

/**
 * Starts the process again with a prepend file: the only way to run code before the test runner
 * requires Composer's autoloader, which is when a helper of Composer's `files` and the classes
 * that the runner loads while it starts are still not loaded.
 */
final readonly class Restart
{
    /**
     * @param (Closure(string, list<string>): mixed)|null $replace   pcntl_exec(), where PHP has it: the same process, with its pipes
     * @param ProcessRunner                               $runner    runs the command as a child, on this process's streams, and gives its exit code
     * @param Closure(int): mixed                         $terminate exit()
     */
    public function __construct(private ?Closure $replace, private ProcessRunner $runner, private Closure $terminate)
    {
    }

    /**
     * The command run as the command line runs Sonda's: with the signals that end a command passed
     * on to it, but SIGINT, which the terminal sent its whole group (see Signals::waitFor()). The
     * signals are set up before the command replaces this process too, which then keeps them as
     * they are: SIGCHLD at its default, and ignored for real those this process ignores since it
     * started, as under nohup, where PHP catches them with a handler of its own, which exec() would
     * reset to their default action.
     *
     * The child runs on the descriptors of this process themselves, opened anew: the test runner
     * may have put a filter on STDOUT, and PHP refuses to hand a filtered stream to another process.
     *
     * @param bool $canReplace   whether PHP has pcntl_exec()
     * @param bool $holdsSignals whether PHP has the pcntl and posix functions of Signals::native() (see Signals::available())
     */
    public static function native(bool $canReplace, bool $holdsSignals): self
    {
        $signals = Signals::native($holdsSignals);
        $runner = new SystemProcessRunner(['file', 'php://fd/0', 'r'], ['file', 'php://fd/1', 'w'], ['file', 'php://fd/2', 'w'], $signals);

        return new self($canReplace ? pcntl_exec(...) : null, $runner, exit(...));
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
     * Runs the command in place of this process, which ends with the status of the command, or as
     * interrupted by a signal that came while the command ran as its child.
     *
     * @param non-empty-list<string> $command
     */
    public function run(array $command): void
    {
        if ($this->replace instanceof Closure) {
            // Returns only when the command could not replace the process: then it runs as a child.
            ($this->replace)($command[0], array_slice($command, 1));
        }

        ($this->terminate)($this->exitCodeOf($command));
    }

    /** @param non-empty-list<string> $command */
    private function exitCodeOf(array $command): int
    {
        try {
            return $this->runner->run($command, [], '.');
        } catch (Interrupted $interrupted) {
            return $interrupted->exitCode();
        }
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
