<?php

declare(strict_types=1);

namespace Sonda\Project;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Sonda\Filesystem;

use function in_array;

/** The `resources/views` folders of a Laravel project: its own and those of the packages and modules kept in it. */
final class ViewFolders
{
    /** Top-level folders that hold no code of the project. */
    private const array SKIPPED = ['.git', 'bootstrap', 'public', 'storage', 'tests'];

    /** Folders of dependencies, at any depth: a package kept in the project may have its own. */
    private const array DEPENDENCIES = ['node_modules', 'vendor'];

    /**
     * `packages/acme/blog/resources/views`, of a package kept as `packages/<vendor>/<name>`, is as
     * deep as it goes; `Modules/Blog/resources/views` is a level above. A folder deeper comes in
     * with --views.
     */
    private const int DEPTH = 4;

    /** @return list<string> sorted real paths */
    public static function in(string $projectRoot): array
    {
        $directories = new RecursiveDirectoryIterator($projectRoot, FilesystemIterator::SKIP_DOTS);
        $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator($directories, static fn (SplFileInfo $entry, string $key, RecursiveDirectoryIterator $iterator): bool => self::enters($entry, $iterator)), RecursiveIteratorIterator::SELF_FIRST);
        $iterator->setMaxDepth(self::DEPTH);

        $folders = [];

        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            if ($entry->getFilename() === 'views' && basename($entry->getPath()) === 'resources') {
                $folders[] = Filesystem::realPath($entry->getPathname());
            }
        }

        sort($folders);

        return $folders;
    }

    /**
     * A folder that cannot be opened (another user's, as the data a database container keeps in
     * the project) is left out: going into it would throw, and as `resources/views` it could not
     * be measured.
     */
    private static function enters(SplFileInfo $entry, RecursiveDirectoryIterator $directories): bool
    {
        if (! $entry->isDir() || ! $entry->isReadable() || in_array($entry->getFilename(), self::DEPENDENCIES, true)) {
            return false;
        }

        return $directories->getSubPath() !== '' || ! in_array($entry->getFilename(), self::SKIPPED, true);
    }
}
