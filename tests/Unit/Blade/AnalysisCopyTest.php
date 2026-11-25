<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Sonda\Report\Compat\CoverageApis;
use Sonda\Blade\{AnalysisCopy, LineMap};

/** @return array{functions: array<string, array{0: int, 1: int}>, executable: list<int>} what php-code-coverage makes of the copy */
function analysed(string $copy): array
{
    $path = TemporaryDirectory::create() . '/copy.php';
    file_put_contents($path, $copy);
    $analyser = CoverageApis::current()->analyser([]);
    $functions = [];

    if (! onCoverage12()) {
        foreach ($analyser->functionsIn($path) as $name => $function) {
            $functions[$name] = [$function['startLine'], $function['endLine']];
        }

        $executable = array_keys($analyser->executableLinesIn($path));
        sort($executable);

        $result = [];
        $result['functions'] = $functions;
        $result['executable'] = $executable;

        return $result;
    }

    $analysis = $analyser->analyse($path);

    foreach ($analysis->functions() as $name => $function) {
        $functions[$name] = [$function->startLine(), $function->endLine()];
    }

    $executable = array_keys($analysis->executableLines());

    sort($executable);

    $result = [];
    $result['functions'] = $functions;
    $result['executable'] = $executable;

    return $result;
}

it('declares the whole view as the function view, on the same lines', function (): void {
    $compiled = "<h1>Home</h1>\n<?php if(\$show): ?>\n    <?php echo e(\$title); ?>\n\n<?php endif; ?>\n";

    $copy = AnalysisCopy::of($compiled, "<h1>Home</h1>\n@if (\$show)\n    {{ \$title }}\n@endif\n");

    expect($copy)->toBe("<?php function view() { ?><h1>Home</h1><?php ?>\n<?php if(\$show): ?>\n<?php echo e(\$title); ?>\n<?php ?>\n<?php endif; ?><?php } ?>\n")
        ->and(substr_count($copy, "\n"))->toBe(substr_count($compiled, "\n"))
        ->and(analysed($copy))->toBe(['functions' => ['view' => [1, 5]], 'executable' => [1, 2, 3]]);
});

it('keeps an endif line out of the executable lines, which the newline of the HTML before it would drag in', function (): void {
    $compiled = "<?php if(\$loud): ?>\n    <strong>!</strong>\n<?php endif; ?>\n";

    expect(analysed($compiled)['executable'])->toBe([1, 2, 3])
        ->and(analysed(AnalysisCopy::of($compiled, $compiled))['executable'])->toBe([1, 2]);
});

