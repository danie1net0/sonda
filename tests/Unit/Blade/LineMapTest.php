<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\View\Factory;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Component;
use Sonda\Blade\{LineMap, ViewInstrumenter};
use Sonda\{Hits, InstrumentationCache, Instrumenter, Pattern, Run};
use Sonda\Report\{CoverageBuilder, Uncovered};

/** A class component for the component tags of the templates. */
final class LineMapCard extends Component
{
    public function __construct(public string $title = '')
    {
    }

    public function render(): string
    {
        return '';
    }
}

function bladeCompiler(): BladeCompiler
{
    $compiler = new BladeCompiler(new Filesystem(), TemporaryDirectory::create());
    // A directive that compiles to three lines of PHP, as a component tag does.
    $compiler->directive('spread', static fn (): string => "<?php\n\$spread = 1;\n\$spread++;\n?>");

    return $compiler;
}

/** @return array<int, int> template line of each compiled line that contains the text */
function linesContaining(string $compiled, array $map, string $text): array
{
    $lines = [];

    foreach (explode("\n", $compiled) as $index => $line) {
        if (str_contains($line, $text)) {
            $lines[$index + 1] = $map[$index + 1];
        }
    }

    return $lines;
}

/** The template with a marker before each construct, each component tag marked whole. */
function markedTemplate(string $template): string
{
    $constructs = new ReflectionMethod(LineMap::class, 'constructs')->invoke(null, $template, []);

    return new ReflectionMethod(LineMap::class, 'mark')->invoke(null, $template, $constructs);
}

beforeEach(function (): void {
    $this->containerBefore = new ReflectionProperty(Container::class, 'instance')->getValue();
});

afterEach(function (): void {
    Container::setInstance($this->containerBefore);
});

it('maps each compiled line to the template line of the construct it comes from', function (): void {
    $compiler = bladeCompiler();
    $template = "<div>\n@if (\$show)\n    {{ \$title }}\n@endif\n@spread\n<p>after</p>\n{{-- a comment\nover two lines --}}\n@foreach (\$items as \$item)\n    <li>{{ \$item }}</li>\n@endforeach\n";
    $compiled = $compiler->compileString($template);

    $map = LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template));

    expect(count($map))->toBe(count(explode("\n", $compiled)))
        ->and(array_values(linesContaining($compiled, $map, '<div>')))->toBe([1])
        ->and(array_values(linesContaining($compiled, $map, 'if($show)')))->toBe([2])
        ->and(array_values(linesContaining($compiled, $map, 'echo e($title)')))->toBe([3])
        ->and(array_values(linesContaining($compiled, $map, 'endif')))->toBe([4])
        ->and(array_values(linesContaining($compiled, $map, '$spread')))->toBe([5, 5])
        ->and(array_values(linesContaining($compiled, $map, '<p>after</p>')))->toBe([6])
        ->and(array_values(linesContaining($compiled, $map, 'foreach($__currentLoopData')))->toBe([9])
        ->and(array_values(linesContaining($compiled, $map, '<li>')))->toBe([10])
        ->and(array_values(linesContaining($compiled, $map, 'endforeach')))->toBe([11]);
});

it('keeps the lines of a php block, which compile one to one', function (): void {
    $compiler = bladeCompiler();
    $template = "@php\n    \$a = 1;\n    \$b = 2;\n@endphp\n<span>{{ \$a + \$b }}</span>\n";
    $compiled = $compiler->compileString($template);

    $map = LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template));

    expect(array_values(linesContaining($compiled, $map, '$a = 1;')))->toBe([2])
        ->and(array_values(linesContaining($compiled, $map, '$b = 2;')))->toBe([3])
        ->and(array_values(linesContaining($compiled, $map, 'echo e($a + $b)')))->toBe([5]);
});

it('leaves a template without constructs alone and maps its lines by their text', function (): void {
    $compile = static fn (string $template): string => $template;

    expect(LineMap::of("<p>\n<p>\n\n<p>\n", "<p>\n<p>\n\n<p>\n", $compile))->toBe([1 => 1, 2 => 2, 3 => 2, 4 => 4, 5 => 4]);
});

it('looks for the text of an unmarked compiled line from the line of the last construct on, not before', function (): void {
    // Line 3 repeats line 1: after the directive on line 2, the compiled "<p>" is line 3.
    $compile = static fn (string $template): string => str_replace('@a', '<?php a(); ?>', $template);

    expect(LineMap::of("<p>\n@a\n<p>\n", "<p>\n<?php a(); ?>\n<p>\n", $compile))->toBe([1 => 1, 2 => 2, 3 => 3, 4 => 3]);
});

/** A compiler of `@a`, `@b` and `@c`, one line each, but `@b` compiles to two lines, as the marked template gives them. */
function splitCompiler(string $markedCompilation): Closure
{
    return static fn (string $template): string => str_replace(
        ['@a', '@b', '@c'],
        ['<?php a(); ?>', str_contains($template, '|---SONDA:') ? $markedCompilation : "<?php\nb(); ?>", '<?php c(); ?>'],
        $template,
    );
}

it('lines up the compilations by text, so a construct the markers change moves no line around it', function (): void {
    // Marked, `@b` compiles to one line: its two compiled lines take no marker, the lines around it keep theirs.
    $template = "@a\n@b\n@c\n";
    $compile = splitCompiler('<?php b(); ?>');

    $map = LineMap::of($template, $compile($template), $compile);

    expect($map)->toBe([1 => 1, 2 => 1, 3 => 1, 4 => 3, 5 => 3]);
});

it('lines up changed lines one by one when the markers keep their number', function (): void {
    // Marked, the first line of `@b` reads otherwise: it still takes the marker of line 2.
    $template = "@a\n@b\n@c\n";
    $compile = splitCompiler("<?php /* marked */\nb(); ?>");

    $map = LineMap::of($template, $compile($template), $compile);

    expect($map)->toBe([1 => 1, 2 => 2, 3 => 2, 4 => 3, 5 => 3]);
});

