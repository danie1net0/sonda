<?php

declare(strict_types=1);

namespace Sonda\Cli;

use Sonda\Project\TestConfiguration;
use Sonda\Report\SourceFiles;
use Sonda\Scope;

use function str_starts_with;

/**
 * The source a run of `sonda test` is about: what changed, the files named with `--files`, the
 * Blade views, and the scopes of those files and of the whole project.
 */
final readonly class SourceSelection
{
    /**
     * @param array<string, list<int>|null> $changes         the changed lines of each changed file, the files named left out
     * @param list<string>                  $explicitFiles   the files of `--files`, checked whole
     * @param list<string>                  $viewDirectories the directories of the Blade views, as real paths
     * @param bool                          $checks          whether `--changed` or `--files` asks for a verdict on files
     */
    public function __construct(
        public array $changes,
        public array $explicitFiles,
        public array $viewDirectories,
        public Scope $narrowed,
        public Scope $wholeProject,
        public bool $checks,
    ) {
    }

    /**
     * @param array<string, list<int>|null>|null $changes the changed files of `--changed`, null without it
     * @param list<string>                       $explicitFiles
     * @param list<string>                       $viewDirectories
     */
    public static function of(TestConfiguration $configuration, ?array $changes, array $explicitFiles, array $viewDirectories): self
    {
        $checks = $changes !== null || $explicitFiles !== [];
        $changes ??= [];

        // A file named explicitly is checked whole, even when it also changed.
        foreach ($explicitFiles as $file) {
            unset($changes[$file]);
        }

        // The files PHPUnit measures, one by one: no directory says which of its files it measures.
        $sources = [...$configuration->files, ...$viewDirectories];

        return new self(
            $changes,
            $explicitFiles,
            $viewDirectories,
            new Scope($sources, $configuration->excludedPaths, [...$explicitFiles, ...array_keys($changes)]),
            new Scope($sources, $configuration->excludedPaths),
            $checks,
        );
    }

    /**
     * The files the verdict checks: those of `--changed` and `--files` in the source, none when
     * nothing of theirs is (a change of other files or deletions only), or null, nothing asked,
     * without them.
     *
     * @return list<string>|null
     */
    public function checkedFiles(): ?array
    {
        if (! $this->checks) {
            return null;
        }

        return $this->narrowed->narrowsToFiles() ? $this->filesOf($this->narrowed) : [];
    }

    /**
     * The files of a scope: its PHP files, apart from those under the view directories, the Blade
     * views, and the files it targets one by one, sorted, each once.
     *
     * @return list<string>
     */
    public function filesOf(Scope $scope): array
    {
        $files = [];
        $candidates = array_unique([...SourceFiles::findAll($scope->targetDirectories(), $scope->excludedPaths()), ...$scope->targetFiles()]);
        sort($candidates);

        foreach ($candidates as $file) {
            if ($scope->includes($file) && (str_ends_with($file, '.blade.php') || ! $this->isUnderTheViews($file))) {
                $files[] = $file;
            }
        }

        return $files;
    }

    private function isUnderTheViews(string $file): bool
    {
        return array_any($this->viewDirectories, static fn (string $directory): bool => str_starts_with($file, $directory . '/'));
    }
}
