<?php

declare(strict_types=1);

use Sonda\Cli\SystemProcessRunner;

/**
 * The arguments that tools/mutation-pest.php hands to Pest, and the memory_limit it runs it with, taken by a Pest
 * that only prints them.
 *
 * @param list<string> $command     what runs the tool: the command before its path
 * @param list<string> $arguments
 *
 * @return array{0: list<string>, 1: string}
 */
function mutationPest(array $command, array $arguments): array
{
    $directory = TemporaryDirectory::create();
    mkdir("{$directory}/tools");
    mkdir("{$directory}/vendor/bin", recursive: true);
    copy(dirname(__DIR__, 2) . '/tools/mutation-pest.php', "{$directory}/tools/mutation-pest.php");
    file_put_contents("{$directory}/vendor/bin/pest", "#!/usr/bin/env php\n<?php echo json_encode([array_slice(\$_SERVER['argv'], 1), ini_get('memory_limit')]);");

    $output = tmpfile();
    $status = new SystemProcessRunner(STDIN, $output, STDERR)->run([...$command, PHP_BINARY, '-d', 'memory_limit=-1', "{$directory}/tools/mutation-pest.php", ...$arguments], [], $directory);

    expect($status)->toBe(0);

    /** @var array{0: list<string>, 1: string} $handed */
    $handed = json_decode(streamContents($output), true, flags: JSON_THROW_ON_ERROR);

    return $handed;
}

/**
 * The filter the mutation plugin writes for a line that the given number of tests covers, half of
 * them in each of two classes.
 */
function filterOfCoveringTests(int $tests): string
{
    $names = [];

    for ($test = 0; $test < $tests; $test++) {
        $class = $test % 2 === 0 ? 'InstrumenterTest' : 'LineMap2Test';
        $names[] = "{$class}::(.*)it.instruments.the.code.of.case.{$test}" . str_repeat('.{1,2}.and.keeps.its.behavior', 4);
    }

    return '--filter="' . implode('|', $names) . '"';
}

it('filters by the classes of the tests when PCRE cannot compile the filter of a mutant by their names', function (): void {
    $filter = filterOfCoveringTests(600);

    [[$bail, $handed]] = mutationPest(['env', 'PEST_MUTATION_TESTING=src/Any.php'], ['--bail', $filter]);

    expect($bail)->toBe('--bail')
        ->and($handed)->toBe('--filter="\\\\(InstrumenterTest|LineMap2Test)::"');

    $expression = substr($handed, strlen('--filter='));

    expect(preg_match($expression, 'P\Tests\Unit\InstrumenterTest::__pest_evaluable_it_instruments'))->toBe(1)
        ->and(preg_match($expression, 'P\Tests\Unit\Blade\LineMap2Test::__pest_evaluable_it_maps'))->toBe(1)
        ->and(preg_match($expression, 'P\Tests\Unit\OtherInstrumenterTest::__pest_evaluable_it_instruments'))->toBe(0);
});

it('hands the arguments on as they are', function (array $command, array $arguments): void {
    expect(mutationPest($command, $arguments)[0])->toBe($arguments);
})->with([
    'a filter that compiles' => [['env', 'PEST_MUTATION_TESTING=src/Any.php'], ['--bail', filterOfCoveringTests(4)]],
    'a long argument that is no filter' => [['env', 'PEST_MUTATION_TESTING=src/Any.php'], [str_replace('--filter', '--path', filterOfCoveringTests(600))]],
    'outside a mutant' => [['env', '-u', 'PEST_MUTATION_TESTING'], [filterOfCoveringTests(600)]],
]);

it('limits the memory of a mutant, and not that of the run of the plugin', function (): void {
    expect(mutationPest(['env', 'PEST_MUTATION_TESTING=src/Any.php'], [])[1])->toBe('1G')
        ->and(mutationPest(['env', '-u', 'PEST_MUTATION_TESTING'], [])[1])->toBe('-1');
});

it('runs the mutants of the gate', function (): void {
    expect(file_get_contents(dirname(__DIR__, 2) . '/scripts/check-mutations.sh'))
        ->toContain('php -d memory_limit=-1 tools/mutation-pest.php --mutate ')
        ->and(is_executable(dirname(__DIR__, 2) . '/tools/mutation-pest.php'))->toBeTrue();
});
