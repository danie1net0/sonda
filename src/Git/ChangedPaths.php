<?php

declare(strict_types=1);

namespace Sonda\Git;

use function trim;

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
        // Both listings name paths from the top level, which a project in a subdirectory of the
        // repository is not; `diff.relative` would name them from that subdirectory, and only its own.
        $root = trim(Git::run($repository, ['rev-parse', '--show-toplevel']));
        $changed = Git::run($repository, ['-c', 'diff.relative=false', 'diff', '--name-only', '--no-renames', '-z', Git::base($repository, $reference)]);
        $untracked = Git::run($repository, ['ls-files', '-z', '--others', '--exclude-standard', '--full-name']);
        $paths = [];

        // Each path ends with a NUL byte and comes as it is: one per line, git would quote a path with a non-ASCII byte.
        foreach ([...explode("\0", $changed), ...explode("\0", $untracked)] as $relative) {
            if ($relative !== '') {
                $paths[$relative] = $root . '/' . $relative;
            }
        }

        ksort($paths);

        return array_values($paths);
    }
}
