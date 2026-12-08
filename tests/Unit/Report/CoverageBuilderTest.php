<?php

declare(strict_types=1);

use Sonda\Report\Compat\CoverageApis;
use SebastianBergmann\CodeCoverage\Node\{AbstractNode, File};
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Sonda\Blade\ViewInstrumenter;
use Sonda\{InstrumentationCache, InstrumentationResult, Instrumenter, Probe, Run};
use Sonda\Report\{CoverageBuilder, Uncovered};
use SebastianBergmann\CodeCoverage\Report\Clover;

it('builds a coverage object with the branch data of the run and the source files never loaded', function (): void {
    $root = TemporaryDirectory::create();
    mkdir($root . '/app');
    $order = $root . '/app/Order.php';
    $unused = $root . '/app/Unused.php';
    file_put_contents($order, "<?php\n\nfinal class Order\n{\n    public function total(): int\n    {\n        return 1;\n    }\n}\n");
    file_put_contents($unused, "<?php\n\nfunction unused(): int\n{\n    return 1;\n}\n");
    new InstrumentationCache($root . '/cache')->store('key', new InstrumentationResult('<?php', [0 => new Probe(7, true, 'Order->total', 7, 7)]));
    $run = new Run($root . '/cache', ['abc' => [$order, 'key']], ['abc' => [0 => 1]]);

    $coverage = CoverageBuilder::build($run, [$order, $unused]);
    $report = $coverage->getReport();

    expect($coverage->collectsBranchAndPathCoverage())->toBeTrue()
        ->and(array_keys(lineTestsOf($coverage->getData())))->toEqualCanonicalizing([$order, $unused])
        ->and($report->numberOfExecutableLines())->toBe(2)
        ->and($report->numberOfExecutedLines())->toBe(1)
        ->and($report->numberOfExecutableBranches())->toBe(1)
        ->and($report->numberOfExecutedBranches())->toBe(1);
});

it('reports a view on the lines of its template, from the coverage of its compiled code', function (): void {
    $root = TemporaryDirectory::create();
    mkdir($root . '/resources/views', 0777, true);
    $view = $root . '/resources/views/home.blade.php';
    file_put_contents($view, "<h1>Home</h1>\n@if (\$show)\n    {{ \$title }}\n@endif\n");
    // Five compiled lines, out of template order: lines 1 and 2 stand for template line 4 (both hit, by the
    // same test), 3 and 4 for template line 2 (only the first hit), and 5 for template line 1 (not hit).
    $compiled = "<?php \$a = 1; ?>\n<?php \$b = 2; ?>\n<?php \$c = 3; ?>\n<?php \$d = 4; ?>\n<?php \$e = 5; ?>\n";
    $probes = [];

    foreach ([1, 2, 3, 4, 5] as $line) {
        $probes[] = new Probe($line, false, '{main}', 0, 0);
    }

    new InstrumentationCache($root . '/cache')->store('view', new InstrumentationResult($compiled, $probes, [1 => 4, 2 => 4, 3 => 2, 4 => 2, 5 => 1], $compiled));
    $run = new Run($root . '/cache', ['v' => [$view, 'view']], ['v' => [0 => 1, 1 => 1, 2 => 1]]);

    $coverage = CoverageBuilder::build($run, [$view]);
    $report = $coverage->getReport();

    expect(lineTestsOf($coverage->getData()))->toBe([$view => [1 => [], 2 => ['sonda'], 4 => ['sonda']]])
        ->and($coverage->getData()->functionCoverage())->toBe([$view => []])
        ->and($coverage->filter()->files())->toBe([$view])
        ->and($coverage->getTests())->toHaveKey('sonda')
        ->and($report->numberOfExecutableLines())->toBe(3)
        ->and($report->numberOfExecutedLines())->toBe(2);
});

