<?php

declare(strict_types=1);

namespace Sonda;

use RuntimeException;

/** realpath() of PHP, with its failure as an exception instead of a false. */
final class RealPath
{
    /** The real path of an existing file or directory, its links and dots resolved. */
    public static function of(string $path): string
    {
        $realPath = realpath($path);

        if ($realPath === false) {
            throw new RuntimeException("The path {$path} does not exist.");
        }

        return $realPath;
    }
}