it('has the executable lines of the flat view when its directives are indented', function (string $flat, string $indented): void {
    $compiler = new BladeCompiler(new Filesystem(), TemporaryDirectory::create());
    $executable = static fn (string $template): array => analysed(AnalysisCopy::of($compiler->compileString($template), $template))['executable'];

    expect($executable($indented))->toBe($executable($flat));
})->with([
    'if' => ["<div>\n@if(\$x)\n<p>y</p>\n@endif\n</div>\n", "<div>\n    @if(\$x)\n        <p>y</p>\n    @endif\n</div>\n"],
    'if, elseif and else' => ["<div>\n@if(\$x)\n<p>a</p>\n@elseif(\$y)\n<p>b</p>\n@else\n<p>c</p>\n@endif\n</div>\n", "<div>\n    @if(\$x)\n        <p>a</p>\n    @elseif(\$y)\n        <p>b</p>\n    @else\n        <p>c</p>\n    @endif\n</div>\n"],
    'foreach' => ["<ul>\n@foreach(\$xs as \$x)\n<li>{{ \$x }}</li>\n@endforeach\n</ul>\n", "<ul>\n    @foreach(\$xs as \$x)\n        <li>{{ \$x }}</li>\n    @endforeach\n</ul>\n"],
    'switch' => ["@switch(\$k)\n@case(1)\none\n@break\n@case(2)\ntwo\n@break\n@default\nother\n@endswitch\n", "@switch(\$k)\n    @case(1)\n        one\n        @break\n    @case(2)\n        two\n        @break\n    @default\n        other\n@endswitch\n"],
    'tabs' => ["<div>\n@if(\$x)\n<p>y</p>\n@endif\n</div>\n", "<div>\n\t@if(\$x)\n\t\t<p>y</p>\n\t@endif\n</div>\n"],
    'CRLF' => ["<div>\r\n@if(\$x)\r\n<p>y</p>\r\n@endif\r\n</div>\r\n", "<div>\r\n    @if(\$x)\r\n        <p>y</p>\r\n    @endif\r\n</div>\r\n"],
    'blanks after the directives' => ["<div>\n@if(\$x)\n<p>y</p>\n<p>z</p>\n@endif\n</div>\n", "<div>\n    @if(\$x) \n        <p>y</p>\n        <p>z</p>\n    @endif  \n</div>\n"],
    'tabs after the directives' => ["<div>\n@if(\$x)\n<p>y</p>\n<p>z</p>\n@endif\n</div>\n", "<div>\n\t@if(\$x)\t\n\t\t<p>y</p>\n\t\t<p>z</p>\n\t@endif \t\n</div>\n"],
    'blanks after the directives, CRLF' => ["<div>\r\n@if(\$x)\r\n<p>y</p>\r\n<p>z</p>\r\n@endif\r\n</div>\r\n", "<div>\r\n    @if(\$x) \r\n        <p>y</p>\r\n        <p>z</p>\r\n    @endif \r\n</div>\r\n"],
    'forelse with blanks after empty' => ["<ul>\n@forelse(\$xs as \$x)\n<li>{{ \$x }}</li>\n@empty\n<li>none</li>\n<li>really none</li>\n@endforelse\n</ul>\n", "<ul>\n    @forelse(\$xs as \$x)\n        <li>{{ \$x }}</li>\n    @empty \n        <li>none</li>\n        <li>really none</li>\n    @endforelse \n</ul>\n"],
]);

it('leaves out the blanks inline HTML starts with before a newline, which the closing tag before them then takes', function (): void {
    expect(AnalysisCopy::of("<?php if(\$x): ?> \t\n<p>y</p>\n<?php endif; ?> \r\n<?php echo 1; ?> <b>x</b>\n", ''))
        ->toBe("<?php function view() { ?><?php if(\$x): ?>\n<p>y</p><?php ?>\n<?php endif; ?><?php ?>\r\n<?php echo 1; ?> <b>x</b><?php ?><?php } ?>\n");
});

it('leaves out the blanks inline HTML ends in, with the tag before the newline they follow', function (): void {
    expect(AnalysisCopy::of("<p>a</p>\n \t<?php echo 1; ?> \t<?php echo 2; ?>\r\n\t<?php echo 3; ?>\n", ''))
        ->toBe("<?php function view() { ?><p>a</p><?php ?>\n<?php echo 1; ?><?php echo 2; ?>\r\n<?php echo 3; ?><?php } ?>\n")
        ->and(AnalysisCopy::of("<?php echo 1; ?>  ", ''))->toBe("<?php function view() { ?><?php echo 1; ?><?php } ?>");
});

it('blanks the use statements, which cannot sit in a function, keeping their lines', function (): void {
    $compiled = "<?php use App\\Models\\User; ?>\n<?php use function strlen,\n    strtoupper; use App\\{A, B}; echo 3; ?>\n<?php \$f = function () use (\$x) { return \$x; }; ?>\n<p><?php echo \$f(); ?></p>\n";
    $blank = static fn (string $statement): string => str_repeat(' ', strlen($statement));

    $copy = AnalysisCopy::of($compiled, $compiled);

    expect($copy)->toBe("<?php function view() { ?><?php " . $blank('use App\\Models\\User;') . " ?>\n<?php " . $blank('use function strlen,') . "\n" . $blank('    strtoupper; use App\\{A, B};') . " echo 3; ?>\n<?php \$f = function () use (\$x) { return \$x; }; ?>\n<p><?php echo \$f(); ?></p><?php ?><?php } ?>\n")
        ->and(analysed($copy)['functions'])->toBe(['view' => [1, 5]]);
});