it('reports the branches of a view on the lines of its template, as the function view the report counts', function (): void {
    $root = TemporaryDirectory::create();
    mkdir($root . '/resources/views', 0777, true);
    $view = $root . '/resources/views/home.blade.php';
    file_put_contents($view, "<h1>Home</h1>\n@if (\$show)\n    {{ \$title }}\n@endif\n");
    $compiler = new BladeCompiler(new Filesystem(), $root . '/compiled');
    $result = new ViewInstrumenter(new Instrumenter(strict: true))->instrument($view, $root . '/compiled/home.php', 'v', static fn (string $template): string => $compiler->compileString($template));
    new InstrumentationCache($root . '/cache')->store('view', $result);
    // Every probe hit but those of the @if body, from compiled line 3 on: its outcome and its lines. The
    // synthetic else and the blanks of the view have no line.
    $hits = [];

    foreach ($result->probes as $id => $probe) {
        if ($probe->lineStart !== 3 && ($probe->line === null || $probe->line < 3)) {
            $hits[$id] = 1;
        }
    }

    $coverage = CoverageBuilder::build(new Run($root . '/cache', ['v' => [$view, 'view']], ['v' => $hits]), [$view]);
    $report = $coverage->getReport();
    $files = array_values(array_filter(iterator_to_array($report, false), static fn (AbstractNode $node): bool => $node instanceof File));
    $file = $files[0];
    $branches = branchesOf($coverage->getData()->functionCoverage()[$view][ViewInstrumenter::FUNCTION], $coverage->getData());

    expect(array_keys($coverage->getData()->functionCoverage()[$view]))->toBe([ViewInstrumenter::FUNCTION])
        ->and(array_column($branches, 'line_start'))->toBe([3, 4])
        ->and(array_column($branches, 'line_end'))->toBe([3, 4])
        ->and(array_map(static fn (array $branch): bool => $branch['hit'] !== [], $branches))->toBe([false, true])
        ->and($files)->toHaveCount(1)
        ->and(array_keys($file->functions()))->toBe([ViewInstrumenter::FUNCTION])
        ->and(CoverageApis::current()->functionSpans($file)[ViewInstrumenter::FUNCTION][0])->toBe(1)
        ->and($report->numberOfExecutableBranches())->toBe(2)
        ->and($report->numberOfExecutedBranches())->toBe(1)
        ->and($report->numberOfExecutableLines())->toBe(3)
        ->and($report->numberOfExecutedLines())->toBe(2)
        ->and(Uncovered::of($coverage))->toBe([$view => ['lines' => [3], 'branches' => [[3, 3]]]]);
});

it('reports an empty view as nothing to cover', function (): void {
    $root = TemporaryDirectory::create();
    mkdir($root . '/resources/views', 0777, true);
    $view = $root . '/resources/views/empty.blade.php';
    file_put_contents($view, '');
    $compiler = new BladeCompiler(new Filesystem(), $root . '/compiled');
    $result = new ViewInstrumenter(new Instrumenter(strict: true))->instrument($view, $root . '/compiled/empty.php', 'v', static fn (string $template): string => $compiler->compileString($template));
    new InstrumentationCache($root . '/cache')->store('view', $result);

    $coverage = CoverageBuilder::build(new Run($root . '/cache', ['v' => [$view, 'view']], []), [$view]);

    expect($result->probes)->toBe([])
        ->and($result->analysisCode)->toBe('')
        ->and(lineTestsOf($coverage->getData()))->toBe([])
        ->and($coverage->getReport()->numberOfExecutableLines())->toBe(0)
        ->and(Uncovered::of($coverage))->toBe([]);
});

it('reports a view of blanks and comments alone as nothing to cover, though it ran', function (string $template): void {
    $root = TemporaryDirectory::create();
    mkdir($root . '/resources/views', 0777, true);
    $view = $root . '/resources/views/blank.blade.php';
    file_put_contents($view, $template);
    $compiler = new BladeCompiler(new Filesystem(), $root . '/compiled');
    $result = new ViewInstrumenter(new Instrumenter(strict: true))->instrument($view, $root . '/compiled/blank.php', 'v', static fn (string $template): string => $compiler->compileString($template));
    new InstrumentationCache($root . '/cache')->store('view', $result);
    $hits = array_fill_keys(array_keys($result->probes), 1);

    $coverage = CoverageBuilder::build(new Run($root . '/cache', ['v' => [$view, 'view']], ['v' => $hits]), [$view]);

    expect($result->analysisCode)->toBe('')
        ->and($coverage->getReport()->numberOfExecutableLines())->toBe(0)
        ->and(Uncovered::of($coverage))->toBe([]);
})->with([
    'Blade comments and blank lines' => ["{{-- a --}}\n\n"],
    'a comment over lines and a blank line' => ["{{-- one --}}\n\n{{-- two\n --}}"],
    'blanks only' => ["  \n\t\n"],
    'a PHP comment after a Blade one' => ["{{-- c\n --}}<?php // c ?>"],
]);

