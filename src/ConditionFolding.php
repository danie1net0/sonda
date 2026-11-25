<?php

declare(strict_types=1);

namespace Sonda;

use ArithmeticError;
use PhpParser\{ConstExprEvaluationException, ConstExprEvaluator};
use PhpParser\Node\{Expr, Identifier, Name};
use PhpParser\Node\Expr\{Cast, ClassConstFetch, ConstFetch, Ternary};
use PhpParser\Node\Expr\BinaryOp\{Coalesce, Concat};
use PhpParser\Node\Expr\Cast\{Bool_ as BoolCast, Double, Int_ as IntCast, String_ as StringCast};
use PhpParser\Node\Scalar\{Float_, Int_, MagicConst, String_};
use PhpParser\Node\Scalar\MagicConst\Line;
use TypeError;

use function in_array, is_numeric;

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
 * parser of PHP gives with its own line: a literal condition, or the operand a constant ternary or
 * `??` picks, when that is a literal.
 *
 * PHP folds what the evaluator of php-parser does, with the scalar casts (not of a float to a
 * string) and the constants it knows while compiling: `true`, `false` and `null`; its own constants
 * by a name that no namespace makes it look up at run time (`\PHP_INT_MAX`, or `PHP_INT_MAX` in the
 * global namespace); `Name::class`; the magic constants; and the class constants it folded where
 * they are declared, before the code: by `self::` in a class (not in a trait, nor in a closure), and
 * by name for a class the file declares before, which PHP binds while compiling it (at the top of
 * the file or of a namespace, implementing no interface, using no trait, extending none or one bound
 * so). It never folds `static::`, an enum case, nor an operation that warns or throws. It folds a
 * constant of the user, or of a class of another file, only when it is defined before PHP compiles
 * the file, which only the run knows: such a constant counts as not folded, as an enum case.
 *
 * A match whose run takes every condition, two at least, is a jump table: a single MATCH on the line
 * of the match, and no condition is compared on a line of its own. A switch compares its cases one by
 * one even after a jump table, which they are the fallback of.
 */
