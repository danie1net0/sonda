<?php

declare(strict_types=1);

use PhpParser\{Error, NodeFinder, NodeTraverser, ParserFactory};
use PhpParser\Node\Name;
use PhpParser\NodeVisitor\NameResolver;
use Sonda\{Hits, InstrumentationResult, Instrumenter, Probe};

function writeSource(string $code): string
{
    $path = TemporaryDirectory::create() . '/Source.php';
    file_put_contents($path, $code);

    return $path;
}

/** Instruments a file that returns a closure, includes it and returns the closure. */
function instrumentedClosure(string $code, Instrumenter $instrumenter): Closure
{
    $result = $instrumenter->instrument(writeSource($code), 'file');
    $path = TemporaryDirectory::create() . '/Instrumented.php';
    file_put_contents($path, $result->code);

    return require $path;
}

it('instruments a file and keeps its line count', function (): void {
    $code = "<?php\n\$total = 1;\nif (\$total > 0) {\n    \$total++;\n}\n";
    $result = new Instrumenter()->instrument(writeSource($code), 'file');

    expect($result->code)->toBe(
        '<?php
\\' . Hits::class . '::$current[\'file\'][0]=1;$total = 1;
'
        . ('\\' . Hits::class . '::$current[\'file\'][1]=1;if ($total > 0) {
')
        . ('    \\' . Hits::class . '::$current[\'file\'][2]=1;$total++;
}
'),
    )
        ->and(substr_count($result->code, "\n"))->toBe(substr_count($code, "\n"))
        ->and($result->probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
            2 => new Probe(4, true, '{main}', 4, 4),
        ]);
});

it('replaces __FILE__ and __DIR__ with the path of the original file', function (): void {
    $path = writeSource("<?php\nreturn [__FILE__, __DIR__];\n");
    $result = new Instrumenter()->instrument($path, 'file');

    expect($result->code)->toContain(var_export($path, true) . ', ' . var_export(dirname($path), true));
});

it('instruments an empty file', function (): void {
    expect(new Instrumenter()->instrument(writeSource(''), 'file'))
        ->code->toBe('')
        ->probes->toBe([]);
});

it('records the outcomes taken when the instrumented code runs', function (): void {
    $classify = instrumentedClosure(<<<'PHP'
    <?php
    return function (int $value): string {
        if ($value > 0) {
            return 'positive';
        }

        return $value < 0 ? 'negative' : 'zero';
    };
    PHP, new Instrumenter());

    expect($classify(5))->toBe('positive')
        ->and(array_keys(Hits::$current['file']))->toBe([0, 1, 3]);

    expect($classify(-1))->toBe('negative')
        ->and($classify(0))->toBe('zero')
        ->and(array_keys(Hits::$current['file']))->toBe([0, 1, 3, 2, 4, 5]);
});

it('keeps the behavior of the code in strict and fast modes', function (): void {
    $code = <<<'PHP'
    <?php
    return function (array $items, ?int $limit): int {
        $sum = 0;
        foreach ($items as $item) {
            if ($item > 10) $sum += 10;
            $sum += $item ?: 1;
        }
        $sum = $limit ?? $sum;
        $sum ??= 0;

        return match (true) {
            $sum > 100 => 100,
            default => $sum,
        } + (fn (int $extra): int => $extra * 2)(1);
    };
    PHP;
    $plain = require writeSource($code);
    $instrumented = instrumentedClosure($code, new Instrumenter(strict: true, fast: true));

    foreach ([[[1, 0, 20], null], [[], 7], [[500], null]] as [$items, $limit]) {
        expect($instrumented($items, $limit))->toBe($plain($items, $limit));
    }

    expect(Hits::$current['file'])->not->toBeEmpty();
});

it('records in fast mode the hits of a declare block that opens a function', function (): void {
    $instrumented = instrumentedClosure("<?php\nreturn static function (): int {\n    declare(ticks=1) {\n        \$value = 1;\n    }\n\n    return \$value;\n};\n", new Instrumenter(fast: true));
    Hits::$current['file'] = [];

    expect($instrumented())->toBe(1)
        ->and(Hits::$current['file'])->toBe([2 => 1, 1 => 1]);
});

it('records the hits of a closure in a constant expression', function (): void {
    $instrumented = instrumentedClosure(<<<'PHP'
    <?php
    final class ClosureConstant
    {
        const SIGN = static function (int $number): int {
            if ($number > 0) {
                return 1;
            }

            return -1;
        };
    }
    return static fn (int $number): int => (ClosureConstant::SIGN)($number);
    PHP, new Instrumenter());
    Hits::$current['file'] = [];

    expect($instrumented(5))->toBe(1)
        ->and(array_keys(Hits::$current['file']))->toEqualCanonicalizing([1, 3, 4]);
})->skip(PHP_VERSION_ID < 80500, 'PHP allows closures in constant expressions from 8.5 on');

it('creates a by-reference arrow function without a warning for a variable missing from its scope', function (): void {
    $code = "<?php\nreturn static function (): array {\n    \$present = 1;\n    \$pick = static fn&() => \$missing;\n\n    return [\$pick(), (fn&() => \$present)()];\n};\n";
    $reported = static function (Closure $closure): array {
        $warnings = [];
        $reporting = error_reporting(E_ALL);
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            if ((error_reporting() & $level) !== 0) {
                $warnings[] = $message;
            }

            return true;
        });

        try {
            $outcome = [$closure(), $warnings];
        } finally {
            restore_error_handler();
            error_reporting($reporting);
        }

        return $outcome;
    };

    expect($reported(instrumentedClosure($code, new Instrumenter())))->toBe($reported(require writeSource($code)))
        ->and($reported(require writeSource($code)))->toBe([[null, 1], []]);
});

