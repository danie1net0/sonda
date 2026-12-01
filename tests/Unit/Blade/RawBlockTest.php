<?php

declare(strict_types=1);

use Sonda\Blade\RawBlock;

it('matches a @verbatim or @php block up to its own end, over lines, and no escaped one', function (string $template, array $blocks): void {
    preg_match_all('/' . RawBlock::PATTERN . '/s', $template, $matches);

    expect($matches[0])->toBe($blocks);
})->with([
    'a @verbatim block' => ["a @verbatim{{ \$b }}@endverbatim c @endverbatim", ['@verbatim{{ $b }}@endverbatim']],
    'a @php block over lines' => ["@php\n    \$a = 1;\n@endphp\n@php \$b = 2; @endphp", ["@php\n    \$a = 1;\n@endphp", '@php $b = 2; @endphp']],
    'an escaped block' => ['@@verbatim {{ $a }} @endverbatim @@php $b @endphp', []],
    'a block without its end' => ['@verbatim {{ $a }} @php $b', []],
]);
