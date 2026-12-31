<?php

declare(strict_types=1);

namespace Sonda;

use PhpParser\Node\{Arg, ArrayItem, Const_ as NodeConstant};
use PhpParser\{Node, NodeFinder, NodeVisitorAbstract, Token};
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use SplObjectStorage;
use PhpParser\Node\{AttributeGroup, Expr, FunctionLike, Identifier, MatchArm, Name, Param, PropertyHook, PropertyItem, Scalar, StaticVar, Stmt, VariadicPlaceholder};
use PhpParser\Node\Expr\{ArrayDimFetch, Array_, ArrowFunction, Assign, AssignOp, AssignRef, BinaryOp, BitwiseNot, BooleanNot, CallLike, Cast, Clone_, Closure, ConstFetch, Empty_, ErrorSuppress, Exit_, FuncCall, Include_, Instanceof_, Isset_, List_, Match_, MethodCall, New_, NullsafeMethodCall, NullsafePropertyFetch, PostDec, PostInc, PreDec, PreInc, Print_, PropertyFetch, ShellExec, StaticCall, StaticPropertyFetch, Ternary, Throw_, UnaryMinus, UnaryPlus, Variable, YieldFrom, Yield_};
use PhpParser\Node\Stmt\{Block, Break_, Case_, Catch_, ClassConst, ClassLike, ClassMethod, Class_, Const_, Continue_, Declare_, Do_, Echo_, ElseIf_, Else_, EnumCase, Enum_, Expression, Finally_, For_, Foreach_, Function_, Global_, Goto_, GroupUse, HaltCompiler, If_, InlineHTML, Interface_, Label, Namespace_, Nop, Property, Return_, Static_, Switch_, Trait_, TryCatch, Unset_, Use_, While_};
use PhpParser\Node\Expr\BinaryOp\{BooleanAnd, BooleanOr, Coalesce, Concat, LogicalAnd, LogicalOr, Pipe};
use PhpParser\Node\Expr\AssignOp\Coalesce as CoalesceAssignment;
use PhpParser\Node\Expr\Cast\Void_;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\{Float_, Int_, InterpolatedString, String_};
use PhpParser\Node\Scalar\MagicConst\{Dir, File};

use function class_exists, dirname, implode, in_array, preg_match, str_contains, str_starts_with, substr, trim;

/**
 * Walks the AST and records the edits (probe insertions) and the probe metadata of a file.
 *
 * Statements get a probe right before them (line coverage). Decision outcomes get a branch
 * probe: the first statement of a function, if/elseif/else, loop, case, catch or finally body,
 * and the right operand of short-circuit operators, the arms of ternaries and match.
 *
 * Opening edits at the same offset keep the order they are created in, which is already
 * outer before inner (the traversal enters parents first). Closing edits at the same offset
 * must go inner before outer, so they are ordered by the visit index, latest first; the
 * outermost edit of a node, which it opens first, closes after its other ones.
 */
final class InstrumentingVisitor extends NodeVisitorAbstract
{
    /** The probes refer to the class by its fully qualified name, whatever namespace the file is in. */
    private const string HITS = '\\' . Hits::class;

    private const string LIVEWIRE_EXTEND_BLADE = 'Livewire\\Mechanisms\\ExtendBlade\\ExtendBlade';

    private const array SUPERGLOBALS = ['GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_REQUEST', '_ENV'];

    /** The key of the variadic parameter among the parameters of a function (see knownParameters): a name no argument can have. */
    private const string VARIADIC = '...';

    /**
     * The functions of PHP it compiles to code of their own (`STRLEN`, `TYPE_CHECK`, `IN_ARRAY`...), or
     * calls without a frame (`FRAMELESS_ICALL`), when it knows them while compiling: it sends them no
     * argument (see zend_try_compile_special_func and the `@frameless-function` functions of PHP).
     */
    private const array COMPILED_FUNCTIONS = [
        'strlen', 'is_null', 'is_bool', 'is_long', 'is_int', 'is_integer', 'is_float', 'is_double', 'is_string', 'is_array', 'is_object',
        'is_resource', 'is_scalar', 'boolval', 'intval', 'floatval', 'doubleval', 'strval', 'defined', 'chr', 'ord', 'call_user_func_array',
        'call_user_func', 'in_array', 'count', 'sizeof', 'get_class', 'get_called_class', 'gettype', 'func_num_args', 'func_get_args',
        'array_slice', 'array_key_exists', 'sprintf', 'clone', 'property_exists', 'class_exists', 'preg_match', 'preg_replace', 'min', 'max',
        'trim', 'implode', 'dirname', 'strstr', 'strpos', 'str_contains', 'str_starts_with', 'substr', 'strtr', 'str_replace', 'dechex',
        'is_numeric',
    ];

    /**
     * The functions of PHP it calls without a frame (`FRAMELESS_ICALL`), by the counts of arguments it
     * does so for, as `php -d opcache.opt_debug_level=0x10000` shows on 8.4 and 8.5: it compiles that
     * call on the line the call starts, and its arguments are operands of it, not sent.
     */
    private const array FRAMELESS_FUNCTIONS = [
        'class_exists' => [1, 2], 'dechex' => [1], 'dirname' => [1, 2], 'implode' => [1, 2], 'in_array' => [2, 3], 'is_numeric' => [1],
        'max' => [2], 'min' => [2], 'preg_match' => [2], 'preg_replace' => [3], 'property_exists' => [2], 'str_contains' => [2],
        'strpos' => [2, 3], 'str_replace' => [3], 'str_starts_with' => [2], 'strstr' => [2, 3], 'strtr' => [2, 3], 'substr' => [2, 3],
        'trim' => [1, 2],
    ];

    /** @var list<Edit> */
    private array $edits = [];

    /** @var array<int, Probe> */
    private array $probes = [];

    private int $nextProbeId = 0;

    /** @var SplObjectStorage<Expr, Expr> operands PHP evaluates only on some paths: arms, right operands; each holds itself */
    private SplObjectStorage $conditionalOperands;

    /** @var SplObjectStorage<Expr, array<int, int>> the probed lines in force before each conditional operand */
    private SplObjectStorage $enclosingProbedLines;

    /** Only the relative order of visits matters. */
    private int $visitIndex = 0;

    /** @var SplObjectStorage<Node, array{int, int}> how many edits there were, and the visit index, as the traversal entered each evaluation root */
    private SplObjectStorage $rootEntries;

    private string $namespace = '';

    /** The class, interface, trait or enum the traversal is in, if any. */
    private ?ClassLike $class = null;

    /** @var array<string, mixed> the constants of that class declared so far, by name, with the value PHP folds them to: one it cannot fold is left out */
    private array $classConstants = [];

    /** @var array<string, array<string, bool>> the methods of that class the traversal has entered so far, by lowercase name, with their parameters (see declaredParameters): PHP adds each to the class as it starts to compile it */
    private array $classMethods = [];

    /** @var array<string, ?array<string, array<string, bool>>> the classes at the top of the file PHP has bound so far, by lowercase name, with their public methods then (see publicMethodsOf) */
    private array $boundClasses = [];

    /** @var array<string, Function_> the functions at the top of the file, by lowercase name: PHP knows each once it has compiled it */
    private array $topLevelFunctions = [];

    /** @var array<string, array<string, mixed>> the classes declared so far that PHP binds while compiling the file, by lowercase name, with their constants so */
    private array $fileClasses = [];

    /** @var SplObjectStorage<Class_|Interface_, Class_|Interface_> the classes at the top of the file PHP may bind while compiling it; each holds itself */
    private SplObjectStorage $topLevelClasses;

    /**
     * @var array{name: string, local: bool, node: ?Node, function: string, method: string} local: holds a `$__sonda` reference (fast mode);
     *                                                                                    node: the function-like node, none at the top of the file;
     *                                                                                    function and method: what `__FUNCTION__` and `__METHOD__`
     *                                                                                    give in its code, empty at the top of the file
     */
    private array $scope;

    /** @var array<int, int> the lines with a probe that runs whenever the code the traversal is in does */
    private array $probedLines = [];

    /** @var SplObjectStorage<Node, array<int, int>> the probed lines in force before each function-like node */
    private SplObjectStorage $enclosingFunctionProbedLines;

    /** @var SplObjectStorage<Node, array{class: ?ClassLike, constants: array<string, mixed>, methods: array<string, array<string, bool>>}> the class in force before each class node, and each named function */
    private SplObjectStorage $enclosingClasses;

    /** @var SplObjectStorage<Node, array{name: string, local: bool, node: ?Node, function: string, method: string}> the scope in force before each function-like node */
    private SplObjectStorage $enclosingScopes;

    /** Compiled Blade view: the code Blade writes around the template is not probed as decisions. */
    private readonly bool $view;

    /** @var SplObjectStorage<Node, Node> conditions Blade wrote around the template, left alone; each holds itself */
    private SplObjectStorage $bookkeeping;

    /** @var SplObjectStorage<Node, Node> bodies Blade wrote around the template: lines, not outcomes; each holds itself */
    private SplObjectStorage $plainBodies;

    /** @var SplObjectStorage<Case_, Expr> the cases PHP compares on a line of their own, with what it compares there */
    private SplObjectStorage $casesOnTheirLine;

    /** @var SplObjectStorage<Expr, array{0: Expr, 1: Token, 2: ?Expr}> the variables PHP compares a variable with, that variable, the token what runs next follows, and the body of an arm of a match (see markReadAfterSubject) */
    private SplObjectStorage $readAfterSubject;

    /** @var SplObjectStorage<NullsafeMethodCall|NullsafePropertyFetch, list<int>> the lines php-code-coverage takes out of parts each `?->` skips on a null value (see linesTakenOut) */
    private SplObjectStorage $nonNullLines;

    /** @var SplObjectStorage<Node, Node> the closures whose last line counts as PHP gets to their end (see linesTakenOut); each holds itself */
    private SplObjectStorage $endingClosures;

    /** @var SplObjectStorage<Expr, int> the condition of a switch or match PHP compares with the parts of it it folded, and the line it gives them */
    private SplObjectStorage $foldingLines;

    /** While the line of such a condition is computed, the line PHP gives its folded parts. */
    private ?int $foldingLine = null;

    /** @var SplObjectStorage<Node, Node> constant expressions inside nodes that are probed otherwise; each holds itself */
    private SplObjectStorage $constantExpressions;

    /** The node left alone (no probe, no edit but the constants of the file) the traversal is in, if any. */
    private ?Node $leftAlone = null;

    /** @var SplObjectStorage<Node, Node> the statements PHP can reach no path to (see markUnreachable); each holds itself */
    private SplObjectStorage $unreachableStatements;

    /** @var SplObjectStorage<Node, Node> the statements PHP gets to only past their start, through a label in them (see markEnteredByLabel); each holds itself */
    private SplObjectStorage $statementsEnteredByLabel;

    /** The outermost such statement the traversal is in, if any, out of the functions inside it. */
    private ?Node $unreachableCode = null;

    /** @var SplObjectStorage<Node, ?Node> that statement in force before each function-like node */
    private SplObjectStorage $enclosingUnreachableCode;

    /** @var SplObjectStorage<Node, Node> the nodes given as other text, whose parts go with them; each holds itself */
    private SplObjectStorage $replacedNodes;

    /** @var SplObjectStorage<PropertyHook, string> the property of each hook, by name */
    private SplObjectStorage $hookProperties;

    /** @var SplObjectStorage<Node, ?Node> the node left alone in force before each closure, if any */
    private SplObjectStorage $enclosingLeftAlone;

    /** @var array<Node> the file-level statements, where the `goto` of the file-level code is */
    private array $fileStatements = [];

    /** @var array<int, int> object ids of nodes where an undefined value gives no warning */
    private array $silentNodes = [];

    /** @var array<int, int> object ids of expressions whose value nothing uses on the line they end */
    private array $unusedValues = [];

    /** @var array<int, int> file positions where an expression interpolated in a string starts */
    private array $interpolationStarts = [];

    /** @var array<int, int> lines of a `finally` PHP calls from the end of the body before it, each keyed by itself (see enterTry) */
    private array $finallyCallLines = [];

    /** @var array<int, int>|null the lines php-code-coverage starts a group of its own on (see groupLines); null until asked */
    private ?array $groupLines = null;

    /** Where the data after `__halt_compiler();` starts in the original file; null without one. */
    private ?int $haltOffset = null;

    /**
     * @param array<Token> $tokens
     * @param string       $code      the source the tokens come from
     * @param string          $mainScope       the function name of the file-level code: `{main}`, whose branches are
     *                                         not reported, or the name of a function declared in the analysis copy
     * @param array<int, int> $doubledNewlines in a view, the lines that start with the newline Blade writes a second
     *                                         time after an echo tag (see DoubledNewlines), each keyed by itself
     */
    public function __construct(private readonly array $tokens, private readonly string $code, private readonly string $fileId, private readonly string $path, private readonly bool $strict, private readonly bool $fast, string $mainScope = '{main}', private readonly array $doubledNewlines = [])
    {
        $this->scope = ['name' => $mainScope, 'local' => false, 'node' => null, 'function' => '', 'method' => ''];
        $this->view = $mainScope !== '{main}';
        $this->bookkeeping = new SplObjectStorage();
        $this->plainBodies = new SplObjectStorage();
        $this->constantExpressions = new SplObjectStorage();
        $this->replacedNodes = new SplObjectStorage();
        $this->casesOnTheirLine = new SplObjectStorage();
        $this->readAfterSubject = new SplObjectStorage();
        $this->nonNullLines = new SplObjectStorage();
        $this->endingClosures = new SplObjectStorage();
        $this->foldingLines = new SplObjectStorage();
        $this->conditionalOperands = new SplObjectStorage();
        $this->enclosingProbedLines = new SplObjectStorage();
        $this->enclosingClasses = new SplObjectStorage();
        $this->topLevelClasses = new SplObjectStorage();
        $this->enclosingScopes = new SplObjectStorage();
        $this->enclosingFunctionProbedLines = new SplObjectStorage();
        $this->enclosingLeftAlone = new SplObjectStorage();
        $this->hookProperties = new SplObjectStorage();
        $this->rootEntries = new SplObjectStorage();
        $this->unreachableStatements = new SplObjectStorage();
        $this->statementsEnteredByLabel = new SplObjectStorage();
        $this->enclosingUnreachableCode = new SplObjectStorage();
    }

    /** @return list<Edit> */
    public function edits(): array
    {
        return $this->edits;
    }

    /** @return array<int, Probe> */
    public function probes(): array
    {
        return $this->probes;
    }

    /** @param array<Node> $statements the file-level statements, which no node owns */
    public function instrumentTopLevel(array $statements): void
    {
        foreach (new NodeFinder()->findInstanceOf($statements, HaltCompiler::class) as $halt) {
            $this->haltOffset = strlen($this->code) - strlen($halt->remaining);
        }

        $this->fileStatements = $statements;
        $this->registerTopLevelDeclarations($statements);
        $this->statementList($statements, false);
    }

    /** @param array<Node> $nodes */
    public function afterTraverse(array $nodes): null
    {
        $this->fileReturnProbe();

        return null;
    }

    public function enterNode(Node $node): ?int
    {
        $this->visitIndex++;
        $this->enterEvaluationRoot($node);
        $this->replaceFileConstant($node);
        $this->enterUnreachable($node);

        if (isset($this->conditionalOperands[$node])) {
            $this->enterConditionalOperand($this->conditionalOperands[$node]);
        }

        if ($node instanceof Closure) {
            $this->enterClosure($node);

            return null;
        }

        if ($this->leftAlone instanceof Node) {
            return null;
        }

        if ($this->isLeftAlone($node)) {
            $this->leftAlone = $node;

            return null;
        }

        match (true) {
            $node instanceof Namespace_ => $this->enterNamespace($node),
            $node instanceof Declare_ => $this->statementList($node->stmts ?? [], false),
            $node instanceof ClassLike => $this->enterClass($node),
            $node instanceof ClassConst => $this->declareClassConstants($node),
            $node instanceof ClassMethod => $this->enterMethod($node),
            $node instanceof Function_ => $this->enterNamedFunction($node),
            $node instanceof ArrowFunction => $this->enterArrowFunction($node),
            $node instanceof PropertyHook => $this->enterPropertyHook($node),
            $node instanceof Property => $this->nameHooks($node->hooks, $node->props[0]->name->toString()),
            $node instanceof Param => $this->enterParameter($node),
            $node instanceof StaticVar => $this->enterStaticVariable($node),
            $node instanceof If_ => $this->enterIf($node),
            $node instanceof ElseIf_ => $this->enterElseIf($node),
            $node instanceof Do_ => $this->enterDo($node),
            $node instanceof Else_ => $this->body($node, $node->stmts, ! isset($this->plainBodies[$node])),
            $node instanceof Foreach_ => $this->body($node, $node->stmts, ! $this->isBladeLoop($node)),
            $node instanceof While_ => $this->body($node, $node->stmts),
            $node instanceof For_ => $this->enterFor($node),
            $node instanceof Switch_ => $this->enterSwitch($node),
            $node instanceof Case_ => $this->enterCase($node),
            $node instanceof TryCatch => $this->enterTry($node),
            $node instanceof Block => $this->statementList($node->stmts, false),
            $node instanceof Finally_ => $this->statementList($node->stmts, true),
            $node instanceof Catch_ => $this->enterCatch($node),
            $node instanceof Coalesce => $this->enterCoalesce($node),
            $this->isShortCircuit($node) => $this->enterBooleanShortCircuit($node),
            $node instanceof NullsafeMethodCall,
            $node instanceof NullsafePropertyFetch => $this->enterNullsafe($node),
            $node instanceof InterpolatedString,
            $node instanceof ShellExec => $this->enterInterpolation($node->parts),
            $this->isCallTo($node, 'get_defined_vars') => $this->enterDefinedVariables($node),
            $node instanceof Isset_ => $this->silenceIsset($node->vars),
            $node instanceof Empty_ => $this->silenceEmpty($node->expr),
            $node instanceof CoalesceAssignment => $this->enterCoalesceAssignment($node),
            $node instanceof Assign, $node instanceof AssignOp => $this->markAssignedValue($node),
            $node instanceof Expression, $node instanceof Void_ => $this->markUnusedValue($node->expr),
            $node instanceof Ternary => $this->enterTernary($node),
            $node instanceof Match_ => $this->enterMatch($node),
            default => null,
        };

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node === $this->leftAlone) {
            $this->leftAlone = null;
        }

        if (isset($this->enclosingLeftAlone[$node])) {
            $this->leftAlone = $this->enclosingLeftAlone[$node];
            unset($this->enclosingLeftAlone[$node]);
        }

        if (isset($this->topLevelClasses[$node])) {
            $this->bindClass($this->topLevelClasses[$node]);
        }

        if (isset($this->enclosingClasses[$node])) {
            $this->class = $this->enclosingClasses[$node]['class'];
            $this->classConstants = $this->enclosingClasses[$node]['constants'];
            $this->classMethods = $this->enclosingClasses[$node]['methods'];
            unset($this->enclosingClasses[$node]);
        }

        if (isset($this->enclosingScopes[$node])) {
            $this->scope = $this->enclosingScopes[$node];
            $this->probedLines = $this->enclosingFunctionProbedLines[$node];
            unset($this->enclosingScopes[$node], $this->enclosingFunctionProbedLines[$node]);
        }

        // After the lines a function that is itself an operand restores, those from before the operand.
        if (isset($this->enclosingProbedLines[$node])) {
            $this->probedLines = $this->enclosingProbedLines[$node];
            unset($this->enclosingProbedLines[$node]);
        }

        if ($node === $this->unreachableCode) {
            $this->unreachableCode = null;
        }

        if (isset($this->enclosingUnreachableCode[$node])) {
            $this->unreachableCode = $this->enclosingUnreachableCode[$node];
            unset($this->enclosingUnreachableCode[$node]);
        }

