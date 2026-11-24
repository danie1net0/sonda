<?php

declare(strict_types=1);

namespace Sonda\Git;

use function trim;

/**
 * The files changed since a reference, as git lists them from the top level of the repository:
 * those the diff from the merge base to the working tree names (committed, staged or not, deleted
 * too, a rename as the deletion of the old path and the creation of the new one) and the untracked
 * ones that are not ignored.
 *
 * Both listings run at the top level, whatever directory of the repository the project is in:
 * there git lists the untracked files of the whole repository, as the diff does, and names every
 * path from the top level, whatever `diff.relative` says.
 */
final readonly class ChangedFiles
{
    /**
     * @param list<string> $changed   paths relative to the top level, as the diff names them
     * @param list<string> $untracked paths relative to the top level
     */
    private function __construct(
        public string $root,
        public string $base,
        public array $changed,
        public array $untracked,
    ) {
    }

    public static function since(string $repository, string $reference): self
    {
        $root = trim(Git::run($repository, ['rev-parse', '--show-toplevel']));
        $base = Git::base($repository, $reference);
        $changed = Git::run($root, ['diff', '--name-only', '--no-renames', '-z', $base]);
        $untracked = Git::run($root, ['ls-files', '-z', '--others', '--exclude-standard']);

        return new self($root, $base, self::paths($changed), self::paths($untracked));
    }

    /**
     * The paths of a listing. Each ends with a NUL byte (`-z`) and comes as it is: one per line,
     * git would quote a path that holds a non-ASCII byte. The limit of -1 leaves out the empty
     * entry after the NUL that ends the last path, the only entry of an empty listing.
     *
     * @return list<string>
     */
    private static function paths(string $listing): array
    {
        return explode("\0", $listing, -1);
    }
}
