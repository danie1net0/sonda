<?php

declare(strict_types=1);

use Sonda\Blade\TemplateLinesOfCode;

it('counts the lines of a template, those of its Blade comments and the others', function (string $template, array $expected): void {
    expect(TemplateLinesOfCode::of($template))->toBe($expected);
})->with([
    'no comment' => ["<p>{{ \$a }}</p>\n@if (\$b)\n    yes\n@endif\n", ['linesOfCode' => 5, 'commentLinesOfCode' => 0, 'nonCommentLinesOfCode' => 5]],
    'a comment over three lines after the first' => ["<p>\n{{-- one\n    two\nthree --}}\n<p>", ['linesOfCode' => 5, 'commentLinesOfCode' => 3, 'nonCommentLinesOfCode' => 2]],
    'two comments on a line and one on the next, the lines once' => ["{{-- a --}} <p> {{-- b --}}\n{{-- c\n--}}\n<p>", ['linesOfCode' => 4, 'commentLinesOfCode' => 3, 'nonCommentLinesOfCode' => 1]],
    'a comment that ends where the next starts' => ["{{-- a\n--}}{{-- b --}}\n<p>", ['linesOfCode' => 3, 'commentLinesOfCode' => 2, 'nonCommentLinesOfCode' => 1]],
    'carriage returns' => ["<p>\r\n{{-- a\rb --}}\r\n<p>", ['linesOfCode' => 4, 'commentLinesOfCode' => 2, 'nonCommentLinesOfCode' => 2]],
    'an empty template' => ['', ['linesOfCode' => 1, 'commentLinesOfCode' => 0, 'nonCommentLinesOfCode' => 1]],
    'an unclosed comment' => ["{{-- a\n<p>", ['linesOfCode' => 2, 'commentLinesOfCode' => 0, 'nonCommentLinesOfCode' => 2]],
    'a comment inside @verbatim, which Blade keeps as text, and one after it' => ["@verbatim\n{{-- a\nb --}}\n@endverbatim\n{{-- c --}}", ['linesOfCode' => 5, 'commentLinesOfCode' => 1, 'nonCommentLinesOfCode' => 4]],
    'a comment inside a @php block, which Blade keeps as code' => ["@php\n\$a = '{{-- b --}}';\n@endphp\n", ['linesOfCode' => 4, 'commentLinesOfCode' => 0, 'nonCommentLinesOfCode' => 4]],
    'a comment after an escaped @@verbatim and an escaped @@php' => ["@@verbatim @@php {{-- a --}} @endverbatim @endphp", ['linesOfCode' => 1, 'commentLinesOfCode' => 1, 'nonCommentLinesOfCode' => 0]],
]);