it('fingerprints the code of its sources, its mode and the PHP it runs on: the version and the extensions, in order of name', function (): void {
    $contents = implode('', array_map(file_get_contents(...), Instrumenter::sources()));
    $extensions = get_loaded_extensions();
    sort($extensions);
    $php = PHP_VERSION_ID . ':' . implode(',', $extensions);

    expect(new Instrumenter()->fingerprint())->toBe(sha1($contents . '00' . $php))
        ->and(new Instrumenter(strict: true, fast: true)->fingerprint())->toBe(sha1($contents . '11' . $php))
        // The extensions load in an order of their own: `Core` comes first.
        ->and(get_loaded_extensions())->not->toBe($extensions);
});

it('takes as sources the files that decide its output', function (): void {
    $directory = dirname(__DIR__, 2) . '/src';

    expect(Instrumenter::sources())->toBe([
        $directory . '/Instrumenter.php',
        $directory . '/InstrumentingVisitor.php',
        $directory . '/ConditionFolding.php',
        $directory . '/SourceEditor.php',
        $directory . '/Edit.php',
        $directory . '/Probe.php',
        $directory . '/Pattern.php',
        $directory . '/Blade/AnalysisCopy.php',
        $directory . '/Blade/DoubledNewlines.php',
        $directory . '/Blade/LineMap.php',
        $directory . '/Blade/RawBlock.php',
        $directory . '/Blade/ViewInstrumenter.php',
    ]);
});

/** Whether a name is of a class, an interface, a trait or an enum (a class to class_exists): any of them may decide the output. */
function isClassLike(string $name): bool
{
    return class_exists($name) || interface_exists($name) || trait_exists($name);
}

it('takes as sources every class, interface, trait and enum of Sonda they use, but the runtime the output calls, the reading of files and the result that carries it', function (): void {
    $parser = new ParserFactory()->createForHostVersion();
    $classFiles = [];

    foreach (Instrumenter::sources() as $source) {
        $statements = new NodeTraverser(new NameResolver())->traverse($parser->parse(file_get_contents($source)));

        foreach (new NodeFinder()->findInstanceOf($statements, Name::class) as $name) {
            if (str_starts_with($name->toString(), 'Sonda\\') && isClassLike($name->toString())) {
                $classFiles[] = new ReflectionClass($name->toString())->getFileName();
            }
        }
    }

    $directory = dirname(__DIR__, 2) . '/src';

    expect(array_values(array_unique(array_diff($classFiles, Instrumenter::sources()))))
        ->toEqualCanonicalizing([$directory . '/Hits.php', $directory . '/Filesystem.php', $directory . '/InstrumentationResult.php']);
});

it('changes its fingerprint with the mode and keeps it otherwise', function (): void {
    $fingerprints = [
        new Instrumenter()->fingerprint(),
        new Instrumenter(strict: true)->fingerprint(),
        new Instrumenter(fast: true)->fingerprint(),
        new Instrumenter(strict: true, fast: true)->fingerprint(),
    ];

    expect(array_unique($fingerprints))->toHaveCount(4)
        ->and(new Instrumenter()->fingerprint())->toBe($fingerprints[0])
        ->and($fingerprints[0])->toMatch('/^[0-9a-f]{40}$/');
});

