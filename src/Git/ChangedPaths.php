<?php

declare(strict_types=1);

namespace Sonda\Git;

/**
 * Every file changed since a reference, of any kind: committed since the merge base, modified,
 * deleted or new in the working tree. A rename counts as the deletion of the old path and the
 * creation of the new one.
 */
final class ChangedPaths
{
    /** @return list<string> absolute paths, under the top level of the repository, sorted */
    public static function since(string $repository, string $reference): array
    {
        $changes = ChangedFiles::since($repository, $reference);
        $paths = [];

        foreach ([...$changes->changed, ...$changes->untracked] as $relative) {
            $paths[$relative] = $changes->root . '/' . $relative;
        }

        ksort($paths);

        return array_values($paths);
    }
}
