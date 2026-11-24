<?php

declare(strict_types=1);

namespace Sonda\Git;

use function preg_match, str_starts_with, substr, trim;

/**
 * The PHP files changed since a reference and, in each, the lines the change added or replaced:
 * committed since the merge base, modified or new in the working tree. An untracked file maps to
 * null, which stands for every line of it; a new file git already knows, staged or committed,
 * comes through the diff with every line it has.
 */
final class ChangedLines
{
    /**
     * The diff as addedLinesByFile() reads it, whatever the configuration of git says: no colour,
     * no external diff nor text conversion, renames found, and the new path from the top level
     * under `b/` (`diff.relative` is set by `-c`, as `--no-relative` only came with git 2.28).
     */
    private const array DIFF = ['-c', 'diff.relative=false', 'diff', '--no-color', '--no-ext-diff', '--no-textconv', '--find-renames', '--dst-prefix=b/', '--unified=0'];

    /** @return array<string, list<int>|null> real path => changed lines, sorted by path */
    public static function since(string $repository, string $reference): array
    {
        // The listings and the diff headers name paths from the top level, which a project in a subdirectory of the repository is not.
        $root = trim(Git::run($repository, ['rev-parse', '--show-toplevel']));
        $base = Git::base($repository, $reference);
        $hunks = self::addedLinesByFile(Git::run($repository, [...self::DIFF, $base]));
        $changes = [];

        foreach (self::phpFiles($root, Git::run($repository, ['-c', 'diff.relative=false', 'diff', '--name-only', $base])) as $relative => $path) {
            $changes[$path] = $hunks['b/' . $relative] ?? [];
        }

        foreach (self::phpFiles($root, Git::run($repository, ['ls-files', '--others', '--exclude-standard', '--full-name'])) as $path) {
            $changes[$path] = null;
        }

        ksort($changes);

        return $changes;
    }

    /**
     * The PHP files of a listing that still exist, by their path in the listing, which is relative to the top level.
     *
     * @return array<string, string> relative path => real path
     */
    private static function phpFiles(string $root, string $listing): array
    {
        $files = [];

        foreach (explode("\n", $listing) as $relative) {
            $path = realpath($root . '/' . $relative);

            // A deleted file has no real path; the empty last line resolves to the top level itself.
            if ($path !== false && str_ends_with($path, '.php')) {
                $files[$relative] = $path;
            }
        }

        return $files;
    }

    /**
     * The lines of the new version that a diff without context added or replaced, by file: each
     * file starts with `diff --git`, its `+++ b/<path>` header names it (`+++ /dev/null` a deleted
     * one, whose hunks add no line), and each `@@ -a,b +c,d @@` hunk header adds `d` lines from
     * `c`, one when `d` is absent, none when it is zero. The diff covers the whole tree so that a
     * renamed file keeps only the lines its content changed.
     *
     * Only the first `+++ ` line of a file is its header: after it, one is an added line whose
     * content starts with `++ `, as `++ $count;` does.
     *
     * @return array<string, list<int>> name in the `+++` header => lines
     */
    private static function addedLinesByFile(string $diff): array
    {
        $lines = [];
        $file = null;

        foreach (explode("\n", $diff) as $diffLine) {
            if (str_starts_with($diffLine, 'diff --git ')) {
                $file = null;
            }

            if ($file === null && str_starts_with($diffLine, '+++ ')) {
                $file = substr($diffLine, 4);
            }

            if (preg_match('/^@@ -\d+(?:,\d+)? \+(\d+)(?:,(\d+))? @@/', $diffLine, $hunk) !== 1) {
                continue;
            }

            // A hunk without its count is one line: that group comes last, so the match leaves it out.
            foreach (self::hunkLines((int) $hunk[1], (int) ($hunk[2] ?? 1)) as $line) {
                $lines[$file][] = $line;
            }
        }

        return $lines;
    }

    /** @return list<int> the lines of a hunk, from its first one */
    private static function hunkLines(int $start, int $count): array
    {
        $lines = [];

        for ($line = $start; $line < $start + $count; $line++) {
            $lines[] = $line;
        }

        return $lines;
    }
}