it('renders an instrumented template exactly as the original', function (): void {
    $template = <<<'PHP'
    <ul>
    <?php if ($items !== []) { ?>
        <?php foreach ($items as $item): ?>
            <li><?= $item ?></li>
        <?php endforeach ?>
    <?php } ?>
    <?php if ($footer): ?><p>end</p><?php endif ?>
    </ul>
    PHP;
    $render = static function (string $path, array $items, bool $footer): string {
        ob_start();
        require $path;

        return (string) ob_get_clean();
    };
    $original = writeSource($template);
    $instrumented = TemporaryDirectory::create() . '/template.php';
    $code = new Instrumenter(strict: true)->instrument($original, 'file')->code;
    file_put_contents($instrumented, $code);

    foreach ([[['a', 'b'], true], [[], false]] as [$items, $footer]) {
        expect($render($instrumented, $items, $footer))->toBe($render($original, $items, $footer));
    }

    expect(Hits::$current['file'])->not->toBeEmpty()
        ->and(substr_count($code, "\n"))->toBe(substr_count($template, "\n"));
});

it('reads the data after __halt_compiler through constant expressions as the original does', function (): void {
    $code = "<?php\nclass HaltReader { const OFFSET = __COMPILER_HALT_OFFSET__; public function read(int \$offset = __COMPILER_HALT_OFFSET__): string { return substr(file_get_contents(__FILE__), \$offset) . '|' . substr(file_get_contents(__FILE__), self::OFFSET); } }\nreturn static fn (): string => new HaltReader()->read();\n__halt_compiler();DATA";

    expect(instrumentedClosure($code, new Instrumenter())())->toBe('DATA|DATA');
});

it('runs up to __halt_compiler, probing its line, and reads the data after it as the original does', function (bool $strict, bool $fast): void {
    $code = "<?php\necho substr(file_get_contents(__FILE__), __COMPILER_HALT_OFFSET__);\n__halt_compiler();DATA";
    $result = new Instrumenter($strict, $fast)->instrument(writeSource($code), 'file');
    $path = TemporaryDirectory::create() . '/Instrumented.php';
    file_put_contents($path, $result->code);

    ob_start();
    require $path;
    $output = ob_get_clean();

    expect($output)->toBe('DATA')
        ->and($result->probes[1]->lines())->toBe([3])
        ->and(array_keys(Hits::$current['file']))->toBe([0, 1]);
})->with([
    'plain' => [false, false],
    'strict' => [true, false],
    'fast' => [false, true],
    'strict and fast' => [true, true],
]);

it('keeps the output and the lines of a template whose inline HTML starts with a newline', function (string $newline): void {
    $template = "{$newline}<p>x</p>{$newline}<?php echo __LINE__; ?>{$newline}{$newline}<p>y</p><?php echo __LINE__;";
    $render = static function (string $path): string {
        ob_start();
        require $path;

        return (string) ob_get_clean();
    };
    $original = writeSource($template);
    $instrumented = TemporaryDirectory::create() . '/template.php';
    file_put_contents($instrumented, new Instrumenter()->instrument($original, 'file')->code);

    expect($render($original))->toBe("{$newline}<p>x</p>{$newline}3{$newline}<p>y</p>5")
        ->and($render($instrumented))->toBe($render($original));
})->with(["\n", "\r\n", "\r"]);

it('keeps the behavior of ?-> chains, also with undefined values in silent contexts', function (): void {
    $code = <<<'PHP'
    <?php
    return function (?object $order, array $data): array {
        $results   = [];
        $results[] = $order?->customer?->name;
        $results[] = $order?->customer->name;
        $results[] = isset($data['user']?->name);
        $results[] = empty($data['user']?->name);
        $results[] = $data['user']?->name ?? 'none';
        $results[] = $order?->total();

        return $results;
    };
    PHP;
    $order = new class() {
        public object $customer;

        public function __construct()
        {
            $this->customer = (object) ['name' => 'Ana'];
        }

        public function total(): int
        {
            return 10;
        }
    };
    $plain = require writeSource($code);

    foreach ([true, false] as $strict) {
        $instrumented = instrumentedClosure($code, new Instrumenter(strict: $strict, fast: true));

        foreach ([[$order, ['user' => $order->customer]], [null, []]] as [$value, $data]) {
            expect($instrumented($value, $data))->toBe($plain($value, $data));
        }
    }

    expect(Hits::$current['file'])->not->toBeEmpty();
});