it('keeps a view without run data out of the report, which cannot tell its executable lines', function (): void {
    $root = TemporaryDirectory::create();
    $view = $root . '/home.blade.php';
    $other = $root . '/Other.php';
    file_put_contents($view, "<h1>{{ \$title }}</h1>\n");
    file_put_contents($other, "<?php\n\nfunction other(): int\n{\n    return 1;\n}\n");
    new InstrumentationCache($root . '/cache')->store('other', new InstrumentationResult('<?php', [0 => new Probe(5, true, 'other', 5, 5)]));
    $run = new Run($root . '/cache', ['o' => [$other, 'other']], ['o' => [0 => 1]]);

    $coverage = CoverageBuilder::build($run, [$other, $view]);

    expect(array_keys(lineTestsOf($coverage->getData())))->toBe([$other])
        ->and(lineTestsOf($coverage->getData())[$other][5])->toBe(['sonda'])
        ->and($coverage->filter()->files())->toBe([$other]);
});

it('maps the lines php-code-coverage marks as not executable, and keeps the source files beside the view', function (): void {
    $root = TemporaryDirectory::create();
    mkdir($root . '/resources/views', 0777, true);
    $view = $root . '/resources/views/home.blade.php';
    $other = $root . '/Other.php';
    file_put_contents($view, "@if (\$a)\n    {{ \$b }}\n@endif\n");
    file_put_contents($other, "<?php\n\nfunction other(): int\n{\n    return 1;\n}\n");
    // Line 3 has no probe: php-code-coverage decides it from its branch, never executed.
    $compiled = "<?php if (\$a) {\n    \$b = 1;\n    \$c = 2;\n}\n\$d = 3;\n";
    new InstrumentationCache($root . '/cache')->store('view', new InstrumentationResult($compiled, [0 => new Probe(1, false, '{main}', 0, 0), 1 => new Probe(2, false, '{main}', 0, 0), 2 => new Probe(5, false, '{main}', 0, 0)], [1 => 1, 2 => 2, 3 => 2, 4 => 3, 5 => 3], $compiled));
    new InstrumentationCache($root . '/cache')->store('other', new InstrumentationResult('<?php', [0 => new Probe(5, true, 'other', 5, 5)]));
    $run = new Run($root . '/cache', ['v' => [$view, 'view'], 'o' => [$other, 'other']], ['v' => [0 => 1, 2 => 1], 'o' => [0 => 1]]);

    $coverage = CoverageBuilder::build($run, [$other, $view]);

    expect(lineTestsOf($coverage->getData())[$view])->toBe([1 => ['sonda'], 2 => [], 3 => ['sonda']])
        ->and(array_keys(lineTestsOf($coverage->getData())))->toEqualCanonicalizing([$other, $view])
        ->and($coverage->filter()->files())->toBe([$other, $view]);
});

it('keeps a view out of the report when it is not a source file', function (): void {
    $root = TemporaryDirectory::create();
    $view = $root . '/home.blade.php';
    $other = $root . '/Other.php';
    file_put_contents($other, "<?php\n\nfunction other(): int\n{\n    return 1;\n}\n");
    new InstrumentationCache($root . '/cache')->store('view', new InstrumentationResult('<?php', [0 => new Probe(1, false, '{main}', 0, 0)], [1 => 1], "<?php \$a = 1;"));
    $run = new Run($root . '/cache', ['v' => [$view, 'view']], ['v' => [0 => 1]]);

    expect(array_keys(lineTestsOf(CoverageBuilder::build($run, [$other])->getData())))->toBe([$other]);
});

