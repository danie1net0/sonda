<?php

declare(strict_types=1);

use Sonda\Cli\SystemProcessRunner;

/**
 * Runs tools/mutation-shard.php, and gives its exit code, its output and its error output.
 *
 * @param list<string> $arguments
 *
 * @return array{0: int, 1: string, 2: string}
 */
function mutationShard(array $arguments): array
{
    // proc_open() takes a file, not a stream in memory.
    $output = tmpfile();
    $error = tmpfile();
    $status = new SystemProcessRunner(STDIN, $output, $error)->run([PHP_BINARY, 'tools/mutation-shard.php', ...$arguments], [], dirname(__DIR__, 2));

    $result = [];
    $result[] = $status;
    $result[] = streamContents($output);
    $result[] = streamContents($error);

    return $result;
}

/**
 * Files of the given sizes in bytes, by name, in a directory of their own.
 *
 * @param array<string, int> $sizes
 *
 * @return array<string, string> the path of each file, by its name
 */
function filesOfSizes(array $sizes): array
{
    $directory = TemporaryDirectory::create();
    $paths = [];

    foreach ($sizes as $name => $size) {
        $paths[$name] = "{$directory}/{$name}.php";
        file_put_contents($paths[$name], str_repeat('x', $size));
    }

    return $paths;
}

it('gives each file, from the largest down, to the shard with the fewest bytes so far, and lists a shard in the order given', function (): void {
    $paths = filesOfSizes(['large' => 100, 'medium' => 60, 'small' => 50, 'tiny' => 40]);
    $given = [$paths['tiny'], $paths['small'], $paths['medium'], $paths['large']];

    expect(mutationShard(['1/2', ...$given]))->toBe([0, "{$paths['tiny']}\n{$paths['large']}\n", ''])
        ->and(mutationShard(['2/2', ...$given]))->toBe([0, "{$paths['small']}\n{$paths['medium']}\n", '']);
});

it('splits files of the same size by their paths, whatever the order given', function (): void {
    $paths = filesOfSizes(['first' => 10, 'second' => 10]);

    expect(mutationShard(['1/2', $paths['second'], $paths['first']]))->toBe([0, "{$paths['first']}\n", ''])
        ->and(mutationShard(['2/2', $paths['first'], $paths['second']]))->toBe([0, "{$paths['second']}\n", '']);
});

it('puts every file in exactly one shard', function (): void {
    $paths = array_values(filesOfSizes(['one' => 7, 'two' => 30, 'three' => 12, 'four' => 30, 'five' => 1]));
    $listed = [];

    foreach (['1/3', '2/3', '3/3'] as $shard) {
        [$status, $output] = mutationShard([$shard, ...$paths]);
        expect($status)->toBe(0);
        $listed = [...$listed, ...array_filter(explode("\n", $output))];
    }

    sort($listed);
    $expected = $paths;
    sort($expected);

    expect($listed)->toBe($expected);
});

it('leaves a shard empty when there are fewer files than shards', function (): void {
    $paths = filesOfSizes(['only' => 5]);

    expect(mutationShard(['2/2', $paths['only']]))->toBe([0, '', ''])
        ->and(mutationShard(['1/1']))->toBe([0, '', '']);
});

it('refuses a shard it cannot take, or a file that is not there', function (array $arguments, string $reason): void {
    $usage = "usage: php tools/mutation-shard.php <shard>/<shards> [file...], with 1 <= shard <= shards\n";

    expect(mutationShard($arguments))->toBe([2, '', "{$reason}\n{$usage}"]);
})->with([
    'no shard' => [[], 'No shard in "".'],
    'no slash' => [['2'], 'No shard in "2".'],
    'shard zero' => [['0/2'], 'No shard in "0/2".'],
    'no shards' => [['1/0'], 'No shard in "1/0".'],
    'not a number' => [['a/b'], 'No shard in "a/b".'],
    'trailing text' => [['1/2x'], 'No shard in "1/2x".'],
    'leading text' => [['x1/2'], 'No shard in "x1/2".'],
    'past the last' => [['3/2'], 'Shard 3 of only 2.'],
    'missing file' => [['1/2', 'src/Nothing.php'], 'No file src/Nothing.php.'],
]);
