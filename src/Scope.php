<?php

declare(strict_types=1);

namespace Sonda;

use InvalidArgumentException;

use function str_starts_with;

/** Which files are instrumented and reported: the target directories and files, minus the excluded directories and files, narrowed to a list when given. */
final readonly class Scope
{
    /** @var list<string> real paths, with a trailing slash */
    private array $targetDirectories;

    /** @var array<string, string> real paths, as keys and values: a scope may target thousands of files one by one */
    private array $targetFiles;

    /** @var list<string> real paths; directories have a trailing slash, files do not */
    private array $excludedPaths;

    /** @var array<string, string> real paths, as keys and values */
    private array $onlyFiles;

    /**
     * @param list<string> $targets       directories or individual files, which must exist
     * @param list<string> $excludedPaths directories or individual files; a missing one excludes nothing
     * @param list<string> $onlyFiles     when not empty, only these files are in scope
     */
    public function __construct(array $targets, array $excludedPaths = [], array $onlyFiles = [])
    {
        $realTargets = $this->realTargets($targets);
        $this->targetDirectories = array_values(array_filter($realTargets, static fn (string $target): bool => str_ends_with($target, '/')));
        $targetFiles = array_diff($realTargets, $this->targetDirectories);
        $this->targetFiles = array_combine($targetFiles, $targetFiles);
        $this->excludedPaths = $this->realExcludedPaths($excludedPaths);
        $this->onlyFiles = $this->realFiles($onlyFiles);
    }

    public function includes(string $realPath): bool
    {
        if ($this->onlyFiles !== [] && ! isset($this->onlyFiles[$realPath])) {
            return false;
        }

        if ($this->isUnder($realPath, $this->excludedPaths)) {
            return false;
        }

        return isset($this->targetFiles[$realPath]) || $this->isUnder($realPath, $this->targetDirectories);
    }

    public function narrowsToFiles(): bool
    {
        return $this->onlyFiles !== [];
    }

    /** @return list<string> real paths, with a trailing slash */
    public function targetDirectories(): array
    {
        return $this->targetDirectories;
    }

    /** @return list<string> the real paths of the files targeted one by one */
    public function targetFiles(): array
    {
        return array_values($this->targetFiles);
    }

    /** @return list<string> */
    public function excludedPaths(): array
    {
        return $this->excludedPaths;
    }

    /**
     * @param list<string> $targets
     *
     * @return list<string> real paths; directories with a trailing slash
     */
    private function realTargets(array $targets): array
    {
        $realTargets = [];

        foreach ($targets as $target) {
            $realTarget = realpath($target);

            if ($realTarget === false) {
                throw new InvalidArgumentException("The directory or file {$target} does not exist.");
            }

            $realTargets[] = is_dir($realTarget) ? $realTarget . '/' : $realTarget;
        }

        return $realTargets;
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string> real paths of those that exist; directories with a trailing slash
     */
    private function realExcludedPaths(array $paths): array
    {
        $realPaths = [];

        foreach ($paths as $path) {
            $realPath = realpath($path);

            if ($realPath !== false) {
                $realPaths[] = is_dir($realPath) ? $realPath . '/' : $realPath;
            }
        }

        return $realPaths;
    }

    /**
     * @param list<string> $files
     *
     * @return array<string, string> real paths of those that exist, as keys and values
     */
    private function realFiles(array $files): array
    {
        $realFiles = [];

        foreach ($files as $file) {
            $realFile = realpath($file);

            if ($realFile !== false) {
                $realFiles[$realFile] = $realFile;
            }
        }

        return $realFiles;
    }

    /** @param list<string> $paths directories, with a trailing slash, and files */
    private function isUnder(string $path, array $paths): bool
    {
        return array_any($paths, fn (string $entry): bool => $path === $entry || (str_ends_with($entry, '/') && str_starts_with($path, $entry)));
    }
}
