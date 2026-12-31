<?php

declare(strict_types=1);

use PhpParser\{Modifiers, Node};
use PhpParser\Node\Expr;
use PhpParser\{NodeFinder, NodeTraverser, ParserFactory};
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Stmt\{ClassConst, Class_, Expression, Interface_};
use PhpParser\NodeVisitor\NameResolver;
use Sonda\ConditionFolding;

/**
 * The statements of a piece of code, with the names NameResolver resolves in attributes, as the
 * instrumenter has them.
 *
 * @return array<Node>
 */
function resolvedStatements(string $code): array
{
    /** @var array<Node> $statements */
    $statements = new ParserFactory()->createForHostVersion()->parse($code);

    return new NodeTraverser(new NameResolver(new Collecting(), ['replaceNodes' => false]))->traverse($statements);
}

/**
 * The first expression a statement of a piece of code is.
 */
function firstExpressionOf(string $code): Expr
{
    /** @var Expression $statement */
    $statement = new NodeFinder()->findFirstInstanceOf(resolvedStatements($code), Expression::class);

    return $statement->expr;
}

/**
 * The expressions of a list of conditions, as the instrumenter has them.
 *
 * @return list<Expr>
 */
function conditionList(string $conditions): array
{
    /** @var Array_ $array */
    $array = firstExpressionOf("<?php\n[{$conditions}];\n");
    $expressions = [];

    foreach ($array->items as $item) {
        $expressions[] = $item->value;
    }

    return $expressions;
}

/**
 * What PHP compares on a line of its own among the conditions of a switch or a match, by their
 * index, as the source of what it compares there, after the code of a prelude: a namespace and its
 * imports.
 *
 * @param array<string, mixed>                $classConstants
 * @param array<string, array<string, mixed>> $fileClasses
 * @param array<string, bool>                 $scopeNames
 *
 * @return array<int, string>
 */
function comparedConditions(string $conditions, bool $isSwitch, string $prelude = '', array $classConstants = [], array $fileClasses = [], array $scopeNames = []): array
{
    $code = "<?php\n{$prelude}\n[{$conditions}];\n";
    /** @var Array_ $array */
    $array = firstExpressionOf($code);
    $expressions = [];

    foreach ($array->items as $item) {
        $expressions[] = $item->value;
    }

    $folding = new ConditionFolding($classConstants, $fileClasses, $scopeNames);
    $comparisons = $isSwitch ? $folding->switchComparisons($expressions) : $folding->matchComparisons($expressions);
    $sources = [];

    foreach ($comparisons as $index => $comparison) {
        $sources[$index] = substr($code, $comparison->getStartFilePos(), $comparison->getEndFilePos() + 1 - $comparison->getStartFilePos());
    }

    return $sources;
}

/**
 * The constants of a class after a constant `NAME` of a value, as PHP folds it where it is declared,
 * declared with attributes.
 *
 * @param array<string, mixed> $constants      those declared before
 * @param array<string, mixed> $classConstants those `self::` names
 *
 * @return array<string, mixed>
 */
function foldedConstant(string $value, string $prelude = '', array $constants = [], array $classConstants = [], string $attributes = ''): array
{
    /** @var ClassConst $declaration */
    $declaration = new NodeFinder()->findFirstInstanceOf(resolvedStatements("<?php\n{$prelude}\nclass K { {$attributes} const NAME = {$value}; }\n"), ClassConst::class);

    return new ConditionFolding($classConstants, [], [])->withConstant($constants, $declaration, $declaration->consts[0]);
}

/** The class a piece of code declares first, its names resolved. */
function declaredClass(string $code): Class_|Interface_
{
    /** @var Class_|Interface_ $class */
    $class = new NodeFinder()->findFirst(resolvedStatements($code), static fn (Node $node): bool => $node instanceof Class_ || $node instanceof Interface_);

    return $class;
}

it('leaves on the line of a switch the cases PHP folds to ints, and gives the literals', function (): void {
    expect(comparedConditions("-1, 2 * 3, 7, PHP_INT_MAX, __LINE__, [5][0], 1 <=> 2, +2", true))->toBe([2 => '7']);
});

it('ends the folding of a switch at a value of another type than the first one', function (): void {
    expect(comparedConditions("-1, 'x' . 'y', -2", true))->toBe([1 => "'x' . 'y'", 2 => '-2'])
        ->and(comparedConditions("'a', -1, 'b'", true))->toBe([0 => "'a'", 2 => "'b'"])
        ->and(comparedConditions("'a', 1, -1", true))->toBe([0 => "'a'", 1 => '1', 2 => '-1'])
        ->and(comparedConditions("'a', 'b'", true))->toBe([0 => "'a'", 1 => "'b'"]);
});

it('ends the folding of a switch at a numeric string', function (): void {
    expect(comparedConditions("'a', '5', 'b' . 'c'", true))->toBe([0 => "'a'", 1 => "'5'", 2 => "'b' . 'c'"])
        ->and(comparedConditions("'a', 1 . 2, -1 . 'b'", true))->toBe([0 => "'a'", 1 => '1 . 2', 2 => "-1 . 'b'"]);
});

