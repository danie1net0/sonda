<?php

declare(strict_types=1);

namespace Sonda;

use ArithmeticError;
use PhpParser\{ConstExprEvaluationException, ConstExprEvaluator};
use PhpParser\Node;
use PhpParser\Node\{Const_, Expr, Identifier, Name};
use PhpParser\Node\Expr\{ArrayDimFetch, Array_, BinaryOp, BitwiseNot, BooleanNot, Cast, ClassConstFetch, ConstFetch, NullsafePropertyFetch, PropertyFetch, Ternary, UnaryMinus, UnaryPlus};
use PhpParser\Node\Expr\BinaryOp\{BooleanAnd, BooleanOr, Coalesce, Concat, LogicalAnd, LogicalOr};
use PhpParser\Node\Expr\Cast\{Array_ as ArrayCast, Bool_ as BoolCast, Double, Int_ as IntCast, String_ as StringCast};
use PhpParser\Node\Scalar\{Float_, Int_, MagicConst, String_};
use PhpParser\Node\Scalar\MagicConst\Line;
use PhpParser\Node\Stmt\{ClassConst, Class_, Interface_};
use ReflectionClass;
use ReflectionConstant;
use SplObjectStorage;
use TypeError;

use function class_exists, is_numeric, preg_match, str_starts_with;

/**
 * Which conditions of a switch or a match PHP compares on a line of their own, as its opcodes show.
 *
 * PHP folds the conditions while compiling, in order, as long as each folds to a value a jump table
 * holds: an int or a string in a match; in a switch, an int or a string of the type of the first
 * one, and not a numeric string. The first condition that does not ends the run, folded if it can
 * be; every one after it is compiled as written, on its own line, `-1` and `true` included.
 *
 * A folded condition is compared on the line of the switch or the match, and its own lines have no
 * code, unless it comes down to a literal, a number, a string or a concatenation of them, which the
 * parser of PHP gives a line of its own, that of the token after it for a concatenation: a literal
 * condition, or the operand a constant ternary or `??` picks, when that is a literal.
 *
 * PHP folds what the evaluator of php-parser does, but a read of an element it does not know (see
 * checkElements), with the casts from PHP 8.5 on but to an object (not of a float or an array to a
 * string, nor one that warns) and the constants it knows while compiling: `true`, `false` and
 * `null`; its own constants, but the deprecated ones and those holding a resource, by a name that
 * no namespace makes it look up at run time (`\PHP_INT_MAX`, `PHP_INT_MAX` in the global namespace
 * or imported by `use const`);
 * `Name::class`, by the name the imports and the namespace give the class; `self::class` and
 * `parent::class` where it knows the class, as for its constants; the magic constants, by the names
 * of where the code is, but `__CLASS__` in a trait, which names the class that uses it; and the
 * class constants it folded where they are declared, before the code, but the deprecated ones: by
 * `self::` in a class (not in a trait, nor in a closure), and by name, the public ones, for a class
 * the file declares before, which PHP binds while compiling it (at the top of the file or of a
 * namespace, implementing no interface, using no trait, extending none or one PHP knows so or as
 * its own); by name too, those of its own classes and interfaces, which it always knows, but the
 * deprecated ones and the enum cases (`\ArrayObject::STD_PROP_LIST`, `\DateTimeInterface::ATOM`). It never
 * folds `static::`, `parent::` but its class, an enum case, nor an operation that warns or throws. It folds a constant of the user, or of a class of another file,
 * only when it is defined before PHP compiles the file, which only the run knows: such a constant
 * counts as not folded, as an enum case.
 *
 * The names in the conditions are those php-parser's NameResolver resolved, in attributes.
 *
 * A match whose run takes every condition, two at least, is a jump table: a single MATCH on the line
 * of the match, and no condition is compared on a line of its own. A switch compares its cases one by
 * one even after a jump table, which they are the fallback of.
 */
