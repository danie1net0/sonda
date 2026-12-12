<?php

declare(strict_types=1);

use PHPUnit\Runner\Version;
use Sonda\Cli\SystemProcessRunner;

/**
 * Runs tools/mutation-scope.php, and gives its exit code, its output and its error output.
 *
 * @param list<string> $arguments
 *
 * @return array{0: int, 1: string, 2: string}
 */
function mutationScope(array $arguments): array
{
    // proc_open() takes a file, not a stream in memory.
    $output = tmpfile();
    $error = tmpfile();
    $status = new SystemProcessRunner(STDIN, $output, $error)->run([PHP_BINARY, 'tools/mutation-scope.php', ...$arguments], [], dirname(__DIR__, 2));

    $result = [];
    $result[] = $status;
    $result[] = streamContents($output);
    $result[] = streamContents($error);

    return $result;
}

/**
 * The files the installed PHPUnit leaves out, and the table of every version.
 *
 * @return array{0: list<string>, 1: array<int, list<string>>}
 */
function leftOutHere(): array
{
    /** @var array<int, list<string>> $leftOut */
    $leftOut = require dirname(__DIR__, 2) . '/tools/files-left-out-by-phpunit-version.php';

    $result = [];
    $result[] = $leftOut[Version::majorVersionNumber()];
    $result[] = $leftOut;

    return $result;
}

it('leaves out of the analysis and the coverage the files of the installed PHPUnit, and keeps a file for every version', function (): void {
    [$here, $leftOut] = leftOutHere();
    $files = array_merge(...array_values($leftOut));

    expect(require dirname(__DIR__, 2) . '/tools/files-of-other-coverage-versions.php')->toBe($here)
        ->and(array_keys($leftOut))->toBe([11, 12, 13])
        ->and(array_filter($files, static fn (string $file): bool => ! is_file(dirname(__DIR__, 2) . '/' . $file)))->toBe([])
        // A file every version leaves out would never be mutated.
        ->and(array_intersect(...array_values($leftOut)))->toBe([]);
});

it('keeps the files the installed PHPUnit measures, and refuses the others with the version to mutate them on', function (): void {
    [$here] = leftOutHere();
    $version = Version::majorVersionNumber();

    [$status, $output, $error] = mutationScope(['refuse', 'src/Edit.php', $here[0], 'src/Probe.php']);

    expect($status)->toBe(1)
        ->and($output)->toBe("src/Edit.php\nsrc/Probe.php\n")
        ->and($error)->toStartWith("PHPUnit {$version} does not measure {$here[0]}, and would give it no mutant: mutate it with PHPUnit ")
        ->toEndWith(" installed, as the mutation job of the CI for that version does.\n")
        ->not->toContain("PHPUnit {$version} installed");
});

it('refuses nothing when the installed PHPUnit measures every file', function (): void {
    expect(mutationScope(['refuse', 'src/Edit.php']))->toBe([0, "src/Edit.php\n", '']);
});

it('leaves the files the installed PHPUnit does not measure to the mutation jobs of the other versions', function (): void {
    [$here] = leftOutHere();
    $version = Version::majorVersionNumber();

    [$status, $output, $error] = mutationScope(['skip', $here[0], 'src/Edit.php', $here[1]]);

    expect($status)->toBe(0)
        ->and($output)->toBe("src/Edit.php\n")
        ->and(explode("\n", $error))->toHaveCount(3)
        ->and($error)->toStartWith('Left to the mutation job of PHPUnit ')
        ->toContain(", as PHPUnit {$version} does not measure it: {$here[0]}\n")
        ->toEndWith(", as PHPUnit {$version} does not measure it: {$here[1]}\n");
});

it('names the files that a mutation of the whole of src/ leaves out here, each with the versions that measure it', function (): void {
    $compatibility = 'src/Report/Compat/';
    $measuredBy = [];
    $measuredBy[11] = [$compatibility . 'V12CoverageApi.php' => '12', $compatibility . 'V14CoverageApi.php' => '13', $compatibility . 'ObjectCoverageData.php' => '12 or 13', 'src/Report/ViewSourceAnalyser.php' => '12 or 13', 'src/PhpUnit/StartRetriedTestSubscriber.php' => '13', 'src/PhpUnit/FinishRetriedTestSubscriber.php' => '13', 'src/PhpUnit/CoverageTargetingOption.php' => '13'];
    $measuredBy[12] = [$compatibility . 'V11CoverageApi.php' => '11', $compatibility . 'V11ViewFileAnalyser.php' => '11', $compatibility . 'V14CoverageApi.php' => '13', 'src/PhpUnit/StartRetriedTestSubscriber.php' => '13', 'src/PhpUnit/FinishRetriedTestSubscriber.php' => '13', 'src/PhpUnit/CoverageTargetingOption.php' => '13'];
    $measuredBy[13] = [$compatibility . 'V11CoverageApi.php' => '11', $compatibility . 'V11ViewFileAnalyser.php' => '11', $compatibility . 'V12CoverageApi.php' => '12', $compatibility . 'Coverage12AndOlder.php' => '11 or 12', 'src/PhpUnit/NoCoverageTargetingOption.php' => '11 or 12'];
    $version = Version::majorVersionNumber();
    $expected = '';

    foreach ($measuredBy[$version] as $file => $versions) {
        $expected .= "Not mutated here, as PHPUnit {$version} does not measure it (mutate it with PHPUnit {$versions} installed): {$file}\n";
    }

    [$status, , $error] = mutationScope(['everything']);

    expect($status)->toBe(0)
        ->and($error)->toBe($expected);
});

it('lists, for the shards of a mutation of the whole of src/, every file of src/ the installed PHPUnit measures', function (): void {
    [$here] = leftOutHere();
    $root = dirname(__DIR__, 2);
    $listed = [];
    exec('git -C ' . escapeshellarg($root) . ' ls-files --cached --others --exclude-standard -- src', $listed);
    $expected = array_values(array_filter($listed, static fn (string $file): bool => str_ends_with($file, '.php') && ! in_array($file, $here, true)));
    sort($expected);

    [$status, $output] = mutationScope(['everything']);

    expect($status)->toBe(0)
        ->and($output)->toBe(implode('', array_map(static fn (string $file): string => "{$file}\n", $expected)))
        ->toContain("src/Edit.php\n")
        ->not->toContain($here[0]);
});

it('fails on a mode it does not know', function (): void {
    $usage = "usage: php tools/mutation-scope.php refuse|skip [file...], or php tools/mutation-scope.php everything\n";

    expect(mutationScope(['bogus', 'src/Edit.php']))->toBe([2, '', $usage])
        ->and(mutationScope([]))->toBe([2, '', $usage]);
});