it('leaves on the line of a switch a concatenation PHP folds of more than literals', function (): void {
    expect(comparedConditions("'x', -1 . 'b', 'b' . -1, 'y'", true))->toBe([0 => "'x'", 3 => "'y'"]);
});

it('folds a scalar cast, to a string of what is not a float', function (): void {
    expect(comparedConditions('1, (string) 5, -1', true))->toBe([0 => '1', 2 => '-1'])
        ->and(comparedConditions("-1, (int) '3', +2", true))->toBe([]);
})->skip(PHP_VERSION_ID < 80500, 'PHP folds casts from 8.5 on');

it('ends the folding at a cast before PHP 8.5, which compiles it as written, on its own line', function (string $condition): void {
    // php -p on 8.4: `CAST (string) int(5)`, `BOOL int(1)`, on the line of the condition.
    expect(comparedConditions("-1, {$condition}, -2", true))->toBe([1 => $condition, 2 => '-2'])
        ->and(comparedConditions("-1, {$condition}, -2", false))->toBe([1 => $condition, 2 => '-2']);
})->with([
    'a cast to a string' => ['(string) 5'],
    'a cast to an int' => ["(int) '3'"],
    'a cast to a float' => ["(float) '1'"],
    'a cast to a bool' => ['(bool) 1'],
    'a cast to an array' => ['(array) 1'],
])->skip(PHP_VERSION_ID >= 80500, 'PHP folds casts from 8.5 on');

it('ends the folding at a value no jump table holds, which PHP still folds', function (string $condition): void {
    expect(comparedConditions("-1, {$condition}, -2", true))->toBe([2 => '-2'])
        ->and(comparedConditions("-1, {$condition}, -2", false))->toBe([2 => '-2']);
})->with([
    'true' => ['true'],
    'null' => ['null'],
    'a float it computes' => ['-1.5'],
    'an array' => ['[1]'],
    'a constant of PHP of another type' => ['M_PI'],
]);

it('ends the folding at a cast no jump table holds, which PHP folds from 8.5 on', function (string $condition): void {
    // php -p on 8.5: `IS_IDENTICAL CV0($v) array(...)` for the cast to an array, on the line of the match.
    expect(comparedConditions("-1, {$condition}, -2", true))->toBe([2 => '-2'])
        ->and(comparedConditions("-1, {$condition}, -2", false))->toBe([2 => '-2']);
})->with([
    'a cast to a float' => ["(float) '1'"],
    'a cast to a bool' => ['(bool) 1'],
    'a cast to an array' => ['(array) 1'],
])->skip(PHP_VERSION_ID < 80500, 'PHP folds casts from 8.5 on');

it('gives a literal that ends the folding, and every condition after it', function (): void {
    expect(comparedConditions('-1, 1.5, -2', true))->toBe([1 => '1.5', 2 => '-2'])
        ->and(comparedConditions('1, 2, 2.5', false))->toBe([0 => '1', 1 => '2', 2 => '2.5']);
});

it('ends the folding at a condition PHP compiles as written, on its own line', function (string $condition): void {
    expect(comparedConditions("-1, {$condition}, -2", true))->toBe([1 => $condition, 2 => '-2'])
        ->and(comparedConditions("-1, {$condition}, -2", false))->toBe([1 => $condition, 2 => '-2']);
})->with([
    'a variable' => ['$value'],
    'a call' => ['f()'],
    'an interpolated string' => ['"a{$value}"'],
    'an operation that throws' => ['1 % 0'],
    'an operation that warns' => ["'5 apples' + 1"],
    'an operation on a value of the wrong type' => ['[] + 1'],
    'a float cast to a string' => ['(string) 1.5'],
    'an array cast to a string' => ['(string) [1]'],
    'a cast to an object' => ['(object) []'],
    'a float too large for an int cast to one, which warns' => ['(int) 1e100'],
    'NAN cast to a bool, which warns' => ['(bool) NAN'],
    'a constant PHP does not know' => ['SONDA_UNKNOWN'],
    'a constant of another class' => ['Other::LIMIT'],
    'a constant by static::' => ['static::LIMIT'],
    'a constant of a dynamic class' => ['$class::LIMIT'],
    'a constant of a dynamic name' => ['self::{$name}'],
    'a constant self:: names, but PHP does not know' => ['self::LIMIT'],
    'a constant by parent::' => ['parent::LIMIT'],
    'the class of static::' => ['static::class'],
    'the class of self:: where PHP does not know it' => ['self::class'],
    'the class of parent:: where PHP does not know it' => ['parent::class'],
    'a deprecated constant of PHP' => ['E_STRICT'],
    'a constant of PHP that holds a resource' => ['STDIN'],
    'the class of the code in a trait' => ['__CLASS__'],
]);

