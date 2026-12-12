<?php

declare(strict_types=1);

// The files of one shard of a mutation, one per line and in the order given, so the CI can mutate the files of a
// change, or the whole of src/, in parallel jobs. Each file goes, from the largest down, to the shard with the fewest
// bytes so far: the size stands in for the number of mutants. Every file lands in exactly one shard, and the same
// files split the same way whatever their order. scripts/check-mutations.sh runs it with MUTATION_SHARD.
//
// php tools/mutation-shard.php <shard>/<shards> [file...]

/**
 * The shard of each file, by its path.
 *
 * @param list<string> $files
 *
 * @return array<string, int>
 */
function shardsOf(array $files, int $shards): array
{
    $sizes = [];

    foreach ($files as $file) {
        $sizes[$file] = (int) filesize($file);
    }

    // The largest first, and a tie by path, so that the order given does not change the split.
    uksort($sizes, static fn (string $left, string $right): int => [$sizes[$right], $left] <=> [$sizes[$left], $right]);

    /** @var non-empty-array<int, int> $loads at least one shard, as the command line requires */
    $loads = array_fill(1, $shards, 0);
    $assigned = [];

    foreach ($sizes as $file => $size) {
        $lightest = (int) array_search(min($loads), $loads, true);
        $assigned[$file] = $lightest;
        $loads[$lightest] += $size;
    }

    return $assigned;
}

function refuse(string $reason): never
{
    fwrite(STDERR, "{$reason}\nusage: php tools/mutation-shard.php <shard>/<shards> [file...], with 1 <= shard <= shards\n");

    exit(2);
}

$arguments = $_SERVER['argv'] ?? null;
$strings = is_array($arguments) ? array_values(array_filter($arguments, is_string(...))) : [];
$specification = $strings[1] ?? '';

if (preg_match('~^([1-9][0-9]*)/([1-9][0-9]*)$~', $specification, $match) !== 1) {
    refuse("No shard in \"{$specification}\".");
}

$shard = (int) $match[1];
$shards = (int) $match[2];

if ($shard > $shards) {
    refuse("Shard {$shard} of only {$shards}.");
}

$files = array_slice($strings, 2);

foreach ($files as $file) {
    if (! is_file($file)) {
        refuse("No file {$file}.");
    }
}

$assigned = shardsOf($files, $shards);

foreach ($files as $file) {
    if ($assigned[$file] === $shard) {
        echo $file, "\n";
    }
}
