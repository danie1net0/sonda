<?php

declare(strict_types=1);

namespace Sonda\Blade;

use Sonda\Pattern;
use Throwable;

use function str_replace, str_starts_with, substr, trim;

/**
 * Which line of a Blade template each line of its compiled PHP comes from.
 *
 * Blade keeps the literal text of a template and replaces each construct (directive, echo,
 * component tag) by PHP, sometimes several lines of it, so the compiled line numbers drift. A
 * marker inserted before every construct survives compilation as text: compiling the marked
 * template once more tells, for each compiled line, the line of the construct on it. A compiled
 * line without a marker is literal text or the rest of a multi-line construct: it takes the
 * next template line with the same text, each line once. Otherwise, while the last line mapped
 * is still a line of the last construct marked, it takes the line after it: Blade keeps the line
 * breaks of an echo and of the arguments of a directive, so the compiled lines of the construct
 * go line by line as the same code written in PHP would. Past the construct it takes the last
 * line mapped.
 *
 * A component tag gets one marker, at its start, and none inside it: the compiler reads the
 * attributes of the tag, and a marker among them (before `{{ $attributes }}` or `@class`) breaks
 * the tag, which then compiles to other lines. Its own lines end at that line: Blade compiles the
 * tag to lines of its own, not to the lines of its attributes.
 *
 * The two compilations are lined up by their text without the markers, not by line number: a
 * construct that a marker still changes moves no line around it. Its own compiled lines take no
 * marker when their count changed, and go line by line when it did not; either way every line
 * maps to a line of the template.
 */
final class LineMap
{
    /** The first and the last line of a construct. */
    private const string MARKER = '|---SONDA:%d-%d---|';

    private const string MARKER_PATTERN = '/\|---SONDA:(\d+)-(\d+)---\|/';

    /**
     * An opening component tag (`<x-`, `<x:` or a prefix such as `livewire:`) up to its `>`, which a
     * quoted value, an echo or parentheses may hold. The parentheses end at their own closing one,
     * past those inside a quoted string, as Blade counts them with the PHP tokenizer. A custom HTML element is no component tag: Blade
     * compiles it as text, so the constructs inside it get their own markers.
     */
    private const string COMPONENT_TAG = '<\s*(?=x[-:]|\w+:)[a-zA-Z]\w*[-:][\w\-:.]*+'
        . '(?:"[^"]*"|\'[^\']*\'|\{\{.*?\}\}|\{!!.*?!!\}|(?<parentheses>\((?:\'(?:[^\'\\\\]|\\\\.)*+\'|"(?:[^"\\\\]|\\\\.)*+"|[^()\'"]++|(?&parentheses))*+\))|[^>"\'{(]++|[{(])*+>?';

    /**
     * An echo up to its end, a directive and its arguments, a whole component tag or the start of
     * another tag with a prefix: matching the component tag whole leaves its attributes without a
     * construct of their own. Only the tags start with `<`. An escaped echo or directive (`@{{`,
     * `@@if`) is matched with its escape, as Blade matches it, so the marker goes before the escape:
     * between the two `@` of a directive, it would make the marked compilation compile the directive
     * that the real one keeps as text. A directive name may hold a namespace (`@money::sum`), as
     * Blade's own pattern and its custom directives allow.
     */
    private const string CONSTRUCT_PATTERN = '/@?\{\{(?:.*?\}\})?|@?\{!!(?:.*?!!\})?|\B@@?\w+(?:::\w+)?(?:[ \t]*(?&parentheses))?|'
        . self::COMPONENT_TAG . '|<\s*\/?\s*[a-zA-Z]\w*[-:][\w\-:.]*/s';

    /** How many lines the markers may add or change before the compilations are no longer lined up by text. */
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
        $templateLines = array_map(trim(...), explode("\n", $template));
        $map = [];
        $templateLine = 1;
        $constructEnd = $templateLine;
        $floor = 1;

        foreach ($compiledLines as $index => $line) {
            $number = $index + 1;

            if (isset($markers[$index])) {
                [$templateLine, $constructEnd] = $markers[$index];
                $floor = $templateLine + 1;
                $map[$number] = $templateLine;

                continue;
            }

            if (($found = self::sameTextFrom($templateLines, $floor, trim($line)) ?? self::nextOf($templateLine, $constructEnd)) !== null) {
                $templateLine = $found;
                $floor = $found + 1;
            }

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
     * The first template line, from one on, with the text given; none for an empty text.
     *
     * @param list<string> $templateLines trimmed
     */
    private static function sameTextFrom(array $templateLines, int $from, string $text): ?int
    {
        if ($text === '') {
            return null;
        }

        foreach (array_slice($templateLines, $from - 1, null, true) as $index => $templateText) {
            if ($templateText === $text) {
                return $index + 1;
            }
        }

        return null;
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
            return self::lines($compile(self::mark($template)));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * For each compiled line whose matching line of the marked compilation has markers, the template
     * line the first marker names and the last line of the construct of the last one, which goes on
     * past the line.
     *
     * @param list<string> $compiledLines
     * @param list<string> $markedLines
     *
     * @return array<int, array{int, int}> compiled index => [template line, last line of the construct]
     */
    private static function markers(array $compiledLines, array $markedLines): array
    {
        $unmarkedLines = array_map(static fn (string $line): string => Pattern::replace(self::MARKER_PATTERN, '', $line), $markedLines);
        $markers = [];

        foreach (self::lineUp($compiledLines, $unmarkedLines) as $compiledIndex => $markedIndex) {
            if (preg_match_all(self::MARKER_PATTERN, $markedLines[$markedIndex], $matches, PREG_SET_ORDER) > 0) {
                $markers[$compiledIndex] = [(int) $matches[0][1], (int) $matches[count($matches) - 1][2]];
            }
        }

        return $markers;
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
     * The template with a marker before each construct, naming its first line and the last line Blade
     * keeps of it, from the end so offsets hold.
     */
    private static function mark(string $template): string
    {
        preg_match_all(self::CONSTRUCT_PATTERN, $template, $matches, PREG_OFFSET_CAPTURE);

        foreach (array_reverse($matches[0]) as [$construct, $offset]) {
            $line = substr_count($template, "\n", 0, $offset) + 1;
            $template = substr($template, 0, $offset) . sprintf(self::MARKER, $line, self::lastLine($construct, $line)) . substr($template, $offset);
        }

        return $template;
    }

    /**
     * The last line Blade keeps of a construct that starts on the line given: that of the end of an
     * echo or of the arguments of a directive, and the first one for a tag, which it compiles to
     * lines of its own.
     */
    private static function lastLine(string $construct, int $line): int
    {
        if (str_starts_with($construct, '<')) {
            return $line;
        }

        return $line + substr_count($construct, "\n");
    }
}