it('leaves out the annotated code of a file the run never loaded, and keeps its deprecated code, as php-code-coverage does', function (): void {
    $root = TemporaryDirectory::create();
    $never = $root . '/Never.php';
    file_put_contents($never, "<?php\n\nfinal class Never\n{\n    /** @codeCoverageIgnore */\n    public function ignored(): int\n    {\n        return 1;\n    }\n\n    /** @deprecated */\n    public function old(): int\n    {\n        return 2;\n    }\n}\n");

    $coverage = CoverageBuilder::build(new Run($root . '/cache', [], []), [$never]);

    expect(lineTestsOf($coverage->getData())[$never])->toBe([14 => []]);
});

it('reports a view and a source file side by side, each with its own data', function (): void {
    $root = TemporaryDirectory::create();
    $view = $root . '/home.blade.php';
    $other = $root . '/Other.php';
    file_put_contents($view, "<h1>{{ \$title }}</h1>\n");
    file_put_contents($other, "<?php\n\nfunction other(): int\n{\n    return 1;\n}\n");
    $compiled = "<h1><?php echo e(\$title); ?></h1>\n";
    $cache = new InstrumentationCache($root . '/cache');
    $cache->store('view', new InstrumentationResult($compiled, [0 => new Probe(1, false, 'view', 0, 0)], [1 => 1, 2 => 1], $compiled));
    $cache->store('other', new InstrumentationResult('<?php', [0 => new Probe(5, true, 'other', 5, 5)]));

    $run = new Run($root . '/cache', ['v' => [$view, 'view'], 'o' => [$other, 'other']], ['v' => [0 => 1], 'o' => [0 => 1]]);

    $coverage = CoverageBuilder::build($run, [$other, $view]);

    expect(lineTestsOf($coverage->getData()))->toBe([$other => [5 => ['sonda']], $view => [1 => ['sonda']]])
        ->and($coverage->getReport()->numberOfExecutedLines())->toBe(2);
});

it('names the tests that ran each covered line and branch, and describes the ones that ran the report', function (): void {
    $root = TemporaryDirectory::create();
    mkdir($root . '/app');
    $order = $root . '/app/Order.php';
    file_put_contents($order, "<?php\n\nfinal class Order\n{\n    public function total(int \$a): int\n    {\n        if (\$a > 1) {\n            return 1;\n        }\n\n        return 2;\n    }\n}\n");
    new InstrumentationCache($root . '/cache')->store('key', new InstrumentationResult('<?php', [
        0 => new Probe(8, true, 'Order->total', 7, 9),
        1 => new Probe(11, true, 'Order->total', 11, 11),
        2 => new Probe(7, false, 'Order->total', 0, 0),
    ]));
    $run = new Run($root . '/cache', ['o' => [$order, 'key']], ['o' => [0 => 1, 2 => 1]], testRecords([
        'OrderTest::test_large' => ['/tests/OrderTest.php', 'small', false, 0.25, ['o' => pack('V*', 0, 2)]],
        'OrderTest::test_none' => ['/tests/OrderTest.php', 'unknown', true, 0.0, []],
    ]));

    $coverage = CoverageBuilder::build($run, [$order], coveredBy: true);
    $branches = branchesOf($coverage->getData()->functionCoverage()[$order]['Order->total'], $coverage->getData());

    $lines = lineTestsOf($coverage->getData())[$order];
    ksort($lines);

    expect($lines)->toBe([7 => ['OrderTest::test_large'], 8 => ['OrderTest::test_large'], 11 => []])
        ->and(array_column($branches, 'hit'))->toBe([['OrderTest::test_large'], []])
        ->and($branches[0]['line_start'])->toBe(7)
        ->and($branches[0]['line_end'])->toBe(9)
        ->and($coverage->getTests())->toBe(['OrderTest::test_large' => ['size' => 'small', 'status' => 'failure', 'time' => 0.25]]);
});