it('lines up the compilations line by line when they differ in more lines than it compares', function (): void {
    $template = str_repeat("@a\n", 300);
    $compile = static fn (string $template): string => str_contains($template, '|---SONDA:') ? str_replace('@a', 'marked', $template) : str_replace('@a', 'plain', $template);

    $map = LineMap::of($template, $compile($template), $compile);

    // 300 lines only in each compilation: past the edits it compares, the same number of lines still pair one by one.
    expect(array_values($map))->toBe([...range(1, 300), 300]);
});

it('maps the compiled lines by their text alone when the marked template does not compile', function (): void {
    $map = LineMap::of("<p>\n@a\n<p>\n", "<p>\n<?php a(); ?>\n<p>\n", static function (string $template): string {
        if (str_contains($template, '|---SONDA:')) {
            throw new RuntimeException('marked');
        }

        return "<p>\n<?php a(); ?>\n<p>\n";
    });

    expect($map)->toBe([1 => 1, 2 => 1, 3 => 3, 4 => 3]);
});

it('marks a template once per construct, including escaped echos, raw echos and component tags', function (): void {
    $compile = static fn (string $template): string => $template;
    $template = "@{{ a }} {!! b !!} <x-alert /> </x-alert> <livewire:counter />\n@if(1)@endif";

    $map = LineMap::of($template, $template, $compile);

    expect($map)->toBe([1 => 1, 2 => 2]);
    expect(LineMap::of("plain\n@if (\n    \$a\n)\nx\n@endif\n", "plain\n<?php if(\n    \$a\n): ?>\nx\n<?php endif; ?>\n", static fn (string $template): string => str_replace(['@if (', '@endif'], ['<?php if(', '<?php endif; ?>'], str_replace(")\nx", "): ?>\nx", $template))))
        ->toBe([1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6, 7 => 6]);
});

it('maps the lines of a multi-line construct one by one, up to its last line and no further', function (): void {
    $compiler = bladeCompiler();
    // The echo keeps its line breaks and adds an empty line after it; the empty line stays on the last line of the echo.
    $template = "<div>\n{{ \$records\n    ->count() }}\n</div>\n";
    $compiled = $compiler->compileString($template);

    $map = LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template));

    expect($compiled)->toBe("<div>\n<?php echo e(\$records\n    ->count()); ?>\n\n</div>\n")
        ->and($map)->toBe([1 => 1, 2 => 2, 3 => 3, 4 => 3, 5 => 4, 6 => 4]);
});

it('goes on along the construct that the last marker of a line starts', function (): void {
    $compiler = bladeCompiler();
    $template = "<p>{{ \$a }} {{ \$b\n    ? 1\n    : 2 }}</p>\n";
    $compiled = $compiler->compileString($template);

    $map = LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template));

    expect($map)->toBe([1 => 1, 2 => 2, 3 => 3, 4 => 3]);
});

it('ends an echo without its closing braces at its own line', function (): void {
    $marked = markedTemplate("{{ \$a\n{!! \$b\n@if (\$c\n");

    expect($marked)->toBe("|---SONDA:1-1-1---|{{ \$a\n|---SONDA:2-2-2---|{!! \$b\n|---SONDA:3-3-3---|@if (\$c\n");
});

it('ends a directive at the parenthesis that closes its arguments, a raw echo at its closing marks', function (): void {
    $marked = markedTemplate("@if (\$a\n    && (\$b\n    || \$c))\n{!! \$d\n!!}\n@endif");

    expect($marked)->toBe("|---SONDA:1-3-1---|@if (\$a\n    && (\$b\n    || \$c))\n|---SONDA:4-5-4---|{!! \$d\n!!}\n|---SONDA:6-6-6---|@endif");
});

it('ends the arguments of a directive at their own closing parenthesis, past the parentheses inside strings', function (): void {
    $template = <<<'BLADE'
    @if(str_starts_with($a, '('))
    {{ $b }}
    @if($c === ")\"" || $c === '\'(')
    <p>{{ rtrim($d, ')') }}</p>
    BLADE;

    $marked = markedTemplate($template);

    expect($marked)->toBe(<<<'MARKED'
    |---SONDA:1-1-1---|@if(str_starts_with($a, '('))
    |---SONDA:2-2-2---|{{ $b }}
    |---SONDA:3-3-3---|@if($c === ")\"" || $c === '\'(')
    <p>|---SONDA:4-4-4---|{{ rtrim($d, ')') }}</p>
    MARKED);
});

it('ends the arguments of a directive at their own closing parenthesis, past the parentheses inside PHP comments', function (): void {
    $template = "@if (\$a /* ( */)\n{{ \$b }}\n@if (\$c // (\n)\n{{ \$d }}\n@if (\$e # (\n)\n{{ \$f }}\n@if (\$g / 2 > (1))\n{{ \$h }}";

    expect(markedTemplate($template))->toBe(
        "|---SONDA:1-1-1---|@if (\$a /* ( */)\n|---SONDA:2-2-2---|{{ \$b }}\n"
        . "|---SONDA:3-4-3---|@if (\$c // (\n)\n|---SONDA:5-5-5---|{{ \$d }}\n"
        . "|---SONDA:6-7-6---|@if (\$e # (\n)\n|---SONDA:8-8-8---|{{ \$f }}\n"
        . "|---SONDA:9-9-9---|@if (\$g / 2 > (1))\n|---SONDA:10-10-10---|{{ \$h }}",
    );
});