it('folds a constant of PHP by a name a namespace does not make it look up at run time', function (): void {
    expect(comparedConditions('-1, PHP_INT_MAX, -2', true))->toBe([])
        ->and(comparedConditions('-1, \PHP_INT_MAX, -2', true, 'namespace App;'))->toBe([])
        ->and(comparedConditions('-1, PHP_INT_MAX, -2', true, 'namespace App;'))->toBe([1 => 'PHP_INT_MAX', 2 => '-2'])
        ->and(comparedConditions('-1, PHP_INT_MAX, E_ALL, -2', true, 'namespace App; use const PHP_INT_MAX, E_ALL;'))->toBe([])
        ->and(comparedConditions('-1, BIG, -2', true, 'namespace App; use const PHP_INT_MAX as BIG;'))->toBe([])
        ->and(comparedConditions('-1, BIG, -2', true, 'namespace App; use const App\\BIG;'))->toBe([1 => 'BIG', 2 => '-2']);
});

it('leaves a deprecated constant of PHP to the run, which warns of it', function (): void {
    expect(comparedConditions('-1, E_ALL, E_STRICT, -2', true))->toBe([2 => 'E_STRICT', 3 => '-2']);
});

it('leaves a constant of the user to the run', function (): void {
    if (! defined('SONDA_FOLDING_USER_CONSTANT')) {
        define('SONDA_FOLDING_USER_CONSTANT', 3);
    }

    expect(comparedConditions('-1, SONDA_FOLDING_USER_CONSTANT, -2', true))->toBe([1 => 'SONDA_FOLDING_USER_CONSTANT', 2 => '-2']);
});

it('folds the name of a class and the magic constants to the values PHP gives them where the code is', function (): void {
    $scope = [];
    $scope['__CLASS__'] = 'App\\Order';
    $scope['__FUNCTION__'] = 'total';
    $scope['__NAMESPACE__'] = '';

    expect(comparedConditions("'a', Foo::class, \\Bar\\Baz::CLASS, __CLASS__, __FUNCTION__, 'b'", true, scopeNames: $scope))->toBe([0 => "'a'", 5 => "'b'"])
        ->and(comparedConditions('-1, __LINE__, -2', true))->toBe([])
        ->and(comparedConditions("__NAMESPACE__ ? 'a' : 'b', __CLASS__ ? 'c' : 'd', 'e'", true, scopeNames: $scope))->toBe([0 => "'b'", 1 => "'c'", 2 => "'e'"])
        ->and(comparedConditions("__CLASS__ === 'App\\Order' ? 'a' : 'b', __FUNCTION__ === 'Order' ? 'c' : 'd', 'e'", true, scopeNames: $scope))->toBe([0 => "'a'", 1 => "'d'", 2 => "'e'"])
        ->and(comparedConditions("'a', __METHOD__, 'b'", true, scopeNames: $scope))->toBe([0 => "'a'", 1 => '__METHOD__', 2 => "'b'"]);
});

it('gives the name of a class the one its import or the namespace gives it', function (): void {
    $kinds = [];
    $kinds['A'] = 'a';
    $classes = [];
    $classes['app\\kinds'] = $kinds;

    expect(comparedConditions("'x', K::A, 'y'", true, 'namespace App; use App\\Kinds as K;', [], $classes))->toBe([0 => "'x'", 2 => "'y'"])
        ->and(comparedConditions("'x', Kinds::A, 'y'", true, 'namespace App;', [], $classes))->toBe([0 => "'x'", 2 => "'y'"])
        ->and(comparedConditions("'x', K::A, 'y'", true, 'namespace Other; use App\\Kinds as K;', [], $classes))->toBe([0 => "'x'", 2 => "'y'"])
        ->and(comparedConditions("'x', K::A, 'y'", true, 'namespace App;', [], $classes))->toBe([0 => "'x'", 1 => 'K::A', 2 => "'y'"])
        ->and(comparedConditions("K::class, 'App\\Kinds' ? 1 : 2", true, 'namespace App; use App\\Kinds as K;'))->toBe([1 => '1']);
});

it('folds the class of self:: and parent:: where PHP knows it', function (): void {
    $scope = [];
    $scope['self::class'] = 'App\\Child';
    $scope['parent::class'] = 'App\\Rates';

    expect(comparedConditions("'a', self::class, parent::CLASS, 'b'", true, scopeNames: $scope))->toBe([0 => "'a'", 3 => "'b'"])
        ->and(comparedConditions("self::class === 'App\\Child' ? 'a' : 'b', parent::class === 'App\\Child' ? 'c' : 'd'", true, scopeNames: $scope))->toBe([0 => "'a'", 1 => "'d'"]);
});

it('folds a constant self:: names with the value PHP folded it to, and leaves another to the run', function (): void {
    $constants = [];
    $constants['LOW'] = 1;
    $constants['NAME'] = 'n';

    expect(comparedConditions('self::LOW, -1', true, '', $constants))->toBe([])
        ->and(comparedConditions('self::LOW, self::NAME, -1', true, '', $constants))->toBe([2 => '-1'])
        ->and(comparedConditions('self::LOW, self::HIGH, -1', true, '', $constants))->toBe([1 => 'self::HIGH', 2 => '-1']);
});

