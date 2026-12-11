<?php

declare(strict_types=1);

use Sonda\Report\CoverageDriver;
use Sonda\Report\Compat\{CoverageApi, ObjectCoverageData, V14CoverageApi};
use SebastianBergmann\CodeCoverage\{CodeCoverage, Filter};
use SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData;
use SebastianBergmann\CodeCoverage\Node\Directory;
use SebastianBergmann\CodeCoverage\Serialization\Unserializer;
use SebastianBergmann\CodeCoverage\StaticAnalysis\Registry;

beforeEach(function (): void {
    if (! onCoverage14()) {
        $this->markTestSkipped('php-code-coverage 14 only');
    }

    $this->analysersBefore = new ReflectionProperty(Registry::class, 'analysers')->getValue();
});

afterEach(function (): void {
    if (! onCoverage14()) {
        return;
    }

    new ReflectionProperty(Registry::class, 'analysers')->setValue(null, $this->analysersBefore);
});

it('speaks to php-code-coverage 14 through its objects', function (): void {
    expect(V14CoverageApi::class)->toImplement(CoverageApi::class)
        ->and(class_uses(V14CoverageApi::class))->toBe([ObjectCoverageData::class => ObjectCoverageData::class]);
});

it('puts the analyser in the registry, where the report asks for it', function (): void {
    $api = new V14CoverageApi();
    $analyser = $api->analyser([]);
    $coverage = new CodeCoverage(new CoverageDriver(), new Filter());

    $api->useAnalyser($coverage, $analyser);

    expect(reportAnalyser($coverage))->toBe($analyser);
});

it('puts the analyser where a report with other settings asks for it, not where one with the usual settings does', function (): void {
    $api = new V14CoverageApi();
    $analyser = $api->analyser([]);
    $coverage = new CodeCoverage(new CoverageDriver(), new Filter());
    $coverage->disableAnnotationsForIgnoringCode();

    $api->useAnalyser($coverage, $analyser);

    expect(reportAnalyser($coverage))->toBe($analyser)
        ->and(reportAnalyser(new CodeCoverage(new CoverageDriver(), new Filter())))->not->toBe($analyser);
});

it('keeps the analysers the registry holds for reports with other settings', function (): void {
    $other = new CodeCoverage(new CoverageDriver(), new Filter());
    $other->ignoreDeprecatedCode();

    $otherAnalyser = reportAnalyser($other);
    $api = new V14CoverageApi();
    $analyser = $api->analyser([]);

    $api->useAnalyser(new CodeCoverage(new CoverageDriver(), new Filter()), $analyser);

    expect(reportAnalyser($other))->toBe($otherAnalyser)
        ->and($otherAnalyser)->not->toBe($analyser);
});

it('keeps the tests of a line or a branch as indexes of the data, adding the tests it lacks', function (): void {
    $data = new ProcessedCodeCoverageData();
    $data->setTestIds([0 => 'sonda']);

    $hits = new V14CoverageApi()->testHits($data, ['A::a' => [], 'sonda' => [], 'B::b' => []]);

    expect($hits(['B::b', 'sonda']))->toBe([2 => 1, 0 => 1])
        ->and($hits([]))->toBe([])
        ->and($data->testIds())->toBe([0 => 'sonda', 1 => 'A::a', 2 => 'B::b']);
});

it('starts the indexes at zero in data without tests', function (): void {
    $data = new ProcessedCodeCoverageData();

    $hits = new V14CoverageApi()->testHits($data, ['A::a' => []]);

    expect($hits(['A::a']))->toBe([0 => 1])
        ->and($data->testIds())->toBe([0 => 'A::a']);
});

it('names each test of two merged lines once', function (): void {
    expect(new V14CoverageApi()->mergedHits([0 => 1, 1 => 1], [1 => 1, 2 => 1]))->toBe([0 => 1, 1 => 1, 2 => 1]);
});

it('merges a compiled line into a template line, where a line not executable adds nothing', function (?array $templateTests, ?array $compiledTests, ?array $merged): void {
    expect(new V14CoverageApi()->mergedHits($templateTests, $compiledTests))->toBe($merged);
})->with([
    'the first executable compiled line' => [null, [2 => 1], [2 => 1]],
    'a first compiled line not executable' => [null, null, null],
    'a compiled line not executable after one that is' => [[0 => 1], null, [0 => 1]],
    'a compiled line no test ran' => [null, [], []],
]);

it('tells a line a test ran from one none ran or none can run', function (?array $tests, bool $ran): void {
    expect(new V14CoverageApi()->ranByATest($tests))->toBe($ran);
})->with([
    'ran' => [[0 => 1], true],
    'not run' => [[], false],
    'unreachable' => [null, false],
]);

it('hands the tree of the report to the report writers', function (): void {
    expect(new V14CoverageApi()->reportInput(new CodeCoverage(new CoverageDriver(), new Filter())))->toBeInstanceOf(Directory::class);
});

it('writes a .cov file with the serializer of php-code-coverage 14', function (): void {
    $file = TemporaryDirectory::create() . '/coverage.cov';

    new V14CoverageApi()->writeCoverageFile(new CodeCoverage(new CoverageDriver(), new Filter()), $file);

    expect(new Unserializer()->unserialize($file)['codeCoverage'])->toBeInstanceOf(ProcessedCodeCoverageData::class);
});

/** The analyser a report analyses its files with: the one the registry holds under the report's key. */
function reportAnalyser(CodeCoverage $coverage): object
{
    return new ReflectionMethod(CodeCoverage::class, 'analyser')->invoke($coverage);
}