it('blanks a use statement first in its PHP block, whatever the HTML before the opening tag', function (): void {
    // `{{ $count }})@use('App\Models\User')`: the HTML between the two tags is a lone parenthesis, no closure's.
    $compiled = "<?php echo e(\$count); ?>)<?php use App\\Models\\User; ?>\n";

    expect(AnalysisCopy::of($compiled, $compiled))
        ->toBe("<?php function view() { ?><?php echo e(\$count); ?>)<?php " . str_repeat(' ', strlen('use App\\Models\\User;')) . " ?><?php } ?>\n");
});

it('keeps the use of a closure whose parenthesis a comment parts from it', function (): void {
    $compiled = "<?php \$f = function () /* captures */ use (\$x) { return \$x; }; \$g = function () /** captures */\n use (\$y) { return \$y; }; ?>\n";

    expect(AnalysisCopy::of($compiled, $compiled))->toBe("<?php function view() { ?>" . substr($compiled, 0, -1) . "<?php } ?>\n");
});

it('blanks a use statement that a closing tag ends', function (): void {
    expect(AnalysisCopy::of("<?php use App\\Models\\User ?>\n<p>x</p>\n", ''))
        ->toBe("<?php function view() { ?><?php " . str_repeat(' ', strlen('use App\\Models\\User')) . " ?>\n<p>x</p><?php ?><?php } ?>\n");
});

it('blanks only the use statement, after braces of strings and blocks and before the code that follows it', function (): void {
    $compiled = "<?php echo \"{\$a} \${b}\"; foreach ([1] as \$i) { echo \$i; } use App\\A;echo 2; ?>\n";

    expect(AnalysisCopy::of($compiled, $compiled))
        ->toBe("<?php function view() { ?><?php echo \"{\$a} \${b}\"; foreach ([1] as \$i) { echo \$i; } " . str_repeat(' ', strlen('use App\\A;')) . "echo 2; ?><?php } ?>\n");
});

it('leaves the use of a trait alone, which sits inside a class', function (): void {
    $compiled = "<?php class Row { use Sortable; } ?>\n";

    expect(AnalysisCopy::of($compiled, $compiled))->toBe("<?php function view() { ?><?php class Row { use Sortable; } ?><?php } ?>\n");
});

it('keeps the newline a view starts with on its own line, which the function opening does not take', function (): void {
    expect(AnalysisCopy::of("\n<p>x</p>\n", ''))->toBe("<?php function view() { ?>\n<p>x</p><?php ?><?php } ?>\n")
        ->and(AnalysisCopy::of("\r\n<p>x</p>\r\n", ''))->toBe("<?php function view() { ?>\r\n<p>x</p><?php ?><?php } ?>\r\n")
        ->and(AnalysisCopy::of("\r\n<p>x</p>", ''))->toBe("<?php function view() { ?>\r\n<p>x</p><?php } ?>")
        ->and(AnalysisCopy::of("<p>x</p>\r\n", ''))->toBe("<?php function view() { ?><p>x</p><?php ?><?php } ?>\r\n")
        ->and(AnalysisCopy::of("<p>x</p>", ''))->toBe("<?php function view() { ?><p>x</p><?php } ?>");
});

it('has the executable lines of the compiled view when it starts with a newline', function (string $compiled): void {
    expect(analysed(AnalysisCopy::of($compiled, $compiled))['executable'])->toBe(analysed($compiled)['executable']);
})->with([
    'HTML after the newline' => ["\n<div>\n<?php if(\$show): ?>\n  <?php echo e(\$title); ?>\n<?php endif; ?>\n</div>\n"],
    'PHP after the newline' => ["\n<?php echo 1; ?>\n<p>x</p>\n<?php echo 2; ?>\n"],
    'a blank line after the newline' => ["\n\n<?php echo 1; ?>\n"],
]);