it('compares on its own line the literal a folded ternary or ?? comes down to', function (): void {
    expect(comparedConditions('PHP_INT_SIZE > 4 ? 8 : 4, null ?? 7, 8 ?? 9, 5 ?: 6, 0 ?: 6, true ? -3 : 4, PHP_INT_SIZE < 4 ? 1 : -1', true))
        ->toBe([0 => '8', 1 => '7', 2 => '8', 3 => '5', 4 => '6']);
});

it('folds a read of an element PHP knows: a key a constant array has, an offset within a string', function (): void {
    expect(comparedConditions("[1, 'a'][1], 'b'", false))->toBe([])
        ->and(comparedConditions("[5 => 'a']['5'], 'b'", false))->toBe([])
        ->and(comparedConditions("'abc'[1], 'abc'[0], 'abc'['2'], 'abc'['1 '], PHP_EOL[0], 'z'", false))->toBe([])
        ->and(comparedConditions("['k' => 'z']['k'] ?? 'x', [null][0] ?? 'y', [1][0] ?? 'w', 'b'", false))->toBe([]);
});

it('gives the keys of the reads of a string by an offset the key only starts with, the outermost one as a whole, by the integer PHP folds them by', function (): void {
    $code = "<?php\n'abc'['2x'] . 'abc'['1'] . 'abc'[0] . ['1x' => 'k']['1x'] . 'abc'['abc'[' 1x'] . 'x'] . 'abc'[('abc'['1x'] === 'b') . 'x'] . 'abc'['1x']['0y'];\n";
    $offsets = new ConditionFolding([], [], [])->leadingIntegerOffsets(firstExpressionOf($code));
    $keys = [];

    foreach ($offsets as $key) {
        $keys[] = [substr($code, $key->getStartFilePos(), $key->getEndFilePos() + 1 - $key->getStartFilePos()), $offsets[$key]];
    }

    expect($keys)->toBe([["'2x'", 2], ["' 1x'", 1], ["('abc'['1x'] === 'b') . 'x'", 1], ["'0y'", 0], ["'1x'", 1]]);
});

it('gives the keys of the parts PHP folds in place of a condition it does not fold as a whole, as far as it folds through what holds them', function (string $condition, array $expected): void {
    $code = "<?php\n{$condition};\n";
    $offsets = new ConditionFolding([], [], [])->leadingIntegerOffsets(firstExpressionOf($code));
    $keys = [];

    foreach ($offsets as $key) {
        $keys[] = [substr($code, $key->getStartFilePos(), $key->getEndFilePos() + 1 - $key->getStartFilePos()), $offsets[$key]];
    }

    expect($keys)->toBe($expected);
})->with([
    'an operation' => ["'abc'['1x'] . \$y . 'abc'['2x']", [["'1x'", 1], ["'2x'", 2]]],
    'a read by a variable key' => ["'abc'['abc'['1x'] . \$y]", [["'1x'", 1]]],
    'a ternary of a variable condition' => ["\$y ? 'abc'['1x'] : 'abc'['2x']", [["'1x'", 1], ["'2x'", 2]]],
    'a short ternary of a variable condition' => ["\$y ?: 'abc'['1x']", [["'1x'", 1]]],
    'a ternary of a constant condition, the operand it picks' => ["'abc'['0x'] === 'z' ? 'abc'['2x'] . \$y : 'abc'['1x'] . \$y", [["'0x'", 0], ["'1x'", 1]]],
    'a ternary of a constant condition that holds' => ["'abc'['0x'] ? 'abc'['2x'] . \$y : 'abc'['1x'] . \$y", [["'0x'", 0], ["'2x'", 2]]],
    'a call, which PHP does not fold through' => ["strval('abc'['1x']) . 'abc'['2x'] . \$y", [["'2x'", 2]]],
    'a folded read of an array, the keys in what it reads' => ["['k' => 'abc'['1x']]['k'] . \$y", [["'1x'", 1]]],
    'a variable' => ['$y', []],
]);

it('folds an offset of a string by the integer its string starts with, as PHP reads it while folding, without the warning of the run', function (): void {
    // php -p: a MATCH jump table, no FETCH_DIM_R: PHP reads the offset with is_numeric_string(), errors allowed.
    expect(comparedConditions("'abc'['2x'], 'abc'[' 2x'], 'abc'['+1x'], 'abc'['0x1'], 'abc'['1ex'], 'abc'['1e+x'], 'abc'[\"\\n1x\"], 'abc'[\"\\t\\v2x\"], 'abc'['1 x'], 'z'", false))->toBe([]);
});