it('maps the constructs after a parenthesis that a string inside a directive opens', function (): void {
    $compiler = bladeCompiler();
    $template = "<div>\n@if(str_starts_with(\$phone, '('))\n    <p>{{ \$phone }}</p>\n@endif\n@error('phone')\n    <span>{{ \$message }}</span>\n@enderror\n@if(\$show)\n    <p>{{ \$name }}</p>\n@endif\n<p>{{ rtrim(\$phone, ')') }}</p>\n</div>\n";
    $compiled = $compiler->compileString($template);

    $map = LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template));

    expect(array_values(linesContaining($compiled, $map, 'echo e($message)')))->toBe([6])
        ->and(array_values(linesContaining($compiled, $map, 'if($show)')))->toBe([8])
        ->and(array_values(linesContaining($compiled, $map, 'echo e($name)')))->toBe([9])
        ->and(array_values(linesContaining($compiled, $map, '<?php endif; ?>')))->toBe([4, 10]);
});

it('marks a namespaced directive with its arguments, as Blade compiles it', function (): void {
    $compiler = bladeCompiler();
    $compiler->directive('money::sum', static fn (string $expression): string => "<?php echo array_sum([{$expression}]); ?>");

    $template = "<div>\n@money::sum(\n    \$a,\n    \$b\n)\n<p>{{ \$x }}</p>\n</div>\n";
    $compiled = $compiler->compileString($template);

    expect(markedTemplate("@money::sum(\n    \$a\n)"))->toBe("|---SONDA:1-3-1---|@money::sum(\n    \$a\n)")
        ->and(LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template)))->toBe([1 => 1, 2 => 2, 3 => 3, 4 => 6, 5 => 7, 6 => 7]);
});

it('marks an escaped directive before both of its at signs, so the marked compilation keeps it as text too', function (): void {
    $marked = markedTemplate("<p>{{ \$a }} uses @@error('email')</p>\n@@verbatim\n");

    expect($marked)->toBe("<p>|---SONDA:1-1-1---|{{ \$a }} uses |---SONDA:1-1-1---|@@error('email')</p>\n|---SONDA:2-2-2---|@@verbatim\n");
});

it('maps the lines after an escaped directive that Blade would compile to several lines', function (): void {
    $compiler = bladeCompiler();
    $template = "@if(\$a)\n    yes\n@endif\n<p>{{ \$b }} uses @@error('email')</p>\n<p>{{ \$c }}</p>\n";
    $compiled = $compiler->compileString($template);

    expect(LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template)))
        ->toBe([1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 5]);
});

it('marks a component tag once, at its start, so its attributes still compile and no line passes the template', function (): void {
    $container = new Container();
    $container->instance(Factory::class, test()->createStub(Factory::class));
    Container::setInstance($container);
    $compiler = bladeCompiler();
    $compiler->component(LineMapCard::class, 'card');

    $template = "@if (\$show)\n  <x-card\n    {{ \$attributes }}\n    @class(['wide' => \$size > 1])\n    :title=\"\$a > \$b ? 'yes' : 'no'\"\n    data-label='{{ \$label }}'\n  />\n@endif\n<p>{{ \$after }}</p>\n";
    $compiled = $compiler->compileString($template);

    $map = LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template));

    expect(count($map))->toBe(count(explode("\n", $compiled)))
        ->and(max($map))->toBeLessThanOrEqual(substr_count($template, "\n") + 1)
        ->and(array_unique(array_values(linesContaining($compiled, $map, '$__componentOriginal'))))->toBe([2])
        ->and(array_values(linesContaining($compiled, $map, 'endif')))->toContain(8)
        ->and(array_values(linesContaining($compiled, $map, 'echo e($after)')))->toBe([9]);
});

it('keeps the compiled lines of a component tag on its line, past the attribute lines the component repeats', function (): void {
    $container = new Container();
    $container->instance(Factory::class, test()->createStub(Factory::class));
    Container::setInstance($container);
    $compiler = bladeCompiler();
    $compiler->component(LineMapCard::class, 'card');

    // The compiled component repeats the lines of the match as they stand: none of them is a line of the tag.
    $template = "<div>\n    <x-card\n        :title=\"match (true) {\n            \$a => 'warning',\n            default => 'danger',\n        }\"\n    />\n</div>\n";
    $compiled = $compiler->compileString($template);

    $map = LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template));

    expect(array_values(array_unique($map)))->toBe([1, 2, 8])
        ->and(array_values(linesContaining($compiled, $map, "default => 'danger',")))->toBe([2])
        ->and(array_values(linesContaining($compiled, $map, '</div>')))->toBe([8]);
});

it('maps the lines after a multi-line comment past its last line, not to a line inside it with the same text', function (string $template, array $expected): void {
    $compiler = bladeCompiler();
    $compiled = $compiler->compileString($template);

    expect(LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template)))->toBe($expected);
})->with([
    'a comment' => ["<h1>{{ \$title }}</h1>\n{{--\n<?php \$total = count(\$items); ?>\n<p>old</p>\n--}}\n<?php \$total = count(\$items); ?>\n<p>{{ \$total }}</p>\n", [1 => 1, 2 => 2, 3 => 6, 4 => 7, 5 => 7]],
    'a comment with an echo inside it' => ["{{-- {{ \$a }}\n<?php \$b = 1; ?>\n--}}\n<?php \$b = 1; ?>\n", [1 => 1, 2 => 4, 3 => 4]],
]);

it('marks a comment, escaped or not, up to its own end, past an echo inside it', function (): void {
    expect(markedTemplate("{{-- {{ \$a }}\nb --}}\n{{ \$c }}"))->toBe("|---SONDA:1-1-2---|{{-- {{ \$a }}\nb --}}\n|---SONDA:3-3-3---|{{ \$c }}")
        ->and(markedTemplate("@{{-- {{ \$a }}\nb --}}"))->toBe("|---SONDA:1-1-2---|@{{-- {{ \$a }}\nb --}}");
});