it('names the tests of a view on the lines of its template', function (): void {
    $root = TemporaryDirectory::create();
    mkdir($root . '/resources/views', 0777, true);
    $view = $root . '/resources/views/home.blade.php';
    file_put_contents($view, "<h1>Home</h1>\n@if (\$show)\n    {{ \$title }}\n@endif\n");
    $compiled = "<?php \$a = 1; ?>\n<?php \$b = 2; ?>\n<?php \$c = 3; ?>\n";
    $probes = [new Probe(1, false, '{main}', 0, 0), new Probe(2, false, '{main}', 0, 0), new Probe(3, false, '{main}', 0, 0)];
    new InstrumentationCache($root . '/cache')->store('view', new InstrumentationResult($compiled, $probes, [1 => 2, 2 => 2, 3 => 4], $compiled));
    // Compiled line 1 ran in A and B, line 2 in A and C: template line 2 names each test once.
    $run = new Run($root . '/cache', ['v' => [$view, 'view']], ['v' => [0 => 1, 1 => 1]], testRecords([
        'A::a' => ['/tests/A.php', 'unknown', true, 0.0, ['v' => pack('V*', 0, 1)]],
        'B::b' => ['/tests/B.php', 'unknown', true, 0.0, ['v' => pack('V', 0)]],
        'C::c' => ['/tests/C.php', 'unknown', true, 0.0, ['v' => pack('V', 1)]],
    ]));

    expect(lineTestsOf(CoverageBuilder::build($run, [$view], coveredBy: true)->getData()))->toBe([$view => [2 => ['A::a', 'B::b', 'C::c'], 4 => []]]);
});

it('names the tests of a probed line on the other lines of its block, which php-code-coverage marks executed with it', function (): void {
    $root = TemporaryDirectory::create();
    $order = $root . '/Order.php';
    $unused = $root . '/Unused.php';
    // The assignment spans lines 5 to 8, one block; line 10 is a block of its own.
    file_put_contents($order, "<?php\n\nfunction total(int \$a): void\n{\n    \$c = max(\n        \$a,\n        2,\n    );\n\n    \$b = 1;\n}\n");
    file_put_contents($unused, "<?php\n\nfunction unused(): int\n{\n    return 1;\n}\n");
    // Probe 2, on the blank line 9, is no executable line; probe 3 sits on line 6, in the block of probe 0.
    new InstrumentationCache($root . '/cache')->store('key', new InstrumentationResult('<?php', [
        0 => new Probe(5, false, 'total', 0, 0),
        1 => new Probe(10, false, 'total', 0, 0),
        2 => new Probe(9, false, 'total', 0, 0),
        3 => new Probe(6, false, 'total', 0, 0),
    ]));
    $run = new Run($root . '/cache', ['o' => [$order, 'key']], ['o' => [0 => 1, 1 => 1, 2 => 1, 3 => 1]], testRecords([
        'A::a' => ['/tests/A.php', 'unknown', true, 0.0, ['o' => pack('V*', 0, 2)]],
        'B::b' => ['/tests/B.php', 'unknown', true, 0.0, ['o' => pack('V*', 0, 1)]],
        'C::c' => ['/tests/C.php', 'unknown', true, 0.0, ['o' => pack('V', 3)]],
    ]));

    $lines = lineTestsOf(CoverageBuilder::build($run, [$order, $unused], coveredBy: true)->getData());
    ksort($lines[$order]);

    expect($lines[$order])->toBe([5 => ['A::a', 'B::b', 'C::c'], 6 => ['A::a', 'B::b', 'C::c'], 7 => ['A::a', 'B::b', 'C::c'], 8 => ['A::a', 'B::b', 'C::c'], 10 => ['B::b']])
        ->and($lines[$unused])->toBe([5 => []]);
});

it('credits every covered line to the single test sonda unless asked to name the tests', function (): void {
    $root = TemporaryDirectory::create();
    $order = $root . '/Order.php';
    file_put_contents($order, "<?php\n\nfunction total(): int\n{\n    return 1;\n}\n");
    new InstrumentationCache($root . '/cache')->store('key', new InstrumentationResult('<?php', [0 => new Probe(5, false, 'total', 0, 0)]));
    $run = new Run($root . '/cache', ['o' => [$order, 'key']], ['o' => [0 => 1]], testRecords(['A::a' => ['/tests/A.php', 'unknown', true, 0.0, ['o' => pack('V', 0)]]]));

    $coverage = CoverageBuilder::build($run, [$order]);

    expect(lineTestsOf($coverage->getData())[$order])->toBe([5 => ['sonda']])
        ->and(array_keys($coverage->getTests()))->toBe(['sonda']);
});

