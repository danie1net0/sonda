<?php

declare(strict_types=1);

namespace Sonda;

use Closure;
use Exception;

use function in_array;

/**
 * The `file://` stream wrapper while sonda runs: a file of the scope that code includes or
 * requires by its path, outside the autoloader (a Laravel migration, a routes file, a test that
 * requires a file), opens its instrumented copy instead. Every other operation, and every other
 * file, goes to PHP's own wrapper untouched.
 *
 * PHP has one wrapper per protocol: each operation puts PHP's back for its duration. Restoring
 * PHP's over this one would drop this one without freeing it, and PHP would hold the memory until
 * the process ends; unregistering it first frees it, and nothing is kept.
 */
final class IncludeWrapper
{
    private const string PROTOCOL = 'file';

    /**
     * The flag PHP sets on stream_open for include and require, and for the functions that read the
     * text of a file of code (parse_ini_file(), php_strip_whitespace(), highlight_file()); it has
     * no constant in userland.
     */
    private const int OPEN_FOR_INCLUDE = 128;

    /** What runs the file it opens, by the names PHP gives them in a stack trace. */
    private const array INCLUDES = ['include', 'include_once', 'require', 'require_once'];

    /** @var resource|null set by PHP to the context of the operation */
    public mixed $context = null;

    /** @var (Closure(string): ?string)|null the instrumented copy of a path, or null to open the path itself */
    private static ?Closure $copyFor = null;

    private static bool $registered = false;

    /** @var array<string, string> path => the file whose code PHP reads in its place, while that include runs */
    private static array $substitutes = [];

    /** @var resource the open file, from a successful stream_open on */
    private mixed $handle;

    /** @var resource the open directory, from a successful dir_opendir on */
    private mixed $directory;

    /**
     * Takes the place of PHP's own wrapper. Where another stream wrapper answers for `file://`
     * (the one of dg/bypass-finals, for example), it stays out: taking that one's place would
     * drop it for the rest of the run, and a wrapper that hands its operations on to PHP's own
     * would leave this one out of them in turn.
     *
     * @param Closure(string): ?string $copyFor the instrumented copy to include in place of a path, or null for none
     *
     * @return bool whether it took the place of PHP's wrapper
     */
    public static function register(Closure $copyFor): bool
    {
        if (self::anotherAnswers()) {
            return false;
        }

        self::$copyFor = $copyFor;
        self::$registered = true;
        stream_wrapper_unregister(self::PROTOCOL);
        stream_wrapper_register(self::PROTOCOL, self::class);

        return true;
    }

    /**
     * Puts PHP's own wrapper back, unless another one took the place of this one, which then
     * stays where it is; a second call finds PHP's in place, and leaves it there.
     */
    public static function unregister(): void
    {
        self::forget();

        if (self::anotherAnswers()) {
            return;
        }

        stream_wrapper_unregister(self::PROTOCOL);
        stream_wrapper_restore(self::PROTOCOL);
    }

    /**
     * Includes a path with the code of another file: PHP compiles the code of the copy under the
     * name of the path, so what the class says of its file (reflection, a stack trace) is the
     * original. The wrapper is registered for that include alone, unless it already was.
     *
     * Gives false, including nothing, when another stream wrapper answers for `file://` (the one
     * of dg/bypass-finals, for example): taking its place would drop it for the rest of the run.
     * That one may have taken the place of this one after it was registered: this one is then
     * gone, and a later unregister() leaves the other one where it is.
     *
     * @param Closure(string): mixed $include includes the path it is given
     */
    public static function includeWithCodeOf(string $copy, string $path, Closure $include): bool
    {
        if (self::anotherAnswers()) {
            self::forget();

            return false;
        }

        $wasRegistered = self::$registered;

        self::$substitutes[$path] = $copy;
        self::$registered = true;
        stream_wrapper_unregister(self::PROTOCOL);
        stream_wrapper_register(self::PROTOCOL, self::class);

        try {
            $include($path);
        } finally {
            unset(self::$substitutes[$path]);
            self::leave($wasRegistered);
        }

        return true;
    }

    public function stream_open(string $path, string $mode, int $options): bool
    {
        $isRun = self::isOpenedToRun();

        // The copy is resolved with PHP's own wrapper: instrumenting reads the file being opened,
        // which PHP refuses to open again through the wrapper that is opening it.
        $handle = $this->native(function () use ($path, $mode, $options, $isRun): mixed {
            if ($isRun) {
                return $this->openForInclude($this->codeOf($path), $mode);
            }

            if (($options & self::OPEN_FOR_INCLUDE) !== 0) {
                return $this->openForInclude($path, $mode);
            }

            // PHP resolves the include path before it reaches the wrapper: the path here is the file.
            return $this->quietly(fn (): mixed => fopen($path, $mode, false, $this->context));
        });

        if ($handle === false) {
            return false;
        }

        $this->handle = $handle;

        return true;
    }

