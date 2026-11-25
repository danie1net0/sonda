<?php

declare(strict_types=1);

use Sonda\Instrumenter;

// Instruments every PHP file under a directory and lints the output.
// usage: php tools/lint-corpus.php <directory> [strict]
require getcwd() . '/vendor/autoload.php';
require __DIR__ . '/../autoload.php';

/** What PHP's linter says of a file: nothing when it could not run. */
function lint(string $path): string
{
    return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path) . ' 2>&1');
}

$arguments = $_SERVER['argv'] ?? null;
$strings = is_array($arguments) ? array_values(array_filter($arguments, is_string(...))) : [];
$directory = $strings[1] ?? '.';
$output = tempnam(sys_get_temp_dir(), 'covlint'); // unique file created with 0600, not a predictable path
register_shutdown_function(static fn (): bool => @unlink($output));
$valid = 0;
$invalid = 0;
$parseFailures = 0;
$instrumenter = new Instrumenter((bool) ($strings[2] ?? false));

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
    if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
        continue;
    }

    $path = $file->getPathname();

    // Skips the files invalid on this PHP.
    if (! str_contains(lint($path), 'No syntax errors')) {
        continue;
    }

    try {
        $result = $instrumenter->instrument($path, 'x');
    } catch (Throwable) {
        $parseFailures++;

        continue;
    }

    file_put_contents($output, $result->code);
    $lint = lint($output);

    $isValid = str_contains($lint, 'No syntax errors');
    $valid += (int) $isValid;

    if (! $isValid) {
        $invalid++;
    }

    if (! $isValid && $invalid <= 10) {
        echo "BAD {$path}\n   ", trim((string) strtok($lint, "\n")), "\n";
    }

    if (substr_count($result->code, "\n") !== substr_count((string) file_get_contents($path), "\n")) {
        echo "LINES CHANGED {$path}\n";
    }

    foreach (PhpToken::tokenize($result->code) as $token) {
        if ($token->id === T_INLINE_HTML && (str_contains($token->text, 'Sonda') || str_contains($token->text, '$__sonda'))) {
            echo "PROBE IN HTML {$path} line {$token->line}\n";
        }
    }
}

echo "ok={$valid} bad={$invalid} parseFail={$parseFailures}\n";