it('keeps the markers inside a custom HTML element, which Blade compiles as text', function (): void {
    $compiler = bladeCompiler();
    $template = "<my-button\n  label=\"{{ \$label }}\"\n>\n</my-button>\n";
    $compiled = $compiler->compileString($template);

    $map = LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template));

    expect(array_values(linesContaining($compiled, $map, 'echo e($label)')))->toBe([2]);
});

it('keeps the markers inside a namespaced XML element, which Blade compiles as text', function (): void {
    $compiler = bladeCompiler();
    $template = "<!--[if mso]>\n<v:roundrect xmlns:v=\"urn:schemas-microsoft-com:vml\"\n    href=\"{{ \$url }}\"\n    style=\"height:40px;\"\n    fillcolor=\"{{ \$color }}\">\n    <center>{{ \$label }}</center>\n</v:roundrect>\n<![endif]-->\n";
    $compiled = $compiler->compileString($template);

    $map = LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template));

    expect($map)->toBe([1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6, 7 => 7, 8 => 8, 9 => 8]);
});

it('marks a tag with a prefix that a precompiler compiles whole, as a component tag', function (): void {
    $compiler = bladeCompiler();
    // As Livewire turns its tags into a directive, the tag becomes `@spread`, but only with an echo as its title: a marker before the echo would keep it text.
    $compiler->precompiler(static fn (string $template): string => Pattern::replace('/<ui:card\s+title="\{\{ \$\w+ \}\}"\s*\/>/', '@spread', $template));

    $template = "<div>\n  <ui:card\n    title=\"{{ \$title }}\"\n  />\n</div>\n";
    $compiled = $compiler->compileString($template);

    $map = LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template));

    expect($map)->toBe([1 => 1, 2 => 2, 3 => 2, 4 => 2, 5 => 2, 6 => 5, 7 => 5]);
});

it('compiles the marked template again only while a tag it marked whole as a component stays text', function (string $template, int $compilations): void {
    $compiler = bladeCompiler();
    $count = 0;
    $compile = static function (string $template) use ($compiler, &$count): string {
        $count++;

        return $compiler->compileString($template);
    };

    LineMap::of($template, $compiler->compileString($template), $compile);

    expect($count)->toBe($compilations);
})->with([
    'no tag' => ["<p>{{ \$a }}</p>\n", 1],
    'a closing tag and a custom element, no component tag' => ["<my-button>{{ \$a }}</my-button>\n</x-card>\n", 1],
    'a namespaced XML element' => ["<o:p title=\"{{ \$a }}\"></o:p>\n", 2],
    'a namespaced XML element inside another one' => ["grep `<o:p` and\n@if(\$a)\ngrep `<w:anchorlock` too\n@endif\n", 3],
]);

it('marks the constructs after a tag that stays text, which a tag that stays text before it held', function (): void {
    $compiler = bladeCompiler();
    // Without a `>`, each tag goes on to the end of the template: the second one shows once the first one is text.
    $template = "grep `<o:p` and\n@if(\$a)\ngrep `<w:anchorlock` too\n@endif\n{{ \$b }}\n";
    $compiled = $compiler->compileString($template);

    $map = LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template));

    expect(array_values(linesContaining($compiled, $map, 'endif')))->toBe([4])
        ->and(array_values(linesContaining($compiled, $map, 'echo e($b)')))->toBe([5]);
});

it('marks again as text only the tags that stayed text, by their place in the template', function (): void {
    // Two tags with the same name: the one inside @verbatim stays text, the other one compiles.
    $container = new Container();
    $container->instance(Factory::class, test()->createStub(Factory::class));
    Container::setInstance($container);
    $compiler = bladeCompiler();
    $compiler->component(LineMapCard::class, 'card');

    $template = "@verbatim\n<x-card title=\"{{ \$a }}\" />\n@endverbatim\n<x-card\n  {{ \$attributes }}\n/>\n<p>{{ \$b }}</p>\n";
    $compiled = $compiler->compileString($template);

    $map = LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template));

    expect(array_unique(array_values(linesContaining($compiled, $map, '$__componentOriginal'))))->toBe([4])
        ->and(array_values(linesContaining($compiled, $map, 'echo e($b)')))->toBe([7]);
});

it('ends a component tag at its own closing bracket, past quotes, echos and parentheses that hold one', function (): void {
    $compile = static fn (string $template): string => $template;
    $template = "<x-a b=\"1 > 0\" c='>' {{ \$d->e }} {!! \$f->g !!} @h(\$i > (1)) { ( >\n{{ \$after }}\n";

    $markers = [];
    preg_match_all('/\\|---SONDA:(\\d+)-\\d+-\\d+---\\|/', markedTemplate($template), $markers);

    expect($markers[1])->toBe(['1', '2'])
        ->and(LineMap::of($template, $template, $compile))->toBe([1 => 1, 2 => 2, 3 => 2]);
});

it('ends an unclosed component tag at the end of the template', function (): void {
    $template = "<x-a\n{{ \$b }}";

    $markers = [];
    preg_match_all('/\\|---SONDA:(\\d+)-\\d+-\\d+---\\|/', markedTemplate($template), $markers);

    expect($markers[1])->toBe(['1']);
});

it('maps a first compiled line without a construct or a text of the template to the first line', function (): void {
    $compile = static fn (string $template): string => $template;

    expect(LineMap::of("\n<p>\n", "\n<p>\n", $compile))->toBe([1 => 1, 2 => 2, 3 => 2]);
});

it('looks for the text of a line after a construct past the line of the construct, each line once', function (): void {
    // Each `@a` compiles to its PHP and then its own text again: the second copy of line 1 is line 2.
    $compile = static fn (string $template): string => str_replace('@a', "<?php a(); ?>\n@a", $template);
    $template = "@a\n@a";

    expect(LineMap::of($template, $compile($template), $compile))->toBe([1 => 1, 2 => 2, 3 => 2, 4 => 2]);
});

