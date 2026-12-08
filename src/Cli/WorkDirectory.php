<?php

declare(strict_types=1);

namespace Sonda\Cli;

use Closure;
use RuntimeException;
use Sonda\Filesystem;

use function dirname;

/**
 * Where sonda keeps the caches and runs of every project: a directory of the current user's own. In
 * order: `$XDG_CACHE_HOME/sonda` when it is set, as it is; `$HOME/.cache/sonda` when HOME is a
 * directory, the nearest of that cache, `$HOME/.cache` and HOME that is there belongs to the user the
 * process runs as, and the cache is, or can be made, a private directory of that user's; the system's
 * temporary directory otherwise.
 */
final class WorkDirectory
{
    /** What a failure tells to do when no cache under HOME was there to pass over. */
    private const string SET_A_DIRECTORY = 'For the work directory, set XDG_CACHE_HOME or HOME to a directory of your own.';

    /** What a failure tells to do when the user the process runs as, whose the cache under HOME must be, cannot be learned. */
    private const string SET_TMPDIR = 'Without posix_geteuid() or /proc, that is where sonda learns which user it runs as, to tell whether the cache under HOME is its own: for the work directory, set XDG_CACHE_HOME, or TMPDIR to a directory where sonda can create files.';

    /**
     * @param array<string, string> $environment
     * @param string                $temporaryDirectory the system's, for when neither XDG_CACHE_HOME nor a usable HOME is there
     * @param resource              $output             where it says why an existing cache under HOME is passed over
     * @param (Closure(string): int)|null $processUser   the user the process runs as, given the temporary directory:
     *                                                   Filesystem::processUser(), unless another is given
     */
    public static function default(array $environment, string $temporaryDirectory, $output, ?Closure $processUser = null): string
    {
        $cacheHome = self::variable($environment, 'XDG_CACHE_HOME');

        if ($cacheHome !== null) {
            return self::under($cacheHome, 'sonda');
        }

        // PHP gives the temporary directory without its trailing slash: TMPDIR=/ comes as nothing.
        $temporary = rtrim($temporaryDirectory, '/') ?: '/';
        $home = self::variable($environment, 'HOME');

        $processUser ??= Filesystem::processUser(...);

        // A HOME that is not there is nobody's to make: `HOME=/nonexistent` of a system user would come out whole, root's.
        if ($home === null || ! is_dir($home)) {
            return self::withoutHome($temporary, $processUser);
        }

        $cache = self::under($home, '.cache/sonda');
        $existing = file_exists($cache);
        $user = self::user($processUser, $temporary);

        try {
            self::claim($cache, $user);
        } catch (RuntimeException $runtimeException) {
            return self::instead($existing, $runtimeException->getMessage(), $temporary, $output);
        }

        return $cache;
    }

    /**
     * Makes the cache under HOME the process's own, or says why the process may not keep its own
     * there. A HOME set by the environment need not be the user's: root under `sudo -E` has another
     * user's, where what it made would lock that user out of their own cache; `docker run -u` gives
     * `/`. An existing cache the process cannot use (read-only, open to others) is passed over too,
     * unlike XDG_CACHE_HOME, which is set on purpose.
     *
     * @throws RuntimeException with the reason
     */
    private static function claim(string $cache, int $user): void
    {
        // Whose it is before anything is made there, not even a probe: a file the process makes in a directory of another user is its own, not theirs.
        Filesystem::requireOwner(self::nearestExisting($cache), $user);
        Filesystem::privateDirectory($cache);
    }

    /**
     * The temporary directory, for want of a usable HOME. Where nothing can be made there, a HOME of
     * the user's own helps only if the user the process runs as can be learned without it: the
     * failure tells what does.
     *
     * @param Closure(string): int $processUser
     */
    private static function withoutHome(string $temporary, Closure $processUser): string
    {
        try {
            return self::temporary($temporary, self::SET_A_DIRECTORY);
        } catch (RuntimeException $runtimeException) {
            // Without posix_geteuid() or /proc this fails in turn, telling to set TMPDIR rather than HOME.
            self::user($processUser, $temporary);

            throw $runtimeException;
        }
    }

    /**
     * The user the process runs as, whose the cache under HOME must be. Without posix_geteuid() and
     * /proc it is learned from a file made in the temporary directory, and where none can be made it
     * is not learned at all: that is no fault of the cache, and the temporary directory, the only
     * other place to work in, fails the same way.
     *
     * @param Closure(string): int $processUser
     */
    private static function user(Closure $processUser, string $temporary): int
    {
        try {
            return $processUser($temporary);
        } catch (RuntimeException $runtimeException) {
            throw new RuntimeException("{$runtimeException->getMessage()} " . self::SET_TMPDIR, $runtimeException->getCode(), previous: $runtimeException);
        }
    }

    /**
     * The temporary directory, for the cache under HOME that was passed over. The user hears why only
     * of a cache that was there, theirs to lose: the work directory, the test map with it, moves.
     *
     * @param resource $output
     */
    private static function instead(bool $existing, string $reason, string $temporary, $output): string
    {
        // A home of another user (`sudo -E`) that has no cache of Sonda is passed over in silence.
        if (! $existing) {
            return self::temporary($temporary, self::SET_A_DIRECTORY);
        }

        $directory = self::temporary($temporary, "Nor can the cache under HOME be used: {$reason}");
        fwrite($output, "Warning: {$reason} Sonda works in {$directory} instead.\n");

        return $directory;
    }

    /** The path itself when it exists, or its nearest parent that does. */
    private static function nearestExisting(string $path): string
    {
        while (! file_exists($path)) {
            $path = dirname($path);
        }

        return $path;
    }

    /**
     * A variable of the environment, none when it is not set or empty.
     *
     * @param array<string, string> $environment
     */
    private static function variable(array $environment, string $name): ?string
    {
        $value = $environment[$name] ?? '';

        return $value === '' ? null : $value;
    }

    /**
     * A directory of the user in the temporary directory, named after the user the process runs as,
     * whose directory privateDirectory() accepts: not the owner of the script, another user's when
     * root runs a sonda installed by someone else.
     *
     * @param string $advice what the failure tells to do
     */
    private static function temporary(string $temporary, string $advice): string
    {
        // Where the process can create nothing, it cannot create its directory either.
        try {
            $owner = Filesystem::processOwner($temporary);
        } catch (RuntimeException $runtimeException) {
            throw new RuntimeException("{$runtimeException->getMessage()} {$advice}", $runtimeException->getCode(), previous: $runtimeException);
        }

        return self::under($temporary, 'sonda-' . $owner);
    }

    /** The path of a name under a directory, with one slash between them however the directory ends. */
    private static function under(string $directory, string $name): string
    {
        return rtrim($directory, '/') . '/' . $name;
    }
}
