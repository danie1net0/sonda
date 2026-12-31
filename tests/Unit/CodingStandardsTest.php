<?php

declare(strict_types=1);

use PhpParser\{Node, NodeFinder, ParserFactory};
use PhpParser\Node\{FunctionLike, Identifier, Name, PropertyItem, UseItem};
use PhpParser\Node\Expr\{Array_, ArrowFunction, FuncCall, Variable};
use PhpParser\Node\Stmt\{ClassLike, ClassMethod, ElseIf_, Else_, Function_, GroupUse, If_, Namespace_, Return_, Use_};

/** @return Generator<string, array{string}> */
function codingStandardFiles(): Generator
{
    $root = dirname(__DIR__, 2);

    foreach (['src', 'tests/Unit', 'tests/Feature', 'tests/Support', 'tools'] as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $arguments = [];
            $arguments[] = $file->getPathname();

            yield substr($file->getPathname(), strlen($root) + 1) => $arguments;
        }
    }

    foreach (['autoload.php', 'bootstrap.php', 'prepend.php', 'report.php', 'bin/sonda', 'tests/Pest.php'] as $entry) {
        $arguments = [];
        $arguments[] = $root . '/' . $entry;

        yield $entry => $arguments;
    }
}

/** @return list<string> */
function controlFlowViolations(Node $node, int $depth = 0): array
{
    $depth = $node instanceof FunctionLike ? 0 : $depth;
    $violations = [];

    if ($node instanceof Else_ || $node instanceof ElseIf_) {
        $violations[] = 'else/elseif on line ' . $node->getStartLine();
    }

    if ($node instanceof If_ && $depth > 0) {
        $violations[] = 'nested if on line ' . $node->getStartLine();
    }

    $depth += (int) ($node instanceof If_);

    foreach ($node->getSubNodeNames() as $name) {
        $children = is_array($node->{$name}) ? $node->{$name} : [$node->{$name}];

        foreach ($children as $child) {
            if (! $child instanceof Node) {
                continue;
            }

            foreach (controlFlowViolations($child, $depth) as $violation) {
                $violations[] = $violation;
            }
        }
    }

    return $violations;
}

it('keeps executable code flat, leaving syntax samples in fixture strings alone', function (string $file): void {
    $nodes = new ParserFactory()->createForHostVersion()->parse(file_get_contents($file));

    foreach ($nodes as $node) {
        expect(controlFlowViolations($node))->toBe([], $file);
    }
})->with(codingStandardFiles());

it('composes returned arrays by assignment', function (string $file): void {
    $nodes = new ParserFactory()->createForHostVersion()->parse(file_get_contents($file));
    $returns = new NodeFinder()->find($nodes, static fn (Node $node): bool => $node instanceof Return_ || $node instanceof ArrowFunction);
    $violations = [];

    foreach ($returns as $return) {
        // Configuration files may return literals.
        if ($return->expr instanceof Array_ && $return->expr->items !== [] && basename($file) !== 'phpstan-for-installed-coverage.php') {
            $violations[] = $return->getStartLine();
        }
    }

    expect($violations)->toBe([], $file);
})->with(codingStandardFiles());

/**
 * The native functions PHP 8.5 compiles frameless. Called unqualified inside a namespace, each one
 * compiles a fallback jump that only its import removes.
 *
 * @return list<string>
 */
function framelessFunctions(): array
{
    $functions = [];
    $functions[] = 'class_exists';
    $functions[] = 'dechex';
    $functions[] = 'dirname';
    $functions[] = 'implode';
    $functions[] = 'in_array';
    $functions[] = 'is_numeric';
    $functions[] = 'max';
    $functions[] = 'min';
    $functions[] = 'preg_match';
    $functions[] = 'preg_replace';
    $functions[] = 'property_exists';
    $functions[] = 'str_contains';
    $functions[] = 'str_replace';
    $functions[] = 'str_starts_with';
    $functions[] = 'strpos';
    $functions[] = 'strstr';
    $functions[] = 'strtr';
    $functions[] = 'substr';
    $functions[] = 'trim';

    return $functions;
}

/**
 * The functions a file imports, each with the line of its import.
 *
 * @param array<Node> $nodes
 *
 * @return list<array{string, int}>
 */
function functionImports(array $nodes): array
{
    $imports = [];

    foreach (new NodeFinder()->find($nodes, static fn (Node $node): bool => $node instanceof Use_ || $node instanceof GroupUse) as $use) {
        foreach ($use->uses as $import) {
            $type = $use->type === Use_::TYPE_UNKNOWN ? $import->type : $use->type;

            if ($type !== Use_::TYPE_FUNCTION) {
                continue;
            }

            $imports[] = [strtolower($import->name->toString()), $import->getStartLine()];
        }
    }

    return $imports;
}

