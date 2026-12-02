<?php

declare(strict_types=1);

namespace Sonda\Cli;

use RuntimeException;
use Sonda\Filesystem;

/**
 * Where sonda keeps the caches and runs of every project: a directory of the current user's own. In
 * order: `$XDG_CACHE_HOME/sonda` when it is set, as it is; `$HOME/.cache/sonda` when HOME is set and
 * that directory is there or can be made; the system's temporary directory otherwise.
 */
final class WorkDirectory
{
    /**
     * @param array<string, string> $environment
     * @param string                $temporaryDirectory the system's, for when neither XDG_CACHE_HOME nor a usable HOME is there
     */
    public static function default(array $environment, string $temporaryDirectory): string
    {
        $cacheHome = $environment['XDG_CACHE_HOME'] ?? '';

        if ($cacheHome !== '') {
            return self::under($cacheHome, 'sonda');
        }

        $homeCache = self::homeCache($environment['HOME'] ?? '');

        // A HOME set by the environment need not be the user's: `docker run -u` gives `/`, where the user
        // makes nothing. The temporary directory serves then, as it does without HOME.
        if ($homeCache !== null && Filesystem::madeDirectory($homeCache)) {
            return $homeCache;
        }

        return self::temporary($temporaryDirectory);
    }

    /** The cache directory under HOME, none when HOME is not set. */
    private static function homeCache(string $home): ?string
    {
        return $home === '' ? null : self::under($home, '.cache/sonda');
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
