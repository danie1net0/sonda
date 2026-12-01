<?php

declare(strict_types=1);

namespace Sonda\Report;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function str_starts_with;

final class SourceFiles
{
    /**
     * PHP files under a directory, minus the excluded directories and files, as sorted real paths.
     *
     * @param list<string> $excludedPaths
     *
     * @return list<string>
     */
    public static function find(string $directory, array $excludedPaths = []): array
    {
        $excluded = [];

        foreach ($excludedPaths as $excludedPath) {
            $realExcludedPath = realpath($excludedPath);

            // A missing path excludes nothing (an empty one would exclude everything).
            if ($realExcludedPath !== false) {
                $excluded[] = $realExcludedPath;
            }
        }

        $files = [];
        // A directory that cannot be opened is passed over, as PHPUnit's own file iterator does.
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), flags: RecursiveIteratorIterator::CATCH_GET_CHILD);

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            $path = $file->getRealPath();

            // A broken link has no real path.
            if ($path === false) {
                continue;
            }

            if ($file->getExtension() === 'php' && ! self::isExcluded($path, $excluded)) {
                $files[] = $path;
            }
        }

        sort($files);

        return $files;
    }

    /**
     * The files of several directories together, each file once.
     *
     * @param list<string> $directories
     * @param list<string> $excludedPaths
     *
     * @return list<string>
     */
    public static function findAll(array $directories, array $excludedPaths = []): array
    {
        $files = [];

        foreach ($directories as $directory) {
            $files = [...$files, ...self::find($directory, $excludedPaths)];
        }

        $files = array_unique($files);
        sort($files);

        return $files;
    }

    /** @param list<string> $excluded */
    private static function isExcluded(string $path, array $excluded): bool
    {
        return array_any($excluded, static fn (string $excludedPath): bool => $path === $excludedPath || str_starts_with($path, $excludedPath . '/'));
    }
}
