<?php

declare(strict_types=1);

use Sonda\{InstrumentationCache, InstrumentationResult, Probe, Run};
use Sonda\Report\{ReportWriter, UnparsableFiles};

it('writes a php-code-coverage file with the lines and branches of the run', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/app/Providers', 0777, true);
    $order = $directory . '/app/Order.php';
    file_put_contents($order, <<<'PHP'
    <?php

    final class Order
    {
        public function total(int $quantity): int
        {
            if ($quantity > 10) {
                return 10;
            }

            return $quantity;
        }
    }
    PHP);
    file_put_contents($directory . '/app/Providers/AppProvider.php', "<?php\n\nfinal class AppProvider\n{\n}\n");
    $unused = $directory . '/app/Unused.php';
    file_put_contents($unused, "<?php\n\nfunction unused(): int\n{\n    return 1;\n}\n");

    new InstrumentationCache($directory . '/cache')->store('key', new InstrumentationResult('<?php', [
        0 => new Probe(7, true, 'Order->total', 7, 11),
        1 => new Probe(8, true, 'Order->total', 8, 8),
        2 => new Probe(11, false, 'Order->total', 0, 0),
    ]));
    $run = new Run($directory . '/cache', ['abc' => [$order, 'key']], ['abc' => [0 => 1, 2 => 1]]);
    $output = $directory . '/coverage.cov';

    ReportWriter::write($run, [$directory . '/app'], [$directory . '/app/Providers'], $output);

    [$data] = coverageFile($output);
    $lines = array_map(static fn (?array $tests): ?bool => $tests === null ? null : $tests !== [], $data->lineCoverage()[$order]);
    $branches = branchesOf($data->functionCoverage()[$order]['Order->total']);

    expect(array_keys($data->lineCoverage()))->toEqualCanonicalizing([$order, $unused])
        ->and($data->lineCoverage()[$unused])->toBe([5 => []])
        ->and($lines)->toBe([7 => true, 8 => false, 11 => true])
        ->and(array_map(static fn (array $branch): bool => $branch['hit'] !== [], $branches))->toBe([true, false]);
});

it('refuses an empty output path', function (): void {
    expect(fn (): UnparsableFiles => ReportWriter::write(new Run('/cache', [], []), ['/app'], [], ''))
        ->toThrow(InvalidArgumentException::class, 'The report path cannot be empty.');
});

it('leaves out of the report a file php-parser cannot read, and gives back what it left out', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/app');
    $fine = $directory . '/app/Fine.php';
    $broken = $directory . '/app/Broken.php';
    file_put_contents($fine, "<?php\n\nfunction fine(): int\n{\n    return 1;\n}\n");
    file_put_contents($broken, "<?php\n\nfunction broken( {\n");
    $output = $directory . '/coverage.cov';

    $unparsable = ReportWriter::write(new Run($directory . '/cache', [], []), [$directory . '/app'], [], $output);

    [$data] = coverageFile($output);

    expect(array_keys($data->lineCoverage()))->toBe([$fine])
        ->and(array_keys($unparsable->errors))->toBe([$broken])
        ->and($unparsable->readable)->toBe([$fine]);
});
