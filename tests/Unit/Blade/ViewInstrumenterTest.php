<?php

declare(strict_types=1);

use Sonda\Probe;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Sonda\Blade\{AnalysisCopy, ViewInstrumenter};
use Sonda\{Hits, Instrumenter};

it('instruments the compiled code of a view and keeps the way back to the template', function (): void {
    $root = TemporaryDirectory::create();
    $view = $root . '/home.blade.php';
    file_put_contents($view, "<h1>Home</h1>\n@if (\$show)\n    {{ \$title }}\n@endif\n");
    $compiler = new BladeCompiler(new Filesystem(), $root . '/compiled');
    $compile = static fn (string $template): string => $compiler->compileString($template);

    $result = new ViewInstrumenter(new Instrumenter())->instrument($view, $root . '/compiled/home.php', 'vid', $compile);

    $template = (string) file_get_contents($view);

    expect($result->analysisCode)->toBe(AnalysisCopy::of($compile($template), $template))
        ->toStartWith('<?php function view() { ?>')
        ->and($result->code)->toContain('\\' . Hits::class . "::\$current['vid']")
        ->and($result->probes)->not->toBe([])
        ->and(array_unique(array_map(static fn (Probe $probe): string => $probe->functionName, $result->probes)))->toBe([ViewInstrumenter::FUNCTION])
        ->and($result->lineMap)->toBe([1 => 1, 2 => 2, 3 => 3, 4 => 3, 5 => 4, 6 => 4]);
});

it('counts inline HTML right after an echo past the newline Blade writes twice after an echo tag, which the template has not, and on the line PHP prints it after the other echoes, which Blade writes no newline after', function (string $template, array $lines): void {
    // The template written in PHP: PCOV counts no line of `<p>x</p>` past a blank line, `ECHO` on that blank line.
    $root = TemporaryDirectory::create();
    $view = $root . '/view.blade.php';
    file_put_contents($view, $template);
    $compiler = new BladeCompiler(new Filesystem(), $root . '/compiled');

    $result = new ViewInstrumenter(new Instrumenter())->instrument($view, $root . '/compiled/view.php', 'vid', static fn (string $source): string => $compiler->compileString($source));

    expect(array_values(array_map(static fn (Probe $probe): ?int => $probe->line, $result->probes)))->toBe($lines);
})->with([
    'an escaped echo, its text past that newline' => ["<p>\n{{ \$flag }}\n</p>\n", [1, 2, 4]],
    'a raw echo' => ["<p>\n{!! \$flag !!}\n</p>\n", [1, 2, 4]],
    'a triple echo' => ["<p>\n{{{ \$flag }}}\n</p>\n", [1, 2, 4]],
    'an escaped echo, a blank line of the template past that newline' => ["{{ \$a }}\n\nx\n", [1, 3]],
    'an escaped echo whose closing Blade takes up to its line' => ["{{ \$a\n}}\nx\n", [1, 3]],
    'an escaped echo and its Windows newline' => ["{{ \$a }}\r\n\r\nx\r\n", [1, 3]],
    'an escaped echo, its text on its line' => ["{{ \$a }} x\n", [1, 1]],
    'an escaped echo, a comment of two lines before the text' => ["{{ \$a }}\n\n{{-- multi\nline --}}\n\nx\n", [1, 3]],
    'an escaped echo, a comment before its newline' => ["{{ \$a }}{{-- c --}}\n\nx\n", [1, 3]],
    'an include' => ["@include('part')\n\n<p>x</p>\n", [1, 2]],
    'a yield' => ["<body>\n    @yield('content')\n\n    <footer>x</footer>\n</body>\n", [1, 2, 3]],
    'a stack' => ["@stack('s')\n\n<p>x</p>\n", [1, 2]],
    'json' => ["@json(\$a)\n\n<p>x</p>\n", [1, 2]],
    'an echo of a PHP block' => ["@php echo 1; @endphp\n\n<p>x</p>\n", [1, 2]],
    'an echo of raw PHP' => ["<?php echo 1; ?>\n\n<p>x</p>\n", [1, 2]],
]);

it('gives no line to a `@switch` on a variable, past the blanks before it: PHP compiles nothing there', function (string $before): void {
    // PCOV: `ECHO` on the line the text or the blanks start on, then `CASE` on the line of the `@case`; no data on the line of the `@switch`.
    $root = TemporaryDirectory::create();
    $view = $root . '/view.blade.php';
    file_put_contents($view, "{$before}\n    \n@switch(\$n)\n@case(1)\none\n@break\n@endswitch\n");
    $compiler = new BladeCompiler(new Filesystem(), $root . '/compiled');
    $compiler->directive('money', static fn (string $expression): string => "<?php echo number_format({$expression}, 2); ?>");

    $result = new ViewInstrumenter(new Instrumenter())->instrument($view, $root . '/compiled/view.php', 'vid', static fn (string $source): string => $compiler->compileString($source));
    $compiledLines = array_filter(array_column($result->probes, 'line'));
    $templateLines = array_map(static fn (int $line): int => $result->lineMap[$line], $compiledLines);

    expect($templateLines)->not->toContain(3)
        ->and($templateLines)->toContain(1, 4, 5, 6);
})->with([
    'past a directive that echoes' => ['@money($n)'],
    'past two directives that echo' => ['@json($n)@money($n)'],
    'past an echo' => ['{{ $n }}'],
    'past text' => ['text'],
]);