it('imports only frameless native functions and never constants', function (string $file): void {
    $nodes = new ParserFactory()->createForHostVersion()->parse(file_get_contents($file));
    $violations = [];

    foreach (new NodeFinder()->find($nodes, static fn (Node $node): bool => $node instanceof Use_ || $node instanceof GroupUse) as $use) {
        if ($use->type === Use_::TYPE_CONSTANT) {
            $violations[] = 'constant import on line ' . $use->getStartLine();
        }
    }

    foreach (functionImports($nodes) as [$function, $line]) {
        if (! in_array($function, framelessFunctions(), true)) {
            $violations[] = 'function import on line ' . $line;
        }
    }

    expect($violations)->toBe([], $file);
})->with(codingStandardFiles());

it('imports each frameless native function it calls inside a namespace', function (string $file): void {
    $nodes = new ParserFactory()->createForHostVersion()->parse(file_get_contents($file));
    $imported = array_column(functionImports($nodes), 0);
    // Outside a namespace a call goes straight to the native function: there is no fallback to remove.
    $calls = new NodeFinder()->findFirstInstanceOf($nodes, Namespace_::class) instanceof Node ? new NodeFinder()->findInstanceOf($nodes, FuncCall::class) : [];
    $violations = [];

    foreach ($calls as $call) {
        if (! $call->name instanceof Name || ! $call->name->isUnqualified()) {
            continue;
        }

        $function = strtolower($call->name->toString());

        if (in_array($function, framelessFunctions(), true) && ! in_array($function, $imported, true)) {
            $violations[] = $function . ' on line ' . $call->getStartLine();
        }
    }

    expect($violations)->toBe([], $file);
})->with(codingStandardFiles());

it('keeps a dedicated test file for each source class', function (): void {
    $root = dirname(__DIR__, 2);

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $relative = substr($file->getPathname(), strlen($root . '/src/'), -4);

        expect(is_file($root . '/tests/Unit/' . $relative . 'Test.php'))->toBeTrue($relative);
    }
});

it('names variables, parameters, properties, functions, methods and classes in full words', function (string $file): void {
    $abbreviations = ['arg', 'args', 'arr', 'cb', 'cfg', 'cnt', 'conf', 'cov', 'ctx', 'cur', 'curr', 'cwd', 'def', 'dest', 'dst', 'elem', 'err', 'fn', 'func', 'idx', 'info', 'len', 'msg', 'num', 'obj', 'opt', 'opts', 'orig', 'param', 'params', 'pos', 'prev', 'req', 'res', 'resp', 'ret', 'src', 'str', 'tmp', 'val'];
    $nodes = new ParserFactory()->createForHostVersion()->parse(file_get_contents($file));
    $violations = [];

    foreach (new NodeFinder()->find($nodes, static fn (Node $node): bool => $node instanceof Variable || $node instanceof PropertyItem || $node instanceof Function_ || $node instanceof ClassMethod || $node instanceof ClassLike) as $node) {
        $name = $node instanceof Variable ? $node->name : $node->name?->toString();

        // A variable variable ($$name) and an anonymous class have no name to read.
        if (! is_string($name)) {
            continue;
        }

        // Each word of a camelCase or snake_case name counts: $hitsA ends in a loose letter.
        $words = preg_split('/(?<=[a-z0-9])(?=[A-Z])|_/', $name, flags: PREG_SPLIT_NO_EMPTY);
        $short = array_filter($words, static fn (string $word): bool => preg_match('/^[a-z]$/i', $word) === 1 || in_array(strtolower($word), $abbreviations, true));

        if ($short !== []) {
            $violations[] = ($node instanceof Variable ? '$' : '') . $name . ' on line ' . $node->getStartLine();
        }
    }

    expect($violations)->toBe([], $file);
})->with(codingStandardFiles());

it('aliases an import only when its name clashes with another one', function (string $file): void {
    $nodes = new ParserFactory()->createForHostVersion()->parse(file_get_contents($file));
    $names = [];
    $aliased = [];

    foreach (new NodeFinder()->findInstanceOf($nodes, ClassLike::class) as $class) {
        if ($class->name !== null) {
            $names[] = $class->name->toString();
        }
    }

    foreach (new NodeFinder()->find($nodes, static fn (Node $node): bool => $node instanceof Use_ || $node instanceof GroupUse) as $use) {
        foreach ($use->uses as $import) {
            $names[] = $import->name->getLast();
        }

        foreach (array_filter($use->uses, static fn (UseItem $import): bool => $import->alias instanceof Identifier) as $import) {
            $aliased[$import->getStartLine()] = $import->name->getLast();
        }
    }

    $counts = array_count_values($names);
    $violations = [];

    foreach ($aliased as $line => $name) {
        if ($counts[$name] === 1) {
            $violations[] = $name . ' on line ' . $line;
        }
    }

    expect($violations)->toBe([], $file);
})->with(codingStandardFiles());
