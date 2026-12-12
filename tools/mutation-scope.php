<?php

declare(strict_types=1);

// Which of the files of src/ to mutate the installed PHPUnit measures, one per line. The
// compatibility files of the php-code-coverage versions it does not install are out of the
// <source> of tools/phpunit-for-installed-coverage.php: pest --mutate gives them no mutant, and
// --ignore-min-score-on-zero-mutations would let them pass unmutated. "refuse" names the PHPUnit
// that measures each of them and fails; "skip" leaves them to the mutation jobs of the CI that
// install the other versions. "everything" names the files of src/ that a mutation of the whole of
// it leaves out here, and lists the files of src/ it mutates, for the shards of MUTATION_SHARD.
// scripts/check-mutations.sh runs it.
//
// php tools/mutation-scope.php refuse|skip [file...]
// php tools/mutation-scope.php everything

use PHPUnit\Runner\Version;

require __DIR__ . '/../vendor/autoload.php';

/**
 * The PHPUnit versions that measure a file.
 *
 * @param array<int, list<string>> $leftOut PHPUnit version => the files it leaves out
 */
function versionsMeasuring(string $file, array $leftOut): string
{
    $versions = array_keys(array_filter($leftOut, static fn (array $files): bool => ! in_array($file, $files, true)));

    return 'PHPUnit ' . implode(' or ', $versions);
}

/** @param array<int, list<string>> $leftOut PHPUnit version => the files it leaves out */
function noteOf(string $mode, string $file, int $installed, array $leftOut): string
{
    $versions = versionsMeasuring($file, $leftOut);

    if ($mode === 'skip') {
        return "Left to the mutation job of {$versions}, as PHPUnit {$installed} does not measure it: {$file}\n";
    }

    return "PHPUnit {$installed} does not measure {$file}, and would give it no mutant: mutate it with {$versions} installed, as the mutation job of the CI for that version does.\n";
}

/**
 * The files of src/ that the installed PHPUnit measures, in order.
 *
 * @param list<string> $leftOutHere the files the installed PHPUnit leaves out
 *
 * @return list<string>
 */
function measuredFiles(array $leftOutHere): array
{
    $root = dirname(__DIR__);
    $files = [];

    /** @var SplFileInfo $entry */
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/src", FilesystemIterator::SKIP_DOTS)) as $entry) {
        $file = substr($entry->getPathname(), strlen($root) + 1);

        if (str_ends_with($file, '.php') && ! in_array($file, $leftOutHere, true)) {
            $files[] = $file;
        }
    }

    sort($files);

    return $files;
}

/** @var array<int, list<string>> $leftOut */
$leftOut = require __DIR__ . '/files-left-out-by-phpunit-version.php';
$installed = Version::majorVersionNumber();
$arguments = $_SERVER['argv'] ?? null;
$strings = is_array($arguments) ? array_values(array_filter($arguments, is_string(...))) : [];
$mode = $strings[1] ?? '';

if ($mode === 'everything') {
    foreach ($leftOut[$installed] as $file) {
        fwrite(STDERR, "Not mutated here, as PHPUnit {$installed} does not measure it (mutate it with " . versionsMeasuring($file, $leftOut) . " installed): {$file}\n");
    }

    foreach (measuredFiles($leftOut[$installed]) as $file) {
        echo $file, "\n";
    }

    exit(0);
}

if (! in_array($mode, ['refuse', 'skip'], true)) {
    fwrite(STDERR, "usage: php tools/mutation-scope.php refuse|skip [file...], or php tools/mutation-scope.php everything\n");

    exit(2);
}

$refused = 0;

foreach (array_slice($strings, 2) as $file) {
    if (! in_array($file, $leftOut[$installed], true)) {
        echo $file, "\n";

        continue;
    }

    fwrite(STDERR, noteOf($mode, $file, $installed, $leftOut));
    $refused += (int) ($mode === 'refuse');
}

exit($refused > 0 ? 1 : 0);
