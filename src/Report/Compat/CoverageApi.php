<?php

declare(strict_types=1);

namespace Sonda\Report\Compat;

use Closure;
use Sonda\Report\CoverageDriver;
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData;
use SebastianBergmann\CodeCoverage\Node\File;

/**
 * What differs between php-code-coverage 11 (PHPUnit 11, Pest 3), 12 (PHPUnit 12, Pest 4) and 14
 * (PHPUnit 13, Pest 5) in the parts sonda builds its reports from: the static analyser and how a
 * report gets it, the processed branch data, which 12 and 14 keep in objects and 11 in arrays, the
 * tests of a line or a branch, which 14 keeps as indexes, the code units of a report node and the
 * writer of `.cov` files.
 *
 * @phpstan-type Branch array{op_start: int, op_end: int, line_start: int, line_end: int, hit: array<mixed>, out: array<int, int>, out_hit: array<int, int<0, max>>}
 */
interface CoverageApi
{
    /**
     * The file analyser to give php-code-coverage, which reads each view through its analysis copy.
     *
     * @param array<string, string> $copies view path => analysis copy
     */
    public function analyser(array $copies): object;

    /** Makes a report count branches and paths, which sonda's driver reports for every file. */
    public function enableBranches(CodeCoverage $coverage, CoverageDriver $driver): void;

    /** Makes a report analyse its files with the analyser analyser() gave, in place of its own. */
    public function useAnalyser(CodeCoverage $coverage, object $analyser): void;

    /**
     * The executable lines of a file, each with the block php-code-coverage marks executed together.
     *
     * @return array<int, int> line => block
     */
    public function executableLines(object $analyser, string $file): array;

    /**
     * Turns lists of test ids into the tests of a line or a branch, of the kind php-code-coverage
     * keeps in the data: every test the lists name must be among the given tests.
     *
     * @param array<string, mixed> $tests every test the lists will name, by its id
     *
     * @return Closure(list<string>): array<mixed>
     */
    public function testHits(ProcessedCodeCoverageData $data, array $tests): Closure;

    /**
     * The tests of a template line with those of one more of its compiled lines, each test once.
     * php-code-coverage 14 marks an unreachable compiled line (code after a return) not
     * executable, null: it adds nothing, and the template line stays null only while all its
     * compiled lines are.
     *
     * @param array<mixed>|null $templateTests the tests of a line, of the kind php-code-coverage keeps; null while no compiled line of it is executable
     * @param array<mixed>|null $compiledTests null for a line not executable
     *
     * @return array<mixed>|null
     */
    public function mergedHits(?array $templateTests, ?array $compiledTests): ?array;

    /**
     * Whether a test ran a line. php-code-coverage 14 marks an unreachable line (code after a
     * return) not executable, null, whatever sonda's raw data says: no test ran it.
     *
     * @param array<mixed>|null $tests the tests of the line, of the kind php-code-coverage keeps
     */
    public function ranByATest(?array $tests): bool;

    /**
     * The branches of the processed data of a function.
     *
     * @return array<int, Branch> by branch id
     */
    public function branches(mixed $function): array;

    /**
     * The processed data of a function with other branches, of the kind php-code-coverage keeps.
     *
     * @param array<int, Branch> $branches
     */
    public function withBranches(mixed $function, array $branches): mixed;

    /**
     * Puts the processed data of the functions back into the data of a report.
     *
     * @param array<string, array<string, mixed>> $functions by file and function, of the kind withBranches() gives
     */
    public function setFunctionCoverage(ProcessedCodeCoverageData $data, array $functions): void;

    /**
     * The functions and the methods of classes and traits a report node counts, with their spans:
     * `Class->method` for methods, the functions by name.
     *
     * @return array<string, array{0: int, 1: int}> name => [first line, last line]
     */
    public function functionSpans(File $node): array;

    /**
     * What the HTML, Clover and Cobertura writers of php-code-coverage take: the coverage itself in
     * 11 and 12, the tree of its report in 14.
     */
    public function reportInput(CodeCoverage $coverage): object;

    /** Writes a report as a `.cov` file, which every report format of php-code-coverage can read. */
    public function writeCoverageFile(CodeCoverage $coverage, string $file): void;
}
