<?php

declare(strict_types=1);

use Sonda\Pattern;

it('replaces every match of the pattern', function (): void {
    expect(Pattern::replace('/[^\n]/', ' ', "ab\ncd"))->toBe("  \n  ")
        ->and(Pattern::replace('/x/', 'y', 'abc'))->toBe('abc');
});

it('stops on a pattern that fails on the subject, instead of giving an empty text', function (): void {
    $limits = [ini_get('pcre.jit'), ini_get('pcre.backtrack_limit')];
    // Without the JIT, PCRE counts its backtracking, and this pattern backtracks without end.
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1');

    try {
        expect(fn (): string => Pattern::replace('/(?:\D+|<\d+>)*[!?]/', '', 'foobar foobar foobar'))
            ->toThrow(RuntimeException::class, 'The pattern /(?:\D+|<\d+>)*[!?]/ failed: Backtrack limit exhausted.');
    } finally {
        ini_set('pcre.jit', (string) $limits[0]);
        ini_set('pcre.backtrack_limit', (string) $limits[1]);
    }
});
