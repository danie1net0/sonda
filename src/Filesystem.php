<?php

declare(strict_types=1);

namespace Sonda;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

use function dirname, str_starts_with, substr;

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

        $details = new SplFileInfo($directory);

        // The owner before the mode: chmod 700 would not make a directory of another user the process's own.
        if ($details->getOwner() !== self::processOwner($directory)) {
            throw new RuntimeException("The directory {$directory} belongs to another user: chown it to the current user, or use a directory of your own.");
        }

        if (($details->getPerms() & 0o077) !== 0) {
            throw new RuntimeException("The directory {$directory} is open to other users: chmod 700 on it fixes that.");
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

    /** The real path of something that exists: realpath() gives false for what is gone, which stops here. */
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

        $failure = self::creationFailure($probe);

        if ($failure !== null) {
            throw new RuntimeException("Nothing can be created in the directory {$directory}: {$failure}.");
        }

        $owner = new SplFileInfo($probe)->getOwner();
        unlink($probe);

        return $owner;
    }

    /**
     * Why fopen() could not create the file, new, taken from its warning, which goes no further; null
     * when it did.
     */
    private static function creationFailure(string $path): ?string
    {
        $warning = '';
        set_error_handler(static function (int $level, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });

        try {
            $handle = fopen($path, 'x');
        } finally {
            restore_error_handler();
        }

        if ($handle === false) {
            // "fopen(<path>): Failed to open stream: <the system's reason>", where the path is the probe's.
            return substr($warning, strlen("fopen({$path}): Failed to open stream: "));
        }

        fclose($handle);

        return null;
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
