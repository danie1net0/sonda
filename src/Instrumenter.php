<?php

declare(strict_types=1);

namespace Sonda;

use PhpParser\{Node, NodeTraverser, Parser, ParserFactory};
use PhpParser\ErrorHandler\Collecting;
use PhpParser\NodeVisitor\NameResolver;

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
     * @param string $path      what `__FILE__` and `__DIR__` in the code stand for
     * @param string $mainScope the function name of the file-level code (see InstrumentingVisitor)
     */
    public function instrumentCode(string $code, string $path, string $fileId, string $mainScope = '{main}'): InstrumentationResult
    {
        // The parser of the factory throws on code that does not parse: it never gives null.
        /** @var array<Node> $ast */
        $ast = $this->parser->parse($code);
        // The names the conditions of a switch or a match fold by, as PHP resolves them: in attributes,
        // the nodes as written. A name PHP refuses, such as an import of a name in use, fails the file
        // when it is compiled, not here.
        new NodeTraverser(new NameResolver(new Collecting(), ['replaceNodes' => false]))->traverse($ast);

        $visitor = new InstrumentingVisitor($this->parser->getTokens(), $code, $fileId, $path, $this->strict, $this->fast, $mainScope);
        $visitor->instrumentTopLevel($ast);
        new NodeTraverser($visitor)->traverse($ast);

        return new InstrumentationResult(SourceEditor::apply($code, $visitor->edits()), $visitor->probes());
    }

    /** Changes whenever the instrumented output could change: part of the cache key of instrumented files. */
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
        $sources[] = __DIR__ . '/Blade/LineMap.php';
        $sources[] = __DIR__ . '/Blade/ViewInstrumenter.php';

        return $sources;
    }

    private function hashSources(): string
    {
        $contents = '';

        foreach (self::sources() as $source) {
            $contents .= Filesystem::read($source);
        }

        return sha1($contents . (int) $this->strict . (int) $this->fast);
    }
}
