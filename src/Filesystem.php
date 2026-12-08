<?php

declare(strict_types=1);

namespace Sonda;

use Closure;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use SplFileObject;

use function dirname, preg_match, str_starts_with, substr;

final class Filesystem
{
    public static function read(string $path): string
    {
        // Reading a missing path would warn: the check keeps the failure to the exception.
        $contents = is_file($path) ? file_get_contents($path) : false;

        if ($contents === false) {
            throw new RuntimeException("The file {$path} could not be read.");
        }

        return $contents;
    }

    /**
     * Creates a directory only its owner can enter, or checks that an existing one is so. The
     * instrumented copies kept there run as code, so nobody else may write to it.
     */
    public static function privateDirectory(string $directory): void
    {
        self::ensureDirectory($directory);

        // The owner before the mode: chmod 700 would not make a directory of another user the process's own.
        self::requireOwner($directory, self::processOwner($directory));

        if ((new SplFileInfo($directory)->getPerms() & 0o077) !== 0) {
            throw new RuntimeException("The directory {$directory} is open to other users: chmod 700 on it fixes that.");
        }
    }

    /**
     * Refuses a directory of another user than the one given, naming both: it tells to chown it only
     * if it is meant to be that user's, as root should not take the cache of someone else.
     */
    public static function requireOwner(string $directory, int $user): void
    {
        $owner = new SplFileInfo($directory)->getOwner();

        if ($owner !== $user) {
            throw new RuntimeException("The directory {$directory} belongs to uid {$owner}, and sonda runs as uid {$user}: use a directory of your own, or chown it to uid {$user} if it is meant to be that user's.");
        }
    }

    /** Creates a directory with its parents when it is missing; an existing one is left as it is. */
    public static function ensureDirectory(string $directory): void
    {
        if (! self::madeDirectory($directory)) {
            throw new RuntimeException("The directory {$directory} could not be created.");
        }
    }

    /** Whether the directory is there, made with its parents when it was missing, without the warning of one that could not be. */
    public static function madeDirectory(string $directory): bool
    {
        if (! is_dir($directory)) {
            // Parallel test workers may create it at the same time: the loser's warning is noise.
            set_error_handler(static fn (): bool => true);

            try {
                mkdir($directory, 0o700, true);
            } finally {
                restore_error_handler();
            }
        }

        return is_dir($directory);
    }

    /** Removes a directory with everything in it; a missing one is fine. */
    public static function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        /** @var SplFileInfo $entry */
        foreach ($entries as $entry) {
            // A link to a directory is a directory to isDir(), but goes away as a file.
            if ($entry->isDir() && ! $entry->isLink()) {
                rmdir($entry->getPathname());

                continue;
            }

            unlink($entry->getPathname());
        }

