<?php

declare(strict_types=1);

namespace Sonda\Blade;

use Sonda\Pattern;
use Throwable;

use function max, preg_match, str_contains, str_replace, substr, trim;

/**
 * Which line of a Blade template each line of its compiled PHP comes from.
 *
 * Blade keeps the literal text of a template and replaces each construct (directive, echo,
 * component tag) by PHP, sometimes several lines of it, so the compiled line numbers drift. A
 * marker inserted before every construct survives compilation as text: compiling the marked
 * template once more tells, for each compiled line, the line of the construct on it. A compiled
 * line without a marker is literal text or the rest of a multi-line construct. The compiled lines
 * between two markers line up by their text with the template lines between the two constructs,
 * by the shortest edit between them, so a line of the PHP a directive expands to (the `}` of
 * `@props`) takes no line of the text after it that only reads the same; a line lined up takes
 * its template line while that is past the last line mapped. Otherwise, while the last line mapped
 * is still a line of the last construct marked, it takes the line after it: Blade keeps the line
 * breaks of an echo and of the arguments of a directive, so the compiled lines of the construct
 * go line by line as the same code written in PHP would. Past the construct it takes the last
 * line mapped. Only a marker takes the map back to an earlier line: one that names the line of a
 * construct Blade compiled out of the order of the template, as `@extends`, whose layout renders in
 * a footer at the end of the compiled code. A marker inside its arguments, as a PHP comment, goes
 * along with them to the footer.
 *
 * A component tag gets one marker, at its start, and none inside it: the compiler reads the
 * attributes of the tag, and a marker among them (before `{{ $attributes }}` or `@class`) breaks
 * the tag, which then compiles to other lines. Its own lines end at that line: Blade compiles the
 * tag to lines of its own, not to the lines of its attributes, and none of them lines up with the
 * text of the tag, which the compiled component repeats as it stands (a multi-line attribute
 * value). A comment, which Blade removes with its line breaks, and `@props`, which it expands to
 * lines of its own, go the same way. Only a tag Blade compiles is a component tag: a namespaced XML
 * element (`<v:roundrect>`) or a prefix without its precompiler stays text once compiled, and the
 * constructs inside it get their own markers, as inside a custom HTML element. A block Blade keeps
 * as it stands (`@php`, `@verbatim`) is one construct, which keeps its line breaks: Blade stores it
 * before it compiles anything, so a comment opener or `@props` inside it is none.
 *
 * The two compilations are lined up by their text without the markers, not by line number: a
 * construct that a marker still changes moves no line around it. Its own compiled lines take no
 * marker when their count changed, and go line by line when it did not; either way every line
 * maps to a line of the template.
 */
final class LineMap
{
    /** The first line of a construct, the last line Blade keeps of it and the line its text lines up after. */
    private const string MARKER = '|---SONDA:%d-%d-%d---|';

    private const string MARKER_PATTERN = '/\|---SONDA:(\d+)-(\d+)-(\d+)---\|/';

    /** The start of a tag that may be a component, `<x-`, `<x:` or a prefix such as `livewire:`, before its name. */
    private const string COMPONENT_START = '<\s*(?=x[-:]|\w+:)';

    /** The start of a tag with a prefix, opening or closing, up to the end of its name. */
    private const string TAG_START = '<\s*\/?\s*[a-zA-Z]\w*[-:][\w\-:.]*+';

    /**
     * An opening component tag up to its `>`, which a quoted value, an echo or parentheses may hold.
     * The parentheses end at their own closing one, past those inside a quoted string or a PHP
     * comment, as Blade counts them with the PHP tokenizer. A custom HTML element is no component
     * tag: Blade compiles it as text, so the constructs inside it get their own markers.
     */
    private const string COMPONENT_TAG = self::COMPONENT_START . '[a-zA-Z]\w*[-:][\w\-:.]*+'
        . '(?:"[^"]*"|\'[^\']*\'|\{\{.*?\}\}|\{!!.*?!!\}|(?<parentheses>\((?:\'(?:[^\'\\\\]|\\\\.)*+\'|"(?:[^"\\\\]|\\\\.)*+"|\/\*.*?\*\/|(?:\/\/|#)[^\n]*+|[^()\'"\/#]++|\/|(?&parentheses))*+\))|[^>"\'{(]++|[{(])*+>?';

