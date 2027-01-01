<?php

declare(strict_types=1);

namespace Sonda\Blade;

use PhpToken;
use Sonda\Pattern;

use function preg_match, str_replace, str_starts_with;

/**
 * The lines of a compiled view that start with the newline Blade writes a second time after an echo
 * tag (`{{ }}`, `{!! !!}`, `{{{ }}}`): one for the closing tag to eat, so the inline HTML there
 * starts with a newline the template has not. Blade writes no such newline after the other
 * constructs it compiles to an echo (`@include`, `@yield`, `@json`, `@php echo`, `<?php echo`),
 * whose code alone tells none of them from a raw echo: the template does. Inline HTML that starts
 * with newlines, `n` of them before its text, starts with that second newline where the template
 * line `n` lines before the line of its text ends with the closing tag of an echo, right before its
 * newline; otherwise that template line is the first of those newlines: an empty line or the
 * opening of a block (`@verbatim`), which Blade compiles to nothing there. Those are the lines of
 * the template without its comments (`{{-- --}}`), which Blade removes before it compiles an echo,
 * with the line breaks inside them. The template counts its lines by line feed, as the line map
 * does, and the compiled code as PHP does, where a lone carriage return ends a line too. A line map
 * that takes the text before the start of the template tells none.
 */
final class DoubledNewlines
{
    /** The closing tag of an echo at the end of a line, before the carriage return of a Windows newline. */
    private const string ECHO_END = '/(?:\}\}|!!\})\r?$/';

    /** A Blade comment, or a block Blade keeps as it stands before it removes the comments, those inside it included. */
    private const string COMMENT_PATTERN = '/' . RawBlock::PATTERN . '|\{\{--.*?--\}\}/s';

    /** What stands for a line break of a comment, to tell the line of the template past it. */
    private const string COMMENT_BREAK = "\0";

    /**
     * @param array<int, int> $lineMap compiled line => template line (see LineMap)
     *
     * @return array<int, int> the compiled lines, each keyed by itself
     */
    public static function of(string $template, string $compiled, array $lineMap): array
    {
        $templateLines = self::linesWithoutComments($template);
        $lines = [];

        foreach (PhpToken::tokenize($compiled) as $token) {
            $blanks = self::leadingBlanks($token);

            if ($blanks === null) {
                continue;
            }

            $textLine = $token->line + substr_count(Pattern::replace('/\r\n?/', "\n", $blanks), "\n");
            $linesBefore = array_values(array_filter($templateLines, static fn (int $templateLine): bool => $templateLine < $lineMap[$textLine], ARRAY_FILTER_USE_KEY));
            // Where the template line the blanks start on is among them: the end of the line of the construct before the blanks.
            $index = count($linesBefore) - substr_count($blanks, "\n");

            if (! isset($linesBefore[$index]) || preg_match(self::ECHO_END, $linesBefore[$index]) !== 1) {
                continue;
            }

            $lines[$token->line] = $token->line;
        }

        return $lines;
    }

    /**
     * The lines of the template once Blade removes its comments: a comment of several lines makes one
     * of the lines around it.
     *
     * @return array<int, string> each by the last line of the template it takes
     */
    private static function linesWithoutComments(string $template): array
    {
        preg_match_all(self::COMMENT_PATTERN, $template, $matches, PREG_OFFSET_CAPTURE);

        foreach (array_reverse($matches[0]) as [$comment, $offset]) {
            if (! str_starts_with($comment, '{{--')) {
                continue;
            }

            $template = substr_replace($template, str_repeat(self::COMMENT_BREAK, substr_count($comment, "\n")), $offset, strlen($comment));
        }

        $lines = [];
        $lastLine = 0;

        foreach (explode("\n", $template) as $line) {
            $lastLine += 1 + substr_count($line, self::COMMENT_BREAK);
            $lines[$lastLine] = str_replace(self::COMMENT_BREAK, '', $line);
        }

        return $lines;
    }

    /** The newlines and blanks inline HTML starts with before its text, if it starts with a newline and holds text; null otherwise. */
    private static function leadingBlanks(PhpToken $token): ?string
    {
        if (! $token->is(T_INLINE_HTML) || preg_match('/^\r?\n\s*+(?=\S)/', $token->text, $blanks) !== 1) {
            return null;
        }

        return $blanks[0];
    }
}