    /** @param int<1, max> $count PHP reads in chunks, never asking for nothing */
    public function stream_read(int $count): string|false
    {
        return fread($this->handle, $count);
    }

    public function stream_write(string $data): int|false
    {
        return fwrite($this->handle, $data);
    }

    public function stream_eof(): bool
    {
        return feof($this->handle);
    }

    public function stream_tell(): int|false
    {
        return ftell($this->handle);
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return fseek($this->handle, $offset, $whence) === 0;
    }

    public function stream_flush(): bool
    {
        return fflush($this->handle);
    }

    /** @param int<0, max> $size ftruncate() refuses a negative size before it reaches the wrapper */
    public function stream_truncate(int $size): bool
    {
        return ftruncate($this->handle, $size);
    }

    public function stream_lock(int $operation): bool
    {
        // PHP asks with 0 whether the stream can be locked at all (file_put_contents() with LOCK_EX).
        if ($operation === 0) {
            return true;
        }

        /** @var int<1, 7> $operation LOCK_SH, LOCK_EX or LOCK_UN, with LOCK_NB, as flock() received them */
        return flock($this->handle, $operation);
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    /**
     * What a plain file answers: it takes the blocking mode, which changes nothing for it; it has
     * no timeouts, nor a write buffer, which PHP's own wrapper only sets on a file of the C library.
     * PHP reads this stream through a read buffer of its own, which it drops for a stream of its
     * own wrapper and never for one of a wrapper of PHP code, whatever that answers: the buffer is
     * taken, and dropping it refused, or a reader told its stream is unbuffered would read bytes
     * another writer has changed since.
     *
     * @param int $value for the read buffer, STREAM_BUFFER_NONE to drop it, or the kind of buffer to keep
     */
    public function stream_set_option(int $option, int $value): bool
    {
        if ($option === STREAM_OPTION_READ_BUFFER) {
            return $value !== STREAM_BUFFER_NONE;
        }

        return $option === STREAM_OPTION_BLOCKING;
    }

    /** @return resource */
    public function stream_cast(): mixed
    {
        return $this->handle;
    }

    public function stream_close(): void
    {
        fclose($this->handle);
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        return $this->native(static fn (): bool => self::metadata($path, $option, $value));
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        $link = ($flags & STREAM_URL_STAT_LINK) !== 0;

        // PHP's own wrapper never warns here: a missing file is a false the calling function
        // (filesize(), is_file()) turns into its own warning, or into an answer. Checking first
        // keeps the warning from being raised at all, which an error handler would see even under @.
        return $this->native(static function () use ($path, $link): array|false {
            // A link asks after the link itself, which exists even when what it points to does not.
            if ($link) {
                return is_link($path) || file_exists($path) ? lstat($path) : false;
            }

            return file_exists($path) ? stat($path) : false;
        });
    }

    public function unlink(string $path): bool
    {
        return $this->native(fn (): bool => unlink($path, $this->context));
    }

    public function rename(string $from, string $to): bool
    {
        return $this->native(fn (): bool => rename($from, $to, $this->context));
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        $recursive = ($options & STREAM_MKDIR_RECURSIVE) !== 0;

        return $this->native(fn (): bool => mkdir($path, $mode, $recursive, $this->context));
    }

    public function rmdir(string $path): bool
    {
        return $this->native(fn (): bool => rmdir($path, $this->context));
    }

    public function dir_opendir(string $path): bool
    {
        $directory = $this->native(fn (): mixed => $this->quietly(fn (): mixed => opendir($path, $this->context)));

        if ($directory === false) {
            return false;
        }

        $this->directory = $directory;

        return true;
    }

    public function dir_readdir(): string|false
    {
        return readdir($this->directory);
    }

    /** PHP ignores what dir_rewinddir() and dir_closedir() return: rewinddir() and closedir() give nothing back. */
    public function dir_rewinddir(): void
    {
        rewinddir($this->directory);
    }

    public function dir_closedir(): void
    {
        closedir($this->directory);
    }

    /**
     * Opens a file to include, as PHP's own wrapper does: only a regular file, and without a
     * warning of its own when there is none, since the include gives its own.
     *
     * @return resource|false
     */
    private function openForInclude(string $path, string $mode): mixed
    {
        if (! is_file($path)) {
            return false;
        }

        // PHP has resolved the include path already.
        return $this->quietly(fn (): mixed => fopen($path, $mode, context: $this->context));
    }

    /**
     * Whether an include or a require opens the file, and not a function that reads its text, which
     * the options of the open do not tell apart. The third frame from here is what made PHP call
     * stream_open(), the only caller of this method.
     */
    private static function isOpenedToRun(): bool
    {
        $functions = array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3), 'function');