it('keeps undefined keys on the left of ?? silent when that side has a line of its own', function (): void {
    $code = <<<'PHP'
    <?php
    return function (array $overrides, array $defaults): string {
        return $overrides['tone']
            ?? $defaults['tone']
            ?? 'neutral';
    };
    PHP;
    $plain = require writeSource($code);
    $instrumented = instrumentedClosure($code, new Instrumenter(strict: true, fast: true));

    foreach ([[[], []], [[], ['tone' => 'formal']], [['tone' => 'casual'], []]] as [$overrides, $defaults]) {
        expect($instrumented($overrides, $defaults))->toBe($plain($overrides, $defaults));
    }
});

it('places probes correctly after multibyte text', function (): void {
    $code = <<<'PHP'
    <?php
    return function (bool $urgente): string {
        $prefixo = 'Atenção: operação não concluída (ação necessária)';

        return $urgente ? "{$prefixo}!" : $prefixo;
    };
    PHP;
    $plain = require writeSource($code);
    $instrumented = instrumentedClosure($code, new Instrumenter(strict: true, fast: true));

    expect($instrumented(true))->toBe($plain(true))
        ->and($instrumented(false))->toBe($plain(false))
        ->and(array_keys(Hits::$current['file']))->toBe([0, 1, 2, 3, 4]);
});

it('fails when the file cannot be read', function (): void {
    expect(fn (): InstrumentationResult => new Instrumenter()->instrument('/missing/File.php', 'file'))
        ->toThrow(RuntimeException::class, 'The file /missing/File.php could not be read.');
});

it('fails on code that does not parse, which the parser never answers with an empty tree', function (): void {
    expect(fn (): InstrumentationResult => new Instrumenter()->instrumentCode('<?php if (', '/project/File.php', 'file'))
        ->toThrow(Error::class);
});

it('fails on a nested ternary without parentheses, which parses but PHP does not compile, as on code that does not parse', function (string $ternary): void {
    expect(fn (): InstrumentationResult => new Instrumenter()->instrumentCode("<?php\nreturn \$a\n    {$ternary};\n", '/project/File.php', 'file'))
        ->toThrow(Error::class, 'Unparenthesized nested ternary operators are not supported on line 2');
})->with([
    'a ternary in a ternary' => ['? 1 : $b ? 2 : 3'],
    'a ternary in a short one' => ['? 1 : 0 ?: 3'],
    'a short ternary in a ternary' => ['?: $b ? 2 : 3'],
]);

it('instruments the nested ternaries PHP compiles: in parentheses, in an operand, or short ones alone', function (string $ternary): void {
    $code = "<?php\nreturn static function (\$a, \$b) {\n    return {$ternary};\n};\n";
    $plain = require writeSource($code);
    $instrumented = instrumentedClosure($code, new Instrumenter());

    foreach ([[0, 0], [1, 0], [0, 1]] as [$first, $second]) {
        expect($instrumented($first, $second))->toBe($plain($first, $second));
    }
})->with([
    'in parentheses' => ["(\$a\n        ? 1\n        : \$b) ?: 3"],
    'in parentheses that start with others' => ["((\$a)\n        ? 1\n        : \$b) ?: 3"],
    'in the else operand' => ["\$a ? 1 : (\$b\n        ?: 3)"],
    'in the if operand' => ["\$a ? \$b\n        ? 1 : 2 : 3"],
    'short ones' => ["\$a\n        ?: \$b ?: 3"],
]);

it('names the file-level code as asked, so its branches can count toward a declared function', function (): void {
    $result = new Instrumenter(strict: true)->instrumentCode("<?php\nif (\$a) {\n    echo 1;\n}\n", '/project/view.php', 'f', 'view');

    expect(array_map(static fn (Probe $probe): string => $probe->functionName, $result->probes))->toBe(['view', 'view', 'view'])
        ->and(array_filter($result->probes, static fn (Probe $probe): bool => $probe->countsAsBranch()))->toHaveCount(2);
});

it('keeps the notes on \$path and \$mainScope in the one doc comment PHP attaches to instrumentCode', function (): void {
    $documentation = (string) new ReflectionMethod(Instrumenter::class, 'instrumentCode')->getDocComment();

    expect($documentation)->toMatch('/@param string +\$path /')
        ->and($documentation)->toMatch('/@param string +\$mainScope /');
});