        rmdir($directory);
    }

    /**
     * The real path of something that exists: realpath() gives false for what is gone, which stops here.
     *
     * @return non-empty-string
     */
    public static function realPath(string $path): string
    {
        $realPath = realpath($path);

        if ($realPath === false) {
            throw new RuntimeException("The path {$path} does not exist.");
        }

        return $realPath;
    }

    /**
     * A path made absolute: an absolute one as it is, a relative one under the base, without its
     * leading `./`.
     *
     * @return non-empty-string
     */
    public static function absolute(string $path, string $base): string
    {
        if (str_starts_with($path, '/')) {
            return $path;
        }

        if (str_starts_with($path, './')) {
            return $base . '/' . substr($path, 2);
        }

        return $base . '/' . $path;
    }

    /** The path relative to the root, or as given when it lies elsewhere. */
    public static function relative(string $path, string $root): string
    {
        $prefix = rtrim($root, '/') . '/';

        return str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
    }

    /**
     * Writes a file whole and then moves it into place: a reader, a parallel worker included, never
     * sees half of it.
     *
     * @param int $permissions the mode of the file, set before it is in place
     *
     * @throws RuntimeException when the directory of the file cannot be written, the file not whole, or not put in place
     */
    public static function writeAtomically(string $path, string $contents, int $permissions = 0o600): void
    {
        $directory = dirname($path);

        // Where it cannot write, tempnam() puts the file in the system's temporary directory instead, and
        // the move into place fails with nothing but a warning.
        if (! is_writable($directory)) {
            throw new RuntimeException("The directory {$directory} is not writable.");
        }

        $temporary = tempnam($directory, basename($path));

        // A full disk takes part of it: moved into place, the cut file would stand for the whole one (in
        // the instrumentation cache, under a key that never changes).
        if (self::bytesWritten($temporary, $contents) !== strlen($contents)) {
            unlink($temporary);

            throw new RuntimeException("The file {$path} could not be written whole: the disk may be full.");
        }

        chmod($temporary, $permissions);

        // A directory in the way of the file stops the move, with nothing but a warning.
        if (! self::moved($temporary, $path)) {
            unlink($temporary);

            throw new RuntimeException("The file {$path} could not be put in place: is it a directory?");
        }
    }

    /**
     * The user the process runs as, without creating anything where it need not: posix_geteuid() where
     * PHP has it, the effective uid in the status file of the process where the system has one (Linux),
     * the owner of a file it creates in the temporary directory otherwise (processOwner()).
     *
     * @param (Closure(string): bool)|null $exists function_exists(), unless another is given
     * @param string                       $status the status file of the process, unless another is given
     *
     * @throws RuntimeException when it must create that file and cannot, with the reason the system gives
     */
    public static function processUser(string $temporaryDirectory, ?Closure $exists = null, string $status = '/proc/self/status'): int
    {
        $exists ??= function_exists(...);

        if ($exists('posix_geteuid')) {
            return posix_geteuid();
        }

        return self::effectiveUser($status) ?? self::processOwner($temporaryDirectory);
    }

    /**
     * The user the process runs as, read from a file it creates in the directory: getmyuid() gives
     * the owner of the script instead, which differs when root runs a sonda mounted from the host
     * (Docker), and PHP has posix_geteuid() only with that extension.
     *
     * @throws RuntimeException when the process cannot create a file there, with the reason the system gives
     *                          (permission denied, no space left on device, read-only file system...)
     */
    public static function processOwner(string $directory): int
    {
        // Created right there, under a name nobody else picks: tempnam() puts a file it cannot create there in
        // the system's temporary directory instead, another filesystem, which may give its files another owner
        // (a directory mounted into Docker), and gives false where it cannot create one there either.
        $probe = $directory . '/' . bin2hex(random_bytes(PHP_INT_SIZE));

        // SplFileObject throws where fopen() would warn, and the handle goes with the object.
        try {
            $file = new SplFileObject($probe, 'x');
        } catch (RuntimeException $runtimeException) {
            // "SplFileObject::__construct(<probe>): Failed to open stream: <the system's reason>"
            $reason = substr($runtimeException->getMessage(), strlen("SplFileObject::__construct({$probe}): Failed to open stream: "));

            throw new RuntimeException("Nothing can be created in the directory {$directory}" . self::ownership($directory) . ": {$reason}.", $runtimeException->getCode(), previous: $runtimeException);
        }

        $owner = $file->getOwner();
        unlink($probe);

        return $owner;
    }

    /**
     * The effective uid in the status file of the process, read without creating anything; none where
     * the system has no such file, or one of another form (NetBSD's has its fields on one line).
     */
    private static function effectiveUser(string $status): ?int
    {
        if (! is_readable($status)) {
            return null;
        }

        // "Uid:\t<real>\t<effective>\t<saved>\t<filesystem>"
        if (preg_match('/^Uid:\s+\d+\s+(\d+)/m', self::read($status), $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * Whose the path is, for a message, when it is there: a directory where nothing can be created may be
     * another user's, as one root made in someone's home.
     */
    private static function ownership(string $path): string
    {
        if (! file_exists($path)) {
            return '';
        }

        return ', which belongs to uid ' . new SplFileInfo($path)->getOwner();
    }

    /** Whether rename() moved the file, without the warning of a move it could not make: the exception tells. */
    private static function moved(string $from, string $to): bool
    {
        set_error_handler(static fn (): bool => true);

        try {
            return rename($from, $to);
        } finally {
            restore_error_handler();
        }
    }

    /** What file_put_contents() wrote, without the warnings of a write it could not finish: the exception tells. */
    private static function bytesWritten(string $path, string $contents): int|false
    {
        set_error_handler(static fn (): bool => true);

        try {
            return file_put_contents($path, $contents);
        } finally {
            restore_error_handler();
        }
    }
}