final readonly class ConditionFolding
{
    private ConstExprEvaluator $evaluator;

    /**
     * @param string                              $namespace      the namespace of the code, with its trailing backslash; empty for
     *                                                            the global one
     * @param array<string, mixed>                $classConstants the constants `self::` names while PHP compiles the code, by name,
     *                                                            with the value PHP folded them to: none where PHP does not know
     *                                                            the class
     * @param array<string, array<string, mixed>> $fileClasses    the classes declared before that PHP binds while compiling the
     *                                                            file, by lowercase name, with their constants so
     */
    public function __construct(private string $namespace, private array $classConstants, private array $fileClasses)
    {
        $this->evaluator = new ConstExprEvaluator($this->fallback(...));
    }

    /**
     * The constants of the class with one more, if PHP folds it where it is declared: in the order of
     * the declarations, a constant folds with those before it only.
     *
     * @return array<string, mixed>
     */
    public function withConstant(string $name, Expr $value): array
    {
        try {
            $folded = $this->value($value);
        } catch (ConstExprEvaluationException) {
            return $this->classConstants;
        }

        $constants = $this->classConstants;
        $constants[$name] = $folded;

        return $constants;
    }

    /**
     * The classes PHP binds while compiling the file, with one more: its constants, those it inherits
     * included. A class whose parent PHP does not know yet is bound when the code runs: it is left out.
     *
     * @param array<string, mixed> $constants
     *
     * @return array<string, array<string, mixed>>
     */
    public function withClass(string $name, ?Name $parent, array $constants): array
    {
        $classes = $this->fileClasses;
        $inherited = $parent instanceof Name ? $this->fileClasses[$this->lowercaseName($parent)] ?? null : [];

        if ($inherited === null) {
            return $classes;
        }

        $classes[strtolower($this->namespace . $name)] = $constants + $inherited;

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
     * The literal a folded condition comes down to: PHP keeps the operand a constant ternary or `??`
     * picks, and computes a new value, on the line of the switch or match, for anything else.
     */
    private function foldedLiteral(Expr $expression): ?Expr
    {
        return match (true) {
            $this->isLiteral($expression) => $expression,
            $expression instanceof Ternary => $this->foldedLiteral($this->pickedOperand($expression)),
            $expression instanceof Coalesce => $this->foldedLiteral($this->evaluator->evaluateDirectly($expression->left) === null ? $expression->right : $expression->left),
            default => null,
        };
    }

    /** The operand a ternary of a constant condition gives: the condition itself, for a short one that holds. */
    private function pickedOperand(Ternary $expression): Expr
    {
        if (! $this->evaluator->evaluateDirectly($expression->cond)) {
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
        set_error_handler(static fn (): never => throw new ConstExprEvaluationException());

        try {
            return $this->evaluated($expression);
        } catch (ArithmeticError|TypeError) {
            throw new ConstExprEvaluationException();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * What the evaluator gives. It throws the errors of PHP an operation throws too, such as a
     * division by zero, which its own `@throws` leaves out.
     */
    private function evaluated(Expr $expression): mixed
    {
        return $this->evaluator->evaluateDirectly($expression);
    }

    /** A number or a string as written, or a concatenation of them: the parser gives PHP its value, on its own line. */
    private function isLiteral(Expr $expression): bool
    {
        if ($expression instanceof Concat) {
            return $this->isLiteral($expression->left) && $this->isLiteral($expression->right);
        }

        return $expression instanceof Int_ || $expression instanceof Float_ || $expression instanceof String_;
    }

    /** The value PHP gives while compiling to what the evaluator does not know, if it gives one. */
    private function fallback(Expr $expression): mixed
    {
        return match (true) {
            $expression instanceof ConstFetch => $this->constant($expression->name),
            $expression instanceof ClassConstFetch => $this->classConstant($expression),
            $expression instanceof Cast => $this->cast($expression),
            $expression instanceof Line => $expression->getStartLine(),
            $expression instanceof MagicConst => $expression->getName(),
            default => throw new ConstExprEvaluationException(),
        };
    }

    /** A constant of PHP itself, by a name PHP does not look up in a namespace at run time. */
    private function constant(Name $name): mixed
    {
        if (! $name->isFullyQualified() && $this->namespace !== '') {
            throw new ConstExprEvaluationException();
        }

        foreach (get_defined_constants(true) as $extension => $constants) {
            if ($extension !== 'user' && array_key_exists($name->toString(), $constants)) {
                return $constants[$name->toString()];
            }
        }

        throw new ConstExprEvaluationException();
    }

    /**
     * `Name::class`, or a constant PHP folded of the class it compiles, by `self::`, or of a class of
     * the file it binds: a dynamic class or name waits for the run.
     */
    private function classConstant(ClassConstFetch $expression): mixed
    {
        if (! $expression->class instanceof Name || ! $expression->name instanceof Identifier) {
            throw new ConstExprEvaluationException();
        }

        $class = $expression->class->toLowerString();

        if ($expression->name->toLowerString() === 'class' && ! in_array($class, ['self', 'static', 'parent'], true)) {
            return $expression->class->toString();
        }

        $constants = $class === 'self' ? $this->classConstants : $this->fileClasses[$this->lowercaseName($expression->class)] ?? [];

        if (! array_key_exists($expression->name->toString(), $constants)) {
            throw new ConstExprEvaluationException();
        }

        return $constants[$expression->name->toString()];
    }

    /** The name of a class as PHP resolves it in the namespace, in lowercase, as PHP looks classes up. */
    private function lowercaseName(Name $name): string
    {
        return strtolower($name->isFullyQualified() ? $name->toString() : $this->namespace . $name->toString());
    }

    /**
     * A scalar cast. PHP does not turn a float into a string while compiling, which depends on the
     * precision of the run, nor an array, which warns.
     */
    private function cast(Cast $expression): mixed
    {
        /** @var array<mixed>|scalar|null $value what the evaluator gives: no object, no resource */
        $value = $this->evaluator->evaluateDirectly($expression->expr);

        return match (true) {
            $expression instanceof IntCast => (int) $value,
            $expression instanceof Double => (float) $value,
            $expression instanceof BoolCast => (bool) $value,
            $expression instanceof StringCast && ! is_float($value) && ! is_array($value) => (string) $value,
            default => throw new ConstExprEvaluationException(),
        };
    }
}