it('maps the layout that @extends renders at the end of the compiled code to the line of the @extends', function (string $template, array $expected): void {
    $compiler = bladeCompiler();
    $compiled = $compiler->compileString($template);

    expect(LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template)))->toBe($expected);
})->with([
    '@extends' => ["@extends('layout')\n\n@section('content')\n    <p>{{ \$x }}</p>\n@endsection\n", [1 => 3, 2 => 4, 3 => 5, 4 => 5, 5 => 1]],
    '@extendsFirst over two lines' => ["@extendsFirst (['a',\n    'b'])\n@section('content')\n    <p>{{ \$x }}</p>\n@endsection\n", [1 => 3, 2 => 4, 3 => 5, 4 => 5, 5 => 1, 6 => 2]],
]);

it('marks the arguments of @extends and @extendsFirst too, as a PHP comment, and of no other directive', function (): void {
    expect(markedTemplate("@extends ('a')"))->toBe("|---SONDA:1-1-1---|@extends (/*|---SONDA:1-1-1---|*/'a')")
        ->and(markedTemplate("@extendsFirst(['a'])"))->toBe("|---SONDA:1-1-1---|@extendsFirst(/*|---SONDA:1-1-1---|*/['a'])")
        ->and(markedTemplate("@@extends('a') @extendsLayout('a')"))->toBe("|---SONDA:1-1-1---|@@extends('a') |---SONDA:1-1-1---|@extendsLayout('a')");
});

it('counts the lines of the marker from the first character of the template', function (): void {
    $marked = markedTemplate("\n{{ \$a }}");

    expect($marked)->toBe("\n|---SONDA:2-2-2---|{{ \$a }}");
});

it('lines up only the runs of other lines that have as many lines on both sides', function (): void {
    $lined = new ReflectionMethod(LineMap::class, 'lineUp')->invoke(null, ['p', 'a', 'b', 's', 'q'], ['p', 'c', 's', 'd', 'q']);

    expect($lined)->toBe([0 => 0, 3 => 2, 4 => 4]);
});

/** @return array{list<string>, list<string>} two lists that share one line, past as many other lines as given, on each side */
function editsApart(int $before, int $after): array
{
    $from = array_map(static fn (int $line): string => "from {$line}", range(1, $before));
    $from[] = 'shared';
    $to = ['shared', ...array_map(static fn (int $line): string => "to {$line}", range(1, $after))];
    $lists = [];
    $lists[] = $from;
    $lists[] = $to;

    return $lists;
}

it('compares the lists up to the edits it allows and no further', function (): void {
    $sharedLines = new ReflectionMethod(LineMap::class, 'sharedLines');

    expect($sharedLines->invoke(null, ...editsApart(250, 250)))->toBe([250 => 0])
        ->and($sharedLines->invoke(null, ...editsApart(250, 251)))->toBe([]);
});

it('finds the line both lists share past a line only in each of them', function (): void {
    // The shortest edit inserts "c", keeps "a" and deletes "b": three edits, against four that keep nothing.
    $shared = new ReflectionMethod(LineMap::class, 'sharedLines')->invoke(null, ['a', 'b'], ['c', 'a']);

    expect($shared)->toBe([0 => 1]);
});

/**
 * The lines and branches a template reports once compiled, instrumented and run with the data given,
 * the same as the report gives them.
 *
 * @param array<string, mixed> $data
 *
 * @return array{lines: array<int, ?list<string>>, uncovered: array<string, mixed>}
 */
function renderedCoverage(string $template, array $data): array
{
    $root = TemporaryDirectory::create();
    $view = $root . '/view.blade.php';
    file_put_contents($view, $template);
    $compiler = bladeCompiler();
    $result = new ViewInstrumenter(new Instrumenter(strict: true))->instrument($view, $root . '/view.php', 'view', static fn (string $source): string => $compiler->compileString($source));
    file_put_contents($root . '/view.php', $result->code);
    new InstrumentationCache($root . '/cache')->store('view', $result);
    $hitsBefore = Hits::$current;
    Hits::$current = [];
    renderCompiled($root . '/view.php', $data);
    $run = new Run($root . '/cache', ['view' => [$view, 'view']], Hits::$current);
    Hits::$current = $hitsBefore;
    $coverage = CoverageBuilder::build($run, [$view]);
    $rendered = [];
    $rendered['lines'] = lineTestsOf($coverage->getData())[$view];
    $rendered['uncovered'] = Uncovered::of($coverage)[$view] ?? [];

    return $rendered;
}

/** @param array<string, mixed> $data */
function renderCompiled(string $path, array $data): void
{
    ob_start();

    try {
        (static function (string $path, array $data): void {
            extract($data);

            require $path;
        })($path, $data);
    } finally {
        ob_end_clean();
    }
}

