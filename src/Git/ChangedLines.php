<?php

declare(strict_types=1);

namespace Sonda\Git;

use function preg_match, str_starts_with, substr;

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
     * no external diff nor text conversion, every file as text (a `-diff` or `binary` attribute
     * would print `Binary files differ` instead of its lines), renames found, and the new path under
     * `b/`. It runs at the top level, as the listings do, so the path is from there whatever
     * `diff.relative` says.
     */
    private const array DIFF = ['diff', '--no-color', '--no-ext-diff', '--no-textconv', '--text', '--find-renames', '--dst-prefix=b/'];

    /** @return array<string, list<int>|null> real path => changed lines, sorted by path */
    public static function since(string $repository, string $reference): array
    {
        $changes = ChangedFiles::since($repository, $reference);
        $hunks = self::addedLinesByFile(Git::run($changes->root, [...self::DIFF, $changes->base]));
        $lines = [];

        foreach (self::phpFiles($changes->root, $changes->changed) as $relative => $path) {
            $lines[$path] = $hunks['b/' . $relative] ?? [];
        }

        foreach (self::phpFiles($changes->root, $changes->untracked) as $path) {
            $lines[$path] = null;
        }

        ksort($lines);

        return $lines;
    }

    /**
     * The PHP files of a listing that still exist, by their path in the listing, which is relative
     * to the top level. A link is left out: its real path is its target's, whose lines its own
     * diff (the target's path, as one line) would take the place of; the target comes through its
     * own entry when it changed. The real path is spelled as the directories list it, as the
     * source files are: git lists a name precomposed on macOS, which may keep it decomposed.
     *
     * @param list<string> $listing
     *
     * @return array<string, string> relative path => real path
     */
    private static function phpFiles(string $root, array $listing): array
    {
        $files = [];
        $listedPath = ListedPath::onDisk();

        foreach ($listing as $relative) {
            $entry = $root . '/' . $relative;
            $path = realpath($entry);

            // A deleted file has no real path.
            if ($path === false || is_link($entry) || ! str_ends_with($path, '.php')) {
                continue;
            }

            $files[$relative] = $listedPath->of($path);
        }

        return $files;
    }

    /**
     * The lines of the new version that a diff added or replaced, by file: each file starts with
     * `diff --git`, its `+++ b/<path>` header names it (`+++ /dev/null` a deleted one, whose hunks
     * add no line), and each `@@ -a,b +c,d @@` hunk header starts the count of the new version at
     * `c`. The count walks the lines of the hunk, as the `+c,d` range would take in the lines of
     * context the configuration may ask for (`diff.context`, `diff.interHunkContext`, the
     * `--unified` of `GIT_DIFF_OPTS`). The diff covers the whole tree so that a renamed file keeps
     * only the lines its content changed.
     *
     * Outside a hunk, a `+++ ` line is a header; within one, it is an added line whose content
     * starts with `++ `, as `++ $count;` does.
     *
     * @return array<string, list<int>> name in the `+++` header => lines
     */
    private static function addedLinesByFile(string $diff): array
    {
        $lines = [];
        $file = null;
        // The line of the new version that the next line of the hunk stands for; null outside a hunk.
        $next = null;

        foreach (explode("\n", $diff) as $diffLine) {
            if (str_starts_with($diffLine, 'diff --git ')) {
                $next = null;

                continue;
            }

            if ($next === null && str_starts_with($diffLine, '+++ ')) {
                $file = self::headerName(substr($diffLine, 4));

                continue;
            }

            if (preg_match('/^@@ -\d+(?:,\d+)? \+(\d+)(?:,\d+)? @@/', $diffLine, $hunk) === 1) {
                $next = (int) $hunk[1];

                continue;
            }

            // Outside a hunk, the other lines are headers: `---`, `index`, `rename from` and the like.
            if ($next === null) {
                continue;
            }

            if (str_starts_with($diffLine, '+')) {
                $lines[$file][] = $next;
            }

            $next += self::newLinesOf($diffLine);
        }

        return $lines;
    }

    /** How many lines of the new version a line of a hunk stands for: one or none. */
    private static function newLinesOf(string $hunkLine): int
    {
        // A removed line is no line of the new version, nor is the note that a side ends without a newline.
        if (str_starts_with($hunkLine, '-') || str_starts_with($hunkLine, '\\')) {
            return 0;
        }

        // An added line or one of context, which `diff.suppressBlankEmpty` prints empty when it is blank.
        return 1;
    }

    /**
     * The name a `+++` header gives, as the listings give it: git quotes it, C style, when it holds a
     * byte it escapes (a non-ASCII one, unless `core.quotePath` is off), and ends it with a tab when
     * it holds a space.
     */
    private static function headerName(string $header): string
    {
        $name = rtrim($header, "\t");

        // A quoted name is a string literal of C: `\"` and `\\` stand for themselves within it, `\303` for a byte.
        if (preg_match('/^"(.*)"$/', $name, $quoted) !== 1) {
            return $name;
        }

        return stripcslashes($quoted[1]);
    }
}
