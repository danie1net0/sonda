<?php

declare(strict_types=1);

namespace Sonda\Blade;

use PhpToken;
use Sonda\{Edit, Pattern, SourceEditor};

use function max, substr, trim;

/**
 * The copy of a compiled view that php-code-coverage analyses in place of the template: the same
 * lines, so the line map holds, shaped as PHP that tells the report what the template cannot.
 *
 * - The whole view becomes the function `view`, the unit the report counts branches by: the probes
 *   of the view carry that name, and php-code-coverage counts the branches of declared functions only.
 * - `use` statements, which cannot sit inside a function, are blanked; they run no code.
 * - Inline HTML loses the blanks it ends in, the indentation of the directive that follows it, and
 *   those it starts with before a newline, left after the directive before it.
 * - Inline HTML ending in a newline gets `<?php ?>` before it, so the next line is not taken as
 *   part of the HTML statement: an `@endif` line stays non-executable instead of never covered.
 * - The copy has at least as many lines as the template, so the function spans every template line:
 *   the newlines it lacks go in the PHP block that closes the function, where no statement holds them.
 * - The function opening adds no line: its `?>` takes a newline after it, which still counts.
 * - A view that ends in PHP mode closes the function in a PHP block of its own, past a trailing
 *   `//` comment or a statement with no `;`.
 * - A view that runs nothing, empty or of blanks and comments alone, gets an empty copy.
 */
final class AnalysisCopy
{
    private const string OPENING = '<?php function ' . ViewInstrumenter::FUNCTION . '() { ?>';

    public static function of(string $compiled, string $template): string
    {
        $tokens = PhpToken::tokenize($compiled);

        // A view of blanks, comments and the tags around them runs nothing and prints nothing a test
        // could miss: with no function in its copy, not even the closing brace of the function is a
        // line to cover.
        if (array_all($tokens, self::isInert(...))) {
            return '';
        }

        $code = SourceEditor::apply($compiled, self::edits($compiled, $tokens));
        $inHtml = $tokens[count($tokens) - 1]->is([T_INLINE_HTML, T_CLOSE_TAG]);

        return self::OPENING . self::closed($code, ($inHtml ? '' : '?>') . '<?php ' . self::padding($code, $template) . '} ?>');
    }

    /** A blank, a comment, a PHP tag that prints nothing, or inline HTML of blanks alone. */
    private static function isInert(PhpToken $token): bool
    {
        return $token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG]) || ($token->is(T_INLINE_HTML) && trim($token->text) === '');
    }

    /**
     * The edits that shape the compiled view: the end of every inline HTML, and blanks over the
     * `use` statements, which only count outside every brace.
     *
     * @param array<PhpToken> $tokens
     *
     * @return list<Edit>
     */
    private static function edits(string $compiled, array $tokens): array
    {
        $edits = [];
        $depth = 0;

        for ($index = 0, $count = count($tokens); $index < $count; $index++) {
            $token = $tokens[$index];

            if ($token->is(T_INLINE_HTML)) {
                $edits[] = self::html($token);

                continue;
            }

            if ($token->is(T_USE) && $depth === 0 && ! self::closesOver($tokens, $index)) {
                $end = self::statementEnd($tokens, $index);
                $edits[] = self::blank($compiled, $token->pos, $tokens[$end]);
                $index = $end;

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

        return $edits;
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
     * The index of the token that ends a `use` statement: its `;`, or the closing tag that ends it.
     *
     * @param array<PhpToken> $tokens
     */
    private static function statementEnd(array $tokens, int $index): int
    {
        // A `use` at the top of the file holds no `;` before its own: its braces group names.
        while (! $tokens[$index]->is([';', T_CLOSE_TAG])) {
            $index++;
        }

        return $index;
    }

    /** Blanks a statement from its first byte through its `;` (up to, not over, a closing tag), keeping its newlines. */
    private static function blank(string $code, int $start, PhpToken $end): Edit
    {
        $length = ($end->is(';') ? $end->pos + 1 : $end->pos) - $start;

        return Edit::opening($start, Pattern::replace('/[^\r\n]/', ' ', substr($code, $start, $length)), $length);
    }

    /**
     * Inline HTML, reshaped: the blanks it starts with before a newline and those it ends in left
     * out, and `<?php ?>` before the newline that then ends it. The blanks print nothing a test
     * could miss. Those it ends in would be HTML of their own on the line of the directive they
     * indent: executable, or dead after an `@break`. Those after a directive (`@empty `) would
     * keep the closing tag from taking the newline, so the HTML would start on the line of the
     * directive, which would take the executable line of the HTML lines under it.
     */
    private static function html(PhpToken $token): Edit
    {
        $body = rtrim(Pattern::replace('/^[ \t]+(?=\r?\n)/', '', $token->text), " \t");
        $newline = self::trailingNewline($body);
        $tag = $newline === '' ? '' : '<?php ?>';

        return Edit::opening($token->pos, substr($body, 0, strlen($body) - strlen($newline)) . $tag . $newline, strlen($token->text));
    }

    /** The newline that ends the text: `\r\n`, `\n`, or none. */
    private static function trailingNewline(string $text): string
    {
        if (str_ends_with($text, "\r\n")) {
            return "\r\n";
        }

        return str_ends_with($text, "\n") ? "\n" : '';
    }

    /**
     * The newlines the code lacks to have the lines of the template. They go in the PHP block that
     * closes the function: after inline HTML, they would extend its statement, which would then
     * reach lines the compiled view does not have.
     */
    private static function padding(string $code, string $template): string
    {
        $missing = substr_count($template, "\n") - substr_count($code, "\n");

        return str_repeat("\n", max(0, $missing));
    }

    /** The code with the function closed before its final newline, so no line is added. */
    private static function closed(string $code, string $closing): string
    {
        $newline = self::trailingNewline($code);

        return substr($code, 0, strlen($code) - strlen($newline)) . $closing . $newline;
    }
}