        return in_array(end($functions), self::INCLUDES, true);
    }

    /** The file whose code an included path gets: the one given for that include, or the copy the closure maps. */
    private function codeOf(string $path): string
    {
        if (isset(self::$substitutes[$path])) {
            return self::$substitutes[$path];
        }

        if (! self::$copyFor instanceof Closure) {
            return $path;
        }

        return (self::$copyFor)($path) ?? $path;
    }

    /**
     * Whether a stream wrapper other than PHP's own and this one opens files now, asked by opening
     * one: that this one was registered says nothing of it, since another may have taken its place.
     */
    private static function anotherAnswers(): bool
    {
        $handle = fopen(__FILE__, 'r');

        if ($handle === false) {
            return true;
        }

        // The file closes as the function returns, with the last reference to the handle.
        $metadata = stream_get_meta_data($handle);

        if ($metadata['wrapper_type'] === 'plainfile') {
            return false;
        }

        return ! $metadata['wrapper_data'] instanceof self;
    }

    /** Lets go of the wrapper without touching the one that answers for files. */
    private static function forget(): void
    {
        self::$registered = false;
        self::$copyFor = null;
    }

    /** After an include with the code of another file: the wrapper stays only where it already was. */
    private static function leave(bool $wasRegistered): void
    {
        if (! $wasRegistered) {
            self::unregister();
        }
    }

    /**
     * touch(), chmod(), chown() and chgrp(): PHP hands touch() an array of the two times, chmod()
     * the mode, chown() and chgrp() a name or an id. These are the six operations it sends.
     */
    private static function metadata(string $path, int $option, mixed $value): bool
    {
        if ($option === STREAM_META_TOUCH) {
            return self::touch($path, $value);
        }

        if ($option === STREAM_META_ACCESS) {
            return is_int($value) && chmod($path, $value);
        }

        if (! is_int($value) && ! is_string($value)) {
            return false;
        }

        return $option === STREAM_META_OWNER || $option === STREAM_META_OWNER_NAME ? chown($path, $value) : chgrp($path, $value);
    }

    private static function touch(string $path, mixed $times): bool
    {
        // touch() without times hands an empty array; with them, the modification and the access time.
        if (! is_array($times) || $times === []) {
            return touch($path);
        }

        /** @var array{0: int, 1: int} $times */
        return touch($path, $times[0], $times[1]);
    }

    /**
     * Puts this wrapper back after an operation that ran with PHP's own, unless it was unregistered
     * meanwhile: the child of an isolated test lets it go as its test begins, at a class loaded while
     * a copy is made.
     */
    private function reinstate(): void
    {
        if (! self::$registered) {
            return;
        }

        stream_wrapper_unregister(self::PROTOCOL);
        stream_wrapper_register(self::PROTOCOL, self::class);
    }

    /**
     * Runs a filesystem operation with PHP's own wrapper, then puts this one back.
     *
     * @template T
     *
     * @param Closure(): T $operation
     *
     * @return T
     */
    private function native(Closure $operation): mixed
    {
        stream_wrapper_unregister(self::PROTOCOL);
        stream_wrapper_restore(self::PROTOCOL);

        try {
            return $operation();
        } finally {
            $this->reinstate();
        }
    }

    /**
     * Opens a file or a directory without a warning of its own: where the open fails, PHP gives
     * the one warning it gives without this wrapper, naming the function the code called, with
     * the failed call of the wrapper in place of the reason of the system, which it gives no way
     * to pass on. A warning here would come before that one, under another name, and a handler
     * that throws it would throw it from inside the wrapper. A class of SPL that opens a path
     * (new SplFileObject(), new DirectoryIterator()) has each warning thrown while it runs, without
     * asking any handler: the exception thrown here is the failure, and PHP throws its own, which
     * names the class, in its place.
     *
     * @template T
     *
     * @param Closure(): (T|false) $open
     *
     * @return T|false
     */
    private function quietly(Closure $open): mixed
    {
        set_error_handler(static fn (): bool => true);

        try {
            return $open();
        } catch (Exception) {
            return false;
        } finally {
            restore_error_handler();
        }
    }
}
