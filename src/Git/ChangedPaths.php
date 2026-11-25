<?php

declare(strict_types=1);

namespace Sonda\Git;

/**
 * Every file changed since a reference, of any kind: committed since the merge base, modified,
 * deleted or new in the working tree. A rename counts as the deletion of the old path and the
 * creation of the new one.
 *
 * A path that exists is spelled as its directories list it, as the source files are: git lists a
 * name precomposed on macOS, which may keep it decomposed. A deleted one stays as git names it:
 * no directory lists it, and on Linux an entry equal to it under normalization is another file.
 */
final class ChangedPaths
{
    /** @return list<string> absolute paths, under the top level of the repository, sorted */
    public static function since(string $repository, string $reference): array
    {
        $changes = ChangedFiles::since($repository, $reference);
        $paths = [];
        $listedPath = ListedPath::onDisk();

        foreach ([...$changes->changed, ...$changes->untracked] as $relative) {
            // A deleted path stays as git names it: no entry of its directory is that file.
            $paths[$relative] = $listedPath->of($changes->root . '/' . $relative);
        }

        ksort($paths);

        return array_values($paths);
    }
}
