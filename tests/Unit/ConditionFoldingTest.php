<?php

declare(strict_types=1);

use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\Expression;
use PhpParser\ParserFactory;
use Sonda\ConditionFolding;

/**
 * What PHP compares on a line of its own among the conditions of a switch or a match, by their
 * index, as the source of what it compares there.
 *
 * @param array<string, mixed>                $classConstants
 * @param array<string, array<string, mixed>> $fileClasses
 *
 * @return array<int, string>
 */
function comparedConditions(string $conditions, bool $isSwitch, string $namespace = '', array $classConstants = [], array $fileClasses = []): array
{
    $code = "<?php\n[{$conditions}];\n";
    /** @var list<Expression> $statements */
    $statements = new ParserFactory()->createForHostVersion()->parse($code);
    /** @var Array_ $array */
    $array = $statements[0]->expr;
    $expressions = [];

    foreach ($array->items as $item) {
        $expressions[] = $item->value;
    }

    $folding = new ConditionFolding($namespace, $classConstants, $fileClasses);
    $comparisons = $isSwitch ? $folding->switchComparisons($expressions) : $folding->matchComparisons($expressions);
    $sources = [];

    foreach ($comparisons as $index => $comparison) {
        $sources[$index] = substr($code, $comparison->getStartFilePos(), $comparison->getEndFilePos() + 1 - $comparison->getStartFilePos());
    }

    return $sources;
}

/**
 * The constants of a class after a constant `NAME` of a value, as PHP folds it where it is declared.
 *
 * @param array<string, mixed> $classConstants
 *
 * @return array<string, mixed>
 */
function foldedConstant(string $value, string $namespace = '', array $classConstants = []): array
{
    /** @var list<Expression> $statements */
    $statements = new ParserFactory()->createForHostVersion()->parse("<?php\n{$value};\n");

    return new ConditionFolding($namespace, $classConstants, [])->withConstant('NAME', $statements[0]->expr);
}

it('leaves on the line of a switch the cases PHP folds to ints, and gives the literals', function (): void {
    expect(comparedConditions("-1, 2 * 3, 7, PHP_INT_MAX, __LINE__, [5][0], 1 <=> 2, (int) '3', +2", true))->toBe([2 => '7']);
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

it('folds a cast to a string of what is not a float', function (): void {
    expect(comparedConditions('1, (string) 5, -1', true))->toBe([0 => '1', 2 => '-1']);
});

it('ends the folding at a value no jump table holds, which PHP still folds', function (string $condition): void {
    expect(comparedConditions("-1, {$condition}, -2", true))->toBe([2 => '-2'])
        ->and(comparedConditions("-1, {$condition}, -2", false))->toBe([2 => '-2']);
})->with([
    'true' => ['true'],
    'null' => ['null'],
    'a float it computes' => ['-1.5'],
    'an array' => ['[1]'],
    'a cast to a float' => ["(float) '1'"],
    'a cast to a bool' => ['(bool) 1'],
    'a constant of PHP of another type' => ['M_PI'],
]);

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
    'a cast to an array' => ['(array) 1'],
    'a constant PHP does not know' => ['SONDA_UNKNOWN'],
    'a constant of another class' => ['Other::LIMIT'],
    'a constant by static::' => ['static::LIMIT'],
    'a constant of a dynamic class' => ['$class::LIMIT'],
    'a constant of a dynamic name' => ['self::{$name}'],
    'a constant self:: names, but PHP does not know' => ['self::LIMIT'],
    'the class of static::' => ['static::class'],
    'the class of self::' => ['self::class'],
    'the class of parent::' => ['parent::class'],
]);

it('folds a constant of PHP by a name a namespace does not make it look up at run time', function (): void {
    expect(comparedConditions('-1, PHP_INT_MAX, -2', true))->toBe([])
        ->and(comparedConditions('-1, \PHP_INT_MAX, -2', true, 'App\\'))->toBe([])
        ->and(comparedConditions('-1, PHP_INT_MAX, -2', true, 'App\\'))->toBe([1 => 'PHP_INT_MAX', 2 => '-2']);
});

it('leaves a constant of the user to the run', function (): void {
    if (! defined('SONDA_FOLDING_USER_CONSTANT')) {
        define('SONDA_FOLDING_USER_CONSTANT', 3);
    }

    expect(comparedConditions('-1, SONDA_FOLDING_USER_CONSTANT, -2', true))->toBe([1 => 'SONDA_FOLDING_USER_CONSTANT', 2 => '-2']);
});

it('folds the name of a class and the magic constants', function (): void {
    expect(comparedConditions("'a', Foo::class, \Bar\Baz::CLASS, __CLASS__, __FUNCTION__, 'b'", true))->toBe([0 => "'a'", 5 => "'b'"])
        ->and(comparedConditions('-1, __LINE__, -2', true))->toBe([]);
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

    expect(foldedConstant('self::LOW + 1', '', $constants))->toBe($withName)
        ->and(foldedConstant('self::HIGH', '', $constants))->toBe($constants)
        ->and(foldedConstant('PHP_INT_MAX', 'App\\', $constants))->toBe($constants);
});

it('folds a constant of a class the file binds before, by the name the namespace gives it', function (): void {
    $rates = [];
    $rates['LOW'] = 1;
    $rates['NAME'] = 'n';
    $classes = [];
    $classes['app\\rates'] = $rates;

    expect(comparedConditions('Rates::LOW, \\App\\Rates::LOW, RATES::LOW, -1', true, 'App\\', [], $classes))->toBe([])
        ->and(comparedConditions('Rates::LOW, Rates::NAME, -1', true, 'App\\', [], $classes))->toBe([2 => '-1'])
        ->and(comparedConditions('Rates::HIGH, -1', true, 'App\\', [], $classes))->toBe([0 => 'Rates::HIGH', 1 => '-1'])
        ->and(comparedConditions('Rates::LOW, -1', true, '', [], $classes))->toBe([0 => 'Rates::LOW', 1 => '-1']);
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
    $folding = new ConditionFolding('App\\', [], $classes);

    expect($folding->withClass('Child', new Name('Rates'), $own))->toBe($withChild)
        ->and($folding->withClass('Child', new FullyQualified('App\\Rates'), $own))->toBe($withChild)
        ->and($folding->withClass('Child', null, $own))->toBe($withOwn)
        ->and($folding->withClass('Child', new Name('Unknown'), $own))->toBe($classes);
});
