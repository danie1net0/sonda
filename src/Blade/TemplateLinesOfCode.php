<?php

declare(strict_types=1);

namespace Sonda\Blade;

use function str_replace, str_starts_with;

/**
 * The lines of code of a Blade template, as php-code-coverage counts those of a PHP file: every
 * line, the lines a Blade comment takes and the others. The report counts a view by its template,
 * not by the analysis copy of its compiled code, which has as many lines as the compiled PHP.
 */
final class TemplateLinesOfCode
{
    /**
     * A Blade comment, or a block Blade keeps as it stands before it removes the comments, those
     * inside it included: `@verbatim` (text) or `@php` (code).
     */
    private const string COMMENT_PATTERN = '/(?<!@)@verbatim.*?@endverbatim|(?<!@)@php.*?@endphp|\{\{--.*?--\}\}/s';

    /** @return array{linesOfCode: positive-int, commentLinesOfCode: non-negative-int, nonCommentLinesOfCode: non-negative-int} */
    public static function of(string $template): array
    {
        // A lone carriage return ends a line too, as PHP counts the lines of the compiled view.
        $text = str_replace(["\r\n", "\r"], "\n", $template);
        $linesOfCode = substr_count($text, "\n") + 1;
        $commentLinesOfCode = self::commentLines($text);
        /** @var non-negative-int $nonCommentLinesOfCode a comment line is a line of the template */
        $nonCommentLinesOfCode = $linesOfCode - $commentLinesOfCode;
        $counts = [];
        $counts['linesOfCode'] = $linesOfCode;
        $counts['commentLinesOfCode'] = $commentLinesOfCode;
        $counts['nonCommentLinesOfCode'] = $nonCommentLinesOfCode;

        return $counts;
    }

    /**
     * How many lines a Blade comment takes, each line once however many comments it holds: none
     * inside a `@verbatim` or `@php` block, which Blade keeps as it stands.
     *
     * @return non-negative-int
     */
    private static function commentLines(string $text): int
    {
        preg_match_all(self::COMMENT_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE);
        $lines = [];

        foreach ($matches[0] as [$comment, $offset]) {
            if (! str_starts_with($comment, '{{--')) {
                continue;
            }

            // The line of the comment, counted from zero: the line breaks before it.
            $firstLine = substr_count($text, "\n", length: $offset);
            $lines = [...$lines, ...range($firstLine, $firstLine + substr_count($comment, "\n"))];
        }

        return count(array_unique($lines));
    }
}
