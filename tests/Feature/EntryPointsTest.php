<?php

declare(strict_types=1);

/**
 * Runs an entry point of sonda (bootstrap.php, report.php) in a process of its own.
 *
 * @param list<string>          $arguments   after the script
 * @param array<string, string> $environment added to the one of the suite
 *
 * @return array{0: int, 1: string} the exit code and the output, the error output included
 */
function runEntryPoint(string $script, array $arguments, string $directory, array $environment = []): array
{
    $command = [PHP_BINARY, dirname(__DIR__, 2) . '/' . $script, ...$arguments];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $directory, [...getenv(), 'XDEBUG_MODE' => 'off', ...$environment]);

    if (! is_resource($process)) {
        throw new RuntimeException('Could not start ' . $script . '.');
    }

    $output = (string) stream_get_contents($pipes[1]);

    $result = [];
    $result[] = proc_close($process);
    $result[] = $output;

    return $result;
}

it('stops the bootstrap with a message in English when the autoload gives no ClassLoader of Composer', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/src');
    file_put_contents($directory . '/autoload.php', '<?php return 1;');

    [$status, $output] = runEntryPoint('bootstrap.php', [], $directory, [
        'SONDA_AUTOLOAD' => $directory . '/autoload.php',
        'SONDA_TARGET' => $directory . '/src',
        'SONDA_CACHE' => $directory . '/cache',
        'SONDA_OUT' => $directory . '/runs',
    ]);

    expect($status)->toBe(255)
        ->and($output)->toContain("The autoload {$directory}/autoload.php did not return Composer's ClassLoader.");
});

it('builds no report outside the root of a project with vendor/autoload.php', function (): void {
    [$status, $output] = runEntryPoint('report.php', ['/runs', 'src', '/coverage.cov'], TemporaryDirectory::create());

    expect($status)->toBe(1)
        ->and($output)->toBe("Run report.php from the root of a project with vendor/autoload.php.\n");
});

it('ends the report with the message of a run directory it cannot read', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/runs');

    [$status, $output] = runEntryPoint('report.php', [$directory . '/runs', 'src', $directory . '/coverage.cov'], dirname(__DIR__, 2));

    expect($status)->toBe(1)
        ->and($output)->toBe("The directory {$directory}/runs has no sonda runs.\n");
});