it('reports a multi-line construct on the lines the same code written in PHP has', function (string $template, string $php, array $data): void {
    expect(renderedCoverage($template, $data))->toBe(renderedCoverage($php, $data));
})->with([
    'an echo, its ternary false' => ["<p>\n{{ \$flag\n    ? 'yes'\n    : 'no' }}\n</p>\n", "<p>\n<?php echo e(\$flag\n    ? 'yes'\n    : 'no'); ?>\n</p>\n", ['flag' => false]],
    'an echo, its ternary true' => ["<p>\n{{ \$flag\n    ? 'yes'\n    : 'no' }}\n</p>\n", "<p>\n<?php echo e(\$flag\n    ? 'yes'\n    : 'no'); ?>\n</p>\n", ['flag' => true]],
    'a raw echo' => ["<p>\n{!! \$flag\n    ? 'yes'\n    : 'no' !!}\n</p>\n", "<p>\n<?php echo \$flag\n    ? 'yes'\n    : 'no'; ?>\n</p>\n", ['flag' => false]],
    'an @if over two lines, its first operand false' => ["<p>start</p>\n@if (\$flag\n    && \$other)\n    <b>in</b>\n@endif\n<p>end</p>\n", "<p>start</p>\n<?php if(\$flag\n    && \$other): ?>\n    <b>in</b>\n<?php endif; ?>\n<p>end</p>\n", ['flag' => false, 'other' => true]],
    'an @if over two lines, both operands true' => ["<p>start</p>\n@if (\$flag\n    && \$other)\n    <b>in</b>\n@endif\n<p>end</p>\n", "<p>start</p>\n<?php if(\$flag\n    && \$other): ?>\n    <b>in</b>\n<?php endif; ?>\n<p>end</p>\n", ['flag' => true, 'other' => true]],
    'an @php() over two lines' => ["@php(\$double = fn (\$value)\n    => \$value * 2)\n{{ \$double(1) }}\n", "<?php (\$double = fn (\$value)\n    => \$value * 2); ?>\n<?php echo e(\$double(1)); ?>\n", []],
    'an @php block' => ["@php\n    \$double = fn (\$value)\n        => \$flag ? \$value * 2 : \$value;\n@endphp\n{{ \$double(1) }}\n", "<?php\n    \$double = fn (\$value)\n        => \$flag ? \$value * 2 : \$value;\n?>\n<?php echo e(\$double(1)); ?>\n", ['flag' => true]],
    'an escaped directive in a branch that did not run' => ["@if(\$flag)\n    <p>{{ \$text }} uses @@error('email')</p>\n@endif\n", "<?php if(\$flag): ?>\n    <p><?php echo e(\$text); ?> uses error('email')</p>\n<?php endif; ?>\n", ['flag' => false, 'text' => 'a']],
    'a directive argument over four lines' => ["<p @class([\n    'wide' => \$flag,\n    'tall' => \$flag ? false : \$other,\n])></p>\n", "<p class=\"<?php echo \\" . Arr::class . "::toCssClasses([\n    'wide' => \$flag,\n    'tall' => \$flag ? false : \$other,\n]); ?>\"></p>\n", ['flag' => false, 'other' => true]],
]);

it('reports the last line of a multi-line echo on its own line, not on the line above', function (): void {
    // The second operand of the ternary, on line 4, ran; the first, on line 3, did not.
    expect(renderedCoverage("<p>\n{{ \$flag\n    ? 'yes'\n    : 'no' }}\n</p>\n", ['flag' => false]))->toBe([
        'lines' => [1 => ['sonda'], 2 => ['sonda'], 3 => [], 4 => ['sonda'], 5 => ['sonda']],
        'uncovered' => ['lines' => [3], 'branches' => [[3, 3]]],
    ]);
});

it('counts a lone carriage return as a compiled line, as PHP does, on the template line it is part of', function (): void {
    $compiler = bladeCompiler();
    $template = "<p>a\rb</p>\n@if(\$x)\n    yes\n@endif\n<p>end</p>\n";
    $compiled = $compiler->compileString($template);

    expect(LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template)))
        ->toBe([1 => 1, 2 => 1, 3 => 2, 4 => 3, 5 => 4, 6 => 5, 7 => 5])
        ->and(renderedCoverage($template, ['x' => false])['uncovered'])->toBe(['lines' => [3], 'branches' => [[3, 3]]]);
});

it('counts a carriage return and a newline as one compiled line', function (): void {
    $compiler = bladeCompiler();
    $template = "<p>a</p>\r\n@if(\$x)\r\n    yes\r\n@endif\r\n";
    $compiled = $compiler->compileString($template);

    expect(LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template)))
        ->toBe([1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 4]);
});

/** @param array<int, int> $map */
function isMonotonic(array $map): bool
{
    $lines = array_values($map);
    $sorted = $lines;
    sort($sorted);

    return $lines === $sorted;
}

it('keeps the lines of a multi-line directive on it, past a closing brace further down the template', function (string $template, array $expected): void {
    $compiler = bladeCompiler();
    $compiled = $compiler->compileString($template);

    $map = LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template));

    expect(array_values(array_unique(array_values(linesContaining($compiled, $map, '$__')))))->toBe([1])
        ->and(isMonotonic($map))->toBeTrue()
        ->and(array_slice($map, -count($expected), preserve_keys: false))->toBe($expected);
})->with([
    'an Alpine object after @props' => ["@props(['open' => false])\n<div x-data=\"{\n    open: false,\n    toggle() {\n        this.open = !this.open\n    }\n}\">\n    {{ \$slot }}\n</div>\n", [1, 2, 3, 4, 5, 6, 7, 8, 8, 9, 9]],
    'a style block after @props' => ["@props(['type' => 'info'])\n<div class=\"alert\">\n    {{ \$slot }}\n</div>\n<style>\n.alert {\n    color: red;\n}\n</style>\n", [1, 2, 3, 3, 4, 5, 6, 7, 8, 9, 9]],
]);

it('reports the lines of an Alpine object after @props on their own lines', function (): void {
    $template = "@props(['open' => false])\n<div x-data=\"{\n    open: false,\n    toggle() {\n        this.open = !this.open\n    }\n}\">\n    {{ \$slot }}\n</div>\n";

    expect(array_keys(renderedCoverage($template, ['slot' => 'x'])['lines']))->toBe([1, 2, 3, 4, 5, 6, 7, 8, 9]);
});

