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
 * line `n` lines before the line of its text holds the echo tag; otherwise that template line is
 * the first of those newlines, an empty line: with blanks on it, the HTML would start with them. A
 * line map that takes the text before the start of the template tells none.
 */
final class DoubledNewlines
{
    /**
     * @param array<int, int> $lineMap compiled line => template line (see LineMap)
     *
     * @return array<int, int> the compiled lines, each keyed by itself
     */
    public static function of(string $template, string $compiled, array $lineMap): array
    {
        $templateLines = explode("\n", Pattern::replace('/\r\n?/', "\n", $template));
        $lines = [];

        foreach (PhpToken::tokenize($compiled) as $token) {
            $newlines = self::leadingNewlines($token);

            if ($newlines === 0 || ($templateLines[$lineMap[$token->line + $newlines] - $newlines - 1] ?? '') === '') {
                continue;
            }

            $lines[$token->line] = $token->line;
        }

        return $lines;
    }

    /** How many newlines inline HTML starts with before its text, if it starts with one and holds text; none otherwise. */
    private static function leadingNewlines(PhpToken $token): int
    {
        if (! $token->is(T_INLINE_HTML) || preg_match('/^\r?\n\s*+\S/', $token->text, $blanks) !== 1) {
            return 0;
        }

        return substr_count(Pattern::replace('/\r\n?/', "\n", $blanks[0]), "\n");
    }
}
