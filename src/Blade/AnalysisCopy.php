<?php

declare(strict_types=1);

namespace Sonda\Blade;

use PhpToken;
use Sonda\{Edit, Pattern, SourceEditor};

use function max, str_starts_with, substr;

/**
 * The copy of a compiled view that php-code-coverage analyses in place of the template: the same
 * lines, so the line map holds, shaped as PHP that tells the report what the template cannot.
 *
 * - The whole view becomes the function `view`, the unit the report counts branches by: the probes
 *   of the view carry that name, and php-code-coverage counts the branches of declared functions only.
 * - `use` statements, which cannot sit inside a function, are blanked; they run no code.
 * - Inline HTML ending in a newline gets `<?php ?>` before it, so the next line is not taken as
 *   part of the HTML statement: an `@endif` line stays non-executable instead of never covered.
 * - The copy has at least as many lines as the template, so the function spans every template line.
 * - An empty view gets an empty copy.
 */
final class AnalysisCopy
{
    private const string OPENING = '<?php function ' . ViewInstrumenter::FUNCTION . '() { ?>';

    public static function of(string $compiled, string $template): string
    {
        // An empty view runs nothing: with no function in its copy, it has no line to cover.
        if ($compiled === '') {
            return '';
        }

        $tokens = PhpToken::tokenize($compiled);
        $edits = [];
        $depth = 0;

        for ($index = 0, $count = count($tokens); $index < $count; $index++) {
            $token = $tokens[$index];

            if ($token->is(T_INLINE_HTML) && self::trailingNewline($token->text) !== '') {
                $newline = self::trailingNewline($token->text);
                $edits[] = Edit::opening($token->pos + strlen($token->text) - strlen($newline), '<?php ?>');

                continue;
            }

            if ($token->is(T_USE) && $depth === 0 && ! self::closesOver($tokens, $index)) {
                $index = self::blank($compiled, $tokens, $index, $edits);

                continue;
            }

            if ($token->is(['{', T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;

                continue;
            }

            if ($token->is('}')) {
                $depth--;
            }
        }

        $code = self::padded(SourceEditor::apply($compiled, $edits), $template);
        $inHtml = $tokens[count($tokens) - 1]->is([T_INLINE_HTML, T_CLOSE_TAG]);

        return self::opening($code) . self::closed($code, $inHtml ? '<?php } ?>' : ' }');
    }

    /**
     * `function () use ($x)` is a closure capturing variables, not a statement.
     *
     * The walk back skips whitespace and comments only. It stops at the opening tag, which
     * `isIgnorable()` would skip too, and which always comes before a `use`, since that is PHP
     * code: a `use` first in its PHP block is a statement, whatever the HTML before the tag holds,
     * a lone `)` included.
     *
     * @param array<PhpToken> $tokens
     */
    private static function closesOver(array $tokens, int $index): bool
    {
        $previous = $index - 1;

        while ($tokens[$previous]->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
            $previous--;
        }

        return $tokens[$previous]->is(')');
    }

    /**
     * Blanks a `use` statement up to its `;` (or the closing tag that ends it), keeping its newlines.
     *
     * @param array<PhpToken> $tokens
     * @param list<Edit>      $edits
     *
     * @return int the index of the token that ends the statement
     */
    private static function blank(string $code, array $tokens, int $index, array &$edits): int
    {
        $start = $tokens[$index]->pos;

        // A `use` at the top of the file holds no `;` before its own: its braces group names.
        while (! $tokens[$index]->is([';', T_CLOSE_TAG])) {
            $index++;
        }

        $end = $tokens[$index]->is(';') ? $tokens[$index]->pos + 1 : $tokens[$index]->pos;
        $edits[] = Edit::opening($start, Pattern::replace('/[^\r\n]/', ' ', substr($code, $start, $end - $start)), $end - $start);

        return $index;
    }

    /** The newline that ends the text: `\r\n`, `\n`, or none. */
    private static function trailingNewline(string $text): string
    {
        if (str_ends_with($text, "\r\n")) {
            return "\r\n";
        }

        return str_ends_with($text, "\n") ? "\n" : '';
    }

    /** Newlines appended until the code has the lines of the template. */
    private static function padded(string $code, string $template): string
    {
        $missing = substr_count($template, "\n") - substr_count($code, "\n");

        return $code . str_repeat("\n", max(0, $missing));
    }

    /** The function opening, with one more newline when the code starts with one: `?>` eats it. */
    private static function opening(string $code): string
    {
        return self::OPENING . (str_starts_with($code, "\n") || str_starts_with($code, "\r\n") ? "\n" : '');
    }

    /** The code with the function closed before its final newline, so no line is added. */
    private static function closed(string $code, string $closing): string
    {
        $newline = self::trailingNewline($code);

        return substr($code, 0, strlen($code) - strlen($newline)) . $closing . $newline;
    }
}