it('looks for the text of a compiled line between the construct before it and the next one, not past it', function (): void {
    // The compiled "y" comes before the compiled `@b`: line 3, past `@b`, is no line of it.
    $compile = static fn (string $template): string => str_contains($template, '|---SONDA:') ? "|---SONDA:1-1-1---|A\ny\n|---SONDA:2-2-2---|B\n" : "A\ny\nB\n";

    expect(LineMap::of("@a\n@b\ny\n", "A\ny\nB\n", $compile))->toBe([1 => 1, 2 => 1, 3 => 2, 4 => 2]);
});

it('keeps the whole expansion of a multi-line @props on its first line, past the lines of its arguments', function (): void {
    $compiler = bladeCompiler();
    // Blade expands `@props` to lines of its own, the arguments twice among them: none of them is a line of the arguments.
    $template = "@props([\n    'a' => 1,\n    'b' => 2,\n])\n<p>{{ \$a }}</p>\n";
    $compiled = $compiler->compileString($template);

    $map = LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template));

    expect(array_values(array_unique($map)))->toBe([1, 5])
        ->and(array_values(linesContaining($compiled, $map, "'a' => 1,")))->toBe([1, 1])
        ->and(array_values(linesContaining($compiled, $map, 'echo e($a)')))->toBe([5]);
});

it('maps each compiled line to the first line with its text past the last one found when the texts differ in more lines than it compares', function (): void {
    // No marker, and 601 lines only in one of the two texts: past the edits it compares.
    $template = str_repeat("<p>\n<p>\n@a\n", 300);
    $compiled = str_replace('@a', 'A', $template);

    $map = LineMap::of($template, $compiled, static function (string $template): string {
        if (str_contains($template, '|---SONDA:')) {
            throw new RuntimeException('marked');
        }

        return str_replace('@a', 'A', $template);
    });

    $expected = [];

    foreach (range(0, 299) as $group) {
        $expected[3 * $group + 1] = 3 * $group + 1;
        $expected[3 * $group + 2] = 3 * $group + 2;
        $expected[3 * $group + 3] = 3 * $group + 2;
    }

    $expected[901] = 899;

    expect($map)->toBe($expected);
});

it('looks for no text between a construct and a construct of an earlier line after it', function (): void {
    // A compiler that moves `@a` after `@b`: the "y" between them takes no line of the template.
    $compile = static fn (string $template): string => str_contains($template, '|---SONDA:') ? "|---SONDA:3-3-3---|B\ny\n|---SONDA:1-1-1---|A\n" : "B\ny\nA\n";

    expect(LineMap::of("@a\ny\n@b\ny\ny\ny\n", "B\ny\nA\n", $compile))->toBe([1 => 3, 2 => 3, 3 => 1, 4 => 1]);
});

/** A compiler of one fixed text, and another one with markers for the marked template. */
function fixedCompiler(string $compiled, string $marked): Closure
{
    return static fn (string $template): string => str_contains($template, '|---SONDA:') ? $marked : $compiled;
}

it('takes a template line once: a line the construct went on to takes no compiled line by its text', function (): void {
    // "B" takes line 2 as the next line of `@a`: the compiled "x" of line 2 goes on to line 3.
    $compile = fixedCompiler("A(\nB\nx\n)\n", "|---SONDA:1-3-1---|A(\nB\nx\n)\n");

    expect(LineMap::of("@a(\nx\n)\n", "A(\nB\nx\n)\n", $compile))->toBe([1 => 1, 2 => 2, 3 => 3, 4 => 3, 5 => 3]);
});

it('looks for the text of a compiled line up to the first line of the next construct, not along it', function (): void {
    $compile = fixedCompiler("A\ny\nB\n", "|---SONDA:1-1-1---|A\ny\n|---SONDA:2-4-2---|B\n");

    expect(LineMap::of("@a\n@b(\ny\n)\n", "A\ny\nB\n", $compile))->toBe([1 => 1, 2 => 1, 3 => 2, 4 => 3]);
});

it('looks for the text of the compiled lines of a construct along its own lines', function (): void {
    // The compiler leaves out the line "x": "y" and ")" take their own lines by their text.
    $compile = fixedCompiler("A(\ny\n)\n", "|---SONDA:1-4-1---|A(\ny\n)\n");

    expect(LineMap::of("@a(\nx\ny\n)\n", "A(\ny\n)\n", $compile))->toBe([1 => 1, 2 => 3, 3 => 4, 4 => 4]);
});

it('marks a @php or @verbatim block whole, as Blade stores it before it compiles anything, and an escaped one not', function (string $template, string $marked): void {
    expect(markedTemplate($template))->toBe($marked);
})->with([
    'a @php block on one line' => ["@php \$open = '{{--'; @endphp\n{{ \$a }}", "|---SONDA:1-1-1---|@php \$open = '{{--'; @endphp\n|---SONDA:2-2-2---|{{ \$a }}"],
    'a @php block over lines' => ["@php\n    \$s = '{{-- a\n    --}}';\n    @props(['a'])\n@endphp\n", "|---SONDA:1-5-1---|@php\n    \$s = '{{-- a\n    --}}';\n    @props(['a'])\n@endphp\n"],
    'a @verbatim block on one line' => ["<p>@verbatim<code>{{--</code>@endverbatim {{ \$a }}</p>", "<p>|---SONDA:1-1-1---|@verbatim<code>{{--</code>@endverbatim |---SONDA:1-1-1---|{{ \$a }}</p>"],
    'a @verbatim block over lines' => ["@verbatim\n    {{-- a\n    <x-card />\n@endverbatim\n", "|---SONDA:1-4-1---|@verbatim\n    {{-- a\n    <x-card />\n@endverbatim\n"],
    'an escaped @php' => ["@@php {{ \$a }} @endphp", "|---SONDA:1-1-1---|@@php |---SONDA:1-1-1---|{{ \$a }} |---SONDA:1-1-1---|@endphp"],
    'an escaped @verbatim' => ["@@verbatim {{ \$a }} @endverbatim", "|---SONDA:1-1-1---|@@verbatim |---SONDA:1-1-1---|{{ \$a }} |---SONDA:1-1-1---|@endverbatim"],
]);

