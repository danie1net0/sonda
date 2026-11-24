<?php

declare(strict_types=1);

use Sonda\Report\ChangeCoverage;

it('carries the gaps of a change and the size of the part it touched', function (): void {
    $change = new ChangeCoverage(['/app/Order.php' => ['lines' => [8], 'branches' => [[8, 8]]]], 6, 3, 3, 2);

    expect($change)
        ->uncovered->toBe(['/app/Order.php' => ['lines' => [8], 'branches' => [[8, 8]]]])
        ->executableLines->toBe(6)
        ->executedLines->toBe(3)
        ->executableBranches->toBe(3)
        ->executedBranches->toBe(2)
        ->unmeasured->toBe([]);
});

it('carries the checked files it could not measure', function (): void {
    expect(new ChangeCoverage([], 0, 0, 0, 0, ['/views/new.blade.php']))->unmeasured->toBe(['/views/new.blade.php']);
});

it('adds up with the part of another file', function (): void {
    $order = new ChangeCoverage(['/app/Order.php' => ['lines' => [8], 'branches' => []]], 6, 3, 3, 2, ['/views/a.blade.php']);
    $invoice = new ChangeCoverage(['/app/Invoice.php' => ['lines' => [], 'branches' => [[4, 5]]]], 10, 9, 7, 5, ['/views/b.blade.php']);

    expect($order->plus($invoice))
        ->uncovered->toBe(['/app/Order.php' => ['lines' => [8], 'branches' => []], '/app/Invoice.php' => ['lines' => [], 'branches' => [[4, 5]]]])
        ->executableLines->toBe(16)
        ->executedLines->toBe(12)
        ->executableBranches->toBe(10)
        ->executedBranches->toBe(7)
        ->unmeasured->toBe(['/views/a.blade.php', '/views/b.blade.php']);
});
