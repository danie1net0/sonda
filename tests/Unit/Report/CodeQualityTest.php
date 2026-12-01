<?php

declare(strict_types=1);

use Sonda\Report\CodeQuality;

it('reports each run of uncovered lines and each uncovered branch as an issue, with paths from the root', function (): void {
    $report = json_decode(CodeQuality::of([
        '/repo/app/Order.php' => ['lines' => [3, 4, 9], 'branches' => [[20, 23]]],
        '/elsewhere/Thing.php' => ['lines' => [], 'branches' => [[1, 1]]],
    ], '/repo/'), true);

    expect($report)->toBe([
        [
            'type' => 'issue',
            'check_name' => 'sonda-line',
            'description' => 'Lines 3-4 uncovered: no test runs it.',
            'categories' => ['Bug Risk'],
            'severity' => 'minor',
            'fingerprint' => md5('sonda-line:app/Order.php:3:4:1'),
            'location' => ['path' => 'app/Order.php', 'lines' => ['begin' => 3, 'end' => 4]],
        ],
        [
            'type' => 'issue',
            'check_name' => 'sonda-line',
            'description' => 'Line 9 uncovered: no test runs it.',
            'categories' => ['Bug Risk'],
            'severity' => 'minor',
            'fingerprint' => md5('sonda-line:app/Order.php:9:9:1'),
            'location' => ['path' => 'app/Order.php', 'lines' => ['begin' => 9, 'end' => 9]],
        ],
        [
            'type' => 'issue',
            'check_name' => 'sonda-branch',
            'description' => 'Branch at line 20 uncovered: some outcome of this decision was never tested.',
            'categories' => ['Bug Risk'],
            'severity' => 'minor',
            'fingerprint' => md5('sonda-branch:app/Order.php:20:23:1'),
            'location' => ['path' => 'app/Order.php', 'lines' => ['begin' => 20, 'end' => 23]],
        ],
        [
            'type' => 'issue',
            'check_name' => 'sonda-branch',
            'description' => 'Branch at line 1 uncovered: some outcome of this decision was never tested.',
            'categories' => ['Bug Risk'],
            'severity' => 'minor',
            'fingerprint' => md5('sonda-branch:/elsewhere/Thing.php:1:1:1'),
            'location' => ['path' => '/elsewhere/Thing.php', 'lines' => ['begin' => 1, 'end' => 1]],
        ],
    ]);
});

it('writes readable JSON, ending in a newline, and an empty list without gaps', function (): void {
    expect(CodeQuality::of(['/repo/a/ção.php' => ['lines' => [1], 'branches' => []]], '/repo'))
        ->toContain('"path": "a/ção.php"')
        ->toEndWith("]\n")
        ->and(CodeQuality::of([], '/repo'))->toBe("[]\n");
});

it('writes a path that is not UTF-8 with its invalid bytes replaced, which JSON cannot hold, and keeps its fingerprint by its bytes', function (): void {
    $issues = json_decode(CodeQuality::of([
        "/repo/src/caf\xE9.php" => ['lines' => [3], 'branches' => []],
        '/repo/src/Order.php' => ['lines' => [5], 'branches' => []],
    ], '/repo'), true, flags: JSON_THROW_ON_ERROR);

    expect(array_column(array_column($issues, 'location'), 'path'))->toBe(["src/caf\u{FFFD}.php", 'src/Order.php'])
        ->and($issues[0]['fingerprint'])->toBe(md5("sonda-line:src/caf\xE9.php:3:3:1"));
});

it('tells apart the branches of one span, the two arms of a one-line ternary, each numbered among those of its span', function (): void {
    $issues = json_decode(CodeQuality::of([
        '/repo/a.php' => ['lines' => [], 'branches' => [[5, 5], [5, 5], [7, 7]]],
        '/repo/b.php' => ['lines' => [], 'branches' => [[5, 5]]],
    ], '/repo'), true);

    expect(array_column($issues, 'fingerprint'))->toBe([
        md5('sonda-branch:a.php:5:5:1'),
        md5('sonda-branch:a.php:5:5:2'),
        md5('sonda-branch:a.php:7:7:1'),
        md5('sonda-branch:b.php:5:5:1'),
    ]);
});