it('maps the lines after a comment opener that a @php or @verbatim block keeps as text', function (string $template, array $expected): void {
    $compiler = bladeCompiler();
    $compiled = $compiler->compileString($template);

    expect(LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template)))->toBe($expected);
})->with([
    'an opener in one @php block, the closer in another' => ["@php \$open = '{{--'; @endphp\n<p>{{ \$a }}</p>\n@if (\$b)\n    <i>{{ \$c }}</i>\n@endif\n@php \$close = '--}}'; @endphp\n<b>{{ \$d }}</b>\n", [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6, 7 => 7, 8 => 7]],
    'a comment in a string of a @php block over lines' => ["<div>\n@php\n    \$s = '{{-- a\n    --}}'; \$y = strlen(\$s);\n    \$z = \$y + 1;\n@endphp\n<p>{{ \$z }}</p>\n</div>\n", [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6, 7 => 7, 8 => 8, 9 => 8]],
    'an opener in one @verbatim block, the closer in another' => ["<p>Type @verbatim<code>{{--</code>@endverbatim to open a comment.</p>\n@if (\$more)\n    <p>{{ \$more }}</p>\n@endif\n<p>Type @verbatim<code>--}}</code>@endverbatim to close it.</p>\n", [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 5]],
]);

it('reports the lines and branches after a comment opener that a @php or @verbatim block keeps as text', function (string $template, array $data, array $lines, array $uncovered): void {
    $coverage = renderedCoverage($template, $data);

    expect(array_keys($coverage['lines']))->toBe($lines)
        ->and($coverage['uncovered'])->toBe($uncovered);
})->with([
    'an opener in one @php block, the closer in another' => ["@php \$open = '{{--'; @endphp\n<p>{{ \$a }}</p>\n@if (\$b)\n    <i>{{ \$c }}</i>\n@endif\n@php \$close = '--}}'; @endphp\n<b>{{ \$d }}</b>\n", ['a' => 1, 'b' => false, 'c' => 2, 'd' => 3], [1, 2, 3, 4, 6, 7], ['lines' => [4], 'branches' => [[4, 4]]]],
    'a comment in a string of a @php block over lines' => ["<div>\n@php\n    \$s = '{{-- a\n    --}}'; \$y = strlen(\$s);\n    \$z = \$y + 1;\n@endphp\n<p>{{ \$z }}</p>\n</div>\n", [], [1, 3, 4, 5, 7], []],
    'an opener in one @verbatim block, the closer in another' => ["<p>Type @verbatim<code>{{--</code>@endverbatim to open a comment.</p>\n@if (\$more)\n    <p>{{ \$more }}</p>\n@endif\n<p>Type @verbatim<code>--}}</code>@endverbatim to close it.</p>\n", ['more' => false], [1, 2, 3, 5], ['lines' => [3], 'branches' => [[3, 3]]]],
]);

it('maps a compiled line to the construct after a multi-line comment or tag that Blade compiled into it', function (): void {
    $container = new Container();
    $container->instance(Factory::class, test()->createStub(Factory::class));
    Container::setInstance($container);
    $compiler = bladeCompiler();
    $compiler->component(LineMapCard::class, 'card');

    $comment = "<div>\n{{-- the total, shown\n     only to admins --}}@if (\$admin)\n    <span>{{ \$total }}</span>\n@endif\n</div>\n";
    $slot = "<x-card>\n    <x-slot:title\n        class=\"font-bold\">{{ \$heading ?: 'none' }}</x-slot:title>\n    body\n</x-card>\n";
    $compiledSlot = $compiler->compileString($slot);

    expect(LineMap::of($comment, $compiler->compileString($comment), static fn (string $template): string => $compiler->compileString($template)))
        ->toBe([1 => 1, 2 => 3, 3 => 4, 4 => 5, 5 => 6, 6 => 6])
        ->and(array_values(linesContaining($compiledSlot, LineMap::of($slot, $compiledSlot, static fn (string $template): string => $compiler->compileString($template)), "echo e(\$heading ?: 'none')")))->toBe([3]);
});

it('reports the code after a multi-line comment on the last line of the comment', function (): void {
    expect(renderedCoverage("<div>\n{{-- the total, shown\n     only to admins --}}@if (\$admin)\n    <span>{{ \$total }}</span>\n@endif\n</div>\n", ['admin' => false]))->toBe([
        'lines' => [1 => ['sonda'], 3 => ['sonda'], 4 => [], 6 => ['sonda']],
        'uncovered' => ['lines' => [4], 'branches' => [[4, 4]]],
    ]);
});

it('keeps a compiled line on the first construct when it is no multi-line construct compiled to lines of its own', function (): void {
    $compiler = bladeCompiler();
    $template = "@if (\$a) {{-- one\ntwo --}}{{ \$b }}\n@endif\n";
    $compiled = $compiler->compileString($template);

    expect(LineMap::of($template, $compiled, static fn (string $template): string => $compiler->compileString($template)))->toBe([1 => 1, 2 => 2, 3 => 3, 4 => 3]);
});

it('keeps a compiled line on a multi-line construct whose text lines up after its first line, though another one follows it', function (): void {
    // A compiler that joins `@a`, whose arguments go on to line 2, with the `@b` after them: `@a` keeps the line.
    $compile = fixedCompiler("AB\n", "|---SONDA:1-2-1---|A|---SONDA:2-2-2---|B\n");

    expect(LineMap::of("@a(\n)@b\n", "AB\n", $compile))->toBe([1 => 1, 2 => 2]);
});
