<?php

declare(strict_types=1);

namespace Sonda;

use PhpParser\{Error, Node, NodeFinder, NodeTraverser, Parser, ParserFactory};
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Ternary;
use PhpParser\NodeVisitor\{NameResolver, ParentConnectingVisitor};

use function implode;

/**
 * Source-level instrumenter: inserts probe text, which holds no newline, at byte offsets of the
 * original source and takes none of its newlines away, so line numbers never move.
 */
final readonly class Instrumenter
{
    private Parser $parser;

    /** The hash of the sources and the mode, read once: a cache key needs it for every file loaded. */
    private string $fingerprint;

    /**
     * @param bool $strict every `if` needs both outcomes tested: an `else` is synthesized when missing
     * @param bool $fast   bind a local reference once per call, so each probe is a single assignment
     */
    public function __construct(
        private bool $strict = false,
        private bool $fast = false,
    ) {
        $this->parser = new ParserFactory()->createForHostVersion();
        $this->fingerprint = $this->hashSources();
    }

    public function instrument(string $path, string $fileId): InstrumentationResult
    {
        return $this->instrumentCode(Filesystem::read($path), $path, $fileId);
    }

    /**
     * @param string          $path            what `__FILE__` and `__DIR__` in the code stand for
     * @param string          $mainScope       the function name of the file-level code (see InstrumentingVisitor)
     * @param array<int, int> $doubledNewlines in a view, the lines Blade starts with a newline of its own, each keyed by itself (see InstrumentingVisitor)
     */
    public function instrumentCode(string $code, string $path, string $fileId, string $mainScope = '{main}', array $doubledNewlines = []): InstrumentationResult
    {
        // The parser of the factory throws on code that does not parse: it never gives null.
        /** @var array<Node> $ast */
        $ast = $this->parser->parse($code);
        $this->refuseUnparenthesizedTernaries($ast);
        // The names the conditions of a switch or a match fold by, as PHP resolves them: in attributes,
        // the nodes as written. A name PHP refuses, such as an import of a name in use, fails the file
        // when it is compiled, not here. The parent of each node, in an attribute too, tells the
        // expression a match is part of.
        new NodeTraverser(new NameResolver(new Collecting(), ['replaceNodes' => false]), new ParentConnectingVisitor())->traverse($ast);

        $visitor = new InstrumentingVisitor($this->parser->getTokens(), $code, $fileId, $path, $this->strict, $this->fast, $mainScope, $doubledNewlines);
        $visitor->instrumentTopLevel($ast);
        new NodeTraverser($visitor)->traverse($ast);

        return new InstrumentationResult(SourceEditor::apply($code, $visitor->edits()), $visitor->probes());
    }

    /** Changes whenever the instrumented output could change, with the PHP that runs too: part of the cache key of instrumented files and views. */
    public function fingerprint(): string
    {
        return $this->fingerprint;
    }

    /**
     * The files whose code decides the instrumented output, the probe maps, and for a view its line
     * map and analysis copy: every class of Sonda they use but Hits, which the output calls without
     * shaping it, and Filesystem and InstrumentationResult, which only read and carry.
     *
     * @return list<string>
     */
    public static function sources(): array
    {
        $sources = [];
        $sources[] = __FILE__;
        $sources[] = __DIR__ . '/InstrumentingVisitor.php';
        $sources[] = __DIR__ . '/ConditionFolding.php';
        $sources[] = __DIR__ . '/SourceEditor.php';
        $sources[] = __DIR__ . '/Edit.php';
        $sources[] = __DIR__ . '/Probe.php';
        $sources[] = __DIR__ . '/Pattern.php';
        $sources[] = __DIR__ . '/Blade/AnalysisCopy.php';
        $sources[] = __DIR__ . '/Blade/DoubledNewlines.php';
        $sources[] = __DIR__ . '/Blade/LineMap.php';
        $sources[] = __DIR__ . '/Blade/RawBlock.php';
        $sources[] = __DIR__ . '/Blade/ViewInstrumenter.php';

        return $sources;
    }

    private function hashSources(): string
    {
        $contents = '';

        foreach (self::sources() as $source) {
            $contents .= Filesystem::read($source);
        }

        return sha1($contents . (int) $this->strict . (int) $this->fast . $this->php());
    }

    /**
     * The PHP the output is made for: its version, which decides what the parser takes and what PHP
     * folds while compiling (a cast from 8.5 on, see ConditionFolding), and its extensions, whose
     * functions and constants decide how a value is sent to a call and what folds (see
     * InstrumentingVisitor::isSentByValue and ConditionFolding::isFoldedConstant), in the order of
     * their names: a copy made for another PHP is not used.
     */
    private function php(): string
    {
        $extensions = get_loaded_extensions();
        sort($extensions);

        return PHP_VERSION_ID . ':' . implode(',', $extensions);
    }

    /**
     * php-parser takes a ternary right inside the condition of another one, without parentheses,
     * which PHP refuses to compile unless both are short: the copy must not run where the file does
     * not, and a probe around the inner one would give it parentheses. It fails as code that does not
     * parse does, and the file is left to PHP, which gives its own error.
     *
     * @param array<Node> $ast
     *
     * @throws Error
     */
    private function refuseUnparenthesizedTernaries(array $ast): void
    {
        foreach (new NodeFinder()->findInstanceOf($ast, Ternary::class) as $ternary) {
            if ($this->isUnparenthesizedNesting($ternary)) {
                throw new Error('Unparenthesized nested ternary operators are not supported', $ternary->getAttributes());
            }
        }
    }

    /**
     * A ternary right in the condition of another, without parentheses, unless both are short: one
     * in parentheses starts past the ternary around it, which starts on them.
     */
    private function isUnparenthesizedNesting(Ternary $ternary): bool
    {
        return $ternary->cond instanceof Ternary
            && $ternary->cond->getStartTokenPos() === $ternary->getStartTokenPos()
            && ($ternary->if instanceof Expr || $ternary->cond->if instanceof Expr);
    }
}
