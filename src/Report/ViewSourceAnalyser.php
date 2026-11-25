<?php

declare(strict_types=1);

namespace Sonda\Report;

use ReflectionClass;
use Sonda\Filesystem;
use Sonda\Blade\TemplateLinesOfCode;
use SebastianBergmann\CodeCoverage\StaticAnalysis\{AnalysisResult, LinesOfCode, SourceAnalyser};

/**
 * Analyses a Blade view by the analysis copy of its compiled code: the template itself is not
 * PHP, and the copy declares the function `view` that the report counts the branches of. Its
 * lines of code are those of the template, which the report shows, not those of the copy.
 */
final readonly class ViewSourceAnalyser implements SourceAnalyser
{
    /** @param array<string, string> $copies view path => path of its analysis copy */
    public function __construct(private array $copies, private SourceAnalyser $analyser)
    {
    }

    public function analyse(string $sourceCodeFile, string $sourceCode, bool $useAnnotationsForIgnoringCode, bool $ignoreDeprecatedCode): AnalysisResult
    {
        if (! isset($this->copies[$sourceCodeFile])) {
            return $this->analyser->analyse($sourceCodeFile, $sourceCode, $useAnnotationsForIgnoringCode, $ignoreDeprecatedCode);
        }

        $copy = $this->analyser->analyse($sourceCodeFile, Filesystem::read($this->copies[$sourceCodeFile]), $useAnnotationsForIgnoringCode, $ignoreDeprecatedCode);
        $lines = TemplateLinesOfCode::of($sourceCode);

        return $this->withLinesOfCode($copy, new LinesOfCode($lines['linesOfCode'], $lines['commentLinesOfCode'], $lines['nonCommentLinesOfCode']));
    }

    /**
     * The analysis given with other lines of code. php-code-coverage 12 and 14 build it from other
     * arguments, but keep the lines of code in the same property: the copy takes that one and the
     * others as they are.
     */
    private function withLinesOfCode(AnalysisResult $analysis, LinesOfCode $linesOfCode): AnalysisResult
    {
        $class = new ReflectionClass(AnalysisResult::class);
        $copy = $class->newInstanceWithoutConstructor();
        $class->getProperty('linesOfCode')->setValue($copy, $linesOfCode);

        foreach ($class->getProperties() as $property) {
            if ($property->isInitialized($copy)) {
                continue;
            }

            $property->setValue($copy, $property->getValue($analysis));
        }

        return $copy;
    }
}