it('leaves to the run a read of an element PHP does not know, under ?? too, and every condition after it', function (string $read): void {
    expect(comparedConditions("{$read}, 'b'", false))->toBe([0 => $read, 1 => "'b'"]);
})->with([
    'a missing key' => ['[1][5]'],
    'a missing key under ??' => ["[1][5] ?? 'x'"],
    'a key no array has under ??' => ["[1 => 'a']['01'] ?? 'q'"],
    'a float key' => ['[1, 2][1.0]'],
    'a bool key' => ['[1][false]'],
    'a negative offset' => ["'abc'[-1]"],
    'an offset past the string' => ["'abc'[3]"],
    'an offset past the string under ??' => ["'abc'[5] ?? 'q'"],
    'a float offset' => ["'abc'[1.0]"],
    'a string offset that is no int' => ["'abc'['1.0']"],
    'a string offset that is no number' => ["'abc'['x']"],
    'a string offset that starts with no number' => ["'abc'['x2']"],
    'a string offset that starts with a float' => ["'abc'['1.5x']"],
    'a string offset that starts with an int and a point' => ["'abc'['1.x']"],
    'a string offset that starts with an exponent' => ["'abc'['1e1x']"],
    'a string offset that starts with a negative int' => ["'abc'['-1x']"],
    'a string offset that starts with an int past the string' => ["'abc'['9x']"],
    'a string offset that starts with an int past PHP_INT_MAX' => ["'abc'['99999999999999999999x']"],
    'an offset of an int' => ['PHP_INT_MAX[0]'],
    'a string offset past the string' => ["'abc'['3']"],
    'an offset right past the string under ??' => ["'abc'[3] ?? 'q'"],
    'a negative offset under ??' => ["'abc'[-1] ?? 'q'"],
    'a float offset under ??' => ["'abc'[1.0] ?? 'q'"],
    'a float key under ??' => ["[1, 2][1.0] ?? 'q'"],
    'a bool key under ??' => ["[1][false] ?? 'q'"],
    'an offset of an int under ??' => ["PHP_INT_MAX[0] ?? 'q'"],
    'a string offset that is no int under ??' => ["'abc'['1.0'] ?? 'q'"],
    'a read in an operation' => ["'abc'[-1] . 'x'"],
    'a read in an array' => ["['abc'[-1]][0]"],
    'a read on the right of &&' => ["(true && 'abc'[-1]) ? 'c' : 'd'"],
    'a read on the right of ?? after null' => ["null ?? 'abc'[-1]"],
]);

it('reads an element PHP does not know only in the operands it evaluates, as it picks them', function (): void {
    expect(comparedConditions("0 ?? 'abc'[-1], 'z'", false))->toBe([])
        ->and(comparedConditions("true ? 'a' : 'abc'[-1], false ? 'abc'[-1] : 'b', 1 ?? 'abc'[-1], (true || 'abc'[-1]) ? 'c' : 'd', (false && 'abc'[-1]) ? 'e' : 'f', (true or 'abc'[-1]) ? 'g' : 'h', (false and 'abc'[-1]) ? 'i' : 'j', 'z'", false))->toBe([])
        ->and(comparedConditions("null ?? 'abc'[-1], 'z'", false))->toBe([0 => "null ?? 'abc'[-1]", 1 => "'z'"])
        ->and(comparedConditions("(false || 'abc'[-1]) ? 'c' : 'd', 'z'", false))->toBe([0 => "(false || 'abc'[-1]) ? 'c' : 'd'", 1 => "'z'"])
        ->and(comparedConditions("(true && 'abc'[-1]) ? 'c' : 'd', 'z'", false))->toBe([0 => "(true && 'abc'[-1]) ? 'c' : 'd'", 1 => "'z'"])
        ->and(comparedConditions("['abc'[-1]][0], 'z'", false))->toBe([0 => "['abc'[-1]][0]", 1 => "'z'"]);
});

it('tells the condition PHP evaluates last while compiling, the one that ends the run of folded ones', function (): void {
    $folding = new ConditionFolding([], [], []);

    expect($folding->lastEvaluated(conditionList("1, 2, \$a, 3"), false))->toBe(2)
        ->and($folding->lastEvaluated(conditionList('1, true, 3'), false))->toBe(1)
        ->and($folding->lastEvaluated(conditionList("1, 'a', 3"), true))->toBe(1)
        ->and($folding->lastEvaluated(conditionList('1, 2'), false))->toBe(2);
});