it('closes the function in a PHP block of its own when the view ends in PHP mode', function (): void {
    expect(AnalysisCopy::of("<p>x</p>\n<?php echo 1;", ''))->toBe("<?php function view() { ?><p>x</p><?php ?>\n<?php echo 1;?><?php } ?>")
        ->and(AnalysisCopy::of("<p>x</p>\n<?php echo 1;\n", ''))->toBe("<?php function view() { ?><p>x</p><?php ?>\n<?php echo 1;?><?php } ?>\n");
});

it('closes the function past a comment the view ends in, which would take a brace after it', function (string $compiled): void {
    expect(analysed(AnalysisCopy::of($compiled, $compiled))['functions'])->toBe(['view' => [1, 2]]);
})->with([
    'a // comment' => ["<p>x</p>\n<?php \$total = 1; // keep\n"],
    'a # comment' => ["<p>x</p>\n<?php \$total = 1; # note"],
    'a statement with no semicolon' => ["<p>x</p>\n<?php echo 1\n"],
]);

it('pads the copy to the lines of the template, so the function spans them all', function (): void {
    $copy = AnalysisCopy::of("<p>x</p>\n", "<p>x</p>\n{{-- a comment\nover\nlines --}}\n");

    expect($copy)->toBe("<?php function view() { ?><p>x</p><?php ?><?php \n\n\n} ?>\n")
        ->and(analysed($copy)['functions'])->toBe(['view' => [1, 4]])
        ->and(AnalysisCopy::of("<p>x</p>\n", "<p>x</p>\n{{-- c --}}\n"))->toBe("<?php function view() { ?><p>x</p><?php ?><?php \n} ?>\n");
});

it('pads the copy inside PHP, so no executable line falls past the lines of the compiled view', function (string $template): void {
    $compiler = new BladeCompiler(new Filesystem(), TemporaryDirectory::create());
    $compile = static fn (string $view): string => $compiler->compileString($view);
    $compiled = $compile($template);

    $outside = array_diff(analysed(AnalysisCopy::of($compiled, $template))['executable'], array_keys(LineMap::of($template, $compiled, $compile)));

    expect($outside)->toBe([]);
})->with([
    'HTML on its own line after a comment' => ["{{--\n  c\n--}}\n@if(\$x)\n    yes\n@endif\n</div>"],
    'HTML with blanks after a comment' => ["{{--\n\n\n--}}\n<p>x</p>  "],
    'HTML after an echo over lines' => ["<div>\n    {{\n        \$a\n    }}\n</div>"],
    'HTML after an echo over lines, on its line' => ["<p>{{\n    \$a\n}}</p>\n<p>after</p>"],
    'an echo after a comment' => ["{{--\n  c\n--}}\n<p>x</p>\n{{ \$a }}"],
    'HTML after a comment, CRLF' => ["{{--\r\n  c\r\n--}}\r\n<p>x</p>\r\n</div>"],
]);

it('gives a view that runs nothing an empty copy, with no line to cover', function (string $compiled): void {
    expect(AnalysisCopy::of($compiled, $compiled . "\n\n"))->toBe('');
})->with([
    'an empty view' => [''],
    'blank lines' => ["\n\n"],
    'blanks' => [" \t\n "],
    'a PHP comment' => ['<?php // c ?>'],
    'an empty PHP block over lines' => ["<?php\n/** doc */\n# note\n?>\n"],
]);

it('keeps the copy of a view that prints anything but blanks', function (string $compiled): void {
    expect(AnalysisCopy::of($compiled, $compiled))->not->toBe('');
})->with([
    'a character of HTML' => ["\n x\n"],
    'a statement' => ['<?php $a = 1; ?>'],
]);
