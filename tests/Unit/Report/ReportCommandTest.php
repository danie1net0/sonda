<?php

declare(strict_types=1);

use Sonda\{InstrumentationCache, InstrumentationResult, Probe, Run};
use Sonda\Report\ReportCommand;

it('requires the run directory, the source directory and the output file', function (): void {
    expect(fn (): string => ReportCommand::run(['/runs', 'app'], '/project'))
        ->toThrow(InvalidArgumentException::class, ReportCommand::USAGE);
});

it('builds the report of a run directory, leaving out the excluded directories', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/app/Providers', 0777, true);
    $order = $directory . '/app/Order.php';
    file_put_contents($order, "<?php\n\nfinal class Order\n{\n    public function total(): int\n    {\n        return 1;\n    }\n}\n");
    file_put_contents($directory . '/app/Providers/AppProvider.php', "<?php\n\nfinal class AppProvider\n{\n}\n");
    new InstrumentationCache($directory . '/cache')->store('key', new InstrumentationResult('<?php', [0 => new Probe(7, true, 'Order->total', 7, 7)]));
    new Run($directory . '/cache', ['abc' => [$order, 'key']], ['abc' => [0 => 1]])->saveIn($directory . '/runs');

    $message = ReportCommand::run([$directory . '/runs', $directory . '/app', $directory . '/coverage.cov', $directory . '/app/Providers'], $directory);

    [$data] = coverageFile($directory . '/coverage.cov');
    preg_match('/^report built in (\d+\.\d\d)s$/', $message, $duration);

    expect($duration)->toHaveCount(2)
        ->and((float) $duration[1])->toBeLessThan(60.0)
        ->and(array_keys($data->lineCoverage()))->toBe([$order]);
});

it('builds the report with the three required arguments only', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/app/Providers', 0777, true);
    $order = $directory . '/app/Order.php';
    $provider = $directory . '/app/Providers/AppProvider.php';
    file_put_contents($order, "<?php\n\nfinal class Order\n{\n}\n");
    file_put_contents($provider, "<?php\n\nfinal class AppProvider\n{\n}\n");
    new Run($directory . '/cache', [], [])->saveIn($directory . '/runs');

    ReportCommand::run([$directory . '/runs', $directory . '/app', $directory . '/coverage.cov'], $directory);

    [$data] = coverageFile($directory . '/coverage.cov');

    expect(array_keys($data->lineCoverage()))->toEqualCanonicalizing([$order, $provider]);
});

it('tells how long the report took and ends well', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/app');
    new Run($directory . '/cache', [], [])->saveIn($directory . '/runs');
    $errorOutput = memoryStream();

    $status = ReportCommand::main([$directory . '/runs', $directory . '/app', $directory . '/coverage.cov'], $errorOutput, $directory);

    expect($status)->toBe(0)
        ->and(streamContents($errorOutput))->toMatch('/^report built in \d+\.\d\ds\n$/');
});

it('ends with the usage when an argument is missing', function (): void {
    $errorOutput = memoryStream();

    $status = ReportCommand::main(['/runs'], $errorOutput, '/project');

    expect($status)->toBe(1)
        ->and(streamContents($errorOutput))->toBe(ReportCommand::USAGE . "\n");
});

it('ends with the message, not a stack trace, when the runs cannot be read', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/runs');
    $errorOutput = memoryStream();

    $status = ReportCommand::main([$directory . '/runs', $directory, $directory . '/coverage.cov'], $errorOutput, $directory);

    expect($status)->toBe(1)
        ->and(streamContents($errorOutput))->toBe("The directory {$directory}/runs has no sonda runs.\n");
});

it('warns of each file php-parser cannot read, which the report leaves out, before it tells how long it took', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/app');
    file_put_contents($directory . '/app/Broken.php', "<?php\n\nfunction broken( {\n");
    file_put_contents($directory . '/app/Unclosed.php', "<?php\n\n\$value = [1, 2;\n");
    new Run($directory . '/cache', [], [])->saveIn($directory . '/runs');
    $errorOutput = memoryStream();

    $status = ReportCommand::main([$directory . '/runs', $directory . '/app', $directory . '/coverage.cov'], $errorOutput, $directory);

    expect($status)->toBe(0)
        ->and(streamContents($errorOutput))->toMatch('#^Warning: php-parser cannot read app/Broken\.php, so the report leaves it out: Syntax error, [^\n]+ on line 3\n'
            . 'Warning: php-parser cannot read app/Unclosed\.php, so the report leaves it out: [^\n]+\nreport built in \d+\.\d\ds\n$#');
});