final readonly class ConditionFolding
{
    /**
     * The nodes PHP folds the parts of while it evaluates the conditions of a switch or a match ahead
     * (php -p shows a folded constant under them on the line of the subject): not `@`, `print`,
     * `isset()`, `instanceof`, an assignment, an increment, a call, whose parts keep their lines, nor
     * a cast before 8.5 (see FOLDED_CASTS).
     */
    public const array FOLDED_THROUGH = [
        BinaryOp::class, BooleanNot::class, BitwiseNot::class, UnaryMinus::class, UnaryPlus::class,
        Ternary::class, ArrayDimFetch::class, PropertyFetch::class, NullsafePropertyFetch::class, ...self::FOLDED_CASTS,
    ];

    /**
     * A cast, which PHP evaluates while compiling from 8.5 on: before, it compiles a cast as written,
     * its operand included, and keeps the cast out of a constant expression, as an initializer of a
     * static variable PHP evaluates ahead.
     */
    public const array FOLDED_CASTS = self::CASTS_FOLD ? [Cast::class] : [];

    /** Whether PHP folds a cast while compiling, which it does from 8.5 on. */
    private const bool CASTS_FOLD = PHP_VERSION_ID >= 80500;

    /**
     * The casts PHP folds while compiling, by the type each gives: none before 8.5. The other one, to
     * an object, it compiles as written.
     */
    private const array CAST_TYPES = self::CASTS_FOLD ? [IntCast::class => 'int', Double::class => 'float', BoolCast::class => 'bool', StringCast::class => 'string', ArrayCast::class => 'array'] : [];

    /**
     * The nodes PHP folds where it evaluates an expression ahead, a condition or the elements of an
     * array, but not where it compiles the expression as code, which gives them their opcodes:
     * `JMPZ`, `COALESCE`, `FETCH_DIM_R`, `CAST`.
     */
    private const array FOLDED_AHEAD_ONLY = [Ternary::class, Coalesce::class, ArrayDimFetch::class, Cast::class];

    private ConstExprEvaluator $evaluator;

    /**
     * @param array<string, mixed>                $classConstants the constants `self::` names while PHP compiles the code, by name,
     *                                                            with the value PHP folded them to: none where PHP does not know
     *                                                            the class
     * @param array<string, array<string, mixed>> $fileClasses    the classes declared before that PHP binds while compiling the
     *                                                            file, by lowercase name, with their constants so
     * @param array<string, string>               $scopeNames     the magic constants but `__LINE__`, and `self::class` and
     *                                                            `parent::class`, PHP gives a value while compiling the code, by
     *                                                            how they are written, with that value: none for those it leaves
     *                                                            to the run
     */
    public function __construct(private array $classConstants, private array $fileClasses, private array $scopeNames)
    {
        $this->evaluator = new ConstExprEvaluator($this->fallback(...));
    }

    /**
     * The constants of a class with one more of a declaration, if PHP folds it where it is declared:
     * in the order of the declarations, a constant folds with those before it only, which `self::`
     * names where PHP knows the class. PHP folds no deprecated one, whose use warns.
     *
     * @param array<string, mixed> $constants those declared before it
     *
     * @return array<string, mixed>
     */
    public function withConstant(array $constants, ClassConst $declaration, Const_ $constant): array
    {
        if ($this->isDeprecated($declaration)) {
            return $constants;
        }

        try {
            $constants[$constant->name->toString()] = $this->value($constant->value);
        } catch (ConstExprEvaluationException) {
            return $constants;
        }

        return $constants;
    }

    /**
     * The classes PHP binds while compiling the file, with one more: the constants a name of it folds
     * in the code after it, outside it, which are the public ones, those it inherits and does not
     * declare again included. A class whose parent PHP does not know yet is bound when the code
     * runs: it is left out.
     *
     * @param array<string, mixed> $constants those of its own PHP folds
     *
     * @return array<string, array<string, mixed>>
     */
    public function withClass(Class_|Interface_ $class, array $constants): array
    {
        $classes = $this->fileClasses;
        // An interface extends a list, none where PHP binds it.
        $inherited = $class->extends instanceof Name ? $this->knownClassConstants($this->resolvedClass($class->extends)) : [];

        if ($inherited === null) {
            return $classes;
        }

        // NameResolver names every class it declares.
        /** @var Name $name */
        $name = $class->namespacedName;
        $declared = $this->declaredConstants($class);
        $public = array_filter($declared, static fn (ClassConst $declaration): bool => $declaration->isPublic());
        $classes[$name->toLowerString()] = array_intersect_key($constants, $public) + array_diff_key($inherited, $declared);

        return $classes;
    }

    /**
     * @param list<Expr> $conditions in the order PHP compares them
     *
     * @return array<int, Expr> by the index of each condition PHP compares on a line of its own, what
     *                          it compares there: the condition as written, or the literal it comes down to
     */
    public function switchComparisons(array $conditions): array
    {
        return $this->comparisons($conditions, $this->runLength($conditions, true));
    }

    /**
     * @param list<Expr> $conditions in the order PHP compares them
     *
     * @return array<int, Expr> by the index of each condition PHP compares on a line of its own, what
     *                          it compares there: the condition as written, or the literal it comes down to
     */
    public function matchComparisons(array $conditions): array
    {
        $runLength = $this->runLength($conditions, false);

        if ($runLength === count($conditions) && $runLength >= 2) {
            return [];
        }

        return $this->comparisons($conditions, $runLength);
    }

    /**
     * The index of the condition PHP evaluates last while compiling, the one that ends the run of
     * folded ones: where it does not fold as a whole, PHP compares it with the parts of it that do,
     * each a value of its own. The conditions after it are compiled as written.
     *
     * @param list<Expr> $conditions in the order PHP compares them
     */
    public function lastEvaluated(array $conditions, bool $isSwitch): int
    {
        return $this->runLength($conditions, $isSwitch);
    }

    /**
     * Whether PHP folds an expression to a value where it evaluates it ahead, a literal included: a
     * condition, or the initializer of a static variable.
     */
    public function foldsAhead(Expr $expression): bool
    {
        return $this->folds($expression);
    }

    /**
     * Whether PHP folds an expression to a value of its own while compiling, which it gives the line
     * it is at then: not a literal, which keeps its own (see isLiteral).
     */
    public function foldsToNewValue(Expr $expression): bool
    {
        return ! $this->isLiteral($expression) && $this->folds($expression);
    }

    /**
     * Whether PHP folds an expression to a value while it compiles it as code, a literal included: as
     * in a condition, but where it leaves to the run a part it folds only ahead (FOLDED_AHEAD_ONLY).
     */
    public function foldsInCode(Expr $expression): bool
    {
        return ! $this->leavesPartToRun($expression) && $this->folds($expression);
    }

    /**
     * Whether the last part PHP compiles of a condition it does not fold, the one that ends the run,
     * is a part it folded while it evaluated the condition ahead: a value of its own on the line PHP
     * was at then, which the code PHP compiles after it takes too, up to the comparison of the
     * condition (`QM_ASSIGN`, `IS_IDENTICAL` and `JMPNZ` on the line of the subject for `$max ??
     * PHP_INT_MAX`). Only through what PHP folds the parts of (FOLDED_THROUGH): the last operand of
     * an operation, the last operand of a ternary or the one a constant condition picks, the key of
     * a read, the name of a property or, by its name, what it is read from, the operand of the
     * others. A literal keeps its own line (see isLiteral), and so does a constant ternary or `??`
     * that comes down to one (see foldedLiteral).
     */
    public function endsWithFoldedPart(Expr $condition): bool
    {
        $part = $this->lastFoldedThroughOperand($condition);

        if (! $part instanceof Expr) {
            return false;
        }

        return ($this->foldsToNewValue($part) && ! $this->foldedLiteral($part) instanceof Expr) || $this->endsWithFoldedPart($part);
    }

    /**
     * The keys of the reads of a string by an offset the key only starts with, by the integer PHP
     * folds them by (see leadingInteger), outermost first, in a condition PHP evaluates while
     * compiling: in all of it where it folds, and where it does not, the one that ends the run, in
     * the parts PHP folds in place, as far as it folds through what holds them (FOLDED_THROUGH).
     * Where the code compiles the condition as written, which the run does after a condition the code
     * changes, the read warns, and the integer in place of the key gives the value without the
     * warning. Not the keys inside such a key, which goes as a whole.
     *
     * @return SplObjectStorage<Expr, int>
     */
    public function leadingIntegerOffsets(Expr $condition): SplObjectStorage
    {
        /** @var SplObjectStorage<Expr, int> $offsets */
        $offsets = new SplObjectStorage();

        set_error_handler($this->onError(...));

        try {
            $this->collectFoldedInPlace($condition, $offsets);
        } finally {
            restore_error_handler();
        }

        return $offsets;
    }

    /**
     * A number or a string as written, or a concatenation of them: the parser gives PHP its value, on
     * a line of its own, that of the token after it for a concatenation, which it folds as it reads
     * that token.
     */
    public function isLiteral(Expr $expression): bool
    {
        if ($expression instanceof Concat) {
            return $this->isLiteral($expression->left) && $this->isLiteral($expression->right);
        }

        return $expression instanceof Int_ || $expression instanceof Float_ || $expression instanceof String_;
    }

    /**
     * The literal an expression PHP folds ahead comes down to, a condition or the initializer of a
     * static variable: PHP keeps the operand a constant ternary or `??` picks, with its own line, and
     * computes a new value, on the line it is at then, for anything else.
     */
    public function foldedLiteral(Expr $expression): ?Expr
    {
        return match (true) {
            $this->isLiteral($expression) => $expression,
            $expression instanceof Ternary => $this->foldedLiteral($this->pickedOperand($expression)),
            $expression instanceof Coalesce => $this->foldedLiteral($this->evaluated($expression->left) === null ? $expression->right : $expression->left),
            default => null,
        };
    }

    /**
     * Keeps the keys of the parts of a node PHP folds in place: of the whole node where it folds, of
     * those it folds through otherwise.
     *
     * @param SplObjectStorage<Expr, int> $offsets
     */
    private function collectFoldedInPlace(Node $node, SplObjectStorage $offsets): void
    {
        if ($node instanceof Expr && $this->folds($node)) {
            $this->collectLeadingIntegerOffsets($node, $offsets);

            return;
        }

        foreach ($this->operandsFoldedInPlace($node) as $operand) {
            $this->collectFoldedInPlace($operand, $offsets);
        }
    }

    /**
     * The parts PHP folds in place of a node it does not fold as a whole, if it folds through it:
     * every one, but those of a ternary of a constant condition, which only folds the operand it
     * picks.
     *
     * @return list<Node>
     */
    private function operandsFoldedInPlace(Node $node): array
    {
        if (! array_any(self::FOLDED_THROUGH, static fn (string $kind): bool => $node instanceof $kind)) {
            return [];
        }

        if ($node instanceof Ternary && $this->folds($node->cond)) {
            return $this->evaluatedOperands($node);
        }

        return $this->subNodes($node);
    }

    /**
     * The operand PHP compiles last of a node it folds the parts of, none for another node (see
     * endsWithFoldedPart).
     */
    private function lastFoldedThroughOperand(Expr $node): ?Expr
    {
        if (! array_any(self::FOLDED_THROUGH, static fn (string $kind): bool => $node instanceof $kind)) {
            return null;
        }

        if ($node instanceof Ternary) {
            return $this->folds($node->cond) ? $this->pickedOperand($node) : $node->else;
        }

        if ($node instanceof PropertyFetch || $node instanceof NullsafePropertyFetch) {
            return $node->name instanceof Expr ? $node->name : $node->var;
        }

        $operands = $this->subNodes($node);
        /** @var Expr $last the operands of an operation, a read, a unary operator or a cast are expressions, one at least */
        $last = array_pop($operands);

        return $last;
    }

    /** @param SplObjectStorage<Expr, int> $offsets */
    private function collectLeadingIntegerOffsets(Node $node, SplObjectStorage $offsets): void
    {
        if ($node instanceof ArrayDimFetch && $this->keepLeadingIntegerOffset($node, $offsets)) {
            return;
        }

        foreach ($this->evaluatedOperands($node) as $operand) {
            $this->collectLeadingIntegerOffsets($operand, $offsets);
        }
    }

    /**
     * Keeps the key of a read of a string by a leading integer, and those in what it reads: whether
     * the read is one, whose key goes as a whole.
     *
     * @param SplObjectStorage<Expr, int> $offsets
     */
    private function keepLeadingIntegerOffset(ArrayDimFetch $element, SplObjectStorage $offsets): bool
    {
        $offset = $this->leadingIntegerOffset($element);

        if ($offset === null) {
            return false;
        }

        /** @var Expr $key a read by a leading integer has a key */
        $key = $element->dim;
        $offsets[$key] = $offset;
        $this->collectLeadingIntegerOffsets($element->var, $offsets);

        return true;
    }

    /** The integer a read of a string folds by, where its key is a string that only starts with one, which the run warns about. */
    private function leadingIntegerOffset(ArrayDimFetch $element): ?int
    {
        /** @var Expr $key a read has a key: PHP does not compile `[]` for reading */
        $key = $element->dim;
        $container = $this->evaluated($element->var);
        $offset = $this->evaluated($key);

        if (! is_string($container) || ! is_string($offset) || is_numeric($offset)) {
            return null;
        }

        return $this->leadingInteger($offset);
    }

    /** Whether `#[\Deprecated]` marks a declaration, by the name NameResolver resolved for its attribute. */
    private function isDeprecated(ClassConst $declaration): bool
    {
        foreach ($declaration->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if ($this->resolvedClass($attribute->name)->toLowerString() === 'deprecated') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Every constant a class declares, folded or not, by name, with its declaration.
     *
     * @return array<string, ClassConst>
     */
    private function declaredConstants(Class_|Interface_ $class): array
    {
        $declarations = [];

        foreach ($class->getConstants() as $declaration) {
            foreach ($declaration->consts as $constant) {
                $declarations[$constant->name->toString()] = $declaration;
            }
        }

        return $declarations;
    }

    /**
     * The conditions after the folded ones, as written, and the literals folded ones come down to.
     *
     * @param list<Expr> $conditions
     *
     * @return array<int, Expr>
     */
    private function comparisons(array $conditions, int $runLength): array
    {
        $comparisons = [];

        foreach ($conditions as $index => $condition) {
            $comparisons[$index] = $this->isFolded($index, $runLength, $condition) ? $this->foldedLiteral($condition) : $condition;
        }

        return array_filter($comparisons);
    }

    /** The conditions of the run are folded, and the one that ends it if it can be. */
    private function isFolded(int $index, int $runLength, Expr $condition): bool
    {
        return $index < $runLength || ($index === $runLength && $this->folds($condition));
    }

    /**
     * How many conditions, from the first one on, fold to a value that keeps the run going.
     *
     * @param list<Expr> $conditions
     */
    private function runLength(array $conditions, bool $isSwitch): int
    {
        $values = [];

        foreach ($conditions as $condition) {
            try {
                $value = $this->value($condition);
            } catch (ConstExprEvaluationException) {
                return count($values);
            }

            if (! $this->keepsRunGoing($value, $values[0] ?? $value, $isSwitch)) {
                return count($values);
            }

            $values[] = $value;
        }

        return count($values);
    }

    private function keepsRunGoing(mixed $value, mixed $first, bool $isSwitch): bool
    {
        if (! is_int($value) && ! is_string($value)) {
            return false;
        }

        if (! $isSwitch) {
            return true;
        }

        return is_int($value) ? is_int($first) : is_string($first) && ! is_numeric($value);
    }

    /**
     * Whether compiling an expression as code leaves a part to the run that a condition would fold: not
     * in an array, whose elements PHP evaluates ahead, as a condition.
     */
    private function leavesPartToRun(Node $node): bool
    {
        if ($node instanceof Array_) {
            return false;
        }

        if (array_any(self::FOLDED_AHEAD_ONLY, static fn (string $kind): bool => $node instanceof $kind)) {
            return true;
        }

        return array_any($this->subNodes($node), $this->leavesPartToRun(...));
    }

    private function folds(Expr $condition): bool
    {
        try {
            $this->value($condition);
        } catch (ConstExprEvaluationException) {
            return false;
        }

        return true;
    }

    /**
     * The operand a ternary of a constant condition gives: the condition itself, for a short one that
     * holds. The condition folds, by the error handler of value() if it reads a string by an offset a
     * string only starts with, which warns here too.
     */
    private function pickedOperand(Ternary $expression): Expr
    {
        set_error_handler($this->onError(...));

        try {
            $holds = $this->evaluator->evaluateDirectly($expression->cond);
        } finally {
            restore_error_handler();
        }

        if (! $holds) {
            return $expression->else;
        }

        return $expression->if ?? $expression->cond;
    }

    /**
     * The value PHP folds an expression to while compiling. An operation that warns or throws is left
     * to the run, as PHP leaves it.
     *
     * @throws ConstExprEvaluationException where PHP does not fold the expression
     */
    private function value(Expr $expression): mixed
    {
        set_error_handler($this->onError(...));

        try {
            $this->checkElements($expression);

            return $this->evaluated($expression);
        } catch (ArithmeticError|TypeError $error) {
            throw new ConstExprEvaluationException($error->getMessage(), previous: $error);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * A warning or a notice of the evaluator leaves the expression to the run, but the one of a read
     * of a string by an offset a string only starts with, which PHP folds by the integer it starts
     * with (see leadingInteger): the run reads it so too, the value is the same. The other reads
     * of a string checkElements leaves out before.
     *
     * @throws ConstExprEvaluationException
     */
    private function onError(int $level, string $message): true
    {
        if (! str_starts_with($message, 'Illegal string offset')) {
            throw new ConstExprEvaluationException();
        }

        return true;
    }

    /**
     * What the evaluator gives. It throws the errors of PHP an operation throws too, such as a
     * division by zero, which its own `@throws` leaves out.
     */
    private function evaluated(Expr $expression): mixed
    {
        return $this->evaluator->evaluateDirectly($expression);
    }

    /**
     * PHP folds a read of an element only where it knows the element, in the operands it evaluates,
     * as it picks them: a key, an int or a string, that a constant array has, or an offset, an int or
     * a string that is one, within a string from its start. A missing key is left to the run, under
     * `??` too, as a key of another type and a negative offset are (see isKnownElement).
     *
     * @throws ConstExprEvaluationException where PHP leaves a read to the run
     */
    private function checkElements(Node $node): void
    {
        if ($node instanceof ArrayDimFetch) {
            $this->checkElement($node);
        }

        foreach ($this->evaluatedOperands($node) as $operand) {
            $this->checkElements($operand);
        }
    }

    /** @throws ConstExprEvaluationException where PHP does not know the element */
    private function checkElement(ArrayDimFetch $element): void
    {
        /** @var Expr $key a read has a key: PHP does not compile `[]` for reading */
        $key = $element->dim;

        if (! $this->isKnownElement($this->evaluated($element->var), $this->evaluated($key))) {
            throw new ConstExprEvaluationException();
        }
    }

    /**
     * A key of an array is an int or a string, and an offset an int, or a string that starts with
     * one, from the start. What the read itself warns about, a missing key, an offset past the end, a
     * read of what is neither an array nor a string, the error handler of value() leaves to the run:
     * PHP reads the left side of a `??` as any other while folding (see shortCircuitOperands).
     */
    private function isKnownElement(mixed $container, mixed $key): bool
    {
        if (is_array($container)) {
            return is_int($key) || is_string($key);
        }

        $offset = is_string($key) ? $this->leadingInteger($key) : $key;

        return is_int($offset) && $offset >= 0;
    }

    /**
     * The integer a string starts with, as PHP reads a string offset while folding, with
     * is_numeric_string() and errors allowed: blanks, a sign and digits, but those a `.` or an
     * exponent make a float. Null where the string does not start with one.
     */
    private function leadingInteger(string $key): ?int
    {
        return preg_match('/^[ \t\n\r\x0b\f]*[+-]?\d+(?![.\d]|[eE][+-]?\d)/', $key, $integer) === 1 ? (int) $integer[0] : null;
    }

    /**
     * The parts of a node PHP evaluates while folding it: the operand a constant ternary picks, the
     * right one of a `??` only when the left one is null, and of `&&` and `||` only when the left one
     * does not decide. Every one of them otherwise.
     *
     * @return list<Node>
     */
    private function evaluatedOperands(Node $node): array
    {
        $operands = [];

        if ($node instanceof Ternary) {
            $operands[] = $node->cond;
            $operands[] = $this->pickedOperand($node);

            return $operands;
        }

        if ($node instanceof Coalesce || $node instanceof BooleanAnd || $node instanceof BooleanOr || $node instanceof LogicalAnd || $node instanceof LogicalOr) {
            return $this->shortCircuitOperands($node);
        }

        return $this->subNodes($node);
    }

    /**
     * Every node right under a node, in order.
     *
     * @return list<Node>
     */
    private function subNodes(Node $node): array
    {
        $operands = [];

        foreach ($node->getSubNodeNames() as $name) {
            foreach (is_array($node->{$name}) ? $node->{$name} : [$node->{$name}] as $child) {
                if ($child instanceof Node) {
                    $operands[] = $child;
                }
            }
        }

        return $operands;
    }

    /** @return list<Expr> */
    private function shortCircuitOperands(Coalesce|BooleanAnd|BooleanOr|LogicalAnd|LogicalOr $node): array
    {
        $operands = [];
        $operands[] = $node->left;
        $left = $this->evaluated($node->left);
        $decides = match (true) {
            $node instanceof Coalesce => $left !== null,
            $node instanceof BooleanAnd, $node instanceof LogicalAnd => ! $left,
            default => $left,
        };

        if (! $decides) {
            $operands[] = $node->right;
        }

        return $operands;
    }

    /** The value PHP gives while compiling to what the evaluator does not know, if it gives one. */
    private function fallback(Expr $expression): mixed
    {
        return match (true) {
            $expression instanceof ConstFetch => $this->constant($expression->name),
            $expression instanceof ClassConstFetch => $this->classConstant($expression),
            $expression instanceof Cast => $this->cast($expression),
            $expression instanceof Line => $expression->getStartLine(),
            $expression instanceof MagicConst => $this->scopeName($expression->getName()),
            default => throw new ConstExprEvaluationException(),
        };
    }

    /**
     * A constant of PHP itself, by a name PHP does not look up in a namespace at run time, as
     * NameResolver resolved it: it gives a name it cannot resolve none.
     */
    private function constant(Name $name): mixed
    {
        $resolved = $name->getAttribute('resolvedName');

        if (! $resolved instanceof Name || ! $this->isFoldedConstant($resolved->toString())) {
            throw new ConstExprEvaluationException();
        }

        return constant($resolved->toString());
    }

    /**
     * Whether PHP folds one of its constants: not a constant of the user, nor a deprecated one, whose
     * use warns, nor one that holds a resource, as `STDIN` does, which PHP folds only to a value
     * that is not an object.
     */
    private function isFoldedConstant(string $name): bool
    {
        foreach (get_defined_constants(true) as $extension => $constants) {
            if ($extension !== 'user' && array_key_exists($name, $constants)) {
                return ! is_resource($constants[$name]) && ! new ReflectionConstant($name)->isDeprecated();
            }
        }

        return false;
    }

    /**
     * `Name::class`, or a constant PHP folded of the class it compiles, by `self::`, or of a class it
     * knows by name (see knownClassConstants): a dynamic class or name waits for the run, as
     * `static::` and `parent::` do.
     */
    private function classConstant(ClassConstFetch $expression): mixed
    {
        if (! $expression->class instanceof Name || ! $expression->name instanceof Identifier) {
            throw new ConstExprEvaluationException();
        }

        if ($expression->name->toLowerString() === 'class') {
            return $this->className($expression->class);
        }

        $constants = match ($expression->class->toLowerString()) {
            'self' => $this->classConstants,
            'static', 'parent' => [],
            default => $this->knownClassConstants($this->resolvedClass($expression->class)) ?? [],
        };

        if (! array_key_exists($expression->name->toString(), $constants)) {
            throw new ConstExprEvaluationException();
        }

        return $constants[$expression->name->toString()];
    }

    /**
     * The constants a name of a class folds outside it, where PHP knows the class while compiling:
     * one the file binds before, or one of its own (see internalClassConstants). None for another,
     * which only the run knows.
     *
     * @return array<string, mixed>|null
     */
    private function knownClassConstants(Name $class): ?array
    {
        return $this->fileClasses[$class->toLowerString()] ?? $this->internalClassConstants($class->toString());
    }

    /**
     * The constants PHP folds of one of its own classes or interfaces, which it knows while compiling
     * any code: every one, public as all of them are, but the deprecated ones, whose use warns, and
     * the cases of an enum, objects. None for a class of the user, nor for one not declared, which
     * this does not autoload.
     *
     * @return array<string, mixed>|null
     */
    private function internalClassConstants(string $class): ?array
    {
        if (! class_exists($class, false) && ! interface_exists($class, false)) {
            return null;
        }

        $reflection = new ReflectionClass($class);

        if (! $reflection->isInternal()) {
            return null;
        }

        $constants = [];

        foreach ($reflection->getReflectionConstants() as $constant) {
            if ($constant->isDeprecated() || is_object($constant->getValue())) {
                continue;
            }

            $constants[$constant->getName()] = $constant->getValue();
        }

        return $constants;
    }

    /** The name `::class` gives: the one the imports and the namespace give a class, and where the code is that of `self` and `parent`. */
    private function className(Name $class): string
    {
        if (! $class->isSpecialClassName()) {
            return $this->resolvedClass($class)->toString();
        }

        return $this->scopeName($class->toLowerString() . '::class');
    }

    /** The name of a class as NameResolver resolved it, which it does for every class but `self`, `static` and `parent`. */
    private function resolvedClass(Name $class): Name
    {
        /** @var Name $resolved */
        $resolved = $class->getAttribute('resolvedName');

        return $resolved;
    }

    /**
     * The value PHP gives a name of where the code is.
     *
     * @throws ConstExprEvaluationException where PHP leaves the value to the run
     */
    private function scopeName(string $name): string
    {
        if (! array_key_exists($name, $this->scopeNames)) {
            throw new ConstExprEvaluationException();
        }

        return $this->scopeNames[$name];
    }

    /**
     * A cast PHP folds (see CAST_TYPES). PHP does not turn a float into a string while compiling,
     * which depends on the precision of the run, nor an array, which warns, nor NAN into anything,
     * even a float, which does not warn (`CAST (double) float(nan)`). A cast that warns, of a float
     * out of the range of an int, is left to the run by the error handler of value().
     */
    private function cast(Cast $expression): mixed
    {
        $type = self::CAST_TYPES[$expression::class] ?? throw new ConstExprEvaluationException();
        /** @var array<mixed>|scalar|null $value what the evaluator gives: no object, no resource */
        $value = $this->evaluator->evaluateDirectly($expression->expr);

        if ($type === 'string' && (is_float($value) || is_array($value))) {
            throw new ConstExprEvaluationException();
        }

        if (is_float($value) && is_nan($value)) {
            throw new ConstExprEvaluationException();
        }

        settype($value, $type);

        return $value;
    }
}
