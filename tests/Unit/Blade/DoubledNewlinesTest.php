<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Sonda\Blade\{DoubledNewlines, LineMap};

/** The lines of the compiled view of a template that start with the newline Blade writes a second time after an echo tag. */
function doubledNewlinesOf(string $template): array
{
    $compiler = new BladeCompiler(new Filesystem(), sys_get_temp_dir());
    $compile = static fn (string $source): string => $compiler->compileString($source);
    $compiled = $compile($template);

    return DoubledNewlines::of($template, $compiled, LineMap::of($template, $compiled, $compile));
}

it('finds the lines that start with the newline Blade writes a second time after an echo tag, before inline HTML', function (string $template, array $lines): void {
    expect(doubledNewlinesOf($template))->toBe($lines);
})->with([
    'an escaped echo, text on the next line' => ["<p>\n{{ \$flag }}\n</p>\n", [3 => 3]],
    'a raw echo' => ["<p>\n{!! \$flag !!}\n</p>\n", [3 => 3]],
    'a triple echo' => ["{{{ \$flag }}}\nx\n", [2 => 2]],
    'blank lines between' => ["{{ \$a }}\n\n  \nx\n", [2 => 2]],
    'an echo whose closing Blade takes up to its line' => ["{{ \$a\n}}\nx\n", [2 => 2]],
    'Windows newlines' => ["{{ \$a }}\r\n\r\nx\r\n", [2 => 2]],
    'two echoes' => ["{{ \$a }}\nx\n{{ \$b }}\ny\n", [2 => 2, 5 => 5]],
    'a lone carriage return on the line of the echo' => ["<p>\r{{ \$a }}\n\n\rx\n", [3 => 3]],
    'lone carriage returns before the text' => ["{{ \$a }}\n\r\rx", [2 => 2]],
    'an echo past a comment' => ["{{-- c --}}\n<p>x</p>\n{{ \$a }}\ny\n", [4 => 4]],
    'an echo past a comment of two lines' => ["{{-- a\nb --}}\n<p>x</p>\n{{ \$a }}\ny\n", [4 => 4]],
    'an echo past two comments of two lines' => ["{{-- a\nb --}}\n{{-- c\nd --}}\n{{ \$a }}\nx\n", [4 => 4]],
    'an echo of a decrement' => ["{{ \$a--}}\nx\n", [2 => 2]],
    'a comment of two lines between the echo and the text' => ["{{ \$a }}\n\n{{-- multi\nline --}}\n\nx\n", [2 => 2]],
    'two comments of two lines between the echo and the text' => ["{{ \$a }}\n{{-- a\nb --}}\n{{-- c\nd --}}\nx\n", [2 => 2]],
    'a comment that ends on the line of the text' => ["{{ \$a }}\n{{-- a\nb --}}x\n", [2 => 2]],
    'a comment between the echo and its newline' => ["{{ \$a }}{{-- c --}}\n\nx\n", [2 => 2]],
    'a comment of two lines between a raw echo and its Windows newline' => ["{!! \$a !!}{{-- c\r\nd --}}\r\nx\r\n", [2 => 2]],
    'a comment a verbatim block keeps, before an echo' => ["@verbatim\n{{-- a\nb --}}\n@endverbatim\n{{ \$a }}\nx\n", [6 => 6]],
]);

it('finds no such line where Blade writes the newline once', function (string $template): void {
    expect(doubledNewlinesOf($template))->toBe([]);
})->with([
    'text on the line of the echo' => ["{{ \$a }} x\n"],
    'blanks before the newline' => ["{{ \$a }}  \nx\n"],
    'an echo at the end' => ["x\n{{ \$a }}\n"],
    'an echo before blanks alone' => ["{{ \$a }}\n\n"],
    'an include' => ["@include('part')\n\n<p>x</p>\n"],
    'a yield' => ["<body>\n    @yield('content')\n\n    <footer>x</footer>\n</body>\n"],
    'json' => ["@json(\$a)\n\n<p>x</p>\n"],
    'an echo of a PHP block' => ["@php echo 1; @endphp\n\n<p>x</p>\n"],
    'an echo of raw PHP' => ["<?php echo 1; ?>\n\n<p>x</p>\n"],
    'a template that starts with a newline' => ["\nx\n"],
    'a directive' => ["@if (\$a)\n\nx\n@endif\n"],
    'a comment' => ["{{-- header --}}\n<div>x</div>\n"],
    'a comment with Windows newlines' => ["{{-- header --}}\r\n<div>x</div>\r\n"],
    'a comment in a directive' => ["@if (\$a)\n{{-- c --}}\n<p>x</p>\n@endif\n"],
    'the end of a comment of two lines' => ["@php echo 1; @endphp\n{{-- a\nb --}}\n<p>x</p>\n"],
    'a comment after an include' => ["@include('part')\n{{-- c --}}\n<p>x</p>\n"],
    'a comment with an echo in it' => ["@php echo 1; @endphp\n{{-- {{ \$a }}\n{{ \$b }} --}}\n<p>x</p>\n"],
    'two comments of two lines, one before the construct' => ["{{-- a\nb --}}\n@json(\$a)\n{{-- c\nd --}}\n<p>x</p>\n"],
    'a comment of two lines before a block of PHP' => ["@json(\$a)\n{{-- a\nb --}}\n<p>x</p>\n@php \$b = 1; @endphp\n"],
    'blanks between the echo and a comment' => ["{{ \$a }} {{-- c --}}\nx\n"],
    'a verbatim block' => ["@verbatim\n<p>{{ x }}</p>\n@endverbatim\n"],
    'a verbatim block in a directive' => ["@if (\$a)\n@verbatim\n<p>{{ x }}</p>\n@endverbatim\n@endif\n"],
    'a string of PHP code whose text past an interpolation starts with a newline' => ["@php \$x = \"{\$a}\ny\"; @endphp\n"],
]);

it('tells none where the line map takes the text of the HTML before the start of the template', function (): void {
    expect(DoubledNewlines::of("x\n", "<?php echo 1; ?>\n\nx\n", [1 => 1, 2 => 1, 3 => 1, 4 => 1]))->toBe([]);
});