it('names the tests of a file with unreachable code, which php-code-coverage 14 marks not executable', function (): void {
    $root = TemporaryDirectory::create();
    $order = $root . '/Order.php';
    file_put_contents($order, "<?php\n\nfunction total(): int\n{\n    return 1;\n\n    echo 'never';\n}\n\nfunction other(): int\n{\n    return 3;\n}\n");
    new InstrumentationCache($root . '/cache')->store('key', new InstrumentationResult('<?php', [
        0 => new Probe(5, false, 'total', 0, 0),
        1 => new Probe(7, false, 'total', 0, 0),
        2 => new Probe(12, false, 'other', 0, 0),
    ]));
    $run = new Run($root . '/cache', ['o' => [$order, 'key']], ['o' => [0 => 1, 2 => 1]], testRecords(['A::a' => ['/tests/A.php', 'unknown', true, 0.0, ['o' => pack('V*', 0, 2)]]]));

    $lines = lineTestsOf(CoverageBuilder::build($run, [$order], coveredBy: true)->getData())[$order];

    // The line after the return is null on php-code-coverage 14, and never executed before it.
    expect($lines[5])->toBe(['A::a'])
        ->and($lines[7])->toBe(onCoverage14() ? null : [])
        ->and($lines[12])->toBe(['A::a']);
});

it('counts a branch of unreachable code as never covered, as php-code-coverage 14 does with Xdebug, though its lines are not executable there', function (): void {
    $root = TemporaryDirectory::create();
    $order = $root . '/Order.php';
    file_put_contents($order, "<?php\n\nfunction total(int \$x): int\n{\n    if (false) {\n        return 0;\n    }\n\n    return \$x;\n}\n");
    new InstrumentationCache($root . '/cache')->store('key', new InstrumentationResult('<?php', [
        0 => new Probe(5, true, 'total', 3, 10),
        1 => new Probe(6, true, 'total', 6, 6),
        2 => new Probe(9, false, 'total', 0, 0),
    ]));
    $run = new Run($root . '/cache', ['o' => [$order, 'key']], ['o' => [0 => 1, 2 => 1]]);

    $coverage = CoverageBuilder::build($run, [$order]);
    $report = $coverage->getReport();

    expect(lineTestsOf($coverage->getData())[$order][6])->toBe(onCoverage14() ? null : [])
        ->and($report->numberOfExecutableBranches())->toBe(2)
        ->and($report->numberOfExecutedBranches())->toBe(1)
        ->and(Uncovered::of($coverage))->toBe([$order => ['lines' => onCoverage14() ? [] : [6], 'branches' => [[6, 6]]]]);
});

it('spans a branch of a view from the lower template line of its ends to the higher one, whether the line map goes back or not', function (array $lineMap): void {
    $root = TemporaryDirectory::create();
    $view = $root . '/home.blade.php';
    file_put_contents($view, "@if (\$a)\n    <p>{{ \$x }}</p>\n    <p>{{ \$y }}</p>\n@endif\n");
    $compiler = new BladeCompiler(new Filesystem(), $root . '/compiled');
    $result = new ViewInstrumenter(new Instrumenter(strict: true))->instrument($view, $root . '/compiled/home.php', 'v', static fn (string $template): string => $compiler->compileString($template));
    // The body of the @if is one branch, over compiled lines 2 and 3.
    new InstrumentationCache($root . '/cache')->store('view', new InstrumentationResult($result->code, $result->probes, $lineMap, $result->analysisCode));

    $coverage = CoverageBuilder::build(new Run($root . '/cache', ['v' => [$view, 'view']], ['v' => []]), [$view]);
    $branches = branchesOf($coverage->getData()->functionCoverage()[$view][ViewInstrumenter::FUNCTION], $coverage->getData());

    expect(array_map(null, array_column($branches, 'line_start'), array_column($branches, 'line_end')))->toBe([[2, 3], [4, 4]]);
})->with([
    'in order' => [[1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 4]],
    'going back' => [[1 => 1, 2 => 3, 3 => 2, 4 => 4, 5 => 4]],
]);

