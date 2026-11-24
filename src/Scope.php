<?php

declare(strict_types=1);

namespace Sonda;

use InvalidArgumentException;

use function str_starts_with;

/** Which files are instrumented and reported: the target directories, minus the excluded directories and files, narrowed to a list when given. */
final readonly class Scope
{
    /** @var list<string> real paths, with a trailing slash */
    private array $targetDirectories;

    /** @var list<string> real paths; directories have a trailing slash, files do not */
    private array $excludedPaths;

    /** @var array<string, string> real paths, as keys and values */
    private array $onlyFiles;

    /**
     * @param list<string> $targetDirectories   must exist
     * @param list<string> $excludedPaths directories or individual files; a missing one excludes nothing
     * @param list<string> $onlyFiles           when not empty, only these files are in scope
     */
    public function __construct(array $targetDirectories, array $excludedPaths = [], array $onlyFiles = [])
    {
        $targets = [];

        foreach ($targetDirectories as $directory) {
            $realDirectory = realpath($directory);

            if ($realDirectory === false) {
                throw new InvalidArgumentException("The directory {$directory} does not exist.");
            }

            $targets[] = $realDirectory . '/';
        }

        $excluded = [];

        foreach ($excludedPaths as $path) {
            $realPath = realpath($path);

            if ($realPath !== false) {
                $excluded[] = is_dir($realPath) ? $realPath . '/' : $realPath;
            }
        }

        $only = [];

        foreach ($onlyFiles as $file) {
            $realFile = realpath($file);

            if ($realFile !== false) {
                $only[$realFile] = $realFile;
            }
        }

        $this->targetDirectories = $targets;
        $this->excludedPaths = $excluded;
        $this->onlyFiles = $only;
    }

    public function includes(string $realPath): bool
    {
        if ($this->onlyFiles !== [] && ! isset($this->onlyFiles[$realPath])) {
            return false;
        }

        if ($this->isUnder($realPath, $this->excludedPaths)) {
            return false;
        }

        return $this->isUnder($realPath, $this->targetDirectories);
    }

    public function narrowsToFiles(): bool
    {
        return $this->onlyFiles !== [];
    }

    /** @return list<string> */
    public function targetDirectories(): array
    {
        return $this->targetDirectories;
    }

    /** @return list<string> */
    public function excludedPaths(): array
    {
        return $this->excludedPaths;
    }

    /** @param list<string> $paths directories, with a trailing slash, and files */
    private function isUnder(string $path, array $paths): bool
    {
        return array_any($paths, fn (string $entry): bool => $path === $entry || (str_ends_with($entry, '/') && str_starts_with($path, $entry)));
    }
}