it('tells a condition PHP does not fold whose last part it compiles is one it folded ahead, through what it folds the parts of', function (string $condition, bool $endsFolded): void {
    // php -p, for `$max ?? PHP_INT_MAX` in `match ($mode)`: `COALESCE` on its line, `QM_ASSIGN int(...)`, `IS_IDENTICAL` and `JMPNZ`
    // on the line of the subject, where PHP evaluated the condition ahead; `QM_ASSIGN int(5)` on the line of the 5 for `$max ?? 5`.
    expect(new ConditionFolding([], [], [])->endsWithFoldedPart(firstExpressionOf("<?php\n{$condition};\n")))->toBe($endsFolded);
})->with([
    'a `??` that ends with a constant of PHP' => ['$max ?? PHP_INT_MAX', true],
    'a `??` that ends with a negative number' => ['$max ?? -1', true],
    'a `??` that ends with a read of a string' => ["\$max ?? 'abc'[0]", true],
    'a `??` that ends with a literal, which keeps its own line' => ['$max ?? 5', false],
    'a `??` that ends with a variable' => ['$max ?? $min', false],
    'an operation that starts with a constant of PHP' => ['PHP_INT_SIZE + $step', false],
    'an operation over a `??` that ends with a constant' => ['$step + ($max ?? PHP_INT_MAX)', true],
    'a read by a constant' => ['$items[PHP_INT_SIZE]', true],
    'a read by a variable' => ['$items[$key]', false],
    'a ternary that ends with a constant' => ['$x ? $max : PHP_INT_MAX', true],
    'a ternary that ends with a variable' => ['$x ? PHP_INT_MAX : $max', false],
    'a ternary of a constant condition that picks a constant' => ['$max ?? (true ? PHP_INT_SIZE : $x)', true],
    'a ternary of a constant condition that picks a variable' => ['$max ?? (false ? PHP_INT_SIZE : $x)', false],
    'a ternary of a constant condition that picks a variable before a constant' => ['$max ?? (true ? $x : PHP_INT_SIZE)', false],
    'a ternary that ends with a constant ternary that comes down to a literal, which keeps its own line' => ["\$x ? 1 : (true ? 'a' . 'b' : 'c')", false],
    'a ternary that ends with a constant `??` that comes down to a literal' => ["\$x ? 1 : (null ?? 'a')", false],
    'a ternary that ends with a constant ternary that comes down to a constant' => ["\$x ? 1 : (true ? PHP_INT_SIZE : 'c')", true],
    'a property by a constant name' => ['$item->{PHP_EOL}', true],
    'a property by its name of a constant' => ['(PHP_EOL)->name', true],
    'a property by its name of a variable' => ['$item->name', false],
    'a property after `?->` by its name of a constant' => ['(PHP_EOL)?->name', true],
    'a negation of a `??`' => ['-($max ?? PHP_INT_MAX)', true],
    'a call, whose arguments PHP does not fold ahead' => ['f($max ?? PHP_INT_MAX)', false],
]);

it('gives the literal an expression PHP folds comes down to, the operand a constant ternary or `??` picks, and none for a new value', function (string $expression, ?string $literal): void {
    $code = "<?php\n{$expression};\n";
    $folded = new ConditionFolding([], [], [])->foldedLiteral(firstExpressionOf($code));

    expect($folded instanceof Expr ? substr($code, $folded->getStartFilePos(), $folded->getEndFilePos() + 1 - $folded->getStartFilePos()) : null)->toBe($literal);
})->with([
    'a literal' => ['1', '1'],
    'a ternary that picks a literal' => ["true ? 'a' : 'b'", "'a'"],
    'a ternary that picks the other one' => ["false ? 'a' : 'b'", "'b'"],
    'a `??` that picks its right operand' => ["null ?? 'n'", "'n'"],
    'a `??` that picks its left operand' => ["'l' ?? 'n'", "'l'"],
    'a constant of PHP, a new value' => ['PHP_INT_SIZE', null],
    'a ternary that picks a constant' => ['true ? PHP_INT_SIZE : 1', null],
]);

it('tells the expressions PHP folds to a value of its own, which a literal is not', function (string $expression, bool $folds): void {
    expect(new ConditionFolding([], [], [])->foldsToNewValue(firstExpressionOf("<?php\n{$expression};\n")))->toBe($folds);
})->with([
    'an operation on literals' => ['2 * 3', true],
    'a negative number' => ['-1', true],
    'an array of literals' => ['[1, 2]', true],
    'a number' => ['1', false],
    'a string' => ["'a'", false],
    'a concatenation of strings' => ["'a' . 'b'", false],
    'a variable' => ['$a', false],
    'an element PHP does not know' => ['[1][5]', false],
]);

it('tells the expressions PHP folds where it evaluates them ahead, a literal included', function (string $expression, bool $folds): void {
    // getStaticVariables() before the first call: the value of one PHP folds, null for one it leaves to the statement.
    expect(new ConditionFolding([], [], [])->foldsAhead(firstExpressionOf("<?php\n{$expression};\n")))->toBe($folds);
})->with([
    'a number' => ['1', true],
    'a ternary' => ["true ? 'a' : 'b'", true],
    'a read of an element' => ['[1, 2][0]', true],
    'a constant of PHP' => ['PHP_INT_SIZE ?: 2', true],
    'a constant of the user' => ['DEBUG ?: 2', false],
    'a variable' => ['$a', false],
]);

it('tells the expressions PHP folds while it compiles them as code, a literal included', function (string $expression, bool $folds): void {
    // php -p, of yield keys: `YIELD ... array(...)` for an array PHP folds, `FETCH_DIM_R`, `CAST`, `JMPZ`, `COALESCE` for the rest.
    expect(new ConditionFolding([], [], [])->foldsInCode(firstExpressionOf("<?php\n{$expression};\n")))->toBe($folds);
})->with([
    'a number' => ['1', true],
    'an operation on literals' => ['2 * 3', true],
    'a negative number' => ['-1', true],
    'an array of literals' => ['[1, 2]', true],
    'an array that reads an element, which PHP evaluates ahead' => ['[[1][0]]', true],
    'an array of a ternary' => ['[true ? 1 : 2]', true],
    'an array of a cast, which PHP folds from 8.5 on' => ["[(int) '3']", PHP_VERSION_ID >= 80500],
    'an array of a cast of NAN, which PHP never folds' => ['[(float) NAN]', false],
    'a variable' => ['$a', false],
    'a ternary' => ["true ? 'a' : 'b'", false],
    'a `??`' => ["null ?? 'n'", false],
    'a read of an element' => ['[1, 2][0]', false],
    'a cast' => ["(int) '3'", false],
    'an operation over a read of an element' => ['1 + [1][0]', false],
    'an operation that throws' => ['1 % 0', false],
]);