    /**
     * A block Blade keeps as it stands (`@php`, `@verbatim`) up to its end, a comment up to its own
     * end, past an echo inside it, an echo up to its end, a directive and its arguments, a whole
     * component tag or the start of another tag with a prefix: matching the block or the component
     * tag whole leaves what is inside it without a construct of its own. Blade stores the blocks
     * before it compiles anything, so a comment opener inside one is no comment. Only the tags start
     * with `<`. An escaped echo or directive (`@{{`, `@@if`) is matched with its escape, as Blade
     * matches it, so the marker goes before the escape: between the two `@` of a directive, it would
     * make the marked compilation compile the directive that the real one keeps as text. A directive
     * name may hold a namespace (`@money::sum`), as Blade's own pattern and its custom directives allow.
     */
    private const string CONSTRUCT_PATTERN = '/' . RawBlock::PATTERN . '|@?\{\{--.*?--\}\}|@?\{\{(?:.*?\}\})?|@?\{!!(?:.*?!!\})?|\B@@?\w+(?:::\w+)?(?:[ \t]*(?&parentheses))?|'
        . self::COMPONENT_TAG . '|' . self::TAG_START . '/s';

    /** The constructs Blade compiles to lines of their own: a tag, a comment and `@props`. */
    private const string OWN_LINES_PATTERN = '/^(?:<|@?\{\{--|@props\b)/';

    /** How many lines two lists may differ in before they are no longer lined up by the shortest edit between them. */
    private const int MAX_EDITS = 500;

    /**
     * @param callable(string): string $compile the Blade compiler, from template to PHP
     *
     * @return array<int, int> compiled line => template line
     */
    public static function of(string $template, string $compiled, callable $compile): array
    {
        $compiledLines = self::lines($compiled);
        $markers = self::markers($compiledLines, self::markedCompilation($template, $compile));
        $sameText = self::sameTextLines($compiledLines, $markers, array_map(trim(...), explode("\n", $template)));
        $map = [];
        $templateLine = 1;
        $constructEnd = $templateLine;

        foreach (array_keys($compiledLines) as $index) {
            $number = $index + 1;

            if (isset($markers[$index])) {
                [$templateLine, $constructEnd] = $markers[$index];
                $map[$number] = $templateLine;

                continue;
            }

            $templateLine = self::sameTextFrom($sameText, $index, $templateLine) ?? self::nextOf($templateLine, $constructEnd) ?? $templateLine;
            $map[$number] = $templateLine;
        }

        return $map;
    }

    /**
     * The lines of compiled PHP as PHP counts them: a lone carriage return ends a line too, so the
     * line numbers of the probes and of the analysis are those of the list.
     *
     * @return list<string>
     */
    private static function lines(string $code): array
    {
        return explode("\n", str_replace(["\r\n", "\r"], "\n", $code));
    }

    /** The line after the one given while it is still a line of the construct; none past its last line. */
    private static function nextOf(int $templateLine, int $constructEnd): ?int
    {
        if ($templateLine >= $constructEnd) {
            return null;
        }

        return $templateLine + 1;
    }

    /**
     * The template line with the same text as the compiled line, while it is past the last line
     * mapped; none otherwise.
     *
     * @param array<int, int> $sameText compiled index => template line
     */
    private static function sameTextFrom(array $sameText, int $index, int $lastLine): ?int
    {
        if (! isset($sameText[$index]) || $sameText[$index] <= $lastLine) {
            return null;
        }

        return $sameText[$index];
    }

    /**
     * For the compiled lines without a marker, the template line with the same text between the
     * construct marked before them and the next one: from the line after the first line of the
     * construct before them (after its last line, for one compiled to lines of its own) to the first
     * line of the next one, included; past the last marker, up to the end of the template. An empty
     * line has no text to line up.
     *
     * @param list<string> $compiledLines
     * @param array<int, array{int, int, int}> $markers
     * @param list<string> $templateLines trimmed
     *
     * @return array<int, int> compiled index => template line
     */
    private static function sameTextLines(array $compiledLines, array $markers, array $templateLines): array
    {
        $sameText = [];
        $between = [];
        $textAfter = 0;

        foreach ($compiledLines as $index => $line) {
            if (isset($markers[$index])) {
                $sameText += self::lineUpText($between, $templateLines, $textAfter, $markers[$index][0]);
                $between = [];
                $textAfter = $markers[$index][2];

                continue;
            }

            $text = trim($line);

            if ($text !== '') {
                $between[$index] = $text;
            }
        }

        return $sameText + self::lineUpText($between, $templateLines, $textAfter, count($templateLines));
    }

