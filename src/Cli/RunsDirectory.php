<?php

declare(strict_types=1);

namespace Sonda\Cli;

use FilesystemIterator;
use RuntimeException;
use Sonda\Filesystem;

use function str_starts_with;

/**
 * The directory the processes of one run write their hits into, in the work directory of the
 * project. Beside it is a lock the run holds until it removes the directory. The system lets go
 * of a lock when its process ends, however it ends: a signal, a fatal error (memory, while the
 * runs are merged), the machine going down. So a directory whose lock nobody holds is one a run
 * left behind, and each new run sweeps those, with the file the run named in its lock: the one
 * it generated in the project, which a signal leaves there where PHP has no pcntl to hold it off.
 */
final readonly class RunsDirectory
{
    /** @param resource $lock */
    private function __construct(public string $path, private mixed $lock)
    {
    }

    /**
     * Sweeps what the runs before left, then claims a directory for this one, which the processes
     * of the run create as they write into it.
     */
    public static function claim(string $workDirectory): self
    {
        self::sweep($workDirectory);

        // The lock comes before the directory, for a sweep never to find the directory of a live run
        // without its lock held. Where the filesystem has no locks, nothing is swept: no lock is had.
        // A sweep that took the lock between its creation and the flock() deleted it: held then, it
        // keeps nobody from the directory, and the run claims another.
        do {
            $path = $workDirectory . '/runs-' . bin2hex(random_bytes(4));
            $lock = self::lock($path, 'xe');
            flock($lock, LOCK_EX);
        } while (! self::isOnDisk($path, $lock));

        return new self($path, $lock);
    }

    /**
     * Names in the lock the file the run generates in the project, before it is written. The run
     * removes the file itself once done with it; should the run end first, the sweep of a later
     * run removes it.
     */
    public function generates(string $file): void
    {
        fwrite($this->lock, $file);
    }

    public function remove(): void
    {
        self::removeHeld($this->path, $this->lock);
    }

    /** At best: what cannot be opened or read is someone else's to remove (another user's, say), and stays. */
    private static function sweep(string $workDirectory): void
    {
        $left = [];

        // The directory and its lock both stand for the run: either may be all that is left.
        foreach (new FilesystemIterator($workDirectory, FilesystemIterator::KEY_AS_FILENAME | FilesystemIterator::SKIP_DOTS) as $name => $entry) {
            if (str_starts_with($name, 'runs-')) {
                $left[] = $workDirectory . '/' . basename($name, '.lock');
            }
        }

        // A run its directory and its lock both stand for is looked at twice: the second time finds nothing to remove.
        foreach ($left as $path) {
            try {
                self::removeIfLeft($path);
            } catch (RuntimeException) {
                // Someone else's, it stays.
            }
        }
    }

    /**
     * Removes the directory of a run, unless the run still holds its lock. A lock another sweep
     * deleted, or put another in place of, while this one waited for it, is no longer the lock of
     * the directory: the sweep that deleted it removed the directory, or a run claims it anew.
     */
    private static function removeIfLeft(string $path): void
    {
        $lock = self::lock($path, 'c+e');

        // A lock another run holds is let go of with the variable, and its directory stays.
        if (! flock($lock, LOCK_EX | LOCK_NB) || ! self::isOnDisk($path, $lock)) {
            return;
        }

        self::removeGenerated($lock);
        self::removeHeld($path, $lock);
    }

    /**
     * Removes the file a run left in the project, named in its lock (see generates()).
     *
     * @param resource $lock opened for reading too
     */
    private static function removeGenerated($lock): void
    {
        /** @var string $generated reading an open lock cannot fail */
        $generated = stream_get_contents($lock);
        set_error_handler(static fn (): bool => true);

        try {
            // Gone already when the run removed it, and no name at all when it generated none.
            unlink($generated);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Whether the lock held is the file of the run's lock on disk, not one deleted.
     *
     * @param resource $lock
     */
    private static function isOnDisk(string $path, $lock): bool
    {
        set_error_handler(static fn (): bool => true);

        try {
            $onDisk = stat($path . '.lock');
        } finally {
            restore_error_handler();
        }

        /** @var array{ino: int} $held an open file has a status */
        $held = fstat($lock);

        return $onDisk !== false && $onDisk['ino'] === $held['ino'];
    }

    /**
     * The directory first, then the lock, for a sweep that finds the directory to find its lock
     * held. The lock is deleted while held, for a run or a sweep that waits for it to find it gone,
     * and not to hold a lock that nobody else can see.
     *
     * @param resource $lock
     */
    private static function removeHeld(string $path, $lock): void
    {
        Filesystem::removeDirectory($path);
        set_error_handler(static fn (): bool => true);

        try {
            // Gone already when something else removed the work directory.
            unlink($path . '.lock');
        } finally {
            restore_error_handler();
        }

        fclose($lock);
    }

    /**
     * The lock file of a run, opened as fopen() does with the mode given, which closes it in the
     * processes Sonda starts: a runner left alive does not keep it. It holds the name of the file
     * the run generates in the project, if any, which the sweep reads.
     *
     * @return resource
     */
    private static function lock(string $path, string $mode)
    {
        set_error_handler(static function (int $number, string $message) use ($path): never {
            throw new RuntimeException("Could not open the lock of {$path}: {$message}");
        });

        try {
            /** @var resource $lock fopen() fails only with a warning, which the handler throws */
            $lock = fopen($path . '.lock', $mode);
        } finally {
            restore_error_handler();
        }

        return $lock;
    }
}