it('makes a jump table of a match whose every condition folds to an int or a string, two at least', function (): void {
    expect(comparedConditions("-1, 'a', 2 * 3, PHP_INT_MAX, '1', 1", false))->toBe([])
        ->and(comparedConditions('1, 2', false))->toBe([])
        ->and(comparedConditions('1', false))->toBe([0 => '1'])
        ->and(comparedConditions('-1', false))->toBe([])
        ->and(comparedConditions('', false))->toBe([]);
});

it('compares the literals of a match without a jump table, and every condition from what ends the folding', function (): void {
    expect(comparedConditions('1, $value, -2', false))->toBe([0 => '1', 1 => '$value', 2 => '-2'])
        ->and(comparedConditions('true, 1, -2', false))->toBe([1 => '1', 2 => '-2']);
});

it('adds a class constant PHP folds where it is declared, with those declared before it', function (): void {
    $constants = [];
    $constants['LOW'] = 1;
    $withName = [];
    $withName['LOW'] = 1;
    $withName['NAME'] = 2;

    expect(foldedConstant('self::LOW + 1', '', $constants, $constants))->toBe($withName)
        ->and(foldedConstant('self::HIGH', '', $constants, $constants))->toBe($constants)
        ->and(foldedConstant('PHP_INT_MAX', 'namespace App;', $constants, $constants))->toBe($constants);
});

it('adds a class constant to those before it, which self:: names only where PHP knows the class', function (): void {
    $constants = [];
    $constants['LOW'] = 1;
    $withName = [];
    $withName['LOW'] = 1;
    $withName['NAME'] = 2;

    expect(foldedConstant('2', '', $constants))->toBe($withName)
        ->and(foldedConstant('self::LOW + 1', '', $constants))->toBe($constants);
});

it('folds a constant of a class the file binds before, by the name the namespace gives it', function (): void {
    $rates = [];
    $rates['LOW'] = 1;
    $rates['NAME'] = 'n';
    $classes = [];
    $classes['app\\rates'] = $rates;

    expect(comparedConditions('Rates::LOW, \\App\\Rates::LOW, RATES::LOW, -1', true, 'namespace App;', [], $classes))->toBe([])
        ->and(comparedConditions('Rates::LOW, Rates::NAME, -1', true, 'namespace App;', [], $classes))->toBe([2 => '-1'])
        ->and(comparedConditions('Rates::HIGH, -1', true, 'namespace App;', [], $classes))->toBe([0 => 'Rates::HIGH', 1 => '-1'])
        ->and(comparedConditions('Rates::LOW, -1', true, '', [], $classes))->toBe([0 => 'Rates::LOW', 1 => '-1']);
});

it('folds a constant of a class or an interface of PHP itself by the name it resolves to, but a deprecated one and an enum case', function (): void {
    // php -p: a MATCH jump table on the line of the match; getStaticVariables() gives the value of `static $a = \ArrayObject::STD_PROP_LIST;` before the call.
    expect(comparedConditions('ArrayObject::STD_PROP_LIST, DateTimeInterface::ATOM, arrayobject::ARRAY_AS_PROPS', false))->toBe([])
        ->and(comparedConditions('-1, ArrayObject::STD_PROP_LIST, -2', true, 'namespace App;'))->toBe([1 => 'ArrayObject::STD_PROP_LIST', 2 => '-2'])
        ->and(comparedConditions('-1, AO::STD_PROP_LIST, -2', true, 'namespace App; use ArrayObject as AO;'))->toBe([])
        ->and(comparedConditions('RoundingMode::HalfAwayFromZero, -1', false))->toBe([0 => 'RoundingMode::HalfAwayFromZero', 1 => '-1'])
        ->and(comparedConditions('DateTime::RFC7231, -1', false))->toBe(PHP_VERSION_ID >= 80500 ? [0 => 'DateTime::RFC7231', 1 => '-1'] : [])
        ->and(comparedConditions('DateTime::W3C, -1', false))->toBe([]);
});