    /**
     * The template line, from the one after the line given to the last one, with the text of each
     * compiled line: the lines both share by the shortest edit between them or, when they differ in more lines
     * than it compares, the first line with the same text past the last one found.
     *
     * @param array<int, string> $between compiled index => trimmed text
     * @param list<string> $templateLines trimmed
     *
     * @return array<int, int> compiled index => template line
     */
    private static function lineUpText(array $between, array $templateLines, int $textAfter, int $lastLine): array
    {
        $texts = array_values($between);
        $window = array_slice($templateLines, $textAfter, max(0, $lastLine - $textAfter));
        $compiledIndexes = array_keys($between);
        $lined = [];

        foreach (self::sharedLines($texts, $window) ?: self::firstSameText($texts, $window) as $textIndex => $windowIndex) {
            $lined[$compiledIndexes[$textIndex]] = $textAfter + 1 + $windowIndex;
        }

        return $lined;
    }

    /**
     * For each text of the first list, the first line of the second one with the same text past
     * the last one found.
     *
     * @param list<string> $texts
     * @param list<string> $lines
     *
     * @return array<int, int> index in the first list => index in the second
     */
    private static function firstSameText(array $texts, array $lines): array
    {
        $found = [];
        $next = 0;

        foreach ($texts as $index => $text) {
            $line = array_search($text, array_slice($lines, $next, null, true), true);

            if ($line === false) {
                continue;
            }

            $found[$index] = $line;
            $next = $line + 1;
        }

        return $found;
    }