        return null;
    }

    /**
     * The file returns on its last line where that line holds more than blanks (see fileReturnLine):
     * PHP runs the `RETURN 1` of the file there once it is past its last statement, and PCOV counts
     * the line run, even where the code of the line runs on no path, as the body of a function only
     * declared or an else not taken (`function f() { return 1; }` on the last line). A probe past all
     * the code stands for it, where the file gets there (see fallsThrough): in the namespace with
     * braces that ends the file, which takes no code outside them, or else at the end of the file, past
     * its `?>`, or one of its own, which ends the comment the file may end with, on no new line. Not in
     * a view, whose code runs in a function, nor where the file ends in inline HTML, whose line counts
     * there already (see htmlLine), nor in one with `__halt_compiler()`, which returns before the end.
     */
    private function fileReturnProbe(): void
    {
        $line = $this->fileReturnLine();
        $last = $this->lastCompiled($this->fileStatements);

        if ($this->view || $this->haltOffset !== null || $line === null || ! $last instanceof Node || $last instanceof InlineHTML || ! $this->fallsThrough($this->fileStatements)) {
            return;
        }

        $probe = $this->probeCode($this->probe(new Probe($line, false, $this->currentFunction(), 0, 0))) . ';';

        $this->edits[] = match (true) {
            $last->getAttribute('kind') === Namespace_::KIND_BRACED => Edit::opening($last->getEndFilePos(), $probe),
            str_ends_with($this->code, '?>') => Edit::opening(strlen($this->code), '<?php ' . $probe),
            default => Edit::opening(strlen($this->code), ' ?><?php ' . $probe),
        };
    }

    /**
     * The traversal enters a statement PHP can reach no path to, unless it is in one already. A
     * function is code PHP compiles on its own, whose lines PCOV gives data even where PHP can reach
     * no path to the code that makes it: inside it, the traversal is in no such statement.
     */
    private function enterUnreachable(Node $node): void
    {
        if (! $this->isInUnreachableCode($node)) {
            return;
        }

        if ($node instanceof FunctionLike) {
            $this->leaveUnreachableCodeIn($node);

            return;
        }

        $this->unreachableCode ??= $node;
    }

    /** Whether a node is code PHP can reach no path to, or inside such code (see markUnreachable). */
    private function isInUnreachableCode(Node $node): bool
    {
        return $this->unreachableCode instanceof Node || isset($this->unreachableStatements[$node]);
    }

    /** Inside a node, the traversal is in no statement PHP can reach no path to, until it leaves the node. */
    private function leaveUnreachableCodeIn(Node $node): void
    {
        $this->enclosingUnreachableCode[$node] = $this->unreachableCode;
        $this->unreachableCode = null;
    }

    /**
     * The lines PCOV gives data among those of a node of code PHP can reach no path to: the lines
     * the closures it makes end on, where PHP runs them to their end, the line of their implicit
     * `return`. PCOV finds that line in the code of the closure, which PHP compiles on its own, and
     * php-code-coverage shows the lines of the statement around the closure with it. The node makes
     * the closures in its parts but the statements of its lists, each of which is a node of such
     * code of its own, and but the code of a function, closures inside it included, whose lines are
     * its own (see enterUnreachable).
     *
     * @return list<int>
     */
    private function closureEndLines(Node $node): array
    {
        $lines = [];

        if ($this->isClosureRunningToItsEnd($node)) {
            $lines[] = $node->getEndLine();
        }

        if ($node instanceof FunctionLike) {
            return $lines;
        }

        foreach (array_diff($node->getSubNodeNames(), ['stmts']) as $name) {
            foreach (is_array($node->{$name}) ? $node->{$name} : [$node->{$name}] as $child) {
                if ($child instanceof Node) {
                    $lines = [...$lines, ...$this->closureEndLines($child)];
                }
            }
        }

        return $lines;
    }

    /** Whether a node is a closure PHP runs to its end: one whose statements fall through (see fallsThrough). */
    private function isClosureRunningToItsEnd(Node $node): bool
    {
        return $node instanceof Closure && $this->fallsThrough($node->stmts);
    }

    /**
     * Marks the statements of a list PHP can reach no path to: those past one PHP cannot go on past
     * (see goesOn), up to one that is or holds a label a `goto` jumps to (see isGotoTarget). PHP
     * leaves their code out of the paths it can take, and PCOV gives their lines no data, as for
     * `echo 2;` in `return 1; unused: echo 2;`. The code of a function inside them keeps its lines
     * (see enterUnreachable), and of a closure PHP runs to its end, a statement there keeps the line
     * the closure ends on (see closureEndLines): PCOV gives `$f = function () {` no data, the
     * statements of the closure theirs, and its `};` that of the implicit `return` there. PHP gets to
     * a statement that holds such a label past its start (see markEnteredByLabel).
     *
     * @param array<Node> $statements
     * @param bool        $isReached  whether PHP can reach the start of the list
     */
    private function markUnreachable(array $statements, bool $isReached = true): void
    {
        foreach ($statements as $statement) {
            $holdsGotoTarget = $this->holdsGotoTarget($statement);

            if (! $isReached && ! $holdsGotoTarget) {
                $this->unreachableStatements[$statement] = $statement;
            }

            if (! $isReached && $holdsGotoTarget) {
                $this->markEnteredByLabel($statement);
            }

            $isReached = ($isReached || $holdsGotoTarget) && $this->goesOn($statement);
        }
    }

    /**
     * Marks what PHP can reach no path to in a statement it gets to only by a `goto` to a label in it:
     * the conditions of an if and its branches without the label, and the code before the label in the
     * body that holds it. PHP lets no `goto` into a loop or a switch.
     */
    private function markEnteredByLabel(Node $statement): void
    {
        $this->statementsEnteredByLabel[$statement] = $statement;

        if ($statement instanceof If_ || $statement instanceof ElseIf_) {
            $this->unreachableStatements[$statement->cond] = $statement->cond;
        }

        foreach ($statement instanceof If_ ? [...$statement->elseifs, $statement->else] : [] as $branch) {
            $this->markUnreachable(array_filter([$branch]), false);
        }

        /** @var array<Node> $body none for a label itself */
        $body = $statement->stmts ?? [];
        $this->markUnreachable($body, false);
    }

    /**
     * Whether a statement is or holds a label a `goto` jumps to (see isGotoTarget), in its own code:
     * not in that of a function or a closure it declares, whose labels a `goto` of the list cannot
     * reach (`$i = function () { again: goto again; };`).
     */
    private function holdsGotoTarget(Node $statement): bool
    {
        if ($statement instanceof Label) {
            return $this->isGotoTarget($statement);
        }

        if ($statement instanceof FunctionLike) {
            return false;
        }

        return array_any($this->nestedStatements($statement), $this->holdsGotoTarget(...));
    }

    /** A probe without lines, for code PHP can reach no path to (see markUnreachable). */
    private function withoutLines(Probe $probe): Probe
    {
        return new Probe(null, $probe->isBranch, $probe->functionName, $probe->lineStart, $probe->lineEnd);
    }

    /**
     * The probe of a node of code PHP can reach no path to: no lines but those PCOV gives data
     * there, the ends of the closures the node makes that PHP runs to their end (see closureEndLines).
     */
    private function unreachableProbe(Probe $probe, Node $node): Probe
    {
        return new Probe(null, $probe->isBranch, $probe->functionName, $probe->lineStart, $probe->lineEnd, $this->closureEndLines($node));
    }

    /**
     * A node left alone keeps its code as it is: a constant expression, where a probe is not valid,
     * an array PHP folds into a value, or code Blade and Livewire write around a template, whose
     * outcomes the template does not decide.
     */
    private function isLeftAlone(Node $node): bool
    {
        return $this->isConstantContext($node) || isset($this->constantExpressions[$node]) || $this->isFoldedArray($node) || $this->isLivewireGuard($node) || isset($this->bookkeeping[$node]) || $this->isBladeDefault($node);
    }

    /**
     * PHP folds an array of constant parts into a value even where it compiles it as code, the
     * operands in it included: a ternary or a `??` there gives no code of its own, no outcome to
     * probe (`RETURN array(...)`, `YIELD ... array(...)`).
     */
    private function isFoldedArray(Node $node): bool
    {
        return $node instanceof Array_ && $this->conditionFolding()->foldsInCode($node);
    }

    /**
     * A closure is code of its own, even inside a node left alone: since PHP 8.5 a constant expression
     * may hold a static closure, whose body runs when it is called, like any other.
     */
    private function enterClosure(Closure $node): void
    {
        $this->enclosingLeftAlone[$node] = $this->leftAlone;
        $this->leftAlone = null;

        $this->enterFunction($node, '{closure}', $node->stmts);
    }

    private function enterNamespace(Namespace_ $node): void
    {
        $this->namespace = $node->name instanceof Name ? $node->name->toString() . '\\' : '';

        $this->registerTopLevelDeclarations($node->stmts);
        $this->statementList($node->stmts, false);
    }

    private function enterClass(ClassLike $node): void
    {
        $this->enterClassScope($node, $node);
    }

    /** The class whose constants the code of a node sees, none for a function: PHP compiles a function declared in a method out of the class. */
    private function enterClassScope(Node $node, ?ClassLike $class): void
    {
        $enclosing = [];
        $enclosing['class'] = $this->class;
        $enclosing['constants'] = $this->classConstants;
        $enclosing['methods'] = $this->classMethods;

        $this->enclosingClasses[$node] = $enclosing;
        $this->class = $class;
        $this->classConstants = [];
        $this->classMethods = [];
    }

    private function enterMethod(ClassMethod $node): void
    {
        $this->classMethods[$node->name->toLowerString()] = $this->declaredParameters($node->params);
        $this->enterFunction($node, $this->className() . '->' . $node->name->toString(), $node->stmts);
    }

    private function enterNamedFunction(Function_ $node): void
    {
        $this->enterClassScope($node, null);
        $this->enterFunction($node, $this->namespace . $node->name->toString(), $node->stmts);
    }

    /**
     * PHP binds while compiling the file a class declared at its top, or at the top of a namespace,
     * through the braces of a block there, which it compiles as the top too, that implements no
     * interface and uses no trait, and an interface that extends none: their constants fold in the
     * code after them. Not an enum, nor a trait. And a function declared there, which PHP knows once it
     * has compiled it: the code after it knows it (see knownParameters).
     *
     * @param array<Node> $statements
     */
    private function registerTopLevelDeclarations(array $statements): void
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Block) {
                $this->registerTopLevelDeclarations($statement->stmts);
            }

            if ($statement instanceof Function_) {
                /** @var Name $name NameResolver names every function */
                $name = $statement->namespacedName;
                $this->topLevelFunctions[$name->toLowerString()] = $statement;
            }

            if (($statement instanceof Class_ && $statement->implements === [] && $statement->getTraitUses() === []) || ($statement instanceof Interface_ && $statement->extends === [])) {
                $this->topLevelClasses[$statement] = $statement;
            }
        }
    }

    /**
     * A class PHP may bind while compiling the file, whose constants are all declared now, and whose
     * public methods the code after it can call by a name PHP resolves (see resolvedStaticMethod).
     */
    private function bindClass(Class_|Interface_ $node): void
    {
        /** @var Name $name NameResolver names every class at the top of the file */
        $name = $node->namespacedName;
        $this->boundClasses[$name->toLowerString()] = $this->publicMethodsOf($node);

        $this->fileClasses = $this->conditionFolding()->withClass($node, $this->classConstants);
    }

    /**
     * PHP folds a class constant where it is declared, with those declared before it: `self::` gives
     * that value after it. Those of a class in a closure too, whose methods know the class.
     */
    private function declareClassConstants(ClassConst $node): void
    {
        foreach ($node->consts as $constant) {
            $this->classConstants = $this->conditionFolding()->withConstant($this->classConstants, $node, $constant);
        }
    }

    /** The name of the class a method is in, which a method always is. */
    private function className(): string
    {
        /** @var ClassLike $class */
        $class = $this->class;

        return $class->name instanceof Identifier ? $this->namespace . $class->name->toString() : 'class@anonymous';
    }

    /**
     * A body that holds no code PHP compiles runs only its closing brace (see holdsNoCode).
     *
     * @param array<Node>|null $statements null for abstract and interface methods
     */
    private function enterFunction(Node $function, string $name, ?array $statements): void
    {
        $instrumentable = $this->instrumentable($statements ?? []);
        $holdsNoCode = $this->holdsNoCode($instrumentable);
        $local = $this->fast && ! $holdsNoCode;

        $this->enterScope($function, $name, $local);

        if ($statements === null) {
            return;
        }

        if ($holdsNoCode) {
            $this->closingBraceProbe($function);

            return;
        }

        if ($local) {
            $this->bindLocalReference($statements[0]);
        }

        $this->statementList($statements, true);

        if (isset($this->endingClosures[$function]) && ! $this->countsOnItsEndLine($function, $statements)) {
            $this->endProbe($function);
        }
    }

    /**
     * Whether the last statement of a function counts on the line the function ends on: the line
     * counts with it, as PHP gets there (inline HTML of blanks alone before the `}`, see blankLine).
     *
     * @param array<Node> $statements
     */
    private function countsOnItsEndLine(Node $function, array $statements): bool
    {
        /** @var Node $last a function that holds code has a statement, one at least */
        $last = end($statements);

        return $this->lineOf($last, null) === $function->getEndLine();
    }

    /**
     * The last line of a closure counts as PHP gets to its end, past its last statement: where it
     * returns null (`RETURN null` on the line of `}`), which PCOV counts there. Where its last
     * statement counts on that line already, it needs no probe of its own (see countsOnItsEndLine).
     */
    private function endProbe(Node $function): void
    {
        $line = $function->getEndLine();
        $id = $this->probe(new Probe($line, false, $this->currentFunction(), $line, $line));

        $this->edits[] = Edit::opening($function->getEndFilePos(), $this->probeCode($id) . ';');
    }

    /**
     * Fast mode: the reference the probes of a function write through, bound right after the `{` of
     * its body, before every statement: a `declare` block, which has no probe before it, holds probes.
     */
    private function bindLocalReference(Node $firstStatement): void
    {
        $brace = $this->previousSignificantToken($firstStatement->getStartTokenPos());

        $this->edits[] = Edit::opening($brace->pos + 1, '$__sonda = &' . self::HITS . '::$current[\'' . $this->fileId . "'];");
    }

    private function enterArrowFunction(ArrowFunction $node): void
    {
        $this->enterScope($node, '{closure}', false);

        if ($node->byRef) {
            $this->rewriteByReferenceArrowFunction($node);

            return;
        }

        $this->wrapExpression($node->expr, true, $this->arrowFunctionLines($node->expr));
    }

    /**
     * The lines of the expression of an arrow function, up to the line PHP gives its value on: past
     * that of the text of a heredoc or a nowdoc it ends with, the closing label holds no code but the
     * `RETURN null` PHP ends the function with, which never runs. And the line where a function the
     * expression ends with ends, where PHP returns it (see endingFunctionLines). Where
     * php-code-coverage takes the line it starts on out of it, only those where PHP compiles code it
     * runs then (see arrowExpressionLines).
     *
     * @return list<int>
     */
    private function arrowFunctionLines(Expr $expression): array
    {
        $valueLine = $this->endingDocStringValueLine($expression) ?? $expression->getEndLine();
        $lines = [];

        foreach ($this->arrowExpressionLines($expression) as $line) {
            if ($line <= $valueLine) {
                $lines[] = $line;
            }
        }

        foreach ($this->endingFunctionLines($expression) as $line) {
            if (! in_array($line, $lines, true)) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * The lines the expression of an arrow function runs on (see ownLines). Where php-code-coverage
     * takes the line it starts on out of it, its other lines stand alone: those where PHP compiles
     * code PCOV counts (see linesTakenOut), past the first, which the line of a closure on it holds,
     * not a line where PHP compiles nothing it counts (`SEND_VAR_EX` of `$y` on the second line of
     * `fn ($y) => $o->m(function ($v) { return $v; },\n $y)`, sent on the first).
     *
     * @return list<int>
     */
    private function arrowExpressionLines(Expr $expression): array
    {
        $line = $expression->getStartLine();

        if (! $this->startsTakenOut($line, [$expression])) {
            return $this->ownLines($expression);
        }

        $lines = $this->linesTakenOut($line, [$expression]);
        array_unshift($lines, $line);

        return $lines;
    }

    /**
     * The line where a function nested in an expression, and evaluated whenever it is, ends as PHP
     * sees it (see functionEndLine), when the expression ends with it: PHP compiles what takes the
     * function there, the `RETURN` of a function that returns it (`fn ($v) => function () use ($v)
     * {...}`, `fn () => [function () {...}]`). Not where it leaves that line for the one of the list of
     * the arguments (see isLeftForTheLineOfTheArguments). The lines of a nested function are none of
     * the expression's own but its first (see ownLines).
     *
     * @return list<int>
     */
    private function endingFunctionLines(Expr $expression): array
    {
        $lines = [];

        foreach ($this->evaluatedParts($expression) as $part) {
            if (($part instanceof Closure || $part instanceof ArrowFunction) && $part->getEndLine() === $expression->getEndLine() && ! $this->isLeftForTheLineOfTheArguments($part)) {
                $lines[] = $this->functionEndLine($part);
            }
        }

        return $lines;
    }

    /**
     * Whether PHP compiles no code PCOV counts where a function passed to a call ends: it sends the
     * function by an opcode PCOV skips (see sendsCountedCode), and goes back to the line of the list of
     * the arguments for the last one (see sentArgumentsLine), where it stays.
     */
    private function isLeftForTheLineOfTheArguments(Closure|ArrowFunction $function): bool
    {
        $argument = $function->getAttribute('parent');

        if (! $argument instanceof Arg || $this->sendsCountedCode($argument)) {
            return false;
        }

        /** @var CallLike $call an argument is one of a call */
        $call = $argument->getAttribute('parent');

        return $this->sentArgumentsLine($call) !== null;
    }

    /**
     * The line of the text of a heredoc or a nowdoc an expression ends with, where PHP compiles what
     * takes it last, before the closing label: through the right operand of an operation, the value
     * of an assignment, the key of a read, the name of a property, the value of the last item of an
     * array, and the unary operators, the casts, `print` and `@` over it. None where PHP compiles
     * code on the closing label, a call (`DO_ICALL` there) or a ternary, nor where anything else
     * comes last. A concatenation of literals the parser folds into a value on the line of the token
     * after it, past the label: the expression is compiled on that line (see valueLine), which its
     * probe holds.
     */
    private function endingDocStringValueLine(?Node $node): ?int
    {
        return match (true) {
            $node instanceof BinaryOp => $this->endingDocStringValueLine($node->right),
            $node instanceof Assign, $node instanceof AssignOp, $node instanceof Cast, $node instanceof UnaryMinus, $node instanceof UnaryPlus,
            $node instanceof BooleanNot, $node instanceof BitwiseNot, $node instanceof Print_, $node instanceof ErrorSuppress => $this->endingDocStringValueLine($node->expr),
            $node instanceof ArrayDimFetch => $this->endingDocStringValueLine($node->dim),
            $node instanceof PropertyFetch, $node instanceof NullsafePropertyFetch => $this->endingDocStringValueLine($node->name),
            $node instanceof Array_ => $this->endingDocStringValueLine(($node->items[count($node->items) - 1] ?? null)?->value),
            $this->isDocString($node) => $this->valueLine($node),
            default => null,
        };
    }

    /**
     * `fn&(...) => expr` cannot hold a probe around its expression, which must stay a reference: it
     * becomes the closure it is sugar for, `function&(...) use (...) { probe; return expr; }`, with
     * the variables of the expression captured by value, as the arrow function captures them. Only
     * the keyword and the arrow are replaced, so the line breaks of the signature stay where they are.
     *
     * The arrow function skips a variable its scope lacks, where `use` warns: `@` keeps the creation
     * of the closure silent. The body runs later, out of its reach. The closure holds that variable
     * as null, though: reading it gives no warning, and `get_defined_vars()` lists it. No rewrite
     * keeps the reference and leaves the variable out; the known limits say so.
     */
    private function rewriteByReferenceArrowFunction(ArrowFunction $node): void
    {
        $arrowKeyword = $this->nextTokenOfKind($node->getStartTokenPos(), T_FN);
        $captured = $this->capturedVariables($node);
        $use = $captured === [] ? '' : ' use ($' . implode(', $', $captured) . ')';

        if ($captured !== []) {
            $this->edits[] = Edit::opening($node->getStartFilePos(), '@');
        }

        $this->edits[] = Edit::opening($this->tokens[$arrowKeyword]->pos, 'function', 2);
        $this->edits[] = Edit::opening($this->parametersEnd($node, $arrowKeyword)->pos + 1, $use);
        $this->returnFromBlock($node->expr);
        $this->close($node->getEndFilePos() + 1, '; }');
    }

    /**
     * The `)` that closes the parameters of an arrow function: the first one after the last parameter,
     * whose default value may itself end with a `)`.
     */
    private function parametersEnd(ArrowFunction $node, int $arrowKeyword): Token
    {
        $position = $arrowKeyword;

        foreach ($node->params as $parameter) {
            $position = $parameter->getEndTokenPos();
        }

        return $this->tokens[$this->nextTokenOfKind($position + 1, ')')];
    }

    /**
     * The `=>` of a body that returns by reference becomes `{ probe; return `, for the caller to close
     * after the expression: a probe around the expression would turn the reference into a value.
     */
    private function returnFromBlock(Expr $expression): void
    {
        $arrow = $this->arrowBefore($expression);
        $id = $this->expressionProbe($expression, true, $this->arrowFunctionLines($expression));

        $this->edits[] = Edit::opening($arrow->pos, '{ ' . $this->probeCode($id) . '; return ', 2);
    }

    /** The `=>` before an expression: only blanks, comments and opening parentheses come between them. */
    private function arrowBefore(Expr $expression): Token
    {
        $position = $expression->getStartTokenPos();

        do {
            $position--;
        } while (! $this->tokens[$position]->is(T_DOUBLE_ARROW));

        return $this->tokens[$position];
    }

    /**
     * The variables an arrow function takes from its scope: those its expression reads, minus its
     * parameters; the parameters of nested arrow functions and the bodies of nested closures and
     * anonymous classes do not count, but what those closures `use` and those classes get does.
     *
     * @return list<string>
     */
    private function capturedVariables(ArrowFunction $node): array
    {
        $found = [];
        $this->collectVariables($node->expr, ['this', ...$this->parameterNames($node->params)], $found);

        return $found;
    }

    /**
     * @param list<string> $excluded
     * @param list<string> $found
     */
    private function collectVariables(Node $node, array $excluded, array &$found): void
    {
        if ($node instanceof Closure) {
            foreach ($node->uses as $use) {
                $this->collectVariables($use->var, $excluded, $found);
            }

            return;
        }

        if ($node instanceof ClassLike) {
            return;
        }

        if ($node instanceof ArrowFunction) {
            $excluded = [...$excluded, ...$this->parameterNames($node->params)];
        }

        if ($node instanceof Variable && is_string($node->name) && ! in_array($node->name, $excluded, true) && ! in_array($node->name, $found, true) && ! in_array($node->name, self::SUPERGLOBALS, true)) {
            $found[] = $node->name;
        }

        foreach ($node->getSubNodeNames() as $name) {
            $child = $node->{$name};

            foreach (is_array($child) ? $child : [$child] as $item) {
                if ($item instanceof Node) {
                    $this->collectVariables($item, $excluded, $found);
                }
            }
        }
    }

    /**
     * @param array<Param> $parameters
     *
     * @return list<string>
     */
    private function parameterNames(array $parameters): array
    {
        $names = [];

        foreach ($parameters as $parameter) {
            // The parser throws on code that does not parse: a parameter is always a named variable.
            /** @var Variable $variable */
            $variable = $parameter->var;
            /** @var string $name */
            $name = $variable->name;

            $names[] = $name;
        }

        return $names;
    }

    /**
     * The index of the first token of a kind, a token id or a character, or of one of several, from a position on.
     *
     * @param int|string|list<int|string> $kind
     */
    private function nextTokenOfKind(int $position, int|string|array $kind): int
    {
        while (! $this->tokens[$position]->is($kind)) {
            $position++;
        }

        return $position;
    }

    private function enterPropertyHook(PropertyHook $node): void
    {
        $this->enterScope($node, '{hook}', false);

        // A braced hook holds statements, a short one an expression, and an abstract one nothing.
        if (is_array($node->body)) {
            $this->statementList($node->body, true);
        }

        if ($node->body instanceof Expr) {
            $this->enterShortHook($node, $node->body);
        }
    }

    private function enterShortHook(PropertyHook $node, Expr $body): void
    {
        if ($node->byRef) {
            // `&get => expr;` must return a reference: it becomes `&get { probe; return expr; }`.
            $this->returnFromBlock($body);
            $this->close($node->getEndFilePos() + 1, ' }');

            return;
        }

        $this->wrapExpression($body, true, $this->ownLines($body));
    }

    /**
     * A constant expression inside a node whose other parts are probed, children included: the
     * default value of a parameter, beside the property hooks of a promoted one, which are code.
     */
    private function leaveAlone(?Expr $expression): void
    {
        if (! $expression instanceof Expr) {
            return;
        }

        $this->constantExpressions[$expression] = $expression;
    }

    /**
     * Since PHP 8.3 a static variable can start from any expression, evaluated the first time its
     * statement runs: probes there run that once too. One PHP folds to a value while compiling, by
     * the rules of ConditionFolding on names and scopes, is evaluated ahead, as `getStaticVariables()`
     * shows before the first call; a probe would make it wait for the call, so it is left alone. A
     * constant PHP leaves to the run, of the user or looked up in a namespace, `__CLASS__` and
     * `self::` in a trait, waits for the statement with what holds it (`BIND_INIT_STATIC_OR_JMP`,
     * then `FETCH_CONSTANT`).
     */
    private function enterStaticVariable(StaticVar $node): void
    {
        if (! $node->default instanceof Expr) {
            return;
        }

        $this->leaveFoldedAheadAlone($node->default);
        $this->initializerProbe($node, $node->default);
    }

    /**
     * The keys and the values of the items of an array, in order.
     *
     * @return list<Expr>
     */
    private function itemOperands(Array_ $array): array
    {
        $operands = [];

        foreach ($array->items as $item) {
            $operands = [...$operands, ...array_filter([$item->key, $item->value])];
        }

        return $operands;
    }

    /**
     * An initializer PHP evaluates at run time whose code starts past the line of its variable runs
     * that line the first time the statement runs (`INIT_FCALL`, `JMP_SET` on the line of `g($p) ?:`
     * for `static $x =\n g($p) ?: [1, 2];`), where the statement has no probe: a probe right before
     * the initializer, which runs that once too. And so does the line where a function the initializer
     * makes for a call ends, past the line of the variable, where PHP goes on with the call (see
     * calledFunction), and binds the value (`BIND_STATIC` there for `static $x = array_filter($l, fn
     * ($v) =>\n $v);`). Not for one PHP folds, which it never compiles.
     */
    private function initializerProbe(StaticVar $variable, Expr $initializer): void
    {
        if ($this->conditionFolding()->foldsAhead($initializer)) {
            return;
        }

        $line = $this->initializerLine($initializer);
        $calledLines = $this->distinctLinesPast($variable->getStartLine(), $this->calledFunctionEnds([$initializer], $variable->getStartLine()));

        if ($line <= $variable->getStartLine() && $calledLines === []) {
            return;
        }

        $this->wrap($this->probe(new Probe($line, false, $this->currentFunction(), $line, $line, $calledLines)), $initializer);
    }

    /**
     * The line of the first code of an initializer (see compiledLine): for an array PHP builds as
     * code, that of its first item, whose key and value PHP compiles before it starts the array
     * (`INIT_ARRAY` on the line of the value): the key where it is code of its own, the value
     * otherwise (see compilesToCode).
     */
    private function initializerLine(Expr $initializer): int
    {
        if (! $initializer instanceof Array_ || $initializer->items === []) {
            return $this->compiledLine($initializer);
        }

        $first = $initializer->items[0];

        return $this->initializerLine($first->key instanceof Expr && $this->compilesToCode($first->key) ? $first->key : $first->value);
    }

    /**
     * Leaves alone what PHP folds of the initializer of a static variable before it compiles it: all
     * of it, or where PHP leaves it to the run, each part it folds, as far as it folds through what
     * holds them (ConditionFolding::FOLDED_THROUGH, an array). PHP never compiles a ternary or a `??`
     * it folded (`QM_ASSIGN string("a")` for `g() ?? (true ? 'a' : 'b')`): a probe on an operand it
     * drops would count a line with no code.
     */
    private function leaveFoldedAheadAlone(Expr $expression): void
    {
        if ($this->conditionFolding()->foldsAhead($expression)) {
            $this->leaveAlone($expression);

            return;
        }

        foreach ($this->foldedAheadOperands($expression) as $operand) {
            $this->leaveFoldedAheadAlone($operand);
        }
    }

    /**
     * The operands of an expression PHP folds the parts of while it evaluates it ahead: the keys and
     * the values of an array, and those of the nodes ConditionFolding::FOLDED_THROUGH holds.
     *
     * @return list<Expr>
     */
    private function foldedAheadOperands(Expr $expression): array
    {
        $operands = [];

        if ($expression instanceof Array_) {
            return $this->itemOperands($expression);
        }

        if (! array_any(ConditionFolding::FOLDED_THROUGH, static fn (string $kind): bool => $expression instanceof $kind)) {
            return $operands;
        }

        foreach ($expression->getSubNodeNames() as $name) {
            if ($expression->{$name} instanceof Expr) {
                $operands[] = $expression->{$name};
            }
        }

        return $operands;
    }

    private function enterScope(Node $function, string $name, bool $local): void
    {
        $phpName = $this->phpFunctionName($function);
        // A method and a hook are named after their class too.
        $method = $function instanceof ClassMethod || $function instanceof PropertyHook ? $this->className() . '::' . $phpName : $phpName;

        $this->enclosingScopes[$function] = $this->scope;
        $this->enclosingFunctionProbedLines[$function] = $this->probedLines;
        $this->scope = ['name' => $name, 'local' => $local, 'node' => $function, 'function' => $phpName, 'method' => $method];
        // The body of a function does not run when the code around it does.
        $this->probedLines = [];
    }

    /**
     * The name PHP gives a function while compiling it, which `__FUNCTION__` gives: a function of a
     * namespace has it in its name, a hook its property, and a closure, an arrow function too, the
     * function it is declared in and the line of its keyword.
     */
    private function phpFunctionName(Node $function): string
    {
        return match (true) {
            $function instanceof Function_ => $this->namespace . $function->name->toString(),
            $function instanceof ClassMethod => $function->name->toString(),
            $function instanceof PropertyHook => '$' . $this->hookProperties[$function] . '::' . $function->name->toString(),
            default => '{closure:' . $this->closureParent() . ':' . $this->tokens[$this->nextTokenOfKind($function->getStartTokenPos(), $function instanceof ArrowFunction ? T_FN : T_FUNCTION)]->line . '}',
        };
    }

    /**
     * What PHP names a closure after, in the scope it is declared in: the closure around it, or the
     * function around it, with its class if it has one, or else the file.
     */
    private function closureParent(): string
    {
        $function = $this->scope['node'];

        if (! $function instanceof Node) {
            return $this->path;
        }

        if ($function instanceof Closure || $function instanceof ArrowFunction) {
            return $this->scope['function'];
        }

        if (! $this->class instanceof ClassLike) {
            return $this->scope['function'] . '()';
        }

        return $this->className() . '::' . $this->scope['function'] . '()';
    }

    /**
     * The hooks of a property know its name, which PHP gives their functions.
     *
     * @param array<PropertyHook> $hooks
     */
    private function nameHooks(array $hooks, string $property): void
    {
        foreach ($hooks as $hook) {
            $this->hookProperties[$hook] = $property;
        }
    }

    /** The default value of a parameter is a constant expression, and the hooks of a promoted one are those of its property. */
    private function enterParameter(Param $node): void
    {
        $this->leaveAlone($node->default);

        /** @var Variable $variable a parameter is named by a variable */
        $variable = $node->var;
        /** @var string $name */
        $name = $variable->name;

        $this->nameHooks($node->hooks, $name);
    }

    private function enterIf(If_ $node): void
    {
        $isBladeCondition = ($node->elseifs === [] && $this->isBladeCondition($node->cond)) || $this->isLivewireSlotCleanup($node);

        if ($isBladeCondition && $node->else instanceof Else_) {
            $this->plainBodies[$node->else] = $node->else;
        }

        if ($isBladeCondition) {
            $this->bookkeeping[$node->cond] = $node->cond;
            $this->body($node, $node->stmts, false);

            return;
        }

        $this->jumpOverFollowerProbe($node, $node, $node->elseifs[0] ?? $node->else);
        $this->body($node, $node->stmts);

        if (! $this->strict || $node->else instanceof Else_) {
            return;
        }

        $this->syntheticElse($node);
    }

    private function enterElseIf(ElseIf_ $node): void
    {
        /** @var If_ $if an elseif is one of an if */
        $if = $node->getAttribute('parent');
        /** @var int $position the elseif is one of its if */
        $position = array_search($node, $if->elseifs, true);

        $this->jumpOverFollowerProbe($if, $node, $if->elseifs[$position + 1] ?? $if->else);
        $this->enterConditionalBody($node, $node->cond, $node->stmts);
    }

    /**
     * A probe at the end of the body of an if or an elseif an elseif or an else follows, on the line
     * PHP gives its condition (see syntaxLine), where the condition gives no code on that line (see
     * givesCodeOnSyntaxLine), or where a `goto` to a label in the body gets past it: PHP jumps over
     * what follows there (`JMP`), only when the body runs to its end, and has no such path where it
     * cannot (see fallsThrough). The line is no line probed for the code around it. The probe goes
     * right before what follows in the alternative syntax, before the `}` that closes a body in braces,
     * or after the statement of one without, inside the braces it gets (see body): the code of the
     * owner closing at one place goes in the order it comes, and the body comes after; an empty body
     * without braces, a lone `;`, gets braces to hold it (see braceEmptyBody).
     */
    private function jumpOverFollowerProbe(If_ $if, If_|ElseIf_ $owner, ?Node $follower): void
    {
        $runsLineBefore = $this->givesCodeOnSyntaxLine($owner->cond) && ! array_any($owner->stmts, $this->holdsGotoTarget(...));

        if (! $follower instanceof Node || $runsLineBefore || ! $this->fallsThrough($owner->stmts)) {
            return;
        }

        $isAlternative = $this->endifToken($if) instanceof Token;
        $closing = $this->tokens[$this->previousSignificantPosition($follower->getStartTokenPos())];
        $isEmpty = $this->isEmpty($owner->stmts);
        $isBraced = $closing->text === '}' && ($isEmpty || $this->previousSignificantToken($owner->stmts[0]->getStartTokenPos())->text === '{');

        $line = $this->syntaxLine($owner->cond);
        $code = $this->probeCode($this->unlistedProbe(new Probe($line, false, $this->currentFunction(), $line, $line))) . ';';

        match (true) {
            $isAlternative => $this->edits[] = Edit::opening($follower->getStartFilePos(), $code),
            $isBraced => $this->close($closing->pos, $code),
            $isEmpty => $this->braceEmptyBody($follower, $code),
            default => $this->closeAfter($owner->stmts[0], $code, ';'),
        };
    }

    /**
     * Braces around the lone `;` an empty body without braces is, which hold code before it, or
     * around the `?>` in place of that `;` and the `<?php` an elseif or an else then comes after.
     */
    private function braceEmptyBody(Node $follower, string $code): void
    {
        $position = $follower->getStartTokenPos();

        do {
            $position--;
        } while ($this->tokens[$position]->isIgnorable());

        $terminator = $this->tokens[$position];
        $this->edits[] = Edit::opening($terminator->pos, '{ ' . $code);

        if ($terminator->id === T_CLOSE_TAG) {
            $opening = $this->tokens[$position + 1];
            $this->close($opening->pos + strlen($opening->text), ' }');

            return;
        }

        $this->close($terminator->pos + 1, ' }');
    }

    /**
     * Whether PHP compiles code of a condition on the line it gives it (see syntaxLine), where it
     * compiles its first code (see compiledLine): not where that code waits for a value past that
     * line, a concatenation of literals the parser folds there or a variable read on a later line
     * (`IS_IDENTICAL` on the second line of `$s === 'a'\n . 'b'` and of `$s\n === $t`), nor for a
     * leading match that gives no code of its own (see givesCodeOnCompiledLine).
     */
    private function givesCodeOnSyntaxLine(Expr $condition): bool
    {
        return $this->givesCodeOnCompiledLine($condition) && $this->compiledLine($condition) === $this->syntaxLine($condition);
    }

    /**
     * Whether a list of statements can run to its end: not when a statement the code after it can
     * only be reached through a label from ends it, a `return`, a `throw`, a `break`, a `continue`, a
     * `goto`, a block, a declare or an if whose every branch ends so. PHP then leaves the code past
     * the list out of the paths it can take (`JMP` after `RETURN`), which PCOV does not count.
     * `exit` is a call of PHP, which PHP goes on after.
     *
     * @param array<Node> $statements
     */
    private function fallsThrough(array $statements): bool
    {
        foreach (array_reverse($statements) as $statement) {
            if ($statement instanceof Label && $this->isGotoTarget($statement)) {
                return true;
            }

            if (! $this->goesOn($statement)) {
                return false;
            }
        }

        return true;
    }

    /** Whether a `goto` of the function the label is in, or of the file-level code, jumps to it. */
    private function isGotoTarget(Label $label): bool
    {
        $gotos = new NodeFinder()->findInstanceOf($this->scope['node'] ?? $this->fileStatements, Goto_::class);

        return array_any($gotos, static fn (Goto_ $goto): bool => $goto->name->name === $label->name->name);
    }

    /** Whether PHP can go on past a statement (see fallsThrough). */
    private function goesOn(Node $statement): bool
    {
        return match (true) {
            $statement instanceof Return_, $statement instanceof Break_, $statement instanceof Continue_, $statement instanceof Goto_ => false,
            $statement instanceof Expression => ! $statement->expr instanceof Throw_,
            $statement instanceof Block => $this->fallsThrough($statement->stmts),
            $statement instanceof If_ => $this->goesOnPastIf($statement),
            $statement instanceof Switch_ => $this->goesOnPastSwitch($statement),
            $statement instanceof TryCatch => $this->goesOnPastTry($statement),
            $statement instanceof Do_ => $this->fallsThrough($statement->stmts) || array_any($statement->stmts, fn (Node $nested): bool => $this->leavesLoop($nested, 1)),
            $statement instanceof Declare_ => $this->fallsThrough($statement->stmts ?? []),
            $statement instanceof Namespace_ => $this->fallsThrough($statement->stmts),
            default => true,
        };
    }

    /**
     * Whether PHP leaves a switch past its end: without a default, where no case matches, from a last
     * case that runs to its end, the others going on into the next, or by a `break` or a `continue`
     * that ends the switch itself.
     */
    private function goesOnPastSwitch(Switch_ $switch): bool
    {
        $cases = $switch->cases;

        if (! array_any($cases, static fn (Case_ $case): bool => ! $case->cond instanceof Expr)) {
            return true;
        }

        /** @var Case_ $last a switch with a default has a case */
        $last = end($cases);

        return $this->fallsThrough($last->stmts) || array_any($cases, fn (Case_ $case): bool => $this->leavesLoop($case, 1));
    }

    /**
     * Whether a `break` or a `continue` in a statement ends the loop or the switch it is the depth
     * deep in: by its level, that of the loops and switches around it inside that one, plus the depth.
     * Only a jump of a kind, where one is given: a `continue`, which goes on to the condition of a do.
     *
     * @param class-string<Stmt> $kind
     */
    private function leavesLoop(Node $statement, int $depth, string $kind = Stmt::class): bool
    {
        if ($statement instanceof Break_ || $statement instanceof Continue_) {
            return $statement instanceof $kind && ($statement->num instanceof Int_ ? $statement->num->value : 1) === $depth;
        }

        $innerDepth = $statement instanceof While_ || $statement instanceof Do_ || $statement instanceof For_ || $statement instanceof Foreach_ || $statement instanceof Switch_ ? $depth + 1 : $depth;

        return array_any($this->nestedStatements($statement), fn (Node $nested): bool => $this->leavesLoop($nested, $innerDepth, $kind));
    }

    /**
     * The statements right inside a statement, those of its bodies, cases, elseifs, else, catches
     * and finally. A `break` of a function declared there ends one of its loops, as deep at least.
     *
     * @return list<Node>
     */
    private function nestedStatements(Node $statement): array
    {
        $nested = [];

        foreach ($statement->getSubNodeNames() as $name) {
            foreach (is_array($statement->{$name}) ? $statement->{$name} : [$statement->{$name}] as $child) {
                if ($child instanceof Stmt) {
                    $nested[] = $child;
                }
            }
        }

        return $nested;
    }

    /**
     * Whether PHP leaves a try past its end: from its body or a catch that runs to its end. A finally
     * runs on the way out in code of its own (`FAST_CALL`), whose end PHP takes for one it goes on past.
     */
    private function goesOnPastTry(TryCatch $try): bool
    {
        if ($this->fallsThrough($try->stmts)) {
            return true;
        }

        return array_any($try->catches, fn (Catch_ $catch): bool => $this->fallsThrough($catch->stmts));
    }

    /** Whether one of the branches of an if runs to its end, or no else leaves the if as no branch runs. */
    private function goesOnPastIf(If_ $if): bool
    {
        if (! $if->else instanceof Else_ || $this->fallsThrough($if->stmts) || $this->fallsThrough($if->else->stmts)) {
            return true;
        }

        return array_any($if->elseifs, fn (ElseIf_ $elseif): bool => $this->fallsThrough($elseif->stmts));
    }

    /**
     * The line PHP gives an expression, that of its first operand for an operation, a ternary, a
     * unary operator, a cast, `@`, `print`, `clone`, `include`, `empty()` and `isset()`, and of its
     * subject for a match, which PHP gives the elements of an if (`JMP` over what follows on the line
     * of the subject of `if (!\n match ($n) {...})`). A value the parser folds has the line it gives
     * it (see valueLine): the text of a heredoc, the token after a concatenation of literals (`JMP`
     * on the line of `. 'b' ===` for `if ('a'\n . 'b' === ...)`).
     */
    private function syntaxLine(Expr $expression): int
    {
        return $this->valueLine($this->syntaxOperand($expression));
    }

    /** The operand PHP gives an expression the line of (see syntaxLine), the expression itself where it has none. */
    private function syntaxOperand(Expr $expression): Expr
    {
        return match (true) {
            $this->isLiteralConcatenation($expression) => $expression,
            $expression instanceof Match_, $expression instanceof Ternary => $this->syntaxOperand($expression->cond),
            $expression instanceof BinaryOp => $this->syntaxOperand($expression->left),
            $expression instanceof BooleanNot, $expression instanceof BitwiseNot, $expression instanceof UnaryMinus, $expression instanceof UnaryPlus,
            $expression instanceof Cast, $expression instanceof ErrorSuppress, $expression instanceof Print_, $expression instanceof Clone_,
            $expression instanceof Include_, $expression instanceof Empty_ => $this->syntaxOperand($expression->expr),
            $expression instanceof Isset_ => $this->syntaxOperand($expression->vars[0]),
            default => $expression,
        };
    }

    /** Strict mode: an if without else gets one, holding the probe of the outcome where no body runs. */
    private function syntheticElse(If_ $node): void
    {
        $endif = $this->endifToken($node);

        if ($endif instanceof Token) {
            $this->alternativeSyntheticElse($node, $endif);

            return;
        }

        // The line of the last token, which a closing tag that eats a newline ends past.
        $line = $this->tokens[$node->getEndTokenPos()]->line;
        $id = $this->probe(new Probe(null, true, $this->currentFunction(), $line, $line));
        // Before the closing tag that may end the if, an empty last body, left without braces, still needs its `;`.
        $semicolon = $this->isEmpty($this->lastBody($node)) ? ';' : '';

        $this->closeAfter($node, ' else { ' . $this->probeCode($id) . '; }', $semicolon);
    }

    /**
     * `else: probe;` right before the `endif`. An if without else right before the endif would take
     * the else as its own (dangling else): an empty statement closes it first.
     */
    private function alternativeSyntheticElse(If_ $node, Token $endif): void
    {
        $id = $this->probe(new Probe(null, true, $this->currentFunction(), $endif->line, $endif->line));
        $separator = $this->endsWithIfWithoutElse($node) ? '; ' : '';

        $this->close($endif->pos, $separator . 'else: ' . $this->probeCode($id) . '; ');
    }

    /**
     * A do: PHP evaluates its condition after the body, from its end or a `continue` of the loop. Where
     * neither reaches it, it is code PHP can reach no path to, which PCOV gives no data (see
     * markUnreachable), as for `} while ($items);` after `do { return 1; }`: its probe, and those
     * inside it, have no lines, but those the closures in it end on (see closureEndLines).
     */
    private function enterDo(Do_ $node): void
    {
        $id = $this->expressionProbe($node->cond, false, [...$this->writtenLines($node->cond), ...$this->expressionLinesPastFirst([$node->cond])]);
        $this->wrap($id, $node->cond);
        $this->body($node, $node->stmts);

        if ($this->fallsThrough($node->stmts) || array_any($node->stmts, fn (Node $nested): bool => $this->leavesLoop($nested, 1, Continue_::class))) {
            return;
        }

        $this->probes[$id] = $this->unreachableProbe($this->probes[$id], $node->cond);
        $this->unreachableStatements[$node->cond] = $node->cond;
    }

    /**
     * A for: PHP evaluates its loop after the body, from its end or a `continue` of the loop, only when
     * it gets there. Where it runs on lines past its first (see expressionLinesPastFirst), a probe
     * right before it holds them, which runs with it: the probe of the for runs before the body.
     */
    private function enterFor(For_ $node): void
    {
        $lines = $this->expressionLinesPastFirst($node->loop);

        if ($lines !== []) {
            $line = $node->loop[0]->getStartLine();
            $this->wrap($this->probe(new Probe(null, false, $this->currentFunction(), $line, $line, $lines)), $node->loop[0]);
        }

        $this->body($node, $node->stmts);
    }

    /** @param array<Node> $statements */
    private function enterConditionalBody(Node $owner, Expr $condition, array $statements): void
    {
        $id = $this->expressionProbe($condition, false, [...$this->writtenLines($condition), ...$this->expressionLinesPastFirst([$condition])]);
        $this->wrap($id, $condition);
        $this->body($owner, $statements);

        if ($this->isInUnreachableCode($condition)) {
            $this->probes[$id] = $this->unreachableProbe($this->probes[$id], $condition);
        }
    }

    /**
     * A case line holds only its condition: it has code where PHP compares the case on a line of its
     * own, as ConditionFolding tells, and that is the expression to probe.
     */
    private function enterSwitch(Switch_ $node): void
    {
        $cases = [];
        $conditions = [];

        foreach ($node->cases as $case) {
            if ($case->cond instanceof Expr) {
                $cases[] = $case;
                $conditions[] = $case->cond;
            }
        }

        $comparisons = $this->conditionFolding()->switchComparisons($conditions);
        $lastEvaluated = $this->conditionFolding()->lastEvaluated($conditions, true);
        $this->keepFoldingLine($comparisons, $lastEvaluated, $node->cond);
        $this->foldLeadingIntegerOffsets($conditions, $lastEvaluated);

        foreach ($cases as $index => $case) {
            $this->leaveFoldedAlone($conditions[$index], $comparisons[$index] ?? null);

            if (isset($comparisons[$index])) {
                $this->casesOnTheirLine[$case] = $comparisons[$index];
                $this->markReadAfterSubject($node->cond, $comparisons[$index], [':', ';', T_CLOSE_TAG], null);
            }
        }
    }

    /**
     * PHP reads two variables of the function as it compares them, the subject first, each with its
     * warning where it is undefined: `Undefined variable $value`, then `$other`, for `case $other:` of
     * `switch ($value)`. A probe around the second takes its read, and its warning, before the
     * comparison. The order only shows where neither has a value, and there the comparison always
     * holds (`null == null`): the probe gives a null in place of the variable, which is read as what
     * the comparison leads to begins, right past the token given (see wrapReadAfterSubject). On
     * another line than that of the condition, the warning would tell the wrong one, and past a
     * closing tag there is no code: the read stays in the probe.
     *
     * @param int|string|list<int|string> $follower what ends the condition
     * @param Expr|null                   $body     the body of the arm of a match, none for a case
     */
    private function markReadAfterSubject(Expr $subject, Expr $compared, int|string|array $follower, ?Expr $body): void
    {
        if (! $this->isCompiledVariable($subject) || ! $this->isCompiledVariable($compared)) {
            return;
        }

        $token = $this->tokens[$this->nextTokenOfKind($compared->getEndTokenPos(), $follower)];

        if ($token->id === T_CLOSE_TAG || $token->line !== $compared->getEndLine()) {
            return;
        }

        $this->readAfterSubject[$compared] = [$subject, $token, $body];
    }

    /**
     * PHP evaluates the conditions of a switch or match while compiling, after the subject, up to the
     * one that ends the run of folded ones: when PHP compares that one, the parts of it it folded are
     * values on the line it was at then, where the subject ends.
     *
     * @param array<int, Expr> $comparisons
     */
    private function keepFoldingLine(array $comparisons, int $lastEvaluated, Expr $subject): void
    {
        if (isset($comparisons[$lastEvaluated])) {
            $this->foldingLines[$comparisons[$lastEvaluated]] = $subject->getEndLine();
        }
    }

    /**
     * A condition PHP folds is left alone, its operands included: it runs on the line of the switch
     * or match, which has a probe of its own, but for the literal it may come down to.
     */
    private function leaveFoldedAlone(Expr $condition, ?Expr $compared): void
    {
        if ($compared === $condition) {
            return;
        }

        $this->leaveAlone($condition);
    }

    /**
     * PHP folds the conditions of a switch or a match in a run from the first one on, and the parts
     * it can of the one that ends the run, which a probe around a condition before them ends in the
     * copy: there PHP compiles them as written, and a read of a string by an offset its key only
     * starts with warns, where the folding is silent. The key becomes the integer PHP folds it by,
     * which gives the same value without the warning, left alone.
     *
     * @param list<Expr> $conditions
     */
    private function foldLeadingIntegerOffsets(array $conditions, int $lastEvaluated): void
    {
        foreach (array_slice($conditions, 0, $lastEvaluated + 1) as $condition) {
            $offsets = $this->conditionFolding()->leadingIntegerOffsets($condition);

            foreach ($offsets as $key) {
                $this->leaveAlone($key);
                $this->replace($key, (string) $offsets[$key]);
            }
        }
    }

    /** What PHP folds in the conditions of a switch or a match here, and in the constants a class declares. */
    private function conditionFolding(): ConditionFolding
    {
        return new ConditionFolding($this->isClassKnown() ? $this->classConstants : [], $this->fileClasses, $this->scopeNames());
    }

    /**
     * Whether PHP knows the class `self::` names while compiling the code: in its own methods, not in
     * those of a trait, which PHP compiles for every class that uses it, nor in a closure, whose scope
     * it binds at run time.
     *
     * @phpstan-assert-if-true ClassLike $this->class
     */
    private function isClassKnown(): bool
    {
        return $this->class instanceof ClassLike && ! $this->class instanceof Trait_ && $this->currentFunction() !== '{closure}';
    }

    /**
     * The values PHP gives here while compiling to the magic constants but `__LINE__`, and to
     * `self::class` and `parent::class`. It leaves `__CLASS__` to the run in a trait, which names the
     * class that uses it, and `self::class` and `parent::class` where it does not know the class, or
     * the class has no parent. An anonymous class stands for itself by `class@anonymous`: PHP gives it
     * a name that ends with a number only the run tells.
     *
     * @return array<string, string>
     */
    private function scopeNames(): array
    {
        $function = $this->scope['node'];
        $names = [];
        $names['__FILE__'] = $this->path;
        $names['__DIR__'] = dirname($this->path);
        $names['__NAMESPACE__'] = substr($this->namespace, 0, -1);
        $names['__FUNCTION__'] = $this->scope['function'];
        $names['__METHOD__'] = $this->methodName();
        $names['__PROPERTY__'] = $function instanceof PropertyHook ? $this->hookProperties[$function] : '';
        $names['__TRAIT__'] = $this->class instanceof Trait_ ? $this->className() : '';

        if ($this->class instanceof Trait_) {
            return $names;
        }

        $names['__CLASS__'] = $this->class instanceof ClassLike ? $this->className() : '';

        if (! $this->isClassKnown()) {
            return $names;
        }

        $names['self::class'] = $this->className();

        if ($this->class instanceof Class_ && $this->class->extends instanceof Name) {
            /** @var Name $parent NameResolver resolves every class it extends */
            $parent = $this->class->extends->getAttribute('resolvedName');
            $names['parent::class'] = $parent->toString();
        }

        return $names;
    }

    /**
     * What `__METHOD__` gives: that of the function the code is in, but right in the body of a class,
     * which PHP takes as in no function, even one the class is declared in, if no class has it. At the
     * top of the file it is empty.
     */
    private function methodName(): string
    {
        if ($this->class instanceof ClassLike && $this->scope['node'] instanceof Function_) {
            return '';
        }

        return $this->scope['method'];
    }

    private function enterCase(Case_ $node): void
    {
        if (isset($this->casesOnTheirLine[$node])) {
            /** @var Expr $condition a case PHP compares on a line of its own has a condition */
            $condition = $node->cond;
            $this->wrapExpression($this->casesOnTheirLine[$node], false, $this->expressionLinesPastFirst([$condition]));
        }

        $this->statementList($node->stmts, true);
    }

    /**
     * PHP calls the `finally` of a try from the end of the body before it, on the line of the
     * keyword (`FAST_CALL`), which php-code-coverage shows with the lines of that body ending there,
     * unless a catch starts on it, whose line it shows apart (see codeFollowsOn).
     */
    private function enterTry(TryCatch $node): void
    {
        $this->markFinallyCall($node);
        $this->statementList($node->stmts, false);
        $this->markJumpPastCatches($node);
    }

    private function markFinallyCall(TryCatch $node): void
    {
        if (! $node->finally instanceof Finally_) {
            return;
        }

        $line = $node->finally->getStartLine();

        if (array_any($node->catches, static fn (Catch_ $catch): bool => $catch->getStartLine() === $line)) {
            return;
        }

        $this->finallyCallLines[$line] = $line;
    }

    /**
     * PHP jumps past the catches of a try from the end of its body, and past the next ones from the
     * end of a catch (`JMP`), on the line it is on once it has compiled that body (see pastLine):
     * where the body ends in a statement that can go on without running that line, as an if not taken
     * does past its last branch, a probe at the end of the body stands for the jump.
     */
    private function markJumpPastCatches(TryCatch $node): void
    {
        foreach (array_slice([$node, ...$node->catches], 0, -1) as $body) {
            $last = $this->lastCompiled($body->stmts);

            if (! $last instanceof Node || $this->runsItsLastLine($last) || ! $this->fallsThrough($body->stmts) || $this->isInUnreachableCode($node)) {
                continue;
            }

            $brace = $this->tokens[$this->nextTokenOfKind($last->getEndTokenPos() + 1, '}')];
            $id = $this->probe(new Probe($this->pastLine($last), false, $this->currentFunction(), 0, 0));
            $this->edits[] = Edit::opening($brace->pos, $this->probeCode($id) . ';');
        }
    }

    /**
     * Whether a statement PHP goes on past runs the last line of its code on the way: one that holds
     * no other statement and gives code, or a loop, which leaves from its condition or its subject.
     */
    private function runsItsLastLine(Node $statement): bool
    {
        return match (true) {
            $statement instanceof If_, $statement instanceof Switch_, $statement instanceof TryCatch, $statement instanceof Declare_ => false,
            $statement instanceof For_ => $statement->cond !== [],
            default => ! $this->givesNoCode($statement),
        };
    }

    /**
     * The last statement of a list PHP compiles: no comment and no `;` alone.
     *
     * @param array<Node> $statements
     */
    private function lastCompiled(array $statements): ?Node
    {
        return array_find(array_reverse($statements), static fn (Node $statement): bool => ! $statement instanceof Nop);
    }

    /**
     * The line PHP is on once it has compiled a statement: that of the end of the value it computes,
     * echoes or returns (see compiledEndLine), of the condition of a loop, which it compiles last, of
     * the end of the last body of an if, a switch, a try or a block (see pastBodyLine), the line a
     * function it declares ends, and the line any other starts on, a foreach among them.
     */
    private function pastLine(Node $statement): int
    {
        return match (true) {
            $statement instanceof Expression => $this->compiledEndLine($statement->expr),
            $statement instanceof Return_ && $statement->expr instanceof Expr => $this->compiledEndLine($statement->expr),
            $statement instanceof Echo_ => $this->compiledEndLine($statement->exprs[array_key_last($statement->exprs)]),
            $statement instanceof While_, $statement instanceof Do_ => $this->compiledEndLine($statement->cond),
            $statement instanceof For_ => $this->pastForLine($statement),
            $statement instanceof If_ => $this->pastBodyLine($statement->else ?? ($statement->elseifs === [] ? $statement : $statement->elseifs[array_key_last($statement->elseifs)])),
            $statement instanceof Switch_ && $statement->cases !== [] => $this->pastBodyLine($statement->cases[array_key_last($statement->cases)]),
            $statement instanceof TryCatch => $this->pastBodyLine($statement->finally ?? $statement->catches[array_key_last($statement->catches)]),
            $statement instanceof Block, $statement instanceof Declare_ => $this->pastBodyLine($statement),
            $statement instanceof Function_ => $statement->getEndLine(),
            default => $statement->getStartLine(),
        };
    }

    /** The line PHP is on past a for (see pastLine): it compiles its body, then its loop expressions, then its conditions. */
    private function pastForLine(For_ $for): int
    {
        $last = $for->cond === [] ? $for->loop : $for->cond;

        return $last === [] ? $this->pastBodyLine($for) : $this->compiledEndLine($last[array_key_last($last)]);
    }

    /**
     * The line PHP is on once it has compiled the statements of a body: past the last of them (see
     * pastLine), or on the line the body opens, where it compiles none.
     */
    private function pastBodyLine(If_|ElseIf_|Else_|Case_|Catch_|Finally_|For_|Block|Declare_ $body): int
    {
        $last = $this->lastCompiled($body->stmts ?? []);

        if ($last instanceof Node) {
            return $this->pastLine($last);
        }

        $head = match (true) {
            $body instanceof If_, $body instanceof ElseIf_ => $body->cond->getEndTokenPos(),
            $body instanceof Case_ => $body->cond?->getEndTokenPos() ?? $body->getStartTokenPos(),
            default => $body->getStartTokenPos(),
        };

        return $this->tokens[$this->nextTokenOfKind($head, ['{', ':', ';'])]->line;
    }

    private function enterCatch(Catch_ $node): void
    {
        $this->statementList($node->stmts, true);

        // The catch line itself runs when the exception is caught. Its probe goes right after the
        // `{`, which leaves PHP mode only after it: a first statement may start with `<?=`, in HTML.
        $id = $this->probe(new Probe(
            $node->getStartLine(),
            $this->instrumentable($node->stmts) === [],
            $this->currentFunction(),
            $node->getStartLine(),
            $node->getEndLine(),
            $this->laterStartLines($node->getStartLine(), $node->types[0]),
        ));
        $brace = $this->tokens[$this->nextTokenOfKind($node->getStartTokenPos(), '{')];

        $this->edits[] = Edit::opening($brace->pos + 1, $this->probeCode($id) . ';');
    }

    private function enterCoalesce(Coalesce $node): void
    {
        $this->silence($node->left, true, false);
        $this->valueUseProbe($node, $node->right);
        $this->enterShortCircuit($node);
    }

    /**
     * An `&&`, an `||`, an `and` or an `or` gives its value on the line its right operand ends, as a
     * `??` does, where PHP compiles what uses it (see valueUseProbe).
     */
    private function enterBooleanShortCircuit(BinaryOp $node): void
    {
        $this->valueUseProbe($node, $node->right);
        $this->enterShortCircuit($node);
    }

    /**
     * The right operand runs only when the left one does not decide alone: that is one outcome.
     * In strict mode the other one, the left operand deciding alone (short-circuit), is probed
     * too, through a pass-through call around the left operand; not for `??`, whose left side
     * may be an undefined key that only the operator itself reads silently.
     */
    private function enterShortCircuit(BinaryOp $node): void
    {
        $isCoalesce = $node instanceof Coalesce;
        $leftNeedsLineProbe = ! $this->isFoldedLeftOperand($node) && ! isset($this->probedLines[$this->compiledLine($node->left)]) && ! $this->isShortCircuit($node->left)
            && ! $this->conditionFolding()->foldsInCode($node);
        $probesShortCircuit = $this->strict && ! $isCoalesce;

        $this->wrapConditional($node->right, true);

        if ($probesShortCircuit) {
            $skip = $this->probe(new Probe(null, true, $this->currentFunction(), $node->left->getStartLine(), $node->left->getEndLine()));
            $decidesWhenTruthy = $node instanceof BooleanOr || $node instanceof LogicalOr ? 'true' : 'false';

            $this->edits[] = Edit::opening($node->left->getStartFilePos(), self::HITS . "::shortCircuit('" . $this->fileId . "', {$skip}, {$decidesWhenTruthy}, ");
        }

        if ($leftNeedsLineProbe) {
            // A leftmost operand alone on its line runs code on that line. The left side of `??`
            // must stay a plain variable, or an undefined key would warn: the whole `??` is wrapped.
            $this->wrapExpression($isCoalesce ? $node : $node->left, false);
        }

        if ($probesShortCircuit) {
            $this->close($node->left->getEndFilePos() + 1, ')');
        }
    }

    /**
     * Whether PHP folded the left operand of a short-circuit, in the condition that ends the run of a
     * switch or a match: a value there, which gives no code on its line (see keepFoldingLine).
     */
    private function isFoldedLeftOperand(BinaryOp $node): bool
    {
        return $this->isInFoldingCondition($node) && $this->conditionFolding()->foldsToNewValue($node->left);
    }

    /**
     * Whether a node is a part PHP folds of the condition that ends the run of a switch or a match:
     * the condition itself, or a part of a part, as far as PHP folds through what holds them.
     */
    private function isInFoldingCondition(Expr $expression): bool
    {
        $node = $expression;

        while (! isset($this->foldingLines[$node])) {
            $node = $node->getAttribute('parent');

            if (! $this->isFoldedThrough($node)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a node is one PHP folds the parts of in a condition (see ConditionFolding::FOLDED_THROUGH).
     *
     * @phpstan-assert-if-true Expr $node
     */
    private function isFoldedThrough(mixed $node): bool
    {
        return array_any(ConditionFolding::FOLDED_THROUGH, static fn (string $kind): bool => $node instanceof $kind);
    }

    /**
     * `$value?->member` runs the member access only when the value is not null: that is the
     * outcome to probe (and, in strict mode, the null one too). Wrapping the value right before
     * its `?->` keeps the short-circuit of the rest of the chain. Not at the start of an expression
     * interpolated in a string, where PHP would read the call as text.
     */
    private function enterNullsafe(NullsafeMethodCall|NullsafePropertyFetch $node): void
    {
        if (isset($this->interpolationStarts[$node->var->getStartFilePos()])) {
            return;
        }

        $function = $this->currentFunction();
        $start = $node->getStartLine();
        $end = $node->getEndLine();
        $memberLines = $this->nullsafeMemberLines($node);
        $nonNull = $this->probe(new Probe(null, true, $function, $start, $end, [...$memberLines, ...$this->nonNullLines[$node] ?? []]));
        $null = $this->nullProbe($start, $end, $this->nullsafeValueLines($node, $memberLines));
        $silentValue = isset($this->silentNodes[spl_object_id($node)]) ? ' ?? null' : '';

        $this->edits[] = Edit::opening($node->var->getStartFilePos(), self::HITS . "::nullsafe('" . $this->fileId . "', {$nonNull}, {$null}, ");
        $this->close($node->var->getEndFilePos() + 1, $silentValue . ')');
    }

    /**
     * The line of the member a `?->` reads, when it is past the line its value ends: PHP reads it
     * there (`FETCH_OBJ_R`, `INIT_METHOD_CALL`) only when the value is not null, and php-code-coverage
     * 14.6 counts that line in a branch of its own, by what the driver reports for it. None on the
     * line of the value, which counts with the code before it.
     *
     * @return list<int>
     */
    private function nullsafeMemberLines(NullsafeMethodCall|NullsafePropertyFetch $node): array
    {
        $lines = [];
        $line = $node->name->getStartLine();

        if ($line > $node->var->getEndLine()) {
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * The line a `?->` whose member is on a line of its own ends on, where PHP compiles what uses the
     * value of the chain (a return, an argument, an operator...), when the chain ends with it there:
     * a null value skips the rest of the chain and goes right there (`JMP_NULL`), so the line runs
     * whichever way the value goes. Not where the chain goes on past that line, nor where nothing
     * uses the value there (see isValueUsedOn).
     *
     * @param list<int> $memberLines
     *
     * @return list<int>
     */
    private function nullsafeValueLines(NullsafeMethodCall|NullsafePropertyFetch $node, array $memberLines): array
    {
        $lines = [];
        $line = $node->getEndLine();
        $chain = $this->chainEnd($node);

        if ($memberLines !== [] && $chain->getEndLine() === $line && $this->isValueUsedOn($chain, $line)) {
            $lines[] = $line;
        }

        return $lines;
    }

    /** The end of the chain of reads a node is the object or the array of: the node itself, when nothing reads from it. */
    private function chainEnd(Expr $node): Expr
    {
        $parent = $node->getAttribute('parent');

        if (! $parent instanceof PropertyFetch && ! $parent instanceof NullsafePropertyFetch && ! $parent instanceof MethodCall && ! $parent instanceof NullsafeMethodCall && ! $parent instanceof ArrayDimFetch || $parent->var !== $node) {
            return $node;
        }

        return $this->chainEnd($parent);
    }

    /**
     * The probe of the null value before a `?->`: an outcome in strict mode, and in either mode the
     * lines that run whether the value is null or not. None when it is neither.
     *
     * @param list<int> $valueLines
     */
    private function nullProbe(int $start, int $end, array $valueLines): int|string
    {
        if (! $this->strict && $valueLines === []) {
            return 'null';
        }

        return $this->probe(new Probe(null, $this->strict, $this->currentFunction(), $start, $end, $valueLines));
    }

    /**
     * A call to a function of PHP by its name, with or without the leading backslash. The callable
     * `name(...)` is no call: it runs nothing.
     */
    private function isCallTo(Node $node, string $function): bool
    {
        return $node instanceof FuncCall && ! $node->isFirstClassCallable()
            && $node->name instanceof Name && $node->name->toLowerString() === $function;
    }

    /**
     * The fast mode keeps a reference named `$__sonda` in each function, which the function
     * would see among its own variables: the result goes through a function that takes it out.
     * The call itself stays as written, with the line breaks between its parentheses: its last
     * parenthesis becomes two, which close the call and the function around it.
     */
    private function enterDefinedVariables(Node $node): void
    {
        $this->edits[] = Edit::opening($node->getStartFilePos(), self::HITS . '::definedVariables(');
        $this->edits[] = Edit::opening($node->getEndFilePos(), '))', 1);
    }

    /**
     * Inside a string (a heredoc and a shell command included), PHP takes an expression only when
     * it starts with `$`: `"{$order?->total}"` cannot have a call around `$order`.
     *
     * @param array<Node> $parts
     */
    private function enterInterpolation(array $parts): void
    {
        foreach ($parts as $part) {
            $position = $part->getStartFilePos();

            $this->interpolationStarts[$position] = $position;
        }
    }

    /** @param array<Expr> $variables */
    private function silenceIsset(array $variables): void
    {
        foreach ($variables as $variable) {
            $this->silence($variable, true, true);
        }
    }

    /** empty() of a call takes it as an expression, which PHP evaluates as anywhere else. */
    private function silenceEmpty(Expr $expression): void
    {
        if ($expression instanceof MethodCall || $expression instanceof NullsafeMethodCall) {
            return;
        }

        $this->silence($expression, true, true);
    }

    /**
     * Inside isset(), empty() and the left side of `??`, PHP fetches the chain of keys and properties
     * without warning of an undefined one; not the keys themselves, the arguments of a call, nor the
     * object of a call or the class of a static property, which it fetches as anywhere else (an
     * undefined `$class` in `isset($class::$property)` warns). Before a `?->`, an undefined variable
     * gives no warning either when the access is fetched so, or anywhere in the chain of isset() and
     * empty(), the class of a static property included: `isset($user?->type::$default)` is silent.
     * Passed to a function the value would warn: `?? null` keeps it silent where PHP is.
     *
     * @param bool $isFetchedSilently whether PHP fetches the expression without warning
     * @param bool $isIssetChain      whether the expression is in the chain of an isset() or empty()
     */
    private function silence(Expr $expression, bool $isFetchedSilently, bool $isIssetChain): void
    {
        if ($expression instanceof NullsafePropertyFetch || $expression instanceof NullsafeMethodCall) {
            $this->silenceNullsafe($expression, $isFetchedSilently, $isIssetChain);
        }

        if ($expression instanceof PropertyFetch || $expression instanceof NullsafePropertyFetch || $expression instanceof ArrayDimFetch) {
            $this->silence($expression->var, $isFetchedSilently, $isIssetChain);
        }

        if ($expression instanceof MethodCall || $expression instanceof NullsafeMethodCall) {
            $this->silence($expression->var, false, $isIssetChain);
        }

        if ($expression instanceof StaticPropertyFetch && $expression->class instanceof Expr) {
            $this->silence($expression->class, false, $isIssetChain);
        }
    }

    /**
     * The value before `?->` is silent when PHP fetches it so, as the object of a property, or when
     * it is a variable, which `?->` itself reads without warning in a silent fetch or chain.
     */
    private function silenceNullsafe(NullsafeMethodCall|NullsafePropertyFetch $node, bool $isFetchedSilently, bool $isIssetChain): void
    {
        if (! $this->isReadSilently($node, $isFetchedSilently, $isIssetChain)) {
            return;
        }

        $id = spl_object_id($node);

        $this->silentNodes[$id] = $id;
    }

    private function isReadSilently(NullsafeMethodCall|NullsafePropertyFetch $node, bool $isFetchedSilently, bool $isIssetChain): bool
    {
        if ($isFetchedSilently && $node instanceof NullsafePropertyFetch) {
            return true;
        }

        return $node->var instanceof Variable && is_string($node->var->name) && ($isFetchedSilently || $isIssetChain);
    }

    private function enterTernary(Ternary $node): void
    {
        if ($this->isBladeCondition($node->cond)) {
            $this->bookkeeping[$node->cond] = $node->cond;

            return;
        }

        $this->valueUseProbe($node, $node->else);

        if ($node->if instanceof Expr) {
            $this->wrapConditional($node->if, true);
        }

        $this->wrapConditional($node->else, true);
    }

    /**
     * What uses the value of a ternary or a short-circuit (a return, an argument, an operator, the
     * jump of a condition...) is compiled right after it, on the line its last operand ends, or where
     * it gives the text of a heredoc or a nowdoc, on the line of that text: that line runs whenever
     * the expression gives a value, whichever operand is taken, and a line probe there runs right
     * after it, as the one of a match on its last arm. Not where it is compiled elsewhere (see
     * isValueUsedOn).
     */
    private function valueUseProbe(Ternary|BinaryOp $node, Expr $lastOperand): void
    {
        $line = $this->valueEndLine($lastOperand);

        $this->valueLineProbe($node, $line);
        $this->operandContinuationProbe($node, $lastOperand, $line);
    }

    private function valueLineProbe(Ternary|BinaryOp $node, int $line): void
    {
        if ($line === $node->getStartLine() || ! $this->isValueUsedOn($node, $line)) {
            return;
        }

        $this->wrapAfter($this->probe(new Probe($line, false, $this->currentFunction(), $line, $line)), $node);
    }

    /**
     * Where the last operand ends past the line PHP compiles its end on (a match whose `}` is on a line
     * of its own), the expression around goes on past it as it does past a match: the lines where its
     * later parts start run whenever the short-circuit or the ternary gives a value (see
     * continuationProbe), whichever operand gives it.
     */
    private function operandContinuationProbe(Ternary|BinaryOp $node, Expr $lastOperand, int $line): void
    {
        if ($line === $lastOperand->getEndLine()) {
            return;
        }

        $this->continuationProbe($node);
    }

    /**
     * The line PHP compiles the end of a value on, where it goes on with the code that uses it: that of
     * the end of a match, a ternary or a short-circuit it ends with (see operandEndLine), or of the
     * text of a heredoc or a nowdoc, and for any other value the line it ends.
     */
    private function valueEndLine(Expr $value): int
    {
        return $this->staticFoldedLine($value) ?? $this->operandEndLine($value) ?? $this->docStringValueLine($value) ?? $this->endLine($value);
    }

    /** Whether a node is a concatenation of literals, which the parser folds into a value (see valueLine). */
    private function isLiteralConcatenation(Node $node): bool
    {
        return $node instanceof Concat && $this->conditionFolding()->isLiteral($node);
    }

    /**
     * The line PHP is on once it has compiled an expression that ends with a concatenation of literals:
     * the line of the token after it, where the parser folds it into a value (see valueLine), past the
     * lines of the concatenation, which hold no code of it; with a call whose last argument PHP sends on
     * the line of the list of them, that line (see sentArgumentsLine). The line the expression ends on
     * for one that ends with anything else.
     */
    private function endLine(Node $node): int
    {
        if ($this->isLiteralConcatenation($node)) {
            return $this->valueLine($node);
        }

        $argumentsLine = $this->sentArgumentsLine($node);

        if ($argumentsLine !== null) {
            return $argumentsLine;
        }

        foreach ($node->getSubNodeNames() as $name) {
            $child = $node->{$name};

            foreach (is_array($child) ? $child : [$child] as $item) {
                if ($item instanceof Node && $item->getEndTokenPos() === $node->getEndTokenPos()) {
                    return $this->endLine($item);
                }
            }
        }

        return $node->getEndLine();
    }

    /**
     * The line of the variable a static variable initializer PHP evaluates at run time starts, for a
     * value of it PHP folds (a name it knows, an operation on values, an array of them), but a literal:
     * PHP folds those parts of the initializer before it compiles it, into values it gives that line
     * (`QM_ASSIGN null` there for `static $x = g()\n    ?: null;`). A ternary or a `??` it folds comes
     * down to the operand it picks, which keeps its own line where it is a literal (`QM_ASSIGN
     * string("a")` on the line of `? 'a'` for `g() ?? (true\n ? 'a'\n : 'b')`, see
     * ConditionFolding::foldedLiteral): the code that takes it stays there. None for any other
     * expression.
     */
    private function staticFoldedLine(Expr $expression): ?int
    {
        $variable = $this->staticVariableOf($expression);

        if (! $variable instanceof StaticVar || ! $this->conditionFolding()->foldsToNewValue($expression)) {
            return null;
        }

        $literal = $this->conditionFolding()->foldedLiteral($expression);

        if ($literal instanceof Expr) {
            return $this->valueLine($literal);
        }

        return $variable->getStartLine();
    }

    /**
     * The static variable whose initializer a node is part of, up to the statement or the function it
     * is in, or the arm of a match, which PHP compiles on the line of the arm, folded or not
     * (`QM_ASSIGN int(8)` there for `1 => PHP_INT_SIZE`). A node inside a statement has a parent.
     */
    private function staticVariableOf(Node $node): ?StaticVar
    {
        /** @var Node $parent */
        $parent = $node->getAttribute('parent');

        if ($parent instanceof Stmt || $parent instanceof FunctionLike || $parent instanceof MatchArm) {
            return null;
        }

        if ($parent instanceof StaticVar) {
            return $parent;
        }

        return $this->staticVariableOf($parent);
    }

    /**
     * The line PHP compiles the end of a match, a ternary or a short-circuit on: past the operand it
     * compiles last, the last arm of a match (see lastArmLine), the last operand of the others, on the
     * line where that one ends, through those nested in it (`$a && match ($x) {...}` gives its value
     * on the line of the last arm). None for any other value, nor for a match without arms.
     */
    private function operandEndLine(Expr $value): ?int
    {
        return match (true) {
            $value instanceof Match_ && $value->arms !== [] => $this->lastArmLine($value->arms[array_key_last($value->arms)]),
            $value instanceof Ternary => $this->valueEndLine($value->else),
            $this->isShortCircuit($value) => $this->valueEndLine($value->right),
            default => null,
        };
    }

    /**
     * The line PHP compiles the end of a match on, after its last arm: the line it is on once it has
     * compiled the body of that arm (see compiledEndLine), past the conditions of the arm and its `=>`
     * (`QM_ASSIGN` and `RETURN` on the line of `'b'` in `2,\n3 =>\n'b'`).
     */
    private function lastArmLine(MatchArm $arm): int
    {
        return $this->compiledEndLine($arm->body);
    }

    /**
     * The line PHP is on once it has compiled a value, which the code it compiles right after takes:
     * where a match, a ternary or a short-circuit the value is ends (see operandEndLine), the line of
     * the text of a heredoc or a nowdoc, the line of the token after a concatenation of literals (see
     * valueLine), the line where a closure or an arrow function ends as PHP sees it (see
     * functionEndLine), the line of the list of the arguments of a call after a last one PHP sends there
     * (see sentArgumentsLine), else the line of the last one, which PHP compiles last, of the right
     * operand of an operation, of the operand of a unary operator, folded or not (`MUL` by -1 or
     * `int(-1)` on the line of `1` for `-\n1`), and of the value of a compound assignment but a `??=`
     * (`ASSIGN_OP`), and the line of the `]` of an empty array, which the parser makes there; for any
     * other value the line it starts, an assignment among them (`ASSIGN` on the line of its variable).
     */
    private function compiledEndLine(Expr $value): int
    {
        return $this->operandEndLine($value) ?? $this->docStringValueLine($value) ?? $this->sentArgumentsLine($value) ?? match (true) {
            $this->isLiteralConcatenation($value) => $this->valueLine($value),
            $value instanceof Closure, $value instanceof ArrowFunction => $this->functionEndLine($value),
            $value instanceof CallLike && ! $value->isFirstClassCallable() && $value->getArgs() !== [] => $this->compiledEndLine($value->getArgs()[array_key_last($value->getArgs())]->value),
            $value instanceof BinaryOp => $this->compiledEndLine($value->right),
            $value instanceof UnaryMinus, $value instanceof UnaryPlus, $value instanceof BitwiseNot, $value instanceof BooleanNot => $this->compiledEndLine($value->expr),
            $value instanceof AssignOp && ! $value instanceof CoalesceAssignment => $this->compiledEndLine($value->expr),
            $value instanceof Array_ && $value->items === [] => $value->getEndLine(),
            default => $value->getStartLine(),
        };
    }

    /**
     * The line of the list of the arguments of a call, which PHP stays on once it has sent the last one
     * there (see isSentOnTheLineOfTheArguments). None for a call whose last argument it sends
     * otherwise, nor for one without arguments.
     */
    private function sentArgumentsLine(Node $node): ?int
    {
        if (! $node instanceof CallLike || $node->isFirstClassCallable() || $node->getArgs() === []) {
            return null;
        }

        $arguments = $node->getArgs();

        return $this->isSentOnTheLineOfTheArguments($arguments[array_key_last($arguments)]) ? $arguments[0]->getStartLine() : null;
    }

    /**
     * Whether what uses the value of an expression is compiled on a line where the expression gives
     * it. Not when nothing uses it there (see markUnusedValue), nor when PHP compiles another operand
     * between the value and what uses it, which then takes the line of that operand (see
     * laterOperandLine), if that is another line.
     */
    private function isValueUsedOn(Expr $node, int $line): bool
    {
        if (isset($this->unusedValues[spl_object_id($node)])) {
            return false;
        }

        if ($this->isSentWithoutCode($node)) {
            return $this->isLastArgumentUsedOn($node, $line);
        }

        $operandLine = $this->laterOperandLine($node);

        return $operandLine === null || $operandLine === $line;
    }

    /**
     * Whether PHP sends a value to a call by an opcode PCOV skips: unpacked into the arguments
     * (`SEND_UNPACK`), or a temporary value (a match, a ternary, a short-circuit) PHP passes by value
     * to a function of its own it knows while compiling (`SEND_VAL`, see isSentByValue). Not to a call
     * it resolves only as it runs, a method or a function in a namespace by a name it falls back from
     * (`SEND_VAL_EX`, which counts), nor to one it compiles to code of its own (see COMPILED_FUNCTIONS).
     */
    private function isSentWithoutCode(Expr $value): bool
    {
        $argument = $value->getAttribute('parent');

        if (! $argument instanceof Arg) {
            return false;
        }

        return $argument->unpack || $this->isTemporary($value) && $this->isSentByValue($argument);
    }

    /** Whether PHP gives an expression its value in a temporary of its own: a match, a ternary, a short-circuit. */
    private function isTemporary(Expr $expression): bool
    {
        return $expression instanceof Match_ || $expression instanceof Ternary || $this->isShortCircuit($expression);
    }

    /**
     * Whether a temporary passed in a position goes by `SEND_VAL`: to a function of PHP, which it knows
     * while compiling, by a name it resolves then (`\f()`, `f()` out of a namespace or imported), but
     * one it compiles to code of its own; and to a parameter that takes a value (`SEND_VAL_EX` for one
     * by reference). Not to a function of the user, which PHP knows while compiling only where a file
     * it compiled before declared it, without opcache (which ignores the other files), as the run loads
     * them: the copy, kept for the runs after, cannot hang on that order.
     */
    private function isSentByValue(Arg $argument): bool
    {
        /** @var CallLike $call an argument is one of a call */
        $call = $argument->getAttribute('parent');
        $name = $this->resolvedFunctionName($call);

        if (! $name instanceof Name || $argument->name instanceof Identifier || ! $this->isFunctionOfPhp($name) || in_array($name->toLowerString(), self::COMPILED_FUNCTIONS, true)) {
            return false;
        }

        /** @var int $position the argument is one of its call */
        $position = array_search($argument, $call->getRawArgs(), true);
        $parameter = new ReflectionFunction($name->toString())->getParameters()[$position] ?? null;

        return $parameter?->canBePassedByValue() !== false;
    }

    /**
     * Whether PHP compiles code PCOV counts on the line of an argument whose value gives none of its
     * own, a plain variable or a value it folds (see compilesToCode): the send of it. To a function it
     * knows while compiling (see passesByReference), it sends a variable by value by `SEND_VAR`, which
     * PCOV counts, but a variable by reference by `SEND_REF` and a value by `SEND_VAL`, which it
     * skips; to a call it resolves only as it runs, a variable by `SEND_VAR_EX`, which PCOV skips too,
     * and a value by `SEND_VAL_EX`. A function of PHP it compiles to code of its own takes the
     * argument there (`SEND_USER`, `COUNT`), but one it calls without a frame takes it as an operand
     * of the call (see isFrameless), with no send, and a value unpacked goes by `SEND_UNPACK`, which
     * PCOV skips.
     */
    private function sendsCountedCode(Arg $argument): bool
    {
        /** @var CallLike $call an argument is one of a call */
        $call = $argument->getAttribute('parent');

        if ($argument->unpack || $this->isFrameless($call)) {
            return false;
        }

        if ($this->isCompiledCall($call)) {
            return true;
        }

        $byReference = $this->passesByReference($argument);

        if (! $this->isCompiledVariable($argument->value)) {
            return $byReference === null;
        }

        return $byReference === false;
    }

    /**
     * Whether PHP compiles a call to a function of its own to code of its own (see COMPILED_FUNCTIONS):
     * not one it calls without a frame for some counts of arguments (see FRAMELESS_FUNCTIONS), which
     * it calls as any other for the other counts, nor one with an argument unpacked or named (see
     * hasUnpackedOrNamed).
     */
    private function isCompiledCall(CallLike $call): bool
    {
        $name = $this->phpFunctionCalled($call)?->toLowerString();

        return ! $this->hasUnpackedOrNamed($call) && in_array($name, self::COMPILED_FUNCTIONS, true) && ! array_key_exists($name, self::FRAMELESS_FUNCTIONS);
    }

    /**
     * Whether PHP passes an argument by reference, to a function it knows while compiling the call (see
     * knownParameters): as its parameter takes it, by its name for a named argument, else by its
     * position, a position past the parameters as the variadic one takes it, by value where there is
     * none. Null where PHP
     * knows neither the function nor the parameter, a name none has but the variadic one, which
     * collects the arguments of the names it does not know, and past an argument unpacked, after
     * which PHP forgets the function (see followsUnpacking): it leaves those to the run.
     */
    private function passesByReference(Arg $argument): ?bool
    {
        /** @var CallLike $call an argument is one of a call */
        $call = $argument->getAttribute('parent');

        if ($this->followsUnpacking($argument)) {
            return null;
        }

        $parameters = $this->knownParameters($call);

        if ($parameters === null) {
            return null;
        }

        if ($argument->name instanceof Identifier) {
            return $parameters[$argument->name->toString()] ?? null;
        }

        /** @var int $position the argument is one of its call */
        $position = array_search($argument, $call->getRawArgs(), true);

        return array_values($parameters)[$position] ?? $parameters[self::VARIADIC] ?? false;
    }

    /**
     * Whether an argument comes after one unpacked: PHP sends those as to a call it does not know,
     * whose count of arguments only the run tells (zend_compile_args drops the function there).
     */
    private function followsUnpacking(Arg $argument): bool
    {
        /** @var CallLike $call an argument is one of a call */
        $call = $argument->getAttribute('parent');

        foreach ($call->getArgs() as $earlier) {
            if ($earlier === $argument) {
                break;
            }

            if ($earlier->unpack) {
                return true;
            }
        }

        return false;
    }

    /**
     * The name of the function a call calls, where PHP resolves it while compiling: the one of
     * `\f()`, of `f()` out of a namespace or imported, and that of a call of a literal, in parentheses
     * too, which PHP takes for the full name of a function (`'strrev'($x)`, `INIT_FCALL`).
     */
    private function resolvedFunctionName(CallLike $call): ?Name
    {
        if (! $call instanceof FuncCall) {
            return null;
        }

        if (! $call->name instanceof String_) {
            /** @var ?Name the resolver of names gives it to a name alone */
            return $call->name->getAttribute('resolvedName');
        }

        $literal = ltrim($call->name->value, '\\');

        return $literal === '' ? null : new FullyQualified($literal);
    }

    /**
     * The parameters of the function a call calls, where PHP knows it while compiling the call, by a
     * name it resolves then: one of PHP (see isFunctionOfPhp), or one the file declares at its top
     * before the call, which PHP has bound by then (see registerTopLevelDeclarations), and a method it
     * knows then (see resolvedStaticMethod and resolvedMethodOfThis). Not from inside that function, a
     * closure in it included: PHP binds it before it compiles its body, but knows it only once it has
     * compiled it all, and leaves a call made in it to the run (`SEND_VAR_EX`). Null for any other
     * call.
     *
     * @return ?array<string, bool> whether each takes a reference, by name, in order, the variadic one by VARIADIC
     */
    private function knownParameters(CallLike $call): ?array
    {
        if ($call instanceof StaticCall) {
            return $this->resolvedStaticMethod($call);
        }

        if ($call instanceof MethodCall || $call instanceof NullsafeMethodCall) {
            return $this->resolvedMethodOfThis($call);
        }

        $name = $this->resolvedFunctionName($call);

        if (! $name instanceof Name) {
            return null;
        }

        $function = $this->topLevelFunctions[$name->toLowerString()] ?? null;

        // The call comes after the end of the function: it never starts where the function ends, on its closing brace.
        if ($function instanceof Function_ && ($call->getStartFilePos() <=> $function->getEndFilePos()) === 1) {
            return $this->declaredParameters($function->params);
        }

        if (! $this->isFunctionOfPhp($name)) {
            return null;
        }

        return $this->reflectedParameters(new ReflectionFunction($name->toString()));
    }

    /**
     * Whether each parameter a function or method of the file declares takes a reference.
     *
     * @param  array<Param>  $declared
     * @return array<string, bool> by name, in order, the variadic one by VARIADIC
     */
    private function declaredParameters(array $declared): array
    {
        $parameters = [];

        foreach ($declared as $parameter) {
            /** @var Variable $variable a parameter names its variable */
            $variable = $parameter->var;
            /** @var string $parameterName by a name PHP knows while compiling */
            $parameterName = $variable->name;
            $parameters[$parameter->variadic ? self::VARIADIC : $parameterName] = $parameter->byRef;
        }

        return $parameters;
    }

    /**
     * Whether each parameter of a function or method of PHP takes a reference.
     *
     * @return array<string, bool> by name, in order, the variadic one by VARIADIC
     */
    private function reflectedParameters(ReflectionFunctionAbstract $function): array
    {
        $parameters = [];

        foreach ($function->getParameters() as $parameter) {
            $parameters[$parameter->isVariadic() ? self::VARIADIC : $parameter->name] = $parameter->isPassedByReference();
        }

        return $parameters;
    }

    /** Whether a function is one of PHP, which every run of it has, whatever the files it loads. */
    private function isFunctionOfPhp(Name $name): bool
    {
        return function_exists($name->toString()) && new ReflectionFunction($name->toString())->isInternal();
    }

    /**
     * Where PHP sends a value by an opcode PCOV skips, the line runs with it only if the value is the
     * last argument, and the code that uses the value of the call is compiled on that line: PHP
     * compiles the call itself on the line it starts, and stays on the line of the last argument.
     */
    private function isLastArgumentUsedOn(Expr $value, int $line): bool
    {
        /** @var Arg $argument */
        $argument = $value->getAttribute('parent');
        /** @var CallLike $call */
        $call = $argument->getAttribute('parent');
        $arguments = $call->getRawArgs();

        return $arguments[array_key_last($arguments)] === $argument && $this->isValueUsedOn($call, $line);
    }

    /**
     * The line of the operand PHP compiles after a value and before the code that uses it, which it
     * compiles on that line: the right operand of an operation that takes the value as its left one
     * (`ADD` on the line of the right operand), the key an element of the value is read by and the
     * name of a property or method of it (`FETCH_DIM_R`, `FETCH_OBJ_R`, `INIT_METHOD_CALL` there), and
     * the value of an array item or a yield the value is the key of (`INIT_ARRAY`, `YIELD`), but not of
     * a destructuring, which reads the item by its key as soon as it has it (`FETCH_LIST_R`), the class
     * an instanceof reads from a value (`FETCH_CLASS` and `INSTANCEOF` there), and the first case a
     * switch compares its subject with (see firstComparisonLine). Not a short-circuit, which decides
     * on the left operand first, nor a pipe, which sends its left operand to the call on its right as
     * soon as it has it, on the line it gives it (`SEND_VAL` there). Null where PHP uses the value
     * right after it.
     */
    private function laterOperandLine(Expr $node): ?int
    {
        $parent = $node->getAttribute('parent');

        return match (true) {
            $parent instanceof BinaryOp && $node === $parent->left && ! $this->isShortCircuit($parent) && ! $parent instanceof Pipe => $parent->right->getStartLine(),
            $parent instanceof ArrayDimFetch && $node === $parent->var => $this->keyLine($parent),
            ($parent instanceof PropertyFetch || $parent instanceof MethodCall) && $node === $parent->var => $parent->name->getStartLine(),
            $parent instanceof ArrayItem && $node === $parent->key && ! $parent->getAttribute('parent') instanceof List_ => $parent->value->getStartLine(),
            $parent instanceof Yield_ && $node === $parent->key => $this->yieldedLine($parent),
            $parent instanceof Instanceof_ && $node === $parent->expr && $parent->class instanceof Expr => $parent->class->getStartLine(),
            $parent instanceof Switch_ && $node === $parent->cond => $this->firstComparisonLine($parent),
            default => null,
        };
    }

    /**
     * The line where a switch compares its subject first, with its first case that has a condition
     * (`CASE` there): that of the condition, but the line where the subject ends for one PHP folds to
     * a value of its own (see ConditionFolding). Null where no case has a condition: PHP jumps right
     * after the subject.
     */
    private function firstComparisonLine(Switch_ $switch): ?int
    {
        foreach ($switch->cases as $case) {
            if ($case->cond instanceof Expr) {
                return $this->conditionFolding()->foldsToNewValue($case->cond) ? $switch->cond->getEndLine() : $case->cond->getStartLine();
            }
        }

        return null;
    }

    /** The line of the key an element is read by: a value is never appended to, which only a variable can be. */
    private function keyLine(ArrayDimFetch $element): int
    {
        /** @var Expr $key */
        $key = $element->dim;

        return $key->getStartLine();
    }

    /** The line of what a yield with a key yields, which it always has. */
    private function yieldedLine(Yield_ $yield): int
    {
        /** @var Expr $value */
        $value = $yield->value;

        return $value->getStartLine();
    }

    /** A value a statement only computes, or `(void)` throws away, is used by nothing (`FREE`, which PCOV skips). */
    private function markUnusedValue(Expr $expression): void
    {
        $id = spl_object_id($expression);

        $this->unusedValues[$id] = $id;
    }

    /**
     * PHP writes an assigned value on the line of what it assigns to, wherever the assignment is:
     * nothing uses the value on the line it ends (`ASSIGN` on the line of the variable, `ASSIGN_DIM`
     * and the compound `ASSIGN_DIM_OP` and `ASSIGN_OBJ_OP` on that of the element or property). Not a
     * destructuring, which takes the value apart where it ends, nor a compound assignment to a
     * variable, compiled right after its value (`ASSIGN_OP` there).
     */
    private function markAssignedValue(Assign|AssignOp $node): void
    {
        if ($node->var instanceof List_ || ($node instanceof AssignOp && $node->var instanceof Variable)) {
            return;
        }

        $this->markUnusedValue($node->expr);
    }

    /**
     * `??=` reads what it assigns to first: its value is an operand PHP evaluates only on some paths,
     * and written on the line of what it assigns to (`ASSIGN` there), as any other assigned value.
     */
    private function enterCoalesceAssignment(CoalesceAssignment $node): void
    {
        $this->markUnusedValue($node->expr);
        $this->wrapConditional($node->expr, true);
    }

    private function enterMatch(Match_ $node): void
    {
        // The subject is compared on the lines of the arms.
        $this->markUnusedValue($node->cond);

        $lastArmProbe = $this->lastArmProbe($node);

        // The line of an arm holds its body, already probed: a probe on a condition only makes the line
        // count as run also when the arm is reached but not taken, as a comparison of PHP's own on that
        // line would, where PHP compares the condition on a line of its own (ConditionFolding tells).
        $conditions = [];

        foreach ($node->arms as $arm) {
            $conditions = [...$conditions, ...$arm->conds ?? []];
        }

        $this->continuationProbe($node);
        $this->probeBeforeMatch($lastArmProbe, $node);

        $comparisons = $this->conditionFolding()->matchComparisons($conditions);
        $lastEvaluated = $this->conditionFolding()->lastEvaluated($conditions, false);
        $this->keepFoldingLine($comparisons, $lastEvaluated, $node->cond);
        $this->foldLeadingIntegerOffsets($conditions, $lastEvaluated);
        $index = 0;

        foreach ($node->arms as $arm) {
            foreach ($arm->conds ?? [] as $condition) {
                $this->markReadAfterSubject($node->cond, $condition, T_DOUBLE_ARROW, $arm->body);
                $this->matchCondition($condition, $comparisons[$index] ?? null);
                $index++;
            }

            $this->wrapConditional($arm->body, true);
        }
    }

    /**
     * The end of a match is compiled on the line of its last arm, and what uses its value right after
     * it: that line runs whenever the match compares its subject, whichever arm is taken. Its probe
     * goes right after the subject, which a temporary then holds: not a variable of the function,
     * which PHP compares as it stands at each arm, after an arm before it may have changed it. That
     * one gives its value without code: the probe goes before the match (see probeBeforeMatch), and
     * its id comes back. A match without a default arm throws when no arm takes the subject, and runs
     * no code on that line then (`MATCH_ERROR` on another): its probe goes right after the match,
     * which runs when the match gives a value.
     */
    private function lastArmProbe(Match_ $node): ?int
    {
        if ($node->arms === []) {
            return null;
        }

        $line = $this->lastArmLine($node->arms[array_key_last($node->arms)]);

        if (! $this->isValueUsedOn($node, $line)) {
            return null;
        }

        $id = $this->probe(new Probe($line, false, $this->currentFunction(), $line, $line));

        if (! array_any($node->arms, static fn (MatchArm $arm): bool => $arm->conds === null)) {
            $this->wrapAfter($id, $node);

            return null;
        }

        if ($this->isCompiledVariable($node->cond)) {
            return $id;
        }

        $this->wrapAfter($id, $node->cond);

        return null;
    }

    /**
     * The probe of the last arm before a match on a variable of the function, inside the probe after
     * the code around the match, made before it: the later edit at the same place is the inner one.
     */
    private function probeBeforeMatch(?int $id, Match_ $node): void
    {
        if ($id === null) {
            return;
        }

        $this->wrap($id, $node);
    }

    /**
     * The expression around a match goes on past it, whenever the match gives a value. A line where a
     * part of that expression starts runs as the evaluation gets to that part: a probe right after the
     * match, the closest point before it that leaves the part alone, runs with it. A line where no part
     * starts, a line of closing parentheses or brackets, holds no code: PHP compiles nothing there.
     * Only the line where a nested function ends does, where PHP goes on with the code after the
     * function, which runs once the parts before it gave their values: a probe after the expression
     * runs with it, and not when one of those parts throws. php-code-coverage counts those lines with
     * the first line of the statement, which an arm on that line takes into its own branch.
     */
    private function continuationProbe(Match_|Ternary|BinaryOp $node): void
    {
        $root = $this->continuationRoot($node);
        $parts = $this->evaluatedParts($root);
        $partLines = $this->laterPartLines($parts, $node);

        $this->lineProbeAfter($partLines, $node);
        $this->lineProbeAfter($this->laterFunctionEnds($parts, $node, $partLines), $this->continuationTarget($root, $node));
    }

    /**
     * The parts of a node evaluated whenever it is: not those of an operand evaluated on some paths,
     * nor those inside a nested function or class.
     *
     * @return list<Node>
     */
    private function evaluatedParts(Node $node): array
    {
        $conditionalLines = [];
        $parts = [];
        $this->collectEvaluationLines($node, false, $conditionalLines, $parts);

        return $parts;
    }

    /**
     * The lines where a part of the expression around a match, evaluated whenever it is, starts after
     * the match, from the line the match ends on, where the expression goes on after it. On the line a
     * match on a single line ends, which runs with the match, a part may come before it. The parts
     * come in the order of the code, the lines with them.
     *
     * @param list<Node> $parts
     *
     * @return list<int>
     */
    private function laterPartLines(array $parts, Match_|Ternary|BinaryOp $node): array
    {
        $lines = [];

        foreach ($parts as $part) {
            if ($this->givesCodeOnItsLine($part)) {
                $line = $this->valueLine($part);
                $lines[$line] = $line;
            }
        }

        return array_values(array_filter($lines, static fn (int $line): bool => $line >= $node->getEndLine() && $line > $node->getStartLine()));
    }

    /**
     * Whether PHP compiles code of a part on the line it starts. Not for one that starts with a match
     * PHP compares on the lines of its arms (see givesCodeOnCompiledLine), nor for the subject of that
     * match, nor for the literal key of an item whose value is such a part, nor for a left operand that
     * gives no code, which the operation takes past its right one. Not for the class an instanceof
     * names, which it takes as a constant (`INSTANCEOF` on the line of what it checks), nor for a
     * literal an assignment writes, an operand of a write PHP compiles on the line of what it assigns
     * to (in its `OP_DATA`, for an element or a property): but for a compound assignment to a
     * variable, which PHP computes after its value, on the line of it (`ASSIGN_OP`). What is in a value
     * PHP folds goes with that value.
     */
    private function givesCodeOnItsLine(Node $part): bool
    {
        $parent = $part->getAttribute('parent');

        return match (true) {
            $part instanceof ArrayItem => $this->givesCodeOnCompiledLine($part->value),
            $parent instanceof ArrayItem && $part === $parent->key && ! $this->compilesToCode($part) => $this->givesCodeOnCompiledLine($parent->value),
            $parent instanceof Expr && ! $this->compilesToCode($parent) => $this->givesCodeOnItsLine($parent),
            $part instanceof Expr && ! $this->givesCodeOnCompiledLine($part) => false,
            $parent instanceof Match_ && $part === $parent->cond => $this->givesCodeOnCompiledLine($parent),
            $parent instanceof BinaryOp && $part === $parent->left => $this->compilesToCode($part),
            $parent instanceof Instanceof_ => ! $part instanceof Name,
            ($parent instanceof Assign || $parent instanceof AssignOp) && $part === $parent->expr => ! $this->isLiteral($part) || $this->isComputedAfterValue($parent),
            default => true,
        };
    }

    /**
     * Whether PHP compiles code PCOV counts of a part on the line it starts (see givesCodeOnItsLine).
     * An argument whose value gives no code of its own (see compilesToCode), and what is in that
     * value, give none there but the send of the value, where PCOV counts it (see sendsCountedCode);
     * one PHP sends on the line of the list of the arguments gives none at all there (see
     * isSentOnTheLineOfTheArguments), `$this` included, which it fetches on that line too. Nor does
     * the `...` of a callable made of the value of an expression (see callLines).
     */
    private function givesCountedCodeOnItsLine(Node $part): bool
    {
        if ($part instanceof VariadicPlaceholder && $this->isDynamicCall($part->getAttribute('parent'))) {
            return false;
        }

        $argument = $this->argumentAround($part);

        if ($argument instanceof Arg && $this->isSentOnTheLineOfTheArguments($argument)) {
            return false;
        }

        if ($argument instanceof Arg && ! $this->compilesToCode($argument->value)) {
            return $part === $argument->value && $this->sendsCountedCode($argument);
        }

        return $this->givesCodeOnItsLine($part);
    }

    /**
     * The line where PHP takes the value of a call, where it compiles the code that takes it (see
     * takesValueOn), or checks the arguments it left out (see checksUndefinedArguments): the line it
     * is on after the arguments (see compiledEndLine). Null where it does neither there, and for a
     * callable made of a function, which PHP does not call.
     */
    private function valueTakenLine(CallLike $call): ?int
    {
        if ($call->isFirstClassCallable()) {
            return null;
        }

        $line = $this->compiledEndLine($call);

        return ($this->checksUndefinedArguments($call) || $this->takesValueOn($call, $line)) ? $line : null;
    }

    /**
     * Whether PHP sends a plain variable or `$this` to a call it resolves only as it runs: on the line
     * of the list of the arguments, where it fetches `$this` too (`FETCH_THIS`, `SEND_VAR_EX`, see
     * zend_compile_args), and stays then.
     */
    private function isSentOnTheLineOfTheArguments(Arg $argument): bool
    {
        /** @var CallLike $call an argument is one of a call */
        $call = $argument->getAttribute('parent');
        $value = $argument->value;

        return ($this->isCompiledVariable($value) || $this->isVariableNamed($value, 'this')) && ! $argument->unpack && ! $this->isFrameless($call) && $this->passesByReference($argument) === null;
    }

    /** The argument a part is, or is in, the nearest one, if any. */
    private function argumentAround(Node $part): ?Arg
    {
        $node = $part;

        while ($node instanceof Node && ! $node instanceof Arg) {
            /** @var ?Node $node the parent of a node is one too, none for a statement of the file */
            $node = $node->getAttribute('parent');
        }

        return $node;
    }

    /** A compound assignment to a variable, but `??=`, which reads the variable first: PHP computes it after its value. */
    private function isComputedAfterValue(Assign|AssignOp $assignment): bool
    {
        return $assignment instanceof AssignOp && ! $assignment instanceof CoalesceAssignment && $assignment->var instanceof Variable;
    }

    /**
     * The lines past a match where a function nested in the expression around it ends, as PHP sees
     * it, and no part starts: the code PHP compiles after the function, the rest of the expression,
     * takes its line. Two of those functions never end on the same line: the one after the other
     * would start on it, and a part with it.
     *
     * @param list<Node> $parts
     * @param list<int>  $partLines
     *
     * @return list<int>
     */
    private function laterFunctionEnds(array $parts, Match_|Ternary|BinaryOp $node, array $partLines): array
    {
        $lines = [];

        foreach ($parts as $part) {
            if (! $part instanceof Closure && ! $part instanceof ArrowFunction) {
                continue;
            }

            $line = $this->functionEndLine($part);

            if ($line > $node->getEndLine() && ! in_array($line, $partLines, true)) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * The line PHP ends a nested function on: that of the `}` of a closure, and for an arrow function,
     * which the parser ends only when it reads the token after its expression, the line of that token.
     */
    private function functionEndLine(Closure|ArrowFunction $function): int
    {
        if ($function instanceof Closure) {
            return $function->getEndLine();
        }

        return $this->tokens[$this->nextSignificantToken($function->getEndTokenPos())]->line;
    }

    /**
     * A line probe after an expression, for the lines given, if any.
     *
     * @param list<int> $lines
     */
    private function lineProbeAfter(array $lines, Expr $target): void
    {
        if ($lines === []) {
            return;
        }

        $this->wrapContinuation($this->probe(new Probe($lines[0], false, $this->currentFunction(), $lines[0], $lines[0], array_slice($lines, 1))), $target);
    }

    /**
     * What the probe of the lines past a match where no part starts runs after: the code around the
     * match, the last expression of an echo, which prints them one by one. The match itself where that code must stay
     * a variable or a reference (the array of a foreach by reference, an unset, what a function
     * returns by reference), or gives no value back to the code after it (a throw, an exit, a yield,
     * which gives one only once its generator goes on).
     */
    private function continuationTarget(Node $root, Match_|Ternary|BinaryOp $node): Expr
    {
        if ($root instanceof Echo_) {
            return $root->exprs[array_key_last($root->exprs)];
        }

        if (! $root instanceof Expr || $this->isWriteContext($root) || $root instanceof Throw_ || $root instanceof Exit_ || $root instanceof Yield_ || $root instanceof YieldFrom) {
            return $node;
        }

        return $root;
    }

    /** Whether the code around a match must stay a variable or a reference, as it is in its statement. */
    private function isWriteContext(Expr $root): bool
    {
        $parent = $root->getAttribute('parent');

        return match (true) {
            $parent instanceof Foreach_ => $root !== $parent->expr || $parent->byRef,
            $parent instanceof Return_ => $this->scope['node'] instanceof FunctionLike && $this->scope['node']->returnsByRef(),
            $parent instanceof FunctionLike => $parent->returnsByRef(),
            default => $parent instanceof Unset_,
        };
    }

    /**
     * A probe right after the code a match is in, the outermost edit of that code as if the traversal
     * made it entering the code: around the edits the code and what it holds made before the match
     * (see wrapAfterAt). Code the traversal has yet to enter, the last expression of an echo, has
     * none of its own yet.
     */
    private function wrapContinuation(int $id, Expr $target): void
    {
        [$index, $visitIndex] = $this->rootEntries[$target] ?? [count($this->edits), $this->visitIndex];

        $this->wrapAfterAt($id, $target, $index, $visitIndex);
    }

    /** The part of the code evaluated whenever a match is: an echo goes on into the expressions after it. */
    private function continuationRoot(Match_|Ternary|BinaryOp $node): Node
    {
        $root = $this->evaluationRoot($node);
        $parent = $root->getAttribute('parent');

        return $parent instanceof Echo_ ? $parent : $root;
    }

    /**
     * The part of an expression evaluated whenever a node of it is: up to the statement, the function,
     * or the operand evaluated only on some paths it is in. Every node but those at the top of the
     * file, which are statements, has a parent.
     */
    private function evaluationRoot(Node $node): Node
    {
        if ($this->isEvaluationRoot($node)) {
            return $node;
        }

        /** @var Node $parent */
        $parent = $node->getAttribute('parent');

        return $this->evaluationRoot($parent);
    }

    private function isEvaluationRoot(Node $node): bool
    {
        $parent = $node->getAttribute('parent');

        return isset($this->conditionalOperands[$node]) || $parent instanceof Stmt || $parent instanceof FunctionLike;
    }

    /** Where the edits stand as the traversal enters an evaluation root, for the probe after it (see wrapContinuation). */
    private function enterEvaluationRoot(Node $node): void
    {
        if (! $this->isEvaluationRoot($node)) {
            return;
        }

        $this->rootEntries[$node] = [count($this->edits), $this->visitIndex];
    }

    private function matchCondition(Expr $condition, ?Expr $compared): void
    {
        $this->leaveFoldedAlone($condition, $compared);

        if ($compared instanceof Expr) {
            $this->wrapConditional($compared, false, $this->foldedComparisonLines($compared));
        }
    }

    /**
     * The line PHP compares the condition that ends the folding of a match on, where the last part it
     * compiles of it is one it folded there, on the line of the subject (see keepFoldingLine and
     * ConditionFolding::endsWithFoldedPart): the comparison (`IS_IDENTICAL`, `JMPNZ`) and the jump to
     * the default arm run there only when the match evaluates that condition, after an arm before it
     * did not take the subject. None for another condition.
     *
     * @return list<int>
     */
    private function foldedComparisonLines(Expr $compared): array
    {
        $lines = [];

        if (isset($this->foldingLines[$compared]) && $this->conditionFolding()->endsWithFoldedPart($compared)) {
            $lines[] = $this->foldingLines[$compared];
        }

        return $lines;
    }

    /**
     * Body of if/elseif/else/loops. An unbraced body (always a single statement) gets
     * braces, so its probe can go before it. An empty body, or one holding only comments, gets a
     * probe of its own, with no line: running it is an outcome, even though no line runs. A body
     * Blade wrote around the template is not an outcome: its lines are probed, the decision is not.
     *
     * @param array<Node> $statements
     */
    private function body(Node $owner, array $statements, bool $isOutcome = true): void
    {
        $isEmpty = $this->isEmpty($statements);

        if ($isEmpty && $isOutcome) {
            $this->emptyBody($owner);
        }

        if ($isEmpty) {
            return;
        }

        $first = $statements[0];
        $opening = $this->previousSignificantToken($first->getStartTokenPos());
        $prefix = $opening->text === '{' || $opening->text === ':' ? '' : '{ ';

        if ($this->instrumentable($statements) === []) {
            $this->declarationsBody($statements, $opening, $prefix, $isOutcome);

            return;
        }

        $this->statementList($statements, $isOutcome, $prefix);

        if ($prefix !== '') {
            $this->closeAfter($first, ' }', ';');
        }
    }

    /**
     * A body of declarations alone (a conditional function or class, a `declare`) has no line, but
     * running it is an outcome: its probe has no line, as that of an empty body. It goes right after
     * the `{` or `:` that opens the body; an unbraced body, a `declare`, gets braces around it.
     *
     * @param array<Node> $statements
     */
    private function declarationsBody(array $statements, Token $opening, string $prefix, bool $isOutcome): void
    {
        if (! $isOutcome) {
            return;
        }

        $first = $statements[0];
        $last = $statements[count($statements) - 1];
        $id = $this->probe(new Probe(null, true, $this->currentFunction(), $first->getStartLine(), $last->getEndLine()));

        if ($prefix === '') {
            $this->edits[] = Edit::opening($opening->pos + 1, $this->probeCode($id) . ';');

            return;
        }

        $this->edits[] = Edit::opening($first->getStartFilePos(), $prefix . $this->probeCode($id) . ';');
        $this->closeAfter($first, ' }', ';');
    }

    /**
     * Whether a body holds no statement, only comments at most.
     *
     * @param array<Node> $statements
     */
    private function isEmpty(array $statements): bool
    {
        return array_all($statements, static fn (Node $statement): bool => $statement instanceof Nop);
    }

    /**
     * Code that goes right after a statement. A `?>` that ends the statement in place of a `;` leaves
     * PHP mode: the code goes before it, after the `;` the statement then needs, if it needs one. But
     * where a `<?php` follows right away, the code goes after it, the `?>` still ending the statement:
     * the `?>` would otherwise end one more, empty, before an `else`, an `elseif` or the `while` of a
     * `do` the code closes the body for (`if ($a) echo 1 ?><?php else`), which PHP then refuses.
     */
    private function closeAfter(Node $statement, string $text, string $semicolon): void
    {
        $end = $statement->getEndTokenPos();
        $last = $this->tokens[$end];

        if ($last->id !== T_CLOSE_TAG) {
            $this->close($statement->getEndFilePos() + 1, $text);

            return;
        }

        $next = $this->tokens[$end + 1];

        if ($next->id === T_OPEN_TAG) {
            $this->close($next->pos + strlen($next->text), $text);

            return;
        }

        $this->close($last->pos, $semicolon . $text);
    }

    /**
     * @param array<Node> $statements
     * @param string      $prefix     code placed before the probe of the first statement
     */
    private function statementList(array $statements, bool $isOutcome, string $prefix = ''): void
    {
        $lastKey = array_key_last($statements);

        if ($lastKey === null) {
            return;
        }

        $last = $statements[$lastKey];
        // The newline that ends inline HTML belongs to its line, not to the next one php-parser points at.
        $lastLine = $last->getEndLine() - ($last instanceof InlineHTML && str_ends_with($last->value, "\n") ? 1 : 0);
        $instrumentable = $this->instrumentable($statements);
        $this->markUnreachable($statements);

        if ($instrumentable === []) {
            return;
        }

        foreach ($instrumentable as $index => $statement) {
            $isFirst = $index === 0;
            $probe = new Probe(
                $this->lineOf($statement, $instrumentable[$index + 1] ?? null),
                $isOutcome && $isFirst,
                $this->currentFunction(),
                $isOutcome && $isFirst ? $statement->getStartLine() : 0,
                $isOutcome && $isFirst ? $lastLine : 0,
                [
                    ...$this->laterStartLines($statement->getStartLine(), $this->firstEvaluated($statement)),
                    ...$this->writtenLines($statement instanceof If_ ? $statement->cond : null),
                    ...$this->takenOutLines($statement),
                    ...$this->evaluatedLinesPastFirst($statement),
                    ...$this->returnedFunctionLines($statement),
                    ...$this->calledFunctionLines($statement),
                    ...$this->laterStaticVariableLines($statement),
                    ...$this->interpolatedMemberLines($statement),
                ],
            );
            $id = $this->probe($probe);

            if ($this->isInUnreachableCode($statement) || isset($this->statementsEnteredByLabel[$statement])) {
                $this->probes[$id] = $this->unreachableProbe($probe, $statement);
            }

            $this->statementProbe($statement, $id, $isFirst ? $prefix : '');
        }
    }

    /**
     * The lines a return, an echo or an expression runs on past its first that php-code-coverage
     * takes out of its code (see linesTakenOut), and when it starts on such a line, the line where
     * the function returns once the statement is done (see implicitReturnLines). None for another
     * statement.
     *
     * @return list<int>
     */
    private function takenOutLines(Node $statement): array
    {
        $line = $statement->getStartLine();
        $expressions = $this->statementExpressions($statement);
        $lines = $this->linesTakenOut($line, $expressions);

        if ($expressions === [] || ! $this->startsTakenOut($line, $expressions)) {
            return $lines;
        }

        return $this->distinctLinesPast($line, [...$lines, ...$this->implicitReturnLines($statement)]);
    }

    /**
     * The lines past their first of the expressions a statement but a return, an echo or an expression
     * (see takenOutLines and calledFunctionLines) evaluates whenever it runs (see
     * expressionLinesPastFirst): the condition of an if, a while and a switch, the array of a foreach,
     * the initializers and conditions of a for, what an unset unsets, and the initializers of a static
     * statement, which the statement evaluates the first time it runs. PHP compiles the code that takes
     * their value on the line it stays on after them (`JMPZ`, `FE_RESET_R`, `UNSET_DIM`,
     * `BIND_STATIC`). Those of a for hold the line of its condition too, the end of which PHP compiles
     * last (see pastForLine), where a function nested in what comes before it takes that line. Not the
     * loop of a for, which runs only past the body (see enterFor).
     *
     * @return list<int>
     */
    private function evaluatedLinesPastFirst(Node $statement): array
    {
        $expressions = match (true) {
            $statement instanceof If_, $statement instanceof While_, $statement instanceof Switch_ => [$statement->cond],
            $statement instanceof Foreach_ => [$statement->expr],
            $statement instanceof For_ => [...$statement->init, ...$statement->cond],
            $statement instanceof Unset_ => $statement->vars,
            $statement instanceof Static_ => array_values(array_filter(array_map(static fn (StaticVar $variable): ?Expr => $variable->default, $statement->vars))),
            default => [],
        };

        $lines = $this->expressionLinesPastFirst($expressions);

        if (! $statement instanceof For_ || $statement->cond === []) {
            return $lines;
        }

        return $this->distinctLinesPast($expressions[0]->getStartLine(), [...$lines, $this->pastForLine($statement)]);
    }

    /**
     * The lines past their first where expressions evaluated together run, from the line the first
     * starts: those where a function they make for a call ends (see calledFunctionEnds), and those
     * php-code-coverage takes out of them (see linesTakenOut); none for no expression.
     *
     * @param array<Expr> $expressions
     *
     * @return list<int>
     */
    private function expressionLinesPastFirst(array $expressions): array
    {
        $lines = [];
        $first = $expressions[0] ?? null;

        if (! $first instanceof Expr) {
            return $lines;
        }

        $line = $first->getStartLine();

        return $this->distinctLinesPast($line, [...$this->calledFunctionEnds($expressions, $line), ...$this->linesTakenOut($line, $expressions)]);
    }

    /**
     * The lines expressions that start on a line run on past it that php-code-coverage takes out of
     * their code: a line that holds a parameter of the function or method they are in, or a statement
     * of a function nested in them (see nestedStatementLines), which it counts with that statement.
     * When they start on such a line, it counts them on their other lines alone, where PHP compiles
     * the rest of them (`{ return $user\n->name; }`: `FETCH_OBJ_R` and `RETURN` on the second line):
     * those where a part evaluated whenever they are starts and gives code PCOV counts (see
     * givesCountedCodeOnItsLine), and those where PHP takes the value of a call (see valueTakenLine),
     * not a line of closing parentheses or brackets alone, where PHP compiles nothing. Past the line
     * they start, a line it takes out counts so only where it holds such code, which runs with them
     * there: the function nested in them made on it (`DECLARE_LAMBDA_FUNCTION` on the line of
     * `function ($v) { return $v; },` past the first of `array_map(`), the `RETURN` of the value of
     * a call PHP stays on the line of its arguments for. The line of a part a `?->` skips on a null
     * value runs only with the member it reads: it goes to the probe of the value that is not null
     * (see enterNullsafe). The last line of a closure past its first is one of their lines too, where
     * nothing else may run but the `RETURN null` the closure ends with where PHP runs it to its end
     * (see isClosureRunningToItsEnd): it counts with the probe of the end of the closure (see
     * endProbe).
     *
     * @param array<Expr> $expressions
     *
     * @return list<int>
     */
    private function linesTakenOut(int $line, array $expressions): array
    {
        $takenLines = $this->nestedStatementLines($expressions);
        $startsTakenOut = $this->startsTakenOut($line, $expressions);
        $parts = $this->partsOf($expressions);
        $candidates = [];

        foreach ($parts as $part) {
            $partLine = $this->partLine($part);

            if (($startsTakenOut || in_array($partLine, $takenLines, true)) && $this->givesCountedCodeOnItsLine($part)) {
                $candidates = $this->withPartLine($candidates, $part, $partLine, $line);
            }
        }

        foreach ($startsTakenOut ? $parts : [] as $part) {
            if ($this->isClosureRunningToItsEnd($part) && $part->getEndLine() > $part->getStartLine()) {
                $this->endingClosures[$part] = $part;
            }
        }

        foreach ($parts as $part) {
            foreach ($this->callLines($part) as $callLine) {
                if ($startsTakenOut || in_array($callLine, $takenLines, true)) {
                    $candidates = $this->withPartLine($candidates, $part, $callLine, $line);
                }
            }
        }

        return $this->distinctLinesPast($line, $candidates);
    }

    /**
     * The line where PHP compiles the code a part gives: the one it gives its value (see valueLine),
     * for an array that of the value of its first item (see syntaxLine), where its parser starts the
     * list of the items (`SEND_VAL_EX array(...)` on the line of `1` for `[\n1]`), and that of the `]`
     * for an empty one.
     */
    private function partLine(Node $part): int
    {
        if (! $part instanceof Array_) {
            return $this->valueLine($part);
        }

        $first = $part->items[0] ?? null;

        return $first instanceof ArrayItem ? $this->syntaxLine($first->value) : $part->getEndLine();
    }

    /**
     * The lines where PHP compiles code PCOV counts for a part that is a call, past where it starts:
     * where it takes the value of the call (see valueTakenLine), and where it calls the value of an
     * expression (see dynamicCallLine), or makes a callable of it: on the line it is on once it has
     * the value (see compiledEndLine), which `CALLABLE_CONVERT` takes, not that of the `...`. And for
     * a closure passed to a call, where the closure ends and PHP sends it (see sendsCountedCode).
     *
     * @return list<int>
     */
    private function callLines(Node $part): array
    {
        $lines = [];
        $takenLine = $part instanceof CallLike ? $this->valueTakenLine($part) : null;

        if ($takenLine !== null) {
            $lines[] = $takenLine;
        }

        if ($this->isDynamicCall($part)) {
            /** @var FuncCall $part */
            /** @var Expr $name */
            $name = $part->name;
            $lines[] = $part->isFirstClassCallable() ? $this->compiledEndLine($name) : $this->dynamicCallLine($part);
        }

        $argument = $part->getAttribute('parent');

        if ($part instanceof Closure && $argument instanceof Arg && $this->sendsCountedCode($argument)) {
            $lines[] = $part->getEndLine();
        }

        return $lines;
    }

    /** Whether a node is a call of the value of an expression, a function PHP finds only as it runs. */
    private function isDynamicCall(mixed $node): bool
    {
        return $node instanceof FuncCall && $node->name instanceof Expr;
    }

    /**
     * The line where PHP calls the value of an expression: that of the `(` that opens the arguments,
     * the token the parser reads once it has the expression, whose line it gives the call
     * (`DO_FCALL` on the line of `()` for `strrev(function ($v) { return $v; },\n$items)()`), past
     * the `)` of the parentheses around the expression, if any.
     */
    private function dynamicCallLine(FuncCall $call): int
    {
        $position = $this->nextSignificantToken($call->name->getEndTokenPos());

        while ($this->tokens[$position]->text === ')') {
            $position = $this->nextSignificantToken($position);
        }

        return $this->tokens[$position]->line;
    }

    /**
     * The candidates with the line of a part, where it runs whenever the expressions around it do;
     * else, past the line they start, the line goes to the `?->` that skips the part on a null value
     * (see skippingNullsafe), whose probe holds it.
     *
     * @param list<int> $candidates
     *
     * @return list<int>
     */
    private function withPartLine(array $candidates, Node $part, int $partLine, int $line): array
    {
        $nullsafe = $this->skippingNullsafe($part);

        if (! $nullsafe instanceof Node) {
            $candidates[] = $partLine;

            return $candidates;
        }

        $this->nonNullLines[$nullsafe] = $this->distinctLinesPast($line, [...$this->nonNullLines[$nullsafe] ?? [], $partLine]);

        return $candidates;
    }

    /**
     * The `?->` whose null value skips a part: the nearest member read through one, itself or a
     * member past it in its chain, that takes the part in its arguments or its key (`$o?->m(\n
     * function () {...},\n $x)`, `$o?->a()->m(...)`), not as the value it reads from. None where
     * the part runs whatever the values.
     */
    private function skippingNullsafe(Node $part): NullsafeMethodCall|NullsafePropertyFetch|null
    {
        $node = $part;
        /** @var Node $parent a part is in a statement or a function, where the walk ends */
        $parent = $part->getAttribute('parent');

        while (! $parent instanceof Stmt && ! $parent instanceof FunctionLike) {
            $nullsafe = $this->memberNullsafe($parent, $node);

            if ($nullsafe instanceof Node) {
                return $nullsafe;
            }

            $node = $parent;
            /** @var Node $parent */
            $parent = $parent->getAttribute('parent');
        }

        return null;
    }

    /**
     * The `?->` a member reads through (see chainNullsafe), where a node is one of its arguments or
     * its key, not the value it reads from.
     */
    private function memberNullsafe(Node $member, Node $node): NullsafeMethodCall|NullsafePropertyFetch|null
    {
        if (! $member instanceof NullsafeMethodCall && ! $member instanceof MethodCall && ! $member instanceof ArrayDimFetch || $member->var === $node) {
            return null;
        }

        return $this->chainNullsafe($member);
    }

    /**
     * The `?->` a member of a chain reads through: the member itself, or the nearest one before it
     * in the chain, by the values the chain reads from. None where the chain has none.
     */
    private function chainNullsafe(Expr $member): NullsafeMethodCall|NullsafePropertyFetch|null
    {
        return match (true) {
            $member instanceof NullsafeMethodCall, $member instanceof NullsafePropertyFetch => $member,
            $member instanceof MethodCall, $member instanceof PropertyFetch, $member instanceof ArrayDimFetch => $this->chainNullsafe($member->var),
            default => null,
        };
    }

    /**
     * Whether php-code-coverage takes the line expressions start on out of their code (see
     * linesTakenOut).
     *
     * @param array<Expr> $expressions
     */
    private function startsTakenOut(int $line, array $expressions): bool
    {
        return $this->isParameterLine($line) || in_array($line, $this->nestedStatementLines($expressions), true);
    }

    /**
     * The lines of the statements of the closures nested in expressions, and of the members of the
     * classes: php-code-coverage counts them with those statements, out of the code around them,
     * which PHP compiles on those lines too.
     *
     * @param array<Expr> $expressions
     *
     * @return list<int>
     */
    private function nestedStatementLines(array $expressions): array
    {
        $lines = [];
        /** @var list<Closure|Class_> $functions */
        $functions = new NodeFinder()->find($expressions, static fn (Node $node): bool => $node instanceof Closure || $node instanceof Class_);

        foreach ($functions as $function) {
            foreach ($function->stmts as $nested) {
                $lines = [...$lines, ...range($nested->getStartLine(), $nested->getEndLine())];
            }
        }

        return $lines;
    }

    /**
     * The lines past a line, each once, in the order given.
     *
     * @param list<int> $candidates
     *
     * @return list<int>
     */
    private function distinctLinesPast(int $line, array $candidates): array
    {
        $lines = [];

        foreach ($candidates as $candidate) {
            if ($candidate > $line && ! in_array($candidate, $lines, true)) {
                $lines[] = $candidate;
            }
        }

        return $lines;
    }

    /**
     * The line of the closing brace of the function, where the last statement of its body ends on it:
     * PHP returns from the function there once that statement is done (`RETURN null`, and
     * `GENERATOR_RETURN` in a generator). Not after a return or a throw, which leave the function
     * before, nor out of every function, where the file returns past its last line. The statement
     * is a return, an echo or an expression (see takenOutLines).
     *
     * @return list<int>
     */
    private function implicitReturnLines(Node $statement): array
    {
        $lines = [];
        $function = $this->scope['node'];

        if (! $function instanceof FunctionLike) {
            return $lines;
        }

        /** @var list<Stmt> $body the statement is one of it */
        $body = $function->getStmts();

        if ($statement instanceof Return_ || $statement instanceof Expression && $statement->expr instanceof Throw_ || end($body) !== $statement || $function->getEndLine() !== $statement->getEndLine()) {
            return $lines;
        }

        $lines[] = $function->getEndLine();

        return $lines;
    }

    /**
     * The line where a function a return gives back ends, past the line of the return: PHP returns it
     * there (see endingFunctionLines).
     *
     * @return list<int>
     */
    private function returnedFunctionLines(Node $statement): array
    {
        $lines = [];

        if (! $statement instanceof Return_ || ! $statement->expr instanceof Expr) {
            return $lines;
        }

        foreach ($this->endingFunctionLines($statement->expr) as $line) {
            if ($line > $statement->getStartLine()) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * The lines where a function the statement makes for a call ends as PHP sees it (see
     * functionEndLine), past the line of the statement: PHP goes on with the call there whenever the
     * statement runs, right after it makes the function (see calledFunction). That line is none of
     * the function's own, which ends where PHP compiles the end of its value (see ownLines).
     *
     * @return list<int>
     */
    private function calledFunctionLines(Node $statement): array
    {
        return $this->distinctLinesPast($statement->getStartLine(), $this->calledFunctionEnds($this->statementExpressions($statement), $statement->getStartLine()));
    }

    /**
     * The lines where the functions that expressions starting on a line make for a call end as PHP
     * sees it (see calledFunction), those a `?->` skips on a null value aside (see withPartLine).
     *
     * @param array<Expr> $expressions
     *
     * @return list<int>
     */
    private function calledFunctionEnds(array $expressions, int $line): array
    {
        $lines = [];

        foreach ($this->partsOf($expressions) as $part) {
            $function = $this->calledFunction($part);

            if ($function instanceof FunctionLike) {
                $lines = $this->withPartLine($lines, $part, $this->functionEndLine($function), $line);
            }
        }

        return $lines;
    }

    /**
     * The function a part of an expression makes for a call, which PHP goes on with where the function
     * ends: a closure or an arrow function called in place (`INIT_DYNAMIC_CALL` on the line of
     * `})();`), an arrow function passed to a call where PHP compiles more of the call on the line
     * of the token after it (see continuesCall), and a closure or an arrow function whose value PHP
     * takes there (see isTakenRightAfter). None for any other part.
     */
    private function calledFunction(Node $part): Closure|ArrowFunction|null
    {
        return match (true) {
            $part instanceof FuncCall && ($part->name instanceof Closure || $part->name instanceof ArrowFunction) => $part->name,
            $part instanceof ArrowFunction && $this->continuesCall($part) => $part,
            ($part instanceof Closure || $part instanceof ArrowFunction) && $this->isTakenRightAfter($part) => $part,
            default => null,
        };
    }

    /**
     * Whether PHP compiles the code that takes a closure or an arrow function, which it makes without
     * calling it, right after it, where the function ends (see functionEndLine): an item of an array
     * (`INIT_ARRAY`, `ADD_ARRAY_ELEMENT`), an operand of a ternary, of a short-circuit or an arm of a
     * match (`QM_ASSIGN`, `JMPZ`, `BOOL`), and an operand of an operator (see takesOperand) or a
     * yielded key or value, when nothing PHP compiles after it in that operator or `yield` ends past
     * that line (see laterOperand): `IS_IDENTICAL`, `INSTANCEOF`, `CAST`, `BOOL_NOT`, `YIELD` then go
     * on the line where what comes after ends.
     */
    private function isTakenRightAfter(Closure|ArrowFunction $function): bool
    {
        /** @var Node $parent a function is an expression of another node */
        $parent = $function->getAttribute('parent');

        if ($parent instanceof ArrayItem || $parent instanceof Ternary || $parent instanceof MatchArm || $this->isShortCircuit($parent)) {
            return true;
        }

        if (! $this->takesOperand($parent)) {
            return false;
        }

        $later = $this->laterOperand($function);

        return ! $later instanceof Expr || $this->valueEndLine($later) === $this->functionEndLine($function);
    }

    /**
     * Whether a node is an operator or a `yield` that PHP compiles to code of its own after its
     * operands, a pipe the call of the function on its right (`INIT_DYNAMIC_CALL`).
     */
    private function takesOperand(Node $node): bool
    {
        return $node instanceof BinaryOp || $node instanceof Yield_ || $node instanceof Instanceof_
            || $node instanceof Cast || $node instanceof BooleanNot || $node instanceof BitwiseNot || $node instanceof UnaryMinus
            || $node instanceof UnaryPlus || $node instanceof ErrorSuppress || $node instanceof Clone_ || $node instanceof Print_;
    }

    /**
     * The operand PHP compiles after an expression in the operator or the `yield` it is part of: the
     * right operand after the left one, the value after the key, the class after the object, unless
     * a name, which gives no code. None after the last operand.
     */
    private function laterOperand(Expr $operand): ?Expr
    {
        /** @var Node $parent an operand is part of another node */
        $parent = $operand->getAttribute('parent');

        return match (true) {
            $parent instanceof BinaryOp && $operand === $parent->left => $parent->right,
            $parent instanceof Yield_ && $operand === $parent->key => $parent->value,
            $parent instanceof Instanceof_ && $operand === $parent->expr && $parent->class instanceof Expr => $parent->class,
            default => null,
        };
    }

    /**
     * Whether PHP compiles code PCOV counts of the call an arrow function is passed to on the line
     * where the function ends (see functionEndLine): the send of the function to a call it resolves
     * only as it runs, a method, a constructor, a function by a name it falls back from or one another
     * file declares, a static method it does not know while compiling (`SEND_VAL_EX`, see
     * passesByReference); else an argument that starts there and gives code (see sendsCode),
     * the function itself when it starts there (`DECLARE_LAMBDA_FUNCTION`), or, past the arguments,
     * the code that takes the value of the call (see takesValueOn), which PHP compiles on the line of
     * the last one, the function when it is the last. Not the send to a function or a static method it
     * knows while compiling, by name too (`SEND_VAL`, which PCOV skips).
     */
    private function continuesCall(ArrowFunction $function): bool
    {
        $argument = $function->getAttribute('parent');

        if (! $argument instanceof Arg) {
            return false;
        }

        /** @var CallLike $call an argument is one of a call */
        $call = $argument->getAttribute('parent');
        $line = $this->functionEndLine($function);

        if (! $this->isFrameless($call) && $this->passesByReference($argument) === null) {
            return true;
        }

        $arguments = $call->getArgs();

        if (array_any($arguments, fn (Arg $next): bool => $next->getStartLine() === $line && $this->sendsCode($next))) {
            return true;
        }

        return $this->valueTakenLine($call) === $line;
    }

    /**
     * Whether PHP compiles an argument to code PCOV counts: a value it does not fold while compiling it
     * (see ConditionFolding::foldsInCode), which it sends after its code (`SEND_VAR`). Not a value it
     * folds, a literal included, which it sends as a constant (`SEND_VAL`, which PCOV skips) on the
     * line PHP gives the value (see valueLine), nor a value it unpacks that gives no code of its own,
     * a variable (`SEND_UNPACK`, which PCOV skips too), nor one it sends on the line of the list of the
     * arguments (see isSentOnTheLineOfTheArguments).
     */
    private function sendsCode(Arg $argument): bool
    {
        if ($argument->unpack) {
            return $this->compilesToCode($argument->value);
        }

        if ($this->isSentOnTheLineOfTheArguments($argument)) {
            return false;
        }

        return ! $this->conditionFolding()->foldsInCode($argument->value);
    }

    /**
     * Whether PHP compiles the code that takes the value of a call on a line, the one it stays on
     * after the last argument, past the call itself, which it compiles on the line the call starts
     * (`DO_ICALL` there): the send of the value to another call, the return, the echo, an operation,
     * an array, a yield, a compound assignment it computes after its value, the first item an
     * assignment destructures (see isDestructuredRightAfter). Not an assignment, which PHP writes on
     * the line of its variable, nor a statement that drops the value (`FREE`, which PCOV skips). Where
     * PHP compiles an operand between the value and that code, the line of that operand (see
     * laterOperandLine).
     */
    private function takesValueOn(CallLike $call, int $line): bool
    {
        $parent = $call->getAttribute('parent');

        return match (true) {
            $parent instanceof Expression => false,
            $parent instanceof Assign => $this->isDestructuredRightAfter($parent),
            $parent instanceof AssignOp => $this->isComputedAfterValue($parent),
            $parent instanceof Arg => $this->sendsValueOn($parent, $line),
            default => ($this->laterOperandLine($call) ?? $line) === $line,
        };
    }

    /**
     * Whether PHP reads the first item of what an assignment destructures right after the value, on
     * the line it stays on (`FETCH_LIST_R`): one without a key, a skipped item aside. Not one with a
     * key, which PHP compiles first, on the line of the key, nor a plain assignment, which PHP writes
     * on the line of its variable, nor an empty list, which php-parser takes and PHP does not compile.
     * php-parser reads `[...]` that an assignment destructures as a list too.
     */
    private function isDestructuredRightAfter(Assign $assignment): bool
    {
        if (! $assignment->var instanceof List_) {
            return false;
        }

        $first = array_values(array_filter($assignment->var->items))[0] ?? null;

        return $first instanceof ArrayItem && ! $first->key instanceof Expr;
    }

    /**
     * Whether PHP compiles the send of the value of a call, an argument of another, on the line it
     * stays on after it: it sends it there (`SEND_VAR`, `SEND_UNPACK` and `CHECK_UNDEF_ARGS`), or
     * computes it there in a function of its own (`COUNT`). To a function it calls without a frame
     * (see FRAMELESS_FUNCTIONS), which takes it with no send, what takes the value of that call, where
     * it is the last argument.
     */
    private function sendsValueOn(Arg $argument, int $line): bool
    {
        /** @var CallLike $call an argument is one of a call */
        $call = $argument->getAttribute('parent');
        $arguments = $call->getRawArgs();

        if (! $this->isFrameless($call)) {
            return true;
        }

        return $arguments[array_key_last($arguments)] === $argument && $this->takesValueOn($call, $line);
    }

    /**
     * Whether PHP calls a function of its own without a frame, by its count of arguments (see
     * FRAMELESS_FUNCTIONS), none named nor unpacked (zend_args_contain_unpack_or_named): by a name it
     * resolves while compiling, or in a namespace by an unqualified name it falls back from to that
     * function, which it calls so when the namespace declares none of that name (`JMP_FRAMELESS`
     * jumps there). A function the namespace declares in another file is one the run alone tells.
     */
    private function isFrameless(CallLike $call): bool
    {
        $name = $this->phpFunctionCalled($call) ?? $this->fallbackFunctionCalled($call);

        if (! $name instanceof Name || $this->hasUnpackedOrNamed($call)) {
            return false;
        }

        return in_array(count($call->getArgs()), self::FRAMELESS_FUNCTIONS[$name->toLowerString()] ?? [], true);
    }

    /**
     * The function of PHP a call in a namespace falls back to, by an unqualified name NameResolver
     * leaves to the run, none for any other call.
     */
    private function fallbackFunctionCalled(CallLike $call): ?Name
    {
        if (! $call instanceof FuncCall || ! $call->name instanceof Name || $call->name->getAttribute('resolvedName') instanceof Name || ! $this->isFunctionOfPhp($call->name)) {
            return null;
        }

        return $call->name;
    }

    /**
     * Whether PHP checks, after the arguments of a call, that none it left out lacks a default
     * (`CHECK_UNDEF_ARGS`, on the line it stays on after the last one): where arguments are unpacked,
     * whose count only the run tells, and where an argument is named out of the order of the
     * parameters (see namedParameters), or by a name none has. Not where the named arguments come in
     * order, which PHP takes as positional.
     */
    private function checksUndefinedArguments(CallLike $call): bool
    {
        $parameters = $this->namedParameters($call);

        return array_any($call->getArgs(), static fn (Arg $argument, int $position): bool => $argument->unpack || ($argument->name instanceof Identifier && array_search($argument->name->toString(), $parameters, true) !== $position));
    }

    /**
     * The names of the parameters PHP takes the named arguments of a call by, in order: those of the
     * function it knows while compiling the call (see knownParameters), the variadic one aside, which
     * no name reaches, and none for a call it does not know, which it leaves every name to.
     *
     * @return list<string>
     */
    private function namedParameters(CallLike $call): array
    {
        return array_keys($this->knownParameters($call) ?? []);
    }

    /**
     * Whether a call unpacks an argument or names one: PHP compiles it as any other call then, even to
     * a function it has code of its own for (zend_args_contain_unpack_or_named).
     */
    private function hasUnpackedOrNamed(CallLike $call): bool
    {
        return array_any($call->getArgs(), static fn (Arg $argument): bool => $argument->unpack || $argument->name instanceof Identifier);
    }

    /** The name of the function of PHP a call calls by a name PHP resolves while compiling (see isFunctionOfPhp), if any. */
    private function phpFunctionCalled(CallLike $call): ?Name
    {
        $name = $this->resolvedFunctionName($call);

        if (! $name instanceof Name || ! $this->isFunctionOfPhp($name)) {
            return null;
        }

        return $name;
    }

    /**
     * The parameters of the static method a call calls, as knownParameters gives them, where PHP knows
     * it while compiling the call, null for any other: as it compiles the file alone (without opcache,
     * but for the classes other files declared, which the copy cannot hang on): one of a class it has
     * bound by then, a class of its own or one declared at the top of the file before the call (see
     * bindClass), public; or one declared above the call in the class PHP compiles it in, the method it
     * is in included (see classMethods), by the name of that class, or by `self::` where PHP knows the
     * class (see isClassKnown): not those the class inherits, which PHP adds only when it links the
     * class. The method by a name PHP knows while compiling, in braces too (see compiledName). Not by
     * `static::` nor `parent::`, which PHP resolves only as it runs, nor a method `__callStatic()`
     * takes.
     *
     * @return ?array<string, bool>
     */
    private function resolvedStaticMethod(StaticCall $call): ?array
    {
        $method = $this->calledMethod($call);

        if (! $call->class instanceof Name || $method === null) {
            return null;
        }

        if ($call->class->toLowerString() === 'self') {
            return $this->selfMethod($method);
        }

        /** @var Name $class NameResolver resolves every class, `static` and `parent` to themselves, which name no class */
        $class = $call->class->getAttribute('resolvedName');
        $methods = $this->boundClasses[$class->toLowerString()] ?? match (true) {
            $this->isCompiledClass($class) => $this->classMethods,
            default => $this->internalPublicMethods($class->toString()),
        };

        return $methods[$method] ?? null;
    }

    /**
     * The parameters of the method a call on `$this` calls, as knownParameters gives them, where PHP
     * knows it while compiling the call: one declared above it in the class (see selfMethod), private
     * or final, which no class that extends it replaces. Null for any other, that of a final class
     * included.
     *
     * @return ?array<string, bool>
     */
    private function resolvedMethodOfThis(MethodCall|NullsafeMethodCall $call): ?array
    {
        $method = $this->calledMethod($call);

        if ($method === null || ! $this->isVariableNamed($call->var, 'this')) {
            return null;
        }

        $declaration = $this->class?->getMethod($method);

        if (! $declaration instanceof ClassMethod || (! $declaration->isPrivate() && ! $declaration->isFinal())) {
            return null;
        }

        return $this->selfMethod($method);
    }

    /** The name of the method a call calls, in lowercase, where PHP knows it while compiling, in braces too (see compiledName). */
    private function calledMethod(MethodCall|NullsafeMethodCall|StaticCall $call): ?string
    {
        $name = $call->name instanceof Identifier ? $call->name->toString() : $this->compiledName($call->name);

        return $name === null ? null : strtolower($name);
    }

    /**
     * The parameters of a method `self::` calls, one declared above the call in the class PHP knows
     * there (see isClassKnown), none where it does not know the class.
     *
     * @return ?array<string, bool>
     */
    private function selfMethod(string $method): ?array
    {
        if (! $this->isClassKnown()) {
            return null;
        }

        return $this->classMethods[$method] ?? null;
    }

    /** Whether a class is the one PHP compiles the code in, by its name. */
    private function isCompiledClass(Name $class): bool
    {
        return $this->class?->namespacedName?->toLowerString() === $class->toLowerString();
    }

    /**
     * The public methods of a class at the top of the file, with those it inherits, none where PHP
     * cannot bind it while compiling, its parent not bound before it.
     *
     * @return ?array<string, array<string, bool>> by lowercase name, with their parameters (see declaredParameters)
     */
    private function publicMethodsOf(Class_|Interface_ $declaration): ?array
    {
        $inherited = $this->inheritedPublicMethods($declaration);

        if ($inherited === null) {
            return null;
        }

        foreach ($declaration->getMethods() as $method) {
            if ($method->isPublic()) {
                $inherited[$method->name->toLowerString()] = $this->declaredParameters($method->params);
            }
        }

        return $inherited;
    }

    /**
     * The public methods a class at the top of the file inherits from the class it extends, bound
     * before it, of PHP or of the file. None where PHP has not bound it.
     *
     * @return ?array<string, array<string, bool>> by lowercase name, with their parameters
     */
    private function inheritedPublicMethods(Class_|Interface_ $declaration): ?array
    {
        $methods = [];

        if (! $declaration->extends instanceof Name) {
            return $methods;
        }

        /** @var Name $parent NameResolver resolves every class it extends */
        $parent = $declaration->extends->getAttribute('resolvedName');

        return $this->boundClasses[$parent->toLowerString()] ?? $this->internalPublicMethods($parent->toString());
    }

    /**
     * The public methods of a class, an interface or an enum of PHP itself, none for any other: one
     * of the user the process has loaded is no class PHP knows as it compiles the file alone.
     *
     * @return ?array<string, array<string, bool>> by lowercase name, with their parameters (see reflectedParameters)
     */
    private function internalPublicMethods(string $class): ?array
    {
        if (! class_exists($class, false) && ! interface_exists($class, false)) {
            return null;
        }

        $reflection = new ReflectionClass($class);

        if (! $reflection->isInternal()) {
            return null;
        }

        $methods = [];

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $methods[strtolower($method->name)] = $this->reflectedParameters($method);
        }

        return $methods;
    }

    /**
     * The lines where the variables of a static statement start, past its own line: PHP binds each on
     * the line of it (`BIND_STATIC`), whenever the statement runs, past an initializer before it, which
     * it evaluates only once (`BIND_INIT_STATIC_OR_JMP` jumps there).
     *
     * @return list<int>
     */
    private function laterStaticVariableLines(Node $statement): array
    {
        $lines = [];

        if (! $statement instanceof Static_) {
            return $lines;
        }

        foreach ($statement->vars as $variable) {
            $lines[] = $variable->getStartLine();
        }

        return $this->distinctLinesPast($statement->getStartLine(), $lines);
    }

    /**
     * The lines where a `?->` at the start of an expression interpolated in a string, which has no
     * probe of its own (see enterNullsafe), reads its member past the line of its value, in a return,
     * an echo or an expression statement: PHP compiles the rest of the string there (`FAST_CONCAT`,
     * `ROPE_ADD`), which runs whether the value is null or not.
     *
     * @return list<int>
     */
    private function interpolatedMemberLines(Node $statement): array
    {
        $parts = $this->partsOf($this->statementExpressions($statement));
        $starts = [];

        foreach ($parts as $part) {
            if ($part instanceof InterpolatedString || $part instanceof ShellExec) {
                $starts = [...$starts, ...array_map(static fn (Node $interpolated): int => $interpolated->getStartFilePos(), $part->parts)];
            }
        }

        $lines = [];

        foreach ($parts as $part) {
            if (($part instanceof NullsafePropertyFetch || $part instanceof NullsafeMethodCall) && in_array($part->var->getStartFilePos(), $starts, true)) {
                $lines = [...$lines, ...$this->nullsafeMemberLines($part)];
            }
        }

        return $lines;
    }

    /**
     * The expressions of a return, an echo or an expression statement, none for another statement.
     *
     * @return array<Expr>
     */
    private function statementExpressions(Node $statement): array
    {
        $expressions = [];

        if ($statement instanceof Echo_) {
            return $statement->exprs;
        }

        $expression = $statement instanceof Return_ || $statement instanceof Expression ? $statement->expr : null;

        if ($expression instanceof Expr) {
            $expressions[] = $expression;
        }

        return $expressions;
    }

    /**
     * The parts of expressions evaluated whenever they are (see evaluatedParts).
     *
     * @param array<Expr> $expressions
     *
     * @return list<Node>
     */
    private function partsOf(array $expressions): array
    {
        $parts = [];

        foreach ($expressions as $expression) {
            $parts = [...$parts, ...$this->evaluatedParts($expression)];
        }

        return $parts;
    }

    /** Whether a line holds a parameter of the function, method or hook the code is in. */
    private function isParameterLine(int $line): bool
    {
        $function = $this->scope['node'];

        if (! $function instanceof Function_ && ! $function instanceof ClassMethod && ! $function instanceof PropertyHook) {
            return false;
        }

        return array_any($function->getParams(), static fn (Param $parameter): bool => $line >= $parameter->getStartLine() && $line <= $parameter->getEndLine());
    }

    /**
     * The line a statement starts on, but where all its code takes a heredoc or a nowdoc: PHP gives
     * the literal the line its text starts, past the label (`RETURN string(...)` there), which
     * php-code-coverage counts as no line of code, as the other lines of the text.
     */
    private function statementLine(Node $statement): ?int
    {
        $operand = $this->firstOperand($statement);

        if ($operand instanceof Expr && ! $this->givesCodeOnCompiledLine($operand)) {
            return null;
        }

        return $this->docStringValueLine($this->leadingOperand($statement)) ?? $this->statementCodeLine($statement);
    }

    /**
     * The line of the first code PHP compiles of a statement, where it is the one the statement starts
     * on, or past it, that of what an `echo`, a `return`, an `unset`, a `global` or a `static` takes,
     * or of an expression. None for one that only starts there: a loop whose condition is on a later
     * line, a `do` or a `try` whose first statement is (see bodyStartsOn), or a switch on a subject that
     * gives no code of its own, which PHP compares on the lines of its cases (`CASE` there), but where
     * no case has a condition and it jumps to its end or its default.
     */
    private function statementCodeLine(Node $statement): ?int
    {
        $line = $statement->getStartLine();
        $evaluated = $this->firstEvaluated($statement);
        $operand = $this->firstOperand($statement);

        return match (true) {
            $evaluated instanceof Expr && $evaluated->getStartLine() > $line, $statement instanceof Switch_ && $this->comparesOnlyInCases($statement) => null,
            $statement instanceof Do_, $statement instanceof TryCatch => $this->bodyStartsOn($line, $statement) ? $line : null,
            $statement instanceof Unset_, $statement instanceof Global_, $statement instanceof Static_ => $statement->vars[0]->getStartLine(),
            $operand instanceof Expr => $this->syntaxOperand($operand)->getStartLine(),
            default => $line,
        };
    }

    /** Whether the subject of a switch gives no code of its own, and a case compares it (see statementCodeLine). */
    private function comparesOnlyInCases(Switch_ $switch): bool
    {
        return ! $this->compilesToCode($switch->cond) && array_any($switch->cases, static fn (Case_ $case): bool => $case->cond instanceof Expr);
    }

    /**
     * Whether the first statement of the body of a `do` or a `try` that gives code gives it on a line.
     * A `try` whose body gives none jumps past its catches from the line it starts on (`JMP`), and a
     * `do` goes on to its condition.
     */
    private function bodyStartsOn(int $line, Do_|TryCatch $statement): bool
    {
        $first = array_find($this->instrumentable($statement->stmts), fn (Node $nested): bool => ! $this->givesNoCode($nested));

        if (! $first instanceof Node) {
            return $statement instanceof TryCatch;
        }

        return $this->lineOf($first, null) === $line;
    }

    /** The operand whose code a return, an echo or an expression statement starts with: the value it returns, the first it echoes, what it computes. */
    private function firstOperand(Node $statement): ?Expr
    {
        return match (true) {
            $statement instanceof Return_, $statement instanceof Expression => $statement->expr,
            $statement instanceof Echo_ => $statement->exprs[0],
            default => null,
        };
    }

    /**
     * The operand the code of a statement takes, when it is all the code of the statement: the
     * value it returns, those it echoes (the first, when every one is a heredoc or a nowdoc), prints
     * or yields by a key that gives no code, and the value of a compound assignment PHP computes
     * after it, to a variable it compiles to no code (not one it fetches first, on the line of the
     * variable: `FETCH_RW`).
     */
    private function leadingOperand(Node $statement): ?Expr
    {
        return match (true) {
            $statement instanceof Return_ => $statement->expr,
            $statement instanceof Echo_ && array_all($statement->exprs, fn (Expr $expression): bool => $this->docStringValueLine($expression) !== null) => $statement->exprs[0],
            $statement instanceof Expression && $statement->expr instanceof Print_ => $statement->expr->expr,
            $statement instanceof Expression && $statement->expr instanceof Yield_ && ! $this->givesKeyCode($statement->expr) => $statement->expr->value,
            $statement instanceof Expression && $statement->expr instanceof AssignOp && $this->isComputedAfterValue($statement->expr) && $this->isCompiledVariable($statement->expr->var) => $statement->expr->expr,
            default => null,
        };
    }

    /**
     * Whether the key a yield gives with the value is code of its own: not a literal nor a plain
     * variable, nor a value PHP folds while compiling it (`1 + 1`, `-1`, `Name::X`).
     */
    private function givesKeyCode(Yield_ $yield): bool
    {
        return $yield->key instanceof Expr && $this->compilesToCode($yield->key);
    }

    /**
     * Whether PHP compiles an expression to code of its own: not a literal nor a plain variable, nor
     * a value it folds while compiling it (`1 + 1`, `-1`, `PHP_EOL`, `self::X`), which it takes as a
     * constant operand.
     */
    private function compilesToCode(Expr $expression): bool
    {
        return $this->givesCode($expression) && ! $this->conditionFolding()->foldsInCode($expression);
    }

    /**
     * A heredoc or a nowdoc without interpolation: a literal whose text starts on the line after its
     * label.
     *
     * @phpstan-assert-if-true String_ $node
     */
    private function isDocString(?Node $node): bool
    {
        return $node instanceof String_ && in_array($node->getAttribute('kind'), [String_::KIND_HEREDOC, String_::KIND_NOWDOC], true);
    }

    /**
     * The line PHP gives the value of a node that starts with it: past the label of a heredoc or a
     * nowdoc; for a concatenation of literals, which the parser folds into a value as it reads the
     * token after it, the line of that token (`QM_ASSIGN string("ab")` on the line of `)` for `$x ?:
     * ('a'\n. 'b'\n)`, `CASE` there for `case ('a'\n. 'b'\n):`).
     */
    private function valueLine(Node $node): int
    {
        if ($node instanceof Concat && $this->conditionFolding()->isLiteral($node)) {
            return $this->tokens[$this->nextSignificantToken($node->getEndTokenPos())]->line;
        }

        return $node->getStartLine() + ($this->isDocString($node) ? 1 : 0);
    }

    /**
     * The line PHP gives the value of an expression that comes down to a heredoc or a nowdoc: that of
     * its text, past the label, through the unary operators, the casts, `print` and `@` over it, which
     * PHP compiles on the line of their operand, or folds into a value it gives there (`CAST`, `MUL`
     * by -1, `ECHO`, `BEGIN_SILENCE`, `RETURN int(-7)` on the line of the text), and an array PHP
     * folds whose first value comes down to one. None for any other expression.
     */
    private function docStringValueLine(?Expr $expression): ?int
    {
        return match (true) {
            $this->isDocString($expression) => $this->valueLine($expression),
            $expression instanceof Cast, $expression instanceof UnaryMinus, $expression instanceof UnaryPlus, $expression instanceof BooleanNot,
            $expression instanceof BitwiseNot, $expression instanceof Print_, $expression instanceof ErrorSuppress => $this->docStringValueLine($expression->expr),
            $expression instanceof Array_ => $this->foldedArrayValueLine($expression),
            default => null,
        };
    }

    /**
     * An array PHP folds is a value on the line of its first value, its first item being the first
     * part of it PHP compiles (`RETURN array(...)` there): the line of the text of a heredoc or a
     * nowdoc that value comes down to. None for an array PHP builds as code, nor for an empty one.
     */
    private function foldedArrayValueLine(Array_ $array): ?int
    {
        if (! $this->conditionFolding()->foldsInCode($array)) {
            return null;
        }

        return $this->docStringValueLine(($array->items[0] ?? null)?->value);
    }

    /**
     * The expression PHP evaluates first, whenever the statement runs, when php-code-coverage counts
     * it on lines of its own and not on the line of the keyword: the condition of a while, the
     * subject of a switch, the array of a foreach, the first initializer or condition of a for, and
     * the value a throw throws. Not the condition of a do, which waits for the body, nor that of an
     * if, which the if counts on.
     */
    private function firstEvaluated(Node $statement): ?Expr
    {
        return match (true) {
            $statement instanceof While_, $statement instanceof Switch_ => $statement->cond,
            $statement instanceof Foreach_ => $statement->expr,
            $statement instanceof For_ => [...$statement->init, ...$statement->cond][0] ?? null,
            $statement instanceof Expression && $statement->expr instanceof Throw_ => $statement->expr->expr,
            default => null,
        };
    }

    /**
     * The line where the condition of an if, an elseif or a do writes, when it assigns a value whose
     * code comes first, on another line: PHP runs both, and the condition counts on the line of the
     * value (see compiledLine). A compound assignment to a variable writes as it computes, after the
     * value, on the line of it, and an assignment by reference where it refers to (`ASSIGN_REF`
     * there): they have no line of their own.
     *
     * @return list<int>
     */
    private function writtenLines(?Expr $condition): array
    {
        $lines = [];

        if (! $condition instanceof Assign && ! $condition instanceof AssignOp || $this->isComputedAfterValue($condition) || ! $this->givesCode($condition->expr)) {
            return $lines;
        }

        $line = $this->compiledLine($condition->var);

        if ($line !== $this->compiledLine($condition)) {
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * The line a part of a node starts on, when it is past the line the node starts on: it runs
     * whenever the node does, and php-code-coverage counts it as not executed unless told otherwise.
     *
     * @return list<int>
     */
    private function laterStartLines(int $line, ?Node $part): array
    {
        $lines = [];

        if ($part instanceof Node && $part->getStartLine() > $line) {
            $lines[] = $part->getStartLine();
        }

        return $lines;
    }

    /**
     * The line php-code-coverage counts a statement on. An if is compiled on the line of its
     * condition: the line of the keyword has no code when the condition is compiled past it, as a
     * unary operator or a cast is, on the line of its operand. Inline HTML spans lines that hold
     * only whitespace before its text, which it leaves out: the HTML counts on the line its text
     * starts, and HTML of blanks alone on its own line, but in a view (see blankLine). A statement
     * PHP compiles to no code counts on none (see givesNoCode). The statement that follows, if any,
     * is the next one of the same list.
     */
    private function lineOf(Node $statement, ?Node $next): ?int
    {
        if ($this->givesNoCode($statement)) {
            return null;
        }

        if ($statement instanceof If_) {
            return $this->givesCodeOnCompiledLine($statement->cond) ? $this->compiledLine($statement->cond) : null;
        }

        if (! $statement instanceof InlineHTML) {
            return $this->statementLine($statement);
        }

        if (trim($statement->value) === '') {
            return $this->blankLine($statement, $next);
        }

        return $this->htmlLine($statement, $next);
    }

    /**
     * The line of inline HTML that holds more than blanks. PHP prints it on the line it starts on,
     * which php-code-coverage leaves out where it holds blanks alone, before a newline the text
     * starts past: it shows the lines of the HTML with the code PHP compiles on the line the HTML
     * ends on, if any (see codeFollowsOn), and none without. There, the HTML counts on the line its
     * text starts, which keeps the hit of the HTML where the analysis copy of a view ends it before
     * that line; elsewhere on the line PHP prints it.
     */
    private function htmlLine(InlineHTML $html, ?Node $next): int
    {
        if (! $this->codeFollowsOn($html->getEndLine(), $next)) {
            return $this->printLine($html);
        }

        $blank = substr($html->value, 0, strlen($html->value) - strlen(ltrim($html->value)));

        return $html->getStartLine() + preg_match_all('/\r\n|\r|\n/', $blank);
    }

    /**
     * The line PHP prints inline HTML on, the one it starts on. In a view, the newline Blade writes a
     * second time after an echo tag (see DoubledNewlines) is no line of the template: past it, the
     * HTML starts on the next line, as the same template written in PHP does.
     */
    private function printLine(InlineHTML $html): int
    {
        $line = $html->getStartLine();

        if (! isset($this->doubledNewlines[$line])) {
            return $line;
        }

        return $line + 1;
    }

    /**
     * Whether PHP compiles code on the line a statement ends on, past it, that php-code-coverage
     * shows with it: that of the statement that follows in its list, if it gives code there, or at
     * the end of the list, where the function or the file returns (see returnsOn), or where PHP
     * calls a `finally` (see enterTry). Not where code there starts a group of lines of its own
     * (see groupLines), which takes the line out of that of the statement.
     */
    private function codeFollowsOn(int $line, ?Node $next): bool
    {
        if (isset($this->groupLines()[$line])) {
            return false;
        }

        if ($next instanceof Node) {
            return $this->lineOf($next, null) === $line;
        }

        return $this->returnsOn($line) || isset($this->finallyCallLines[$line]);
    }

    /**
     * The lines where php-code-coverage starts a group of lines of its own for code that starts there
     * (see startsGroupOnItsLine), each keyed by itself. The lines of a group take the status of any of
     * them PCOV counts: a line taken out of the group of the inline HTML before it gives the HTML none.
     *
     * @return array<int, int>
     */
    private function groupLines(): array
    {
        if ($this->groupLines === null) {
            $this->groupLines = [];

            foreach (new NodeFinder()->find($this->fileStatements, $this->startsGroupOnItsLine(...)) as $node) {
                $this->groupLines[$node->getStartLine()] = $node->getStartLine();
            }
        }

        return $this->groupLines;
    }

    /**
     * Whether php-code-coverage starts a group of lines of its own on the line a node starts on, one
     * no code before it there joins: for the condition of an if, an elseif, a while or a do, the first
     * part of a for, the subject of a foreach, the condition of a case, the types of a catch, the end
     * of the value of a throw, the body of an arm of a match, and a statement of a closure or of a
     * function or a member of a class, an enum or a trait (not a comment), whose lines it takes out of
     * the code around them.
     */
    private function startsGroupOnItsLine(Node $node): bool
    {
        $line = $node->getStartLine();

        return match (true) {
            $node instanceof If_, $node instanceof ElseIf_, $node instanceof While_, $node instanceof Do_ => $node->cond->getStartLine() === $line,
            $node instanceof For_ => array_any([...$node->init, ...$node->cond, ...$node->loop], static fn (Expr $part): bool => $part->getStartLine() === $line),
            $node instanceof Foreach_ => $node->expr->getStartLine() === $line,
            $node instanceof Case_ => $node->cond instanceof Expr && $node->cond->getStartLine() === $line,
            $node instanceof Catch_ => $node->types[0]->getStartLine() === $line,
            $node instanceof Expression => $node->expr instanceof Throw_ && $node->expr->expr->getEndLine() === $line,
            $node instanceof Match_ => array_any($node->arms, static fn (MatchArm $arm): bool => $arm->body->getStartLine() === $line),
            $node instanceof Closure, $node instanceof Function_, $node instanceof Class_, $node instanceof Enum_, $node instanceof Trait_ => array_any($node->stmts, static fn (Node $statement): bool => ! $statement instanceof Nop && $statement->getStartLine() === $line),
            default => false,
        };
    }

    /**
     * Whether PHP returns on a line from the code it is in: on that of the closing brace of the
     * function, or on the last line of the file (see fileReturnLine).
     */
    private function returnsOn(int $line): bool
    {
        $function = $this->scope['node'];

        if ($function instanceof FunctionLike) {
            return $function->getEndLine() === $line;
        }

        return $this->fileReturnLine() === $line;
    }

    /**
     * The last line of the file, where PHP returns from it, which php-code-coverage counts only where
     * it holds more than blanks (`RETURN 1` of a file that does not end in a newline); null
     * otherwise. PHP counts the lines of the file as it counts those of the code: a lone carriage
     * return ends a line too.
     */
    private function fileReturnLine(): ?int
    {
        if (preg_match('/\S[^\r\n]*+\z/', $this->code) !== 1) {
            return null;
        }

        return preg_match_all('/\r\n|\r|\n/', $this->code) + 1;
    }

    /**
     * The line of inline HTML of blanks alone. At the end of its list, it counts on the line it ends
     * on where code follows there that php-code-coverage shows it with (see codeFollowsOn): where the
     * function or the file returns, PHP prints the blanks on a line php-code-coverage leaves out, and
     * runs the `RETURN` of the line the HTML ends on once it has printed them. In a view it counts on
     * none where a statement follows it in its list: the analysis copy leaves those blanks out, which
     * PHP prints on the line of that statement, whose code counts there. But where that statement
     * starts on their line and gives no code there, PHP prints the blanks on that line (`ECHO` of the
     * indent of `@if ($status\n=== 'a')`, its comparison on the next line): the line is that of the
     * statement in the analysis copy, which nothing else runs. So it is where the blanks end their
     * list, the indent of the directive that ends or follows it (`@endif`, `@elseif`, the next
     * `@case`): the code of that directive runs on another path, or there is none.
     */
    private function blankLine(InlineHTML $blank, ?Node $next): ?int
    {
        $line = $blank->getStartLine();

        if (! $next instanceof Node && $this->codeFollowsOn($blank->getEndLine(), null)) {
            return $blank->getEndLine();
        }

        if (! $this->view || ! $next instanceof Node || $this->startsWithoutCodeOn($line, $next) || $this->indentsWithoutCode($blank, $next)) {
            return $line;
        }

        return null;
    }

    /** Whether a statement starts on a line and gives no code there, its first past it or none. */
    private function startsWithoutCodeOn(int $line, Node $statement): bool
    {
        return $statement->getStartLine() === $line && $this->lineOf($statement, null) !== $line;
    }

    /**
     * Whether blanks indent a line the statement after them gives no code on: nothing but them
     * runs there, past which that statement starts (`ECHO` of the indent of `@php`, whose code
     * starts on the next line, or of `@php /* c *\/ @endphp`).
     */
    private function indentsWithoutCode(InlineHTML $blank, Node $next): bool
    {
        return str_contains("\n\r", substr("\n" . $this->code, $blank->getStartFilePos(), 1)) && $this->lineOf($next, null) !== $blank->getStartLine();
    }

    /**
     * The line PHP compiles an expression on, that of the first code it gives: a unary operator, a
     * cast, an increment and the like take the line of their operand, `@` the line PHP gives its
     * operand (see syntaxLine), where it begins to silence it (`BEGIN_SILENCE` on the line of the
     * path of `@include\n'f.php'`, of the operand of a cast), a ternary or an instanceof that
     * of its first operand, `isset()` and `empty()` that of their first one too, a `?->` that of what
     * it reads first, an assignment by reference that of what it refers to, which it reads before it
     * writes (`ASSIGN_REF` there). A plain variable gives no code of its own: the code that reads it does, on the
     * line of what comes after it. In a condition PHP compares with parts it folded, those parts are
     * on the line PHP gives them (see keepFoldingLine), as far as PHP folds through what holds them.
     */
    private function compiledLine(Expr $expression): int
    {
        $staticLine = $this->staticFoldedLine($expression);

        if ($staticLine !== null) {
            return $staticLine;
        }

        if ($this->isFoldedValue($expression)) {
            return $this->foldingLine;
        }

        if (array_any(ConditionFolding::FOLDED_THROUGH, static fn (string $kind): bool => $expression instanceof $kind)) {
            return $this->firstCodeLine($expression);
        }

        return $this->lineOutOfFolding($expression);
    }

    /**
     * PHP folds nothing under a node it does not fold through while compiling a condition: there,
     * every part keeps its own line.
     */
    private function lineOutOfFolding(Expr $expression): int
    {
        $foldingLine = $this->foldingLine;
        $this->foldingLine = null;
        $line = $this->firstCodeLine($expression);
        $this->foldingLine = $foldingLine;

        return $line;
    }

    /** The line of the first code an expression gives, by its kind (see compiledLine). */
    private function firstCodeLine(Expr $expression): int
    {
        return match (true) {
            $expression instanceof ErrorSuppress => $this->syntaxLine($expression->expr),
            $expression instanceof BooleanNot, $expression instanceof BitwiseNot, $expression instanceof UnaryMinus, $expression instanceof UnaryPlus,
            $expression instanceof Cast, $expression instanceof Clone_, $expression instanceof Print_,
            $expression instanceof Include_, $expression instanceof Instanceof_, $expression instanceof Empty_ => $this->compiledLine($expression->expr),
            $expression instanceof PreInc, $expression instanceof PreDec, $expression instanceof PostInc, $expression instanceof PostDec,
            $expression instanceof NullsafePropertyFetch, $expression instanceof NullsafeMethodCall => $this->compiledLine($expression->var),
            $this->conditionFolding()->isLiteral($expression) => $this->valueLine($expression),
            $expression instanceof BinaryOp => $this->operationLine($expression),
            $expression instanceof Ternary => $this->compiledLine($expression->cond),
            $expression instanceof Assign, $expression instanceof AssignOp => $this->assignmentLine($expression),
            $expression instanceof AssignRef => $this->compiledLine($expression->expr),
            $expression instanceof ArrayDimFetch => $this->elementLine($expression),
            $expression instanceof PropertyFetch => $this->propertyLine($expression),
            $expression instanceof StaticPropertyFetch => $this->staticPropertyLine($expression),
            $expression instanceof Isset_ => $this->compiledLine($expression->vars[0]),
            $expression instanceof InterpolatedString => $this->interpolationLine($expression),
            default => $this->valueLine($expression),
        };
    }

    /**
     * The line PHP compiles an interpolated string on first. Of two parts, it joins them after the
     * second (`FAST_CONCAT`), on the line that part starts, where the first gives no code of its own,
     * a literal or a plain variable (on the line of `$n` for `"WHERE\n id = $n"`). Otherwise, on the
     * line it starts, where it compiles the first part, or starts to build the string of more than
     * two (`ROPE_INIT`).
     */
    private function interpolationLine(InterpolatedString $string): int
    {
        $first = $string->parts[0];

        if (count($string->parts) !== 2 || ($first instanceof Expr && ! $this->isCompiledVariable($first))) {
            return $this->valueLine($string);
        }

        return $string->parts[1]->getStartLine();
    }

    /**
     * PHP compiles a variable of the function itself to no code of its own, by a name it knows while
     * compiling (see compiledName): not `$this`, nor a superglobal, nor a variable variable, which it
     * fetches.
     */
    private function isCompiledVariable(Expr $expression): bool
    {
        if (! $expression instanceof Variable) {
            return false;
        }

        $name = $this->compiledName($expression->name);

        return $name !== null && $name !== 'this' && ! in_array($name, self::SUPERGLOBALS, true);
    }

    /**
     * The name of a variable PHP knows while compiling: one as written, or in braces a literal, a
     * number or a string, or a concatenation of them, which the parser of PHP folds (`${'a' . 1}`).
     * None for a name the run computes.
     */
    private function compiledName(Expr|string $name): ?string
    {
        return match (true) {
            is_string($name) => $name,
            $name instanceof Concat => $this->concatenatedName($name),
            $name instanceof String_, $name instanceof Int_, $name instanceof Float_ => (string) $name->value,
            default => null,
        };
    }

    /** Whether an expression is the variable of a name, as PHP knows it while compiling (`$this`, `${'this'}`). */
    private function isVariableNamed(Expr $expression, string $name): bool
    {
        return $expression instanceof Variable && $this->compiledName($expression->name) === $name;
    }

    /** The name a concatenation of literals gives, none where either side is no literal. */
    private function concatenatedName(Concat $name): ?string
    {
        $left = $this->compiledName($name->left);
        $right = $this->compiledName($name->right);

        if ($left === null || $right === null) {
            return null;
        }

        return $left . $right;
    }

    /**
     * An operation is compiled after its operands, on the line of the right one when the left one
     * gives no code (see givesNoOperandCode). A short-circuit decides on the left one first, but where
     * PHP folded it, in a condition it compares with parts it folded: there the left operand is a
     * value, which gives no code, and a short-circuit it does not decide comes down to its right one
     * (`BOOL` there).
     */
    private function operationLine(BinaryOp $operation): int
    {
        if ($this->isFoldedValue($operation->left) || ($this->givesNoOperandCode($operation) && ! $this->isShortCircuit($operation))) {
            return $this->compiledLine($operation->right);
        }

        return $this->compiledLine($operation->left);
    }

    /**
     * Whether the left operand of an operation gives no code of its own: a plain variable, or a value
     * PHP folds it to while compiling, a literal or a constant of PHP (`CONCAT string("b") CV($n)` on
     * the line of `$n` for `'b'\n. $n`), but in an operation PHP folds whole, which gives no code at
     * all, and leaves its line to the code that takes its value.
     */
    private function givesNoOperandCode(BinaryOp $operation): bool
    {
        if ($this->isCompiledVariable($operation->left)) {
            return true;
        }

        return $this->conditionFolding()->foldsInCode($operation->left) && ! $this->conditionFolding()->foldsInCode($operation);
    }

    /**
     * In a condition PHP compares with parts it folded, whether an expression is such a part, a value
     * of its own (see keepFoldingLine).
     *
     * @phpstan-assert-if-true int $this->foldingLine
     */
    private function isFoldedValue(Expr $expression): bool
    {
        return $this->foldingLine !== null && $this->conditionFolding()->foldsToNewValue($expression);
    }

    /**
     * An assignment gives the code of its value first, if any (a literal or a plain variable gives
     * none), and then writes: a plain variable on its own line, an element or a property where it is
     * written. A compound assignment to a plain variable is compiled after its value, on the line of
     * it; `??=` reads what it assigns first.
     */
    private function assignmentLine(Assign|AssignOp $assignment): int
    {
        if ($assignment instanceof CoalesceAssignment) {
            return $this->compiledLine($assignment->var);
        }

        if ($this->givesCode($assignment->expr) || ($assignment instanceof AssignOp && $this->isCompiledVariable($assignment->var))) {
            return $this->compiledLine($assignment->expr);
        }

        return $this->compiledLine($assignment->var);
    }

    /** A literal, which PHP holds as it is, or a plain variable gives no code of its own. */
    private function givesCode(Expr $value): bool
    {
        return ! $this->isLiteral($value) && ! $this->isCompiledVariable($value);
    }

    /** A scalar written as it is, or an array of them, which PHP holds as a value. */
    private function isLiteral(Expr $expression): bool
    {
        if ($expression instanceof Array_) {
            return array_all($expression->items, fn (ArrayItem $item): bool => $this->isLiteral($item->value) && (! $item->key instanceof Expr || $this->isLiteral($item->key)));
        }

        return $expression instanceof Scalar && ! $expression instanceof InterpolatedString;
    }

    /**
     * An element of a plain variable or of a literal is read on the line of its key, and so is one of
     * `$GLOBALS`, which PHP reads as the global of that name. One appended to (`$items[] = ...`) is
     * written on the line of the variable.
     */
    private function elementLine(ArrayDimFetch $element): int
    {
        if (! $element->dim instanceof Expr || ! $this->isReadByKey($element->var)) {
            return $this->compiledLine($element->var);
        }

        return $this->compiledLine($element->dim);
    }

    /**
     * What PHP reads an element of with its key alone: what gives no code of its own, and `$GLOBALS`,
     * by any name PHP knows while compiling (`${'GLOBALS'}`, see compiledName). In a condition PHP
     * compares with parts it folded, a folded part is a value too.
     */
    private function isReadByKey(Expr $variable): bool
    {
        return ! $this->givesCode($variable) || $this->isVariableNamed($variable, 'GLOBALS') || $this->isFoldedValue($variable);
    }

    /** A property of a plain variable, or of `$this` by any name PHP knows while compiling, is read on the line of its name. */
    private function propertyLine(PropertyFetch $property): int
    {
        if ($this->isCompiledVariable($property->var) || $this->isVariableNamed($property->var, 'this')) {
            return $this->nameLine($property->name);
        }

        return $this->compiledLine($property->var);
    }

    /**
     * The line of the name of a property, where PHP gives it: in a condition PHP compares with parts
     * it folded, a folded name is a value on the line of those parts.
     */
    private function nameLine(Identifier|Expr $name): int
    {
        if ($name instanceof Expr && $this->isFoldedValue($name)) {
            return $this->foldingLine;
        }

        return $name->getStartLine();
    }

    /** A static property of a class by its name is read on the line of the property; of a class in a value, where that value is. */
    private function staticPropertyLine(StaticPropertyFetch $property): int
    {
        if ($property->class instanceof Name) {
            return $property->name->getStartLine();
        }

        return $this->compiledLine($property->class);
    }

    /** @param string $prefix code placed before the probe */
    private function statementProbe(Node $statement, int $id, string $prefix): void
    {
        // `<?=` opens PHP mode itself: a probe before it would be printed as HTML.
        if ($this->isShortEcho($statement)) {
            $this->wrap($id, $statement->exprs[0]);

            return;
        }

        $code = $prefix . $this->probeCode($id) . ';';

        // Inline HTML runs as an echo: its probe opens PHP mode for itself. The closing tag of the
        // probe eats a newline the HTML starts with: the probe prints it, and no line is added.
        if ($statement instanceof InlineHTML) {
            $code = '<?php ' . $code . $this->leadingNewlineEcho($this->tokens[$statement->getStartTokenPos()]->text) . ' ?>';
        }

        $this->edits[] = Edit::opening($statement->getStartFilePos(), $code);
    }

    /** @param list<int> $extraLines */
    private function wrapExpression(Expr $expression, bool $isBranch, array $extraLines = []): void
    {
        $id = $this->expressionProbe($expression, $isBranch, $extraLines);

        if (isset($this->readAfterSubject[$expression])) {
            $this->wrapReadAfterSubject($id, $expression);

            return;
        }

        $this->wrap($id, $expression);
    }

    /**
     * An operand PHP evaluates only on some paths. Its probe, and those inside it, run whenever the
     * code of the operand does, not whenever the code around it does: their lines count as probed
     * inside the operand only, and are left to probe for the code after it. Its probe holds the lines
     * where a function the operand makes for a call ends, past the line it starts (see
     * calledFunction), and those php-code-coverage takes out of its code (see linesTakenOut), which
     * run with it.
     *
     * @param list<int> $extraLines
     */
    private function wrapConditional(Expr $operand, bool $isBranch, array $extraLines = []): void
    {
        $probedLines = $this->probedLines;
        $this->conditionalOperands[$operand] = $operand;

        $this->wrapExpression($operand, $isBranch, [...$extraLines, ...$this->expressionLinesPastFirst([$operand])]);

        $this->probedLines = $probedLines;
    }

    /** Inside a conditional operand, the line of its own probe counts as probed too. */
    private function enterConditionalOperand(Expr $operand): void
    {
        $this->enclosingProbedLines[$operand] = $this->probedLines;
        $this->probedLines[$operand->getStartLine()] = $operand->getStartLine();
    }

    /**
     * A probe that runs right before an expression is evaluated, on the lines of the expression: the
     * line PHP compiles it on first. None for an operand of a short-circuit PHP folds to a value
     * (see ConditionFolding::foldsInCode), which gives no code.
     *
     * @param list<int> $extraLines
     */
    private function expressionProbe(Expr $expression, bool $isBranch, array $extraLines = []): int
    {
        $this->foldingLine = $this->foldingLines[$expression] ?? null;
        $line = ! $this->isFoldedOperand($expression) && $this->givesCodeOnCompiledLine($expression) ? $this->compiledLine($expression) : null;
        $this->foldingLine = null;

        return $this->probe(new Probe(
            $line,
            $isBranch,
            $this->currentFunction(),
            $expression->getStartLine(),
            $expression->getEndLine(),
            $extraLines,
        ));
    }

    /**
     * Whether PHP compiles code of an expression on the line it compiles it on first (see
     * compiledLine). Not where that code is a match on a variable of the function, or on a value PHP
     * takes as a constant operand (see compilesToCode), that compares every condition on a line of its
     * own (see ConditionFolding): the subject gives no code, and the match
     * none on that line, its comparisons and its error (`MATCH_ERROR`) on the lines of its arms; but a
     * jump table (`MATCH`), and a condition PHP folds to a value of its own, compare on that line, and
     * a match without conditions jumps there (`JMP`) to its default arm or its error. The comparison of
     * the condition that ends the folding may run there too, when the last part PHP compiles of it is
     * one it folded there, but only on the path that evaluates that condition: its probe holds the line
     * (see foldedComparisonLines). The match is the expression, or what PHP compiles first in it (see
     * leadingMatch).
     */
    private function givesCodeOnCompiledLine(Expr $expression): bool
    {
        $match = $this->leadingMatch($expression);

        if (! $match instanceof Match_ || $this->compilesToCode($match->cond)) {
            return true;
        }

        $conditions = [];

        foreach ($match->arms as $arm) {
            $conditions = [...$conditions, ...$arm->conds ?? []];
        }

        return $conditions === [] || count($this->conditionFolding()->matchComparisons($conditions)) < count($conditions);
    }

    /**
     * The match whose code PHP compiles first in an expression, if any: the expression itself, or the
     * operand of what PHP compiles after its operand, on the line PHP is on then: a unary operator, a
     * cast, `print`, `throw` (`BOOL_NOT`, `CAST`, `ECHO`, `THROW` on the line of the last arm), the
     * condition of a ternary, and the operand of an operation it computes first, past one that gives
     * no code (see operationLine), a value it folds included (see compilesToCode), the value of a
     * compound assignment to a variable it compiles to no code (`ASSIGN_OP`), and the first item of an
     * array (`INIT_ARRAY`). Not another assignment, which PHP gives the line of its variable (`ASSIGN`
     * there), nor `@`, which starts to silence before its operand (`BEGIN_SILENCE`).
     */
    private function leadingMatch(Expr $expression): ?Match_
    {
        return match (true) {
            $expression instanceof Match_ => $expression,
            $expression instanceof BooleanNot, $expression instanceof BitwiseNot, $expression instanceof UnaryMinus, $expression instanceof UnaryPlus,
            $expression instanceof Cast, $expression instanceof Print_, $expression instanceof Throw_ => $this->leadingMatch($expression->expr),
            $expression instanceof Ternary => $this->leadingMatch($expression->cond),
            $expression instanceof BinaryOp => $this->leadingMatch($this->compilesToCode($expression->left) || $this->isShortCircuit($expression) ? $expression->left : $expression->right),
            $expression instanceof Yield_ && $expression->value instanceof Expr && ! $this->givesKeyCode($expression) => $this->leadingMatch($expression->value),
            $expression instanceof YieldFrom => $this->leadingMatch($expression->expr),
            $expression instanceof AssignOp && $this->isComputedAfterValue($expression) && $this->isCompiledVariable($expression->var) => $this->leadingMatch($expression->expr),
            $expression instanceof Array_ && $expression->items !== [] => $this->leadingItemMatch($expression->items[0]),
            default => null,
        };
    }

    /** The match whose code PHP compiles first in an item of an array (see leadingMatch): in its value, past a key that gives no code. */
    private function leadingItemMatch(ArrayItem $item): ?Match_
    {
        if ($item->key instanceof Expr && $this->compilesToCode($item->key)) {
            return null;
        }

        return $this->leadingMatch($item->value);
    }

    /**
     * `(!(probe) ? null : (expression))`: the probe runs exactly when the expression is evaluated.
     * The expression is the last part PHP compiles, as without the probe: the code PHP compiles after
     * it takes the line PHP is at then, which a warning of that code gives (the comparison of a
     * case, `IS_EQUAL`), where a `null` after it would take that code to the line of the statement.
     */
    private function wrap(int $id, Expr $expression): void
    {
        $this->edits[] = Edit::opening($expression->getStartFilePos(), '(!(' . $this->probeCode($id) . ') ? null : (');
        $this->close($expression->getEndFilePos() + 1, '))');
    }

    /**
     * `(!(probe) ? null : (isset($value) || isset($other) ? $other : Hits::putOffRead('file', 4)))`:
     * as wrap() does around a variable PHP compares another one with, but where neither has a value,
     * its read waits for the comparison (see markReadAfterSubject). It comes first in the statements of
     * the case, or in the body of the arm (`(read ? null : null) ?? (body)`), and only when that
     * comparison led there, not from the case before it.
     */
    private function wrapReadAfterSubject(int $id, Expr $expression): void
    {
        [$subject, $follower, $body] = $this->readAfterSubject[$expression];
        $variable = $this->sourceOf($expression);
        $site = "('{$this->fileId}', {$id})";
        $read = self::HITS . '::isReadPutOff' . $site . ' && ' . $variable;
        $position = $follower->pos + strlen($follower->text);

        $this->edits[] = Edit::opening($expression->getStartFilePos(), '(!(' . $this->probeCode($id) . ') ? null : (isset(' . $this->sourceOf($subject) . ') || isset(' . $variable . ') ? ');
        $this->close($expression->getEndFilePos() + 1, ' : ' . self::HITS . '::putOffRead' . $site . '))');

        if (! $body instanceof Expr) {
            $this->edits[] = Edit::opening($position, ' ' . $read . ';');

            return;
        }

        $this->edits[] = Edit::opening($position, ' (' . $read . ' ? null : null) ?? (');
        $this->close($body->getEndFilePos() + 1, ')');
    }

    /** An expression as written. */
    private function sourceOf(Expr $expression): string
    {
        return substr($this->code, $expression->getStartFilePos(), $expression->getEndFilePos() + 1 - $expression->getStartFilePos());
    }

    /**
     * `(null ?? [expression, probe][0])`: the probe runs right after the expression gives its value,
     * not when it throws. The `??` keeps it a value, as the expression is, which no reference takes:
     * a foreach by reference over an element of a temporary array would not compile. The element is
     * the last part PHP compiles, its key on the line the expression ends: the code PHP compiles after
     * it stays on the line of the code before it, where a `null` after it would take that code to the
     * line of the statement (see wrap). The outermost edit of its node, it closes after the other
     * edits there.
     */
    private function wrapAfter(int $id, Expr $expression): void
    {
        $this->wrapAfterAt($id, $expression, count($this->edits), $this->visitIndex);
    }

    /**
     * The same, with its opening among the edits at an index and its closing in the order of a visit:
     * where the edits stood and the visit index as the traversal entered the expression, for a probe
     * made later that still has to be the outermost edit of the expression.
     */
    private function wrapAfterAt(int $id, Expr $expression, int $index, int $visitIndex): void
    {
        array_splice($this->edits, $index, 0, [Edit::opening($expression->getStartFilePos(), '(null ?? [')]);
        $this->edits[] = Edit::closing($expression->getEndFilePos() + 1, 1 - 2 * $visitIndex, ', ' . $this->probeCode($id) . '][0])');
    }

    /** The echo of the newline a text starts with, `\r\n`, `\n` or `\r`, all of which a closing tag eats. */
    private function leadingNewlineEcho(string $text): string
    {
        if (preg_match('/^\r?\n|^\r/', $text, $newline) !== 1) {
            return '';
        }

        return ' echo "' . addcslashes($newline[0], "\r\n") . '";';
    }

    /**
     * Only an echo statement can start with `<?=`.
     *
     * @phpstan-assert-if-true Echo_ $statement
     */
    private function isShortEcho(Node $statement): bool
    {
        return $this->tokens[$statement->getStartTokenPos()]->id === T_OPEN_TAG_WITH_ECHO;
    }

    /**
     * A branch probe inside an empty body: before its closing brace, after the `{` of a `do` or the
     * `:` of the alternative syntax, after that `:` when the body is a lone `;`, or before the
     * `endif`-like keyword that ends the node. An unbraced lone `;` has nowhere to hold one.
     */
    private function emptyBody(Node $owner): void
    {
        $closingPosition = $this->bodyClosing($owner);
        $closing = $this->tokens[$closingPosition];
        $position = match ($closing->text) {
            '}' => $closing->pos,
            '{', ':' => $closing->pos + 1,
            default => $this->alternativeBodyPosition($closingPosition),
        };

        if ($position === null) {
            return;
        }

        $line = $closing->line;
        $id = $this->probe(new Probe(null, true, $this->currentFunction(), $line, $line));

        // A closing edit, added before the synthetic else of the same if: at the same position, it stays first.
        $this->close($position, $this->probeCode($id) . ';');
    }

    /**
     * The index of the token that closes the body of a node: the brace a `do` opens with, the token
     * before the `elseif` or `else` that follows an `if`, or else the last token of the node.
     */
    private function bodyClosing(Node $owner): int
    {
        if ($owner instanceof Do_) {
            return $this->nextSignificantToken($owner->getStartTokenPos());
        }

        $follower = $owner instanceof If_ ? ($owner->elseifs[0] ?? $owner->else) : null;

        if ($follower instanceof Node) {
            return $this->previousSignificantPosition($follower->getStartTokenPos());
        }

        return $owner->getEndTokenPos();
    }

    /**
     * Where an empty body that ends with a `;` holds its probe, by the token before that `;`: after
     * the `:` that opens a lone `;` in the alternative syntax, before the `endif`, `endwhile`, `endfor`
     * or `endforeach` that ends the node, and nowhere after anything else (an unbraced lone `;`).
     */
    private function alternativeBodyPosition(int $semicolon): ?int
    {
        $token = $this->previousSignificantToken($semicolon);

        if ($token->text === ':') {
            return $token->pos + 1;
        }

        return $token->is([T_ENDIF, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH]) ? $token->pos : null;
    }

    private function nextSignificantToken(int $position): int
    {
        do {
            $position++;
        } while ($this->tokens[$position]->isIgnorable());

        return $position;
    }

    /** The function ends on its closing brace: a body without statements runs only that line. */
    private function closingBraceProbe(Node $function): void
    {
        $line = $function->getEndLine();
        $id = $this->probe(new Probe($line, true, $this->currentFunction(), $line, $line));

        $this->edits[] = Edit::opening($function->getEndFilePos(), $this->probeCode($id) . ';');
    }

    /** Whether the last statement before the `endif` is an if left without an else, braced or not. */
    private function endsWithIfWithoutElse(If_ $node): bool
    {
        $body = $this->lastBody($node);
        $last = $body === [] ? null : $body[array_key_last($body)];

        return $last instanceof If_ && ! $last->else instanceof Else_;
    }

    /**
     * The statements of the last body of an if without else: its own, or those of its last elseif.
     *
     * @return array<Node>
     */
    private function lastBody(If_ $node): array
    {
        return $node->elseifs === [] ? $node->stmts : $node->elseifs[array_key_last($node->elseifs)]->stmts;
    }

    /**
     * The `endif` of an alternative-syntax if, which ends with it after its last statement. An
     * unbraced if whose statement is itself an alternative-syntax if ends together with it, and has
     * none; nor has a braced if, which ends with its `}`, even right after the `endif ?>` of an inner if.
     */
    private function endifToken(If_ $node): ?Token
    {
        $children = [$node->cond, ...$node->stmts, ...$node->elseifs];
        $lastChild = $children[array_key_last($children)];
        $end = $node->getEndTokenPos();

        if ($lastChild->getEndTokenPos() === $end || $this->tokens[$end]->text === '}') {
            return null;
        }

        $token = $this->previousSignificantToken($end);

        return $token->id === T_ENDIF ? $token : null;
    }

    /**
     * `__FILE__` and `__DIR__` stand for the original file, wherever the instrumented copy is loaded
     * from. `__COMPILER_HALT_OFFSET__` is where the data after `__halt_compiler();` starts in the file
     * PHP compiled, the instrumented code, which is longer than the file the code reads the data from:
     * the offset in the original file takes its place. Other nodes stay. Inside a node left alone too,
     * a constant expression above all: the string of the path and the offset are constant expressions.
     * Not inside a node given as other text already, a key PHP folds by its leading integer, which
     * the text takes the place of with all its parts.
     */
    private function replaceFileConstant(Node $node): void
    {
        $text = $this->fileConstantText($node);

        if ($text === null || $this->isInsideReplacedNode($node)) {
            return;
        }

        $this->replace($node, $text);
    }

    /** The text of the original file a constant of the file stands for, if the node is one. */
    private function fileConstantText(Node $node): ?string
    {
        return match (true) {
            $node instanceof File => var_export($this->path, true),
            $node instanceof Dir => var_export(dirname($this->path), true),
            $this->haltOffset !== null && $node instanceof ConstFetch && $node->name->toString() === '__COMPILER_HALT_OFFSET__' => (string) $this->haltOffset,
            default => null,
        };
    }

    /** Whether a node is a part of one given as other text already. */
    private function isInsideReplacedNode(Node $node): bool
    {
        for ($ancestor = $node->getAttribute('parent'); $ancestor instanceof Node; $ancestor = $ancestor->getAttribute('parent')) {
            if (isset($this->replacedNodes[$ancestor])) {
                return true;
            }
        }

        return false;
    }

    /** Gives a node as other text, followed by as many line breaks as the node spans, so the code after it keeps its lines. */
    private function replace(Node $node, string $text): void
    {
        $start = $node->getStartFilePos();
        $lineBreaks = str_repeat("\n", $node->getEndLine() - $node->getStartLine());

        $this->edits[] = Edit::opening($start, $text . $lineBreaks, $node->getEndFilePos() + 1 - $start);
        $this->replacedNodes[$node] = $node;
    }

    /**
     * The lines an expression runs on whenever it is evaluated. Not those of nested functions and
     * classes: all but the first, which the function or the class shares with the code around it (a
     * function on a single line takes none away); the methods of an anonymous class run only when
     * called. Nor those only an operand evaluated on some paths holds, an arm of a ternary or of a
     * match, the right operand of `&&`, `||` or `??`: that operand has probes of its own. Nor those
     * of a concatenation of literals, a value on the line of the token after it (see valueLine). The
     * line PHP is on once it has compiled the expression stays, whichever operand ends there: the
     * function returns on it (see endLine). But an expression that ends with a match has no code past
     * the line PHP compiles the end of the match on, where its `}` stands (see endingMatchLine): the
     * function returns on that line (`RETURN` on the line of the last arm for `fn ($v) => match ($v)
     * {...}`).
     *
     * @return list<int>
     */
    private function ownLines(Expr $expression): array
    {
        $endLine = $this->endingMatchLine($expression) ?? $expression->getEndLine();
        $lines = [];

        foreach ($this->evaluatedLines($expression, [$this->endLine($expression)]) as $line) {
            if ($line <= $endLine) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * The line PHP compiles the end of a match an expression ends with on (see operandEndLine), through a
     * ternary or a short-circuit it is the last operand of. None where the expression ends with
     * anything else, nor with a match without arms.
     */
    private function endingMatchLine(Expr $expression): ?int
    {
        return match (true) {
            $expression instanceof Match_ => $this->operandEndLine($expression),
            $expression instanceof Ternary => $this->endingMatchLine($expression->else),
            $this->isShortCircuit($expression) => $this->endingMatchLine($expression->right),
            default => null,
        };
    }

    /**
     * The lines a node runs on whenever it is evaluated: not those of nested functions and classes but the first,
     * nor those only an operand evaluated on some paths or a concatenation of literals holds, unless a part
     * evaluated whenever the node is starts there, or the line is one of those given.
     *
     * @param list<int> $unconditionalLines
     *
     * @return array<int> in the order of the code
     */
    private function evaluatedLines(Node $node, array $unconditionalLines): array
    {
        $lines = range($node->getStartLine(), $node->getEndLine());
        $nested = new NodeFinder()->find(
            $node,
            static fn (Node $found): bool => $found instanceof Closure || $found instanceof ArrowFunction || $found instanceof ClassLike,
        );

        foreach ($nested as $declaration) {
            $lines = array_diff($lines, array_slice(range($declaration->getStartLine(), $declaration->getEndLine()), 1));
        }

        $codelessLines = [];
        $parts = [];
        $this->collectEvaluationLines($node, false, $codelessLines, $parts);
        $partLines = array_map(fn (Node $part): int => $this->isLiteralConcatenation($part) ? $this->valueLine($part) : $part->getStartLine(), $parts);

        return array_diff($lines, array_diff($codelessLines, [...$unconditionalLines, ...$partLines]));
    }

    /**
     * The lines of the operands evaluated only on some paths and of the concatenations of literals,
     * and the parts evaluated whenever the expression is: a line may hold both. A concatenation of
     * literals is a value on the line of the token after it (see valueLine), where the parser folds
     * it: none of its own lines holds code of it, and the literals it folds are no parts of their own.
     *
     * @param list<int>  $codelessLines
     * @param list<Node> $parts
     */
    private function collectEvaluationLines(Node $node, bool $isConditional, array &$codelessLines, array &$parts): void
    {
        if ($isConditional) {
            $codelessLines = [...$codelessLines, ...range($node->getStartLine(), $node->getEndLine())];

            return;
        }

        $parts[] = $node;

        if ($this->isLiteralConcatenation($node)) {
            $codelessLines = [...$codelessLines, ...range($node->getStartLine(), $node->getEndLine())];

            return;
        }

        if ($node instanceof FunctionLike || $node instanceof ClassLike) {
            return;
        }

        foreach ($node->getSubNodeNames() as $name) {
            $child = $node->{$name};

            foreach (is_array($child) ? $child : [$child] as $item) {
                if ($item instanceof Node) {
                    $this->collectEvaluationLines($item, $this->isConditionalOperand($node, $name), $codelessLines, $parts);
                }
            }
        }
    }

    /** Whether PHP evaluates a part of a node only on some paths: an arm of a ternary or a match, the right operand of a short-circuit. */
    private function isConditionalOperand(Node $node, string $part): bool
    {
        return match (true) {
            $node instanceof Ternary => $part !== 'cond',
            $node instanceof Match_ => $part === 'arms',
            default => $this->isShortCircuit($node) && $part === 'right',
        };
    }

    private function probe(Probe $probe): int
    {
        if ($probe->line !== null) {
            $this->probedLines[$probe->line] = $probe->line;
        }

        return $this->unlistedProbe($probe);
    }

    /**
     * A probe whose line is left out of those probed for the code around it (see probedLines). In
     * code PHP can reach no path to, it has no lines (see markUnreachable), though its line counts
     * as probed there, so the code there gets the same probes as elsewhere.
     */
    private function unlistedProbe(Probe $probe): int
    {
        $id = $this->nextProbeId++;
        $this->probes[$id] = $this->unreachableCode instanceof Node ? $this->withoutLines($probe) : $probe;

        return $id;
    }

    private function probeCode(int $id): string
    {
        if ($this->scope['local']) {
            return '$__sonda[' . $id . ']=1';
        }

        return self::HITS . '::$current[\'' . $this->fileId . "'][" . $id . ']=1';
    }

    private function currentFunction(): string
    {
        return $this->scope['name'];
    }

    /** Closing edits of nodes visited later (inner ones) go first; those of one node in the order they come. */
    private function close(int $position, string $text): void
    {
        $this->edits[] = Edit::closing($position, -2 * $this->visitIndex, $text);
    }

    private function previousSignificantToken(int $position): Token
    {
        return $this->tokens[$this->previousSignificantPosition($position)];
    }

    /** Skips whitespace, comments and `?>`, which in templates sits between a brace and the HTML it opens. */
    private function previousSignificantPosition(int $position): int
    {
        do {
            $position--;
        } while ($this->tokens[$position]->isIgnorable() || $this->tokens[$position]->id === T_CLOSE_TAG);

        return $position;
    }

    /**
     * Statements that can have a probe before them: declarations, `use`, `declare` and comments
     * cannot, nor a `__halt_compiler()` the file does not return on.
     *
     * @param array<Node> $statements
     *
     * @return list<Node>
     */
    private function instrumentable(array $statements): array
    {
        $instrumentable = [];

        foreach ($statements as $statement) {
            if ($statement instanceof Nop || $statement instanceof Namespace_ || $statement instanceof Declare_
                || $statement instanceof Use_ || $statement instanceof GroupUse
                || $statement instanceof ClassLike || $statement instanceof Function_ || $statement instanceof Const_
                || $this->isHaltReturningAfter($statement)) {
                continue;
            }

            // A shebang is dropped by PHP only as the very first bytes: a probe before it would print it.
            // In a file that starts with `#!`, the statement at offset 0 is that shebang, as inline HTML.
            if ($statement->getStartFilePos() === 0 && str_starts_with($this->code, '#!')) {
                continue;
            }

            $instrumentable[] = $statement;
        }

        return $instrumentable;
    }

    /**
     * A statement PHP compiles to no code of its own, whose line it never runs: an expression
     * statement of a variable of the function, a value it folds, `(void)` over either (`$c;`,
     * `[1, 2];`, `-1;`, `PHP_INT_MAX;`), a block, whose braces hold none (`{}`, `{ $c; }`): the
     * code of what it holds counts on the lines of its statements, and a label, a place a `goto`
     * jumps to, past the probe before it (`end:` alone in `<?php end: ?>`).
     */
    private function givesNoCode(Node $statement): bool
    {
        return $statement instanceof Block || $statement instanceof Label || $statement instanceof Expression && $this->compilesToNothing($statement->expr);
    }

    /**
     * Whether statements hold no code PHP compiles: none at all, or only statements that give none
     * (see givesNoCode), through the blocks that hold them (`{ {} }`, `{ { $c; } }`).
     *
     * @param list<Node> $statements
     */
    private function holdsNoCode(array $statements): bool
    {
        return array_all($statements, fn (Node $statement): bool => $statement instanceof Block ? $this->holdsNoCode($this->instrumentable($statement->stmts)) : $this->givesNoCode($statement));
    }

    private function compilesToNothing(Expr $expression): bool
    {
        if ($expression instanceof Void_) {
            return $this->compilesToNothing($expression->expr);
        }

        return $this->isCompiledVariable($expression) || $this->conditionFolding()->foldsInCode($expression);
    }

    /**
     * A `__halt_compiler()` the file returns after. The file returns where PHP stops reading it: on
     * the `;` or `?>` that ends `__halt_compiler()`, or on the next line when the `?>` eats the
     * newline after it. php-code-coverage counts the lines of the statement, which run only in the
     * first case; in the second, no line of it runs.
     */
    private function isHaltReturningAfter(Node $statement): bool
    {
        return $statement instanceof HaltCompiler && preg_match('/[\r\n]$/', $this->tokens[$statement->getEndTokenPos()]->text) === 1;
    }

    /**
     * Livewire wraps every `@if`, `@unless` and `@foreach` of a compiled view in
     * `if (ExtendBlade::isRenderingLivewireComponent()): ... endif;`, which only prints markers and
     * tracks loops. Its outcome depends on how the view is rendered, not on the template: probing it
     * would give each directive a branch that no test can take. It is left alone, body included.
     */
    private function isLivewireGuard(Node $node): bool
    {
        return $node instanceof If_
            && $node->elseifs === [] && ! $node->else instanceof Else_
            && $node->cond instanceof StaticCall
            && $node->cond->class instanceof Name && $node->cond->class->toString() === self::LIVEWIRE_EXTEND_BLADE
            && $node->cond->name instanceof Identifier && $node->cond->name->toString() === 'isRenderingLivewireComponent';
    }

    /**
     * A condition Blade writes around the template, whose outcome depends on how the view is rendered
     * and not on the template: the save and restore of `$component`, `$attributes` and `$message`
     * around a component tag or `@error`, `$component->shouldRender()`, and the checks `@props` and
     * `@aware` make on `$__key` and the other variables Blade names with two underscores.
     */
    private function isBladeCondition(Expr $condition): bool
    {
        if (! $this->view) {
            return false;
        }

        return match (true) {
            $condition instanceof BooleanAnd => $this->isBladeCondition($condition->left) && $this->isBladeCondition($condition->right),
            $condition instanceof Isset_ => array_all($condition->vars, fn (Expr $variable): bool => $this->isBladeSaved($variable)),
            $condition instanceof Instanceof_ => $condition->expr instanceof Variable && $condition->expr->name === 'attributes',
            $condition instanceof MethodCall => $condition->var instanceof Variable && $condition->var->name === 'component'
                && $condition->name instanceof Identifier && $condition->name->toString() === 'shouldRender',
            $condition instanceof FuncCall => $condition->args !== [] && array_all($condition->getArgs(), fn (Arg $argument): bool => $this->isBladeVariable($argument->value)),
            default => false,
        };
    }

    /** Livewire's compiled component tag clears its temporary slots after mounting. */
    private function isLivewireSlotCleanup(If_ $node): bool
    {
        return $this->view
            && $node->elseifs === [] && ! $node->else instanceof Else_
            && $node->cond instanceof Isset_ && count($node->cond->vars) === 1
            && $node->cond->vars[0] instanceof Variable && $node->cond->vars[0]->name === '__slots'
            && count($node->stmts) === 1 && $node->stmts[0] instanceof Unset_
            && count($node->stmts[0]->vars) === 1
            && $node->stmts[0]->vars[0] instanceof Variable && $node->stmts[0]->vars[0]->name === '__slots';
    }

    /** `$component`, `$attributes` and `$message`, which Blade saves and restores, and their saved copies. */
    private function isBladeSaved(Expr $variable): bool
    {
        return $variable instanceof Variable && is_string($variable->name)
            && (in_array($variable->name, ['component', 'attributes', 'message'], true) || preg_match('/^__(component|attributes|message)Original/', $variable->name) === 1);
    }

    /** A variable Blade names with two underscores, `$$__key` included, or an element of one. */
    private function isBladeVariable(Expr $expression): bool
    {
        if ($expression instanceof ArrayDimFetch) {
            return $this->isBladeVariable($expression->var);
        }

        if (! $expression instanceof Variable) {
            return false;
        }

        return is_string($expression->name) ? str_starts_with($expression->name, '__') : $this->isBladeVariable($expression->name);
    }

    /**
     * The defaults Blade fills in: `$$__key ?? $__value` in `@props`, `$__key ??= ...` in `@livewire`,
     * `$__errorArgs[1] ?? 'default'` in `@error`, and `$attributes ??= new ComponentAttributeBag`.
     */
    private function isBladeDefault(Node $node): bool
    {
        if (! $this->view) {
            return false;
        }

        if ($node instanceof Coalesce) {
            return $this->isBladeVariable($node->left);
        }

        if ($node instanceof CoalesceAssignment) {
            return $this->isBladeVariable($node->var) || ($node->var instanceof Variable && $node->var->name === 'attributes' && $node->expr instanceof New_);
        }

        return false;
    }

    /** The loops `@props` and `@aware` run over the attributes, as `$__key => $__value`. */
    private function isBladeLoop(Foreach_ $node): bool
    {
        return $this->view && $node->keyVar instanceof Variable && $node->keyVar->name === '__key'
            && $node->valueVar instanceof Variable && $node->valueVar->name === '__value';
    }

    /** Constant-expression contexts: probes are not valid there. */
    private function isConstantContext(Node $node): bool
    {
        return $node instanceof PropertyItem || $node instanceof NodeConstant || $node instanceof AttributeGroup || $node instanceof EnumCase;
    }

    /**
     * Whether an expression is an operand of a short-circuit PHP folds to a value while it compiles
     * it (`true || $x`, `PHP_INT_SIZE === 8 && 1`): it compiles neither operand to code of its own.
     */
    private function isFoldedOperand(Expr $expression): bool
    {
        /** @var Node $parent a probed expression is part of another node */
        $parent = $expression->getAttribute('parent');

        return $this->isShortCircuit($parent) && $this->conditionFolding()->foldsInCode($parent);
    }

    /** @phpstan-assert-if-true BooleanAnd|BooleanOr|LogicalAnd|LogicalOr|Coalesce $node */
    private function isShortCircuit(Node $node): bool
    {
        return $node instanceof BooleanAnd || $node instanceof BooleanOr
            || $node instanceof LogicalAnd || $node instanceof LogicalOr
            || $node instanceof Coalesce;
    }
}
