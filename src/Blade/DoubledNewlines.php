<?php

declare(strict_types=1);

namespace Sonda\Blade;

use PhpToken;
use Sonda\Pattern;

use function preg_match;

/**
 * The lines of a compiled view that start with the newline Blade writes a second time after an
 * echo tag (`{{ }}`, `{!! !!}`, `{{{ }}}`): one for the closing tag to eat, so the inline HTML
 * there starts with a newline the template has not. Blade writes no such newline after the other
 * constructs it compiles to an echo (`@include`, `@yield`, `@json`, `@php echo`, `<?php echo`),
 * whose code alone tells none of them from a raw echo: the template does. Inline HTML that starts
 * with newlines, `n` of them before its text, starts with that second newline where the template
 * line `n` lines before the line of its text ends with the closing tag of an echo, right before
 * its newline; otherwise that template line is the first of those newlines: an empty line, a
 * comment (`{{-- --}}`) or the opening of a block (`@verbatim`), which Blade compiles to nothing
 * there. The template counts its lines by line feed, as the line map does, and the compiled code
 * as PHP does, where a lone carriage return ends a line too. A line map that takes the text before
 * the start of the template tells none.
 */
final class DoubledNewlines
{
    /** The closing tag of an echo at the end of a line, before the carriage return of a Windows newline: not that of a comment. */
    private const string ECHO_END = '/(?:(?<!--)\}\}|!!\})\r?$/';

    /**
     * @param array<int, int> $lineMap compiled line => template line (see LineMap)
     *
     * @return array<int, int> the compiled lines, each keyed by itself
     */
    public static function of(string $template, string $compiled, array $lineMap): array
    {
        $templateLines = explode("\n", $template);
        $lines = [];

        foreach (PhpToken::tokenize($compiled) as $token) {
            $blanks = self::leadingBlanks($token);

            if ($blanks === '') {
                continue;
            }

            $textLine = $token->line + substr_count(Pattern::replace('/\r\n?/', "\n", $blanks), "\n");
            // The template line the blanks start on, the end of the line of the construct before them.
            $templateLine = $lineMap[$textLine] - substr_count($blanks, "\n");

            if ($templateLine < 1 || preg_match(self::ECHO_END, $templateLines[$templateLine - 1]) !== 1) {
                continue;
            }

            $lines[$token->line] = $token->line;
        }

        return $lines;
    }

    /** The newlines and blanks inline HTML starts with before its text, if it starts with a newline and holds text; none otherwise. */
    private static function leadingBlanks(PhpToken $token): string
    {
        if (! $token->is(T_INLINE_HTML) || preg_match('/^\r?\n\s*+(?=\S)/', $token->text, $blanks) !== 1) {
            return '';
        }

        return $blanks[0];
    }
}