it('maps the unreachable lines of a view, a template line staying null only when all its compiled lines are', function (): void {
    $root = TemporaryDirectory::create();
    mkdir($root . '/resources/views', 0777, true);
    $view = $root . '/resources/views/home.blade.php';
    file_put_contents($view, "@if (\$a)\n@php return; @endphp\n{{ \$b }}\n@endif\n");
    // Compiled lines 4 and 5 come after the return: line 4 shares template line 2 with the return, line 5 is
    // all of template line 3.
    $compiled = "<?php if (\$a) {\n\$a = 1;\nreturn;\n\$b = 2;\n\$c = 3;\n}\n";
    $probes = [];

    foreach ([1, 2, 3, 4, 5] as $line) {
        $probes[] = new Probe($line, false, '{main}', 0, 0);
    }

    new InstrumentationCache($root . '/cache')->store('view', new InstrumentationResult($compiled, $probes, [1 => 1, 2 => 1, 3 => 2, 4 => 2, 5 => 3, 6 => 4], $compiled));
    $run = new Run($root . '/cache', ['v' => [$view, 'view']], ['v' => [0 => 1, 1 => 1, 2 => 1]], testRecords(['A::a' => ['/tests/A.php', 'unknown', true, 0.0, ['v' => pack('V*', 0, 1, 2)]]]));

    expect(lineTestsOf(CoverageBuilder::build($run, [$view])->getData()))->toBe([$view => [1 => ['sonda'], 2 => ['sonda'], 3 => onCoverage14() ? null : []]])
        ->and(lineTestsOf(CoverageBuilder::build($run, [$view], coveredBy: true)->getData()))->toBe([$view => [1 => ['A::a'], 2 => ['A::a'], 3 => onCoverage14() ? null : []]]);
});

it('counts the lines of code of a view by its template in the reports, not by its compiled code', function (): void {
    $root = TemporaryDirectory::create();
    $view = $root . '/home.blade.php';
    file_put_contents($view, "{{-- The title,\n     escaped. --}}\n<h1>{{ \$title }}</h1>\n");
    $compiled = "<?php\n\$a = 1;\n\$b = 2;\n\$c = 3;\n?>\n<h1><?php echo e(\$title); ?></h1>\n";
    new InstrumentationCache($root . '/cache')->store('view', new InstrumentationResult($compiled, [0 => new Probe(7, false, '{main}', 0, 0)], [1 => 1, 2 => 1, 3 => 1, 4 => 1, 5 => 1, 6 => 1, 7 => 3, 8 => 4], $compiled));
    $run = new Run($root . '/cache', ['v' => [$view, 'view']], ['v' => [0 => 1]]);

    $clover = new Clover()->process(CoverageApis::current()->reportInput(CoverageBuilder::build($run, [$view])));

    // Four lines, two of them the comment; the compiled code has eight.
    expect($clover)->toContain('<file name="' . $view . '">')
        ->and(substr_count($clover, 'loc="4" ncloc="2"'))->toBe(2);
});

it('reports no line on the first line of a statement that starts with a match on a variable PHP compares on the lines of its arms, which PCOV leaves out', function (): void {
    // php-code-coverage 11 and 12 take the executable lines from the driver, where PCOV gives none for line 5: `IS_IDENTICAL` on
    // lines 6 and 7, `RETURN` on line 7, nothing on lines 5 and 8 (the closing brace, after a return, is no line of code for them
    // either). php-code-coverage 14 finds the lines of a statement by its own analysis.
    $root = TemporaryDirectory::create();
    $order = $root . '/Order.php';
    $source = "<?php\n\nfunction pick(string \$mode): int\n{\n    return match (\$mode) {\n        'a' => 1,\n        default => 2,\n    };\n}\n";
    file_put_contents($order, $source);
    $result = new Instrumenter(false, false)->instrumentCode($source, $order, 'o');
    new InstrumentationCache($root . '/cache')->store('key', $result);
    $run = new Run($root . '/cache', ['o' => [$order, 'key']], ['o' => array_fill_keys(array_keys($result->probes), 1)]);

    $lines = lineTestsOf(CoverageBuilder::build($run, [$order])->getData())[$order];

    // php-code-coverage 11 and 12 give the lines in the order the driver reported them, not sorted.
    expect(array_keys($lines))->toEqualCanonicalizing([6, 7])->toHaveCount(2);
})->skip(onCoverage14(), 'php-code-coverage 14 counts the lines of a statement by its own analysis');
