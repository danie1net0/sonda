<?php

declare(strict_types=1);

namespace Sonda\Git;

use Closure;

/**
 * Paths spelled as their directories list them. macOS opens a file by its name precomposed (NFC)
 * or decomposed (NFD), whichever the directory keeps: git lists names precomposed, while the report
 * finds the source files by listing their directories, so a changed file takes the spelling of the
 * listing to be found there.
 *
 * Each directory is listed once for all the paths spelled through the same instance.
 */
final class ListedPath
{
    /** @var array<string, array{entries: list<string>, names: array<string, int>}> directory => its entries, and the same as keys */
    private array $listings = [];

    /**
     * @param Closure(string): list<string> $entriesOf   the entries of a directory, none when it cannot be listed
     * @param Closure(string): (int|false)  $inodeOf     the inode of a path
     * @param Closure(string): string       $precomposed a name in its precomposed form (NFC)
     */
    public function __construct(
        private readonly Closure $entriesOf,
        private readonly Closure $inodeOf,
        private readonly Closure $precomposed,
    ) {
    }

    /** The paths of the filesystem, compared under Unicode normalization when intl is there. */
    public static function onDisk(): self
    {
        return self::onDiskNormalizing(function_exists('normalizer_normalize'));
    }

    /**
     * The paths of the filesystem, compared under Unicode normalization or not: without intl, a
     * name the directory does not list is found by its inode alone.
     */
    public static function onDiskNormalizing(bool $normalizes): self
    {
        return new self(static fn (string $directory): array => scandir($directory) ?: [], fileinode(...), self::precomposer($normalizes));
    }

    /**
     * What turns a name into the form names are compared in: precomposed under Unicode
     * normalization, or the name as it is.
     *
     * @return Closure(string): string
     */
    public static function precomposer(bool $normalizes): Closure
    {
        if ($normalizes) {
            return self::precomposedForm(...);
        }

        return static fn (string $name): string => $name;
    }

    /**
     * The path spelled as its directories list it, quietly: a directory that cannot be listed and
     * an entry that cannot be read, a broken link, warn.
     *
     * @param string $path a real path
     */
    public function of(string $path): string
    {
        set_error_handler(static fn (): bool => true);

        try {
            return $this->spelled($path);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The path spelled directory by directory, each name as the entry of its directory that is the
     * same file.
     *
     * @param string $path a real path
     */
    public function spelled(string $path): string
    {
        $listed = '';

        foreach (array_slice(explode('/', $path), 1) as $name) {
            $directory = $listed . '/';
            $listed = $directory . $this->nameIn($directory, $name);
        }

        return $listed;
    }

    /** The name precomposed (NFC); as it is when it is no UTF-8, which intl refuses. */
    public static function precomposedForm(string $name): string
    {
        return normalizer_normalize($name) ?: $name;
    }

    /**
     * The entry of a directory that is the file of the name: the name itself when the directory
     * lists it, as a hard link beside it is another name of the same file; else the entry equal to
     * it under Unicode normalization, and last the first entry with its inode. The name, when it is
     * no file (a deleted one, which an entry equal under normalization is not), when no entry is
     * the file, or when the directory cannot be listed.
     */
    private function nameIn(string $directory, string $name): string
    {
        $listing = $this->listing($directory);

        if (isset($listing['names'][$name])) {
            return $name;
        }

        $inode = ($this->inodeOf)($directory . $name);

        // A deleted file, or every entry of a directory that cannot be searched: none is the file.
        if ($inode === false) {
            return $name;
        }

        $precomposed = ($this->precomposed)($name);

        foreach ($listing['entries'] as $entry) {
            if (($this->precomposed)($entry) === $precomposed) {
                return $entry;
            }
        }

        return $this->entryWithInode($directory, $inode, $listing['entries'], $name);
    }

    /** @param list<string> $entries */
    private function entryWithInode(string $directory, int $inode, array $entries, string $name): string
    {
        foreach ($entries as $entry) {
            if (($this->inodeOf)($directory . $entry) === $inode) {
                return $entry;
            }
        }

        return $name;
    }

    /** @return array{entries: list<string>, names: array<string, int>} */
    private function listing(string $directory): array
    {
        if (isset($this->listings[$directory])) {
            return $this->listings[$directory];
        }

        $entries = ($this->entriesOf)($directory);
        $listing = [];
        $listing['entries'] = $entries;
        $listing['names'] = array_flip($entries);

        return $this->listings[$directory] = $listing;
    }
}
