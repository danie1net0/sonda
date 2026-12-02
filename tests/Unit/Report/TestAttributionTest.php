<?php

declare(strict_types=1);

use Sonda\{InstrumentationCache, InstrumentationResult, Probe, Run, TestRecords};
use Sonda\Report\TestAttribution;

/**
 * A run of /app/Order.php, whose probes 0 and 1 are branches on lines 3 and 4 and probe 2 a
 * plain line 5 that also covers line 6, and of /vendor/Lib.php, outside the report.
 *
 * @param array<string, array{0: string, 1: string, 2: bool, 3: float, 4: array<string, string>}> $tests
 */
function attributedRun(array $tests): Run
{
    $directory = TemporaryDirectory::create();
    new InstrumentationCache($directory)->store('order', new InstrumentationResult('<?php', [
        0 => new Probe(3, true, 'Order->total', 3, 3),
        1 => new Probe(4, true, 'Order->total', 4, 4),
        2 => new Probe(5, false, 'Order->total', 0, 0, [5, 6]),
    ]));

    return new Run($directory, ['o' => ['/app/Order.php', 'order'], 'l' => ['/vendor/Lib.php', 'order']], [], testRecords($tests));
}

it('names the tests that ran each line and each branch', function (): void {
    $run = attributedRun([
        'A::a' => ['/tests/A.php', 'small', true, 0.5, ['l' => pack('V', 0), 'o' => pack('V*', 0, 2)]],
        'B::b' => ['/tests/B.php', 'unknown', false, 1.5, ['o' => pack('V*', 1, 2)]],
    ]);

    $attribution = TestAttribution::of($run, ['/app/Order.php']);

    expect($attribution->lines)->toBe(['/app/Order.php' => [3 => ['A::a'], 5 => ['A::a', 'B::b'], 6 => ['A::a', 'B::b'], 4 => ['B::b']]])
        ->and($attribution->branches)->toBe(['/app/Order.php' => [0 => ['A::a'], 1 => ['B::b']]])
        ->and($attribution->tests)->toBe([
            'A::a' => ['size' => 'small', 'status' => 'success', 'time' => 0.5],
            'B::b' => ['size' => 'unknown', 'status' => 'failure', 'time' => 1.5],
        ]);
});

it('counts a line once for a test whose probes share it', function (): void {
    $directory = TemporaryDirectory::create();
    new InstrumentationCache($directory)->store('order', new InstrumentationResult('<?php', [
        0 => new Probe(3, false, '{main}', 0, 0),
        1 => new Probe(3, false, '{main}', 0, 0),
    ]));
    $run = new Run($directory, ['o' => ['/app/Order.php', 'order']], [], testRecords(['A::a' => ['/tests/A.php', 'unknown', true, 0.0, ['o' => pack('V*', 0, 1)]]]));

    expect(TestAttribution::of($run, ['/app/Order.php'])->lines)->toBe(['/app/Order.php' => [3 => ['A::a']]]);
});

it('expands the same probes once for every test that hit them', function (): void {
    $run = attributedRun([
        'A::a' => ['/tests/A.php', 'unknown', true, 0.0, ['o' => pack('V', 2)]],
        'B::b' => ['/tests/B.php', 'unknown', true, 0.0, ['o' => pack('V', 2)]],
    ]);

    expect(TestAttribution::of($run, ['/app/Order.php'])->lines)->toBe(['/app/Order.php' => [5 => ['A::a', 'B::b'], 6 => ['A::a', 'B::b']]]);
});

it('leaves out of the tests a test that ran nothing of the report, as php-code-coverage does', function (): void {
    // php-code-coverage lists only the tests whose filtered line data is not empty.
    $attribution = TestAttribution::of(attributedRun([
        'A::a' => ['/tests/A.php', 'unknown', true, 0.0, ['l' => pack('V', 0)]],
        'B::b' => ['/tests/B.php', 'unknown', true, 0.0, []],
        'C::c' => ['/tests/C.php', 'small', true, 0.25, ['l' => pack('V', 0), 'o' => pack('V', 2)]],
    ]), ['/app/Order.php']);

    expect($attribution->lines)->toBe(['/app/Order.php' => [5 => ['C::c'], 6 => ['C::c']]])
        ->and($attribution->branches)->toBe([])
        ->and($attribution->tests)->toBe(['C::c' => ['size' => 'small', 'status' => 'success', 'time' => 0.25]]);
});

it('lists among the tests one that only loaded a file of the report, with no line, as php-code-coverage does', function (): void {
    // The driver sees the code of a file run as it loads, and php-code-coverage lists the test, with no line of it.
    $attribution = TestAttribution::of(attributedRun([
        'A::a' => ['/tests/A.php', 'small', true, 0.25, ['o' => '']],
        'B::b' => ['/tests/B.php', 'unknown', true, 0.0, ['l' => '']],
    ]), ['/app/Order.php']);

    expect($attribution->lines)->toBe([])
        ->and($attribution->branches)->toBe([])
        ->and($attribution->tests)->toBe(['A::a' => ['size' => 'small', 'status' => 'success', 'time' => 0.25]]);
});

it('leaves out of the lines, the branches and the tests a test whose coverage PHPUnit leaves out', function (): void {
    // Left out before a test that counts: the tests after it still count.
    $records = new TestRecords();
    $records->add('B::b', '/tests/B.php', 'small', true, 0.5, ['o' => pack('V*', 1, 2)], false);
    $records->add('A::a', '/tests/A.php', 'small', true, 0.5, ['o' => pack('V', 0)], true);

    $base = attributedRun([]);
    $run = new Run($base->cacheDirectory, $base->files, [], $records);

    $attribution = TestAttribution::of($run, ['/app/Order.php']);

    expect($attribution->lines)->toBe(['/app/Order.php' => [3 => ['A::a']]])
        ->and($attribution->branches)->toBe(['/app/Order.php' => [0 => ['A::a']]])
        ->and(array_keys($attribution->tests))->toBe(['A::a']);
});