    /**
     * The compiled marked template, line by line; no line when it does not compile.
     *
     * @param callable(string): string $compile
     *
     * @return list<string>
     */
    private static function markedCompilation(string $template, callable $compile): array
    {
        try {
            return self::lines(self::compiledMarked($template, $compile));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * The template compiled with a marker before each construct. A tag marked whole as a component
     * that Blade keeps as text (a namespaced XML element such as `<v:roundrect>`, a prefix without
     * its precompiler) still follows its marker once compiled: the template is then marked and
     * compiled again with that tag as text, so the constructs inside it get their own markers, until
     * no other tag stays text (one inside such a tag only shows once the tag is text).
     *
     * @param callable(string): string $compile
     */
    private static function compiledMarked(string $template, callable $compile): string
    {
        $textTags = [];

        do {
            $known = $textTags;
            $constructs = self::constructs($template, $textTags);
            $compiled = $compile(self::mark($template, $constructs));
            $textTags += self::textTags($template, $constructs, $compiled);
        } while ($textTags !== $known);

        return $compiled;
    }

    /**
     * Each construct of the template, by its offset. A component tag at one of the offsets of text
     * tags given is text: only its start, the one given, is a construct, and the constructs inside it
     * are found too.
     *
     * @param array<int, string> $textTags offset => start of the tag
     *
     * @return array<int, string> offset => construct
     */
    private static function constructs(string $template, array $textTags): array
    {
        $constructs = [];
        $offset = 0;

        while (preg_match(self::CONSTRUCT_PATTERN, $template, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$construct, $start] = $match[0];
            $constructs[$start] = $textTags[$start] ?? $construct;
            $offset = $start + strlen($constructs[$start]);
        }

        return $constructs;
    }

    /** The start of a tag, up to the end of its name. */
    private static function tagStart(string $tag): string
    {
        return Pattern::replace('/^(' . self::TAG_START . ').*/s', '$1', $tag);
    }

    /**
     * The component tags that the marked compilation keeps as text, each still right after its
     * marker, by their offset, with their start up to the end of their name.
     *
     * @param array<int, string> $constructs offset => construct
     *
     * @return array<int, string> offset => start of the tag
     */
    private static function textTags(string $template, array $constructs, string $markedCompilation): array
    {
        $textTags = [];

        foreach ($constructs as $offset => $construct) {
            if (preg_match('/^' . self::COMPONENT_START . '/', $construct) !== 1) {
                continue;
            }

            $start = self::tagStart($construct);

            if (str_contains($markedCompilation, self::markerAt($template, $offset, $construct) . $start)) {
                $textTags[$offset] = $start;
            }
        }

        return $textTags;
    }

    /**
     * For each compiled line whose matching line of the marked compilation has markers, the template
     * line of the construct the line comes from, and the last line of the construct of the last
     * marker, which goes on past the line, with the line after which the text that follows it lines up.
     *
     * @param list<string> $compiledLines
     * @param list<string> $markedLines
     *
     * @return array<int, array{int, int, int}> compiled index => [template line, last line of the construct, line the text lines up after]
     */
    private static function markers(array $compiledLines, array $markedLines): array
    {
        $unmarkedLines = array_map(static fn (string $line): string => Pattern::replace(self::MARKER_PATTERN, '', $line), $markedLines);
        $markers = [];

        foreach (self::lineUp($compiledLines, $unmarkedLines) as $compiledIndex => $markedIndex) {
            if (preg_match_all(self::MARKER_PATTERN, $markedLines[$markedIndex], $matches, PREG_SET_ORDER) > 0) {
                $markers[$compiledIndex] = [self::firstLine($matches), (int) $matches[count($matches) - 1][2], (int) $matches[count($matches) - 1][3]];
            }
        }

        return $markers;
    }

    /**
     * The template line of the construct a compiled line comes from: the line the first marker on it
     * names, past each construct compiled to lines of its own that goes on past its first line (its
     * text lines up after another line than its first) while another marker follows it. Blade removes
     * a comment with its line breaks and compiles a slot tag to one line: the construct after it,
     * which starts on its last line, is the code of the line.
     *
     * @param list<array{string, numeric-string, numeric-string, numeric-string}> $matches the markers on the line, one at least, each with its three lines
     */
    private static function firstLine(array $matches): int
    {
        $index = 0;

        while ($index < count($matches) - 1 && $matches[$index][3] !== $matches[$index][1]) {
            $index++;
        }

        return (int) $matches[$index][1];
    }

    /**
     * Which line of the second list each line of the first one is. The lines both share, in
     * order, match; a run of other lines between two shared ones matches line by line when both
     * sides have as many lines, and stays unmatched otherwise.
     *
     * @param list<string> $from
     * @param list<string> $to
     *
     * @return array<int, int> index in the first list => index in the second
     */
    private static function lineUp(array $from, array $to): array
    {
        $shared = self::sharedLines($from, $to);
        $shared[count($from)] = count($to);
        $lined = [];
        $previousFrom = -1;
        $previousTo = -1;

        foreach ($shared as $fromIndex => $toIndex) {
            $run = $fromIndex - $previousFrom - 1;

            if ($run === $toIndex - $previousTo - 1) {
                for ($offset = 1; $offset <= $run; $offset++) {
                    $lined[$previousFrom + $offset] = $previousTo + $offset;
                }
            }

            $lined[$fromIndex] = $toIndex;
            $previousFrom = $fromIndex;
            $previousTo = $toIndex;
        }

        unset($lined[count($from)]);

        return $lined;
    }

    /**
     * The lines both lists share, in order, by the shortest edit between them (Myers), as index
     * in the first list => index in the second; none when the edit takes more than MAX_EDITS lines.
     *
     * @param list<string> $from
     * @param list<string> $to
     *
     * @return array<int, int>
     */
    private static function sharedLines(array $from, array $to): array
    {
        $trace = self::editTrace($from, $to);
        $shared = [];
        $fromIndex = count($from);
        $toIndex = count($to);

        for ($edits = count($trace) - 1; $edits >= 0; $edits--) {
            $previousDiagonal = self::previousDiagonal($trace[$edits], $fromIndex - $toIndex, $edits);
            $previousFrom = $trace[$edits][$previousDiagonal];
            $previousTo = $previousFrom - $previousDiagonal;

            while ($fromIndex > $previousFrom && $toIndex > $previousTo) {
                $fromIndex--;
                $toIndex--;
                $shared[$fromIndex] = $toIndex;
            }

            $fromIndex = $previousFrom;
            $toIndex = $previousTo;
        }

        ksort($shared);

        return $shared;
    }

    /**
     * How far along the first list the shortest path on each diagonal gets, before each number of
     * edits, up to the edit that reaches the end of both lists; nothing past MAX_EDITS edits.
     *
     * @param list<string> $from
     * @param list<string> $to
     *
     * @return list<array<int, int>> diagonal (index in the first list less index in the second) => index in the first list
     */
    private static function editTrace(array $from, array $to): array
    {
        $fromCount = count($from);
        $toCount = count($to);
        $furthest = [1 => 0];
        $trace = [];

        for ($edits = 0; $edits <= self::MAX_EDITS; $edits++) {
            $trace[] = $furthest;

            for ($diagonal = -$edits; $diagonal <= $edits; $diagonal += 2) {
                $fromIndex = self::pathStart($furthest, $diagonal, $edits);
                $toIndex = $fromIndex - $diagonal;

                while ($fromIndex < $fromCount && $toIndex < $toCount && $from[$fromIndex] === $to[$toIndex]) {
                    $fromIndex++;
                    $toIndex++;
                }

                $furthest[$diagonal] = $fromIndex;

                if ($fromIndex >= $fromCount && $toIndex >= $toCount) {
                    return $trace;
                }
            }
        }

        return [];
    }

    /**
     * The diagonal the shortest path to this one comes from, one edit before: from above (a line
     * only in the second list) or from the left (a line only in the first one).
     *
     * @param array<int, int> $furthest
     */
    private static function previousDiagonal(array $furthest, int $diagonal, int $edits): int
    {
        if (self::comesFromAbove($furthest, $diagonal, $edits)) {
            return $diagonal + 1;
        }

        return $diagonal - 1;
    }

    /**
     * How far along the first list the path on the diagonal gets with this edit, before the lines
     * both lists share: as far as the diagonal above, or one line past the diagonal on the left.
     *
     * @param array<int, int> $furthest
     */
    private static function pathStart(array $furthest, int $diagonal, int $edits): int
    {
        if (self::comesFromAbove($furthest, $diagonal, $edits)) {
            return $furthest[$diagonal + 1];
        }

        return $furthest[$diagonal - 1] + 1;
    }

    /**
     * Whether the shortest path to the diagonal comes from the diagonal above: always on the lowest
     * diagonal, never on the highest, and otherwise when the path above got further along the first
     * list than the one on the left (on a tie the left one, one line further, wins).
     *
     * @param array<int, int> $furthest
     */
    private static function comesFromAbove(array $furthest, int $diagonal, int $edits): bool
    {
        return $diagonal === -$edits || ($diagonal !== $edits && $furthest[$diagonal - 1] < $furthest[$diagonal + 1]);
    }

    /**
     * The template with a marker before each construct given, from the end so offsets hold.
     *
     * @param array<int, string> $constructs offset => construct
     */
    private static function mark(string $template, array $constructs): string
    {
        foreach (array_reverse($constructs, true) as $offset => $construct) {
            $marker = self::markerAt($template, $offset, $construct);
            $template = substr($template, 0, $offset) . $marker . self::withFooterMarker($construct, $marker) . substr($template, $offset + strlen($construct));
        }

        return $template;
    }

    /**
     * The construct with its marker inside its arguments too, as a PHP comment, when it is `@extends`
     * or `@extendsFirst`: Blade compiles those to a footer at the end of the compiled code, which only
     * a marker inside their arguments goes along with.
     */
    private static function withFooterMarker(string $construct, string $marker): string
    {
        return Pattern::replace('/^@extends(?:First)?[ \t]*\(\K/', '/*' . $marker . '*/', $construct);
    }

    /**
     * The marker of a construct at the offset given: its first line, the last line Blade keeps of it
     * and the line after which the compiled lines line up with the text of the template. Blade keeps
     * the line breaks of an echo and of the arguments of a directive: the construct goes on to its
     * last line, and the text after its first line may line up. It compiles a tag, a comment and
     * `@props` to lines of its own, which keep none of those of the construct: the construct ends on
     * its first line, and no compiled line lines up with its own text, which the compiled code of a
     * component repeats as it stands.
     */
    private static function markerAt(string $template, int $offset, string $construct): string
    {
        $line = substr_count($template, "\n", 0, $offset) + 1;
        $lastLine = $line + substr_count($construct, "\n");

        if (preg_match(self::OWN_LINES_PATTERN, $construct) === 1) {
            return sprintf(self::MARKER, $line, $line, $lastLine);
        }

        return sprintf(self::MARKER, $line, $lastLine, $line);
    }
}
