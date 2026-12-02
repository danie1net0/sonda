<?php

declare(strict_types=1);

namespace Sonda\Cli;

use RuntimeException;
use Sonda\Filesystem;

/** Where sonda keeps the caches and runs of every project: a directory of the current user's own. */
final class WorkDirectory
{
    /**
     * @param array<string, string> $environment
     * @param string                $temporaryDirectory the system's, for when neither XDG_CACHE_HOME nor HOME is set
     */
    public static function default(array $environment, string $temporaryDirectory): string
    {
        $cacheHome = $environment['XDG_CACHE_HOME'] ?? '';

        if ($cacheHome !== '') {
            return $cacheHome . '/sonda';
        }

        $home = $environment['HOME'] ?? '';

        if ($home !== '') {
            return $home . '/.cache/sonda';
        }

        // Named after the user the process runs as, whose directory privateDirectory() accepts: not
        // the owner of the script, another user's when root runs a sonda installed by someone else.
        // Where the process can create nothing, it cannot create its directory either.
        try {
            $owner = Filesystem::processOwner($temporaryDirectory);
        } catch (RuntimeException $runtimeException) {
            throw new RuntimeException("{$runtimeException->getMessage()} For the work directory, set XDG_CACHE_HOME or HOME to a directory of your own.", $runtimeException->getCode(), previous: $runtimeException);
        }

        return $temporaryDirectory . '/sonda-' . $owner;
    }
}
