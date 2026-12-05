<?php

declare(strict_types=1);

namespace Sonda\Cli;

use RuntimeException;
use Sonda\Filesystem;
use SplFileInfo;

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
    /**
     * @param array<string, string> $environment
     * @param string                $temporaryDirectory the system's, for when neither XDG_CACHE_HOME nor a usable HOME is there
     */
    public static function default(array $environment, string $temporaryDirectory): string
    {
        $cacheHome = self::variable($environment, 'XDG_CACHE_HOME');

        if ($cacheHome !== null) {
            return self::under($cacheHome, 'sonda');
        }

        return self::homeCache($environment['HOME'] ?? '') ?? self::temporary($temporaryDirectory);
    }

    /**
     * The cache under HOME, none when the process may not keep its own there. A HOME set by the
     * environment need not be the user's: root under `sudo -E` has another user's, where what it made
     * would lock that user out of their own cache; `docker run -u` gives `/`. An existing cache the
     * process cannot use (read-only, open to others) is passed over too, unlike XDG_CACHE_HOME, which
     * is set on purpose.
     */
    private static function homeCache(string $home): ?string
    {
        // A HOME that is not there is nobody's to make: `HOME=/nonexistent` of a system user would come out whole, root's.
        if (! is_dir($home)) {
            return null;
        }

        $cache = self::under($home, '.cache/sonda');
        $nearest = self::nearestExisting($cache);

        try {
            // Before anything is made there: what the process makes in a directory of another user is its own, not theirs.
            if (Filesystem::processOwner($nearest) !== new SplFileInfo($nearest)->getOwner()) {
                return null;
            }

            Filesystem::privateDirectory($cache);
        } catch (RuntimeException) {
            return null;
        }

        return $cache;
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
     */
    private static function temporary(string $temporaryDirectory): string
    {
        // PHP gives the temporary directory without its trailing slash: TMPDIR=/ comes as nothing.
        $temporary = rtrim($temporaryDirectory, '/') ?: '/';

        // Where the process can create nothing, it cannot create its directory either.
        try {
            $owner = Filesystem::processOwner($temporary);
        } catch (RuntimeException $runtimeException) {
            throw new RuntimeException("{$runtimeException->getMessage()} For the work directory, set XDG_CACHE_HOME or HOME to a directory of your own.", $runtimeException->getCode(), previous: $runtimeException);
        }

        return self::under($temporary, 'sonda-' . $owner);
    }

    /** The path of a name under a directory, with one slash between them however the directory ends. */
    private static function under(string $directory, string $name): string
    {
        return rtrim($directory, '/') . '/' . $name;
    }
}