it('leaves to the run a constant of a class of the user loaded already, and autoloads no class to tell', function (): void {
    $requested = [];
    $autoloader = static function (string $class) use (&$requested): void {
        $requested[] = $class;
    };
    spl_autoload_register($autoloader);

    try {
        $unknown = comparedConditions('-1, \\Nowhere\\Rates::LOW, -2', true);
    } finally {
        spl_autoload_unregister($autoloader);
    }

    expect(class_exists(Modifiers::class))->toBeTrue()
        ->and(comparedConditions('-1, Modifiers::PUBLIC, -2', true, 'use ' . Modifiers::class . ';'))->toBe([1 => 'Modifiers::PUBLIC', 2 => '-2'])
        ->and($unknown)->toBe([1 => '\\Nowhere\\Rates::LOW', 2 => '-2'])
        ->and($requested)->toBe([]);
});

it('adds a class the file binds with the constants it inherits from a class of PHP itself', function (): void {
    $own = [];
    $own['LIMIT'] = 3;
    $bag = [];
    $bag['LIMIT'] = 3;
    $bag['STD_PROP_LIST'] = 1;
    $bag['ARRAY_AS_PROPS'] = 2;
    $classes = [];
    $classes['app\\bag'] = $bag;

    expect(new ConditionFolding([], [], [])->withClass(declaredClass('<?php namespace App; class Bag extends \\ArrayObject { const LIMIT = 3; }'), $own))->toBe($classes)
        ->and(new ConditionFolding([], [], [])->withClass(declaredClass('<?php namespace App; class Bag extends ArrayObject { const LIMIT = 3; }'), $own))->toBe([]);
});

it('adds a class the file binds, with the constants it inherits from one bound before, and not one whose parent waits for the run', function (): void {
    $rates = [];
    $rates['LOW'] = 1;
    $rates['NAME'] = 'n';
    $classes = [];
    $classes['app\\rates'] = $rates;
    $own = [];
    $own['LOW'] = 5;
    $own['HIGH'] = 2;
    $child = [];
    $child['LOW'] = 5;
    $child['HIGH'] = 2;
    $child['NAME'] = 'n';
    $withChild = $classes;
    $withChild['app\\child'] = $child;
    $withOwn = $classes;
    $withOwn['app\\child'] = $own;
    $folding = new ConditionFolding([], $classes, []);

    expect($folding->withClass(declaredClass('<?php namespace App; class Child extends Rates { const LOW = 5, HIGH = 2; }'), $own))->toBe($withChild)
        ->and($folding->withClass(declaredClass('<?php namespace App; class Child extends \\App\\Rates { const LOW = 5, HIGH = 2; }'), $own))->toBe($withChild)
        ->and($folding->withClass(declaredClass('<?php namespace App; use App\\Rates as R; class Child extends R { const LOW = 5, HIGH = 2; }'), $own))->toBe($withChild)
        ->and($folding->withClass(declaredClass('<?php namespace App; class Child { const LOW = 5, HIGH = 2; }'), $own))->toBe($withOwn)
        ->and($folding->withClass(declaredClass('<?php namespace App; interface Child { const LOW = 5, HIGH = 2; }'), $own))->toBe($withOwn)
        ->and($folding->withClass(declaredClass('<?php namespace App; class Child extends Unknown { const LOW = 5, HIGH = 2; }'), $own))->toBe($classes);
});

it('leaves out the constant a class inherits and declares again, though PHP does not fold its own', function (): void {
    $rates = [];
    $rates['LOW'] = 1;
    $rates['NAME'] = 'n';
    $classes = [];
    $classes['rates'] = $rates;
    $own = [];
    $own['HIGH'] = 2;
    $child = [];
    $child['HIGH'] = 2;
    $child['NAME'] = 'n';
    $withChild = $classes;
    $withChild['child'] = $child;

    expect(new ConditionFolding([], $classes, [])->withClass(declaredClass('<?php class Child extends Rates { const LOW = FOO, HIGH = 2; }'), $own))->toBe($withChild);
});

it('adds a class the file binds with the constants of its own a name outside it folds: the public ones', function (): void {
    $own = [];
    $own['OPEN'] = 1;
    $own['MINE'] = 2;
    $own['FAMILY'] = 3;
    $own['PLAIN'] = 4;
    $public = [];
    $public['OPEN'] = 1;
    $public['PLAIN'] = 4;
    $classes = [];
    $classes['rates'] = $public;

    expect(new ConditionFolding([], [], [])->withClass(declaredClass('<?php class Rates { public const OPEN = 1; private const MINE = 2; protected const FAMILY = 3; const PLAIN = 4; }'), $own))->toBe($classes);
});

it('leaves a deprecated class constant to the run, whose use warns, by the name its attribute resolves to', function (): void {
    $constants = [];
    $constants['LOW'] = 1;
    $withName = [];
    $withName['LOW'] = 1;
    $withName['NAME'] = 2;

    expect(foldedConstant('2', '', $constants, attributes: '#[\\Deprecated]'))->toBe($constants)
        ->and(foldedConstant('2', 'use Deprecated as Old;', $constants, attributes: '#[\\Attribute, Old]'))->toBe($constants)
        ->and(foldedConstant('2', 'namespace App;', $constants, attributes: '#[Deprecated]'))->toBe($withName)
        ->and(foldedConstant('2', '', $constants, attributes: '#[\\Attribute]'))->toBe($withName);
});
