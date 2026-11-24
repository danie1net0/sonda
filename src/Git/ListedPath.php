<?php

declare(strict_types=1);

namespace Sonda\Git;

use Closure;

use function in_array;

/**
 * A path spelled as its directories list it. macOS opens a file by its name precomposed (NFC) or
 * decomposed (NFD), whichever the directory keeps: git lists names precomposed, while the report
 * finds the source files by listing their directories, so a changed file takes the spelling of
 * the listing to be found there.
 */
final class ListedPath
{
    /** @param string $path a real path */
    public static function of(string $path): string
    {
        // A directory that cannot be listed and an entry that cannot be read, a broken link, warn.
        set_error_handler(static fn (): bool => true);

        try {
            return self::spelled($path, static fn (string $directory): array => scandir($directory) ?: [], fileinode(...));
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The entry of a directory that is the file of the name: the name itself when the directory
     * lists it, as a hard link beside it has the same inode, then the entry with its inode; the
     * name, when the directory cannot be listed.
     *
     * @param list<string>                $entries the entries of the directory
     * @param Closure(string): (int|false) $inodeOf the inode of an entry of the directory
     */
    public static function nameAmong(string $name, array $entries, Closure $inodeOf): string
    {
        $inode = $inodeOf($name);
        $sameFile = array_filter([$name, ...$entries], static fn (string $entry): bool => in_array($entry, $entries, true) && $inodeOf($entry) === $inode);

        return [...$sameFile, $name][0];
    }

    /**
     * The path spelled directory by directory, each name as the entry of its directory that is the
     * same file.
     *
     * @param string                       $path      a real path
     * @param Closure(string): list<string> $entriesOf the entries of a directory, none when it cannot be listed
     * @param Closure(string): (int|false)  $inodeOf   the inode of a path
     */
    public static function spelled(string $path, Closure $entriesOf, Closure $inodeOf): string
    {
        $listed = '';

        foreach (array_slice(explode('/', $path), 1) as $name) {
            $directory = $listed . '/';
            $listed = $directory . self::nameAmong($name, $entriesOf($directory), static fn (string $entry): int|false => $inodeOf($directory . $entry));
        }

        return $listed;
    }
}
