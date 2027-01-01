<?php

declare(strict_types=1);

use Sonda\TestRecords;

it('starts with no records nor pairs', function (): void {
    $records = new TestRecords();

    expect($records->records)->toBe([])
        ->and($records->pairs)->toBe([]);
});

it('keeps what each test hit, with its file, size, outcome and duration', function (): void {
    $records = new TestRecords();

    $records->add('A::a', '/tests/A.php', 'small', false, 0.5, ['abc' => pack('V*', 0, 3), 'def' => pack('V', 1)], true);

    expect($records->records)->toBe(['A::a' => ['/tests/A.php', 'small', false, 0.5, pack('V*', 0, 1), true]])
        ->and($records->pairs)->toBe([['abc', pack('V*', 0, 3)], ['def', pack('V', 1)]])
        ->and($records->pairsOf($records->records['A::a'][4]))->toBe([0 => ['abc', pack('V*', 0, 3)], 1 => ['def', pack('V', 1)]]);
});

it('keeps once a pair of a file and its probes that several tests hit', function (): void {
    $records = new TestRecords();

    $records->add('A::a', '/tests/A.php', 'unknown', true, 0.0, ['abc' => pack('V', 1), 'def' => pack('V', 2)], true);
    $records->add('B::b', '/tests/B.php', 'unknown', true, 0.0, ['def' => pack('V', 2), 'abc' => pack('V', 3)], true);

    expect($records->pairs)->toBe([['abc', pack('V', 1)], ['def', pack('V', 2)], ['abc', pack('V', 3)]])
        ->and($records->records['B::b'][4])->toBe(pack('V*', 1, 2));
});

it('keeps a test that hit nothing, with no pairs', function (): void {
    $records = new TestRecords();

    $records->add('A::a', '/tests/A.php', 'unknown', true, 0.0, [], true);

    expect($records->records['A::a'][4])->toBe('')
        ->and($records->pairsOf(''))->toBe([]);
});

it('keeps a file id made only of digits as the text it is', function (): void {
    $records = new TestRecords();

    $records->add('A::a', '/tests/A.php', 'unknown', true, 0.0, ['123' => pack('V', 1)], true);

    expect($records->pairs)->toBe([['123', pack('V', 1)]]);
});

it('saves the records and the pairs, and finds the saved pairs again once loaded', function (): void {
    $records = new TestRecords();
    $records->add('A::a', '/tests/A.php', 'small', true, 0.5, ['abc' => pack('V', 1)], true);

    $serialized = serialize($records);
    $loaded = unserialize($serialized);
    $loaded->add('B::b', '/tests/B.php', 'small', true, 0.5, ['abc' => pack('V', 1)], true);

    expect($serialized)->not->toContain('pairIdLookup')
        ->and($loaded->records['A::a'])->toBe($records->records['A::a'])
        ->and($loaded->pairs)->toBe([['abc', pack('V', 1)]])
        ->and($loaded->records['B::b'][4])->toBe(pack('V', 0));
});

it('merges the records of several runs, moving their pairs into one table', function (): void {
    $first = new TestRecords();
    $first->add('A::a', '/tests/A.php', 'small', true, 0.5, ['abc' => pack('V', 1)], true);

    $second = new TestRecords();
    $second->add('B::b', '/tests/B.php', 'large', false, 1.5, ['def' => pack('V', 2), 'abc' => pack('V', 1)], true);
    $second->add('C::c', '/tests/C.php', 'unknown', true, 0.0, ['def' => pack('V', 2)], true);

    $merged = TestRecords::merge([$first, $second]);

    expect($merged->pairs)->toBe([['abc', pack('V', 1)], ['def', pack('V', 2)]])
        ->and($merged->records)->toBe([
            'A::a' => ['/tests/A.php', 'small', true, 0.5, pack('V', 0), true],
            'B::b' => ['/tests/B.php', 'large', false, 1.5, pack('V*', 1, 0), true],
            'C::c' => ['/tests/C.php', 'unknown', true, 0.0, pack('V', 1), true],
        ])
        ->and($first->records)->toHaveCount(1)
        ->and($first->pairs)->toHaveCount(1);
});

it('joins what two runs recorded of the same test: the probes of both, failed if one says so, the longest time', function (): void {
    $first = new TestRecords();
    $first->add('A::a', '/tests/A.php', 'small', true, 0.5, ['abc' => pack('V*', 1, 4), 'ghi' => pack('V', 7)], true);

    $second = new TestRecords();
    $second->add('A::a', '/tests/A.php', 'small', false, 9.0, ['def' => pack('V', 2), 'abc' => pack('V*', 4, 3)], true);
    $second->add('B::b', '/tests/B.php', 'small', true, 0.5, ['abc' => pack('V*', 1, 4)], true);

    $merged = TestRecords::merge([$first, $second]);

    expect($merged->records)->toBe([
        'A::a' => ['/tests/A.php', 'small', false, 9.0, pack('V*', 2, 3, 1), true],
        'B::b' => ['/tests/B.php', 'small', true, 0.5, pack('V', 0), true],
    ])
        ->and($merged->pairs)->toBe([['abc', pack('V*', 1, 4)], ['ghi', pack('V', 7)], ['def', pack('V', 2)], ['abc', pack('V*', 1, 4, 3)]]);
});

it('keeps the probes and the time of the first run when the second recorded the test without probes', function (): void {
    $first = new TestRecords();
    $first->add('A::a', '/tests/A.php', 'small', true, 2.5, ['abc' => pack('V', 1)], true);

    $second = new TestRecords();
    $second->add('A::a', '/tests/A.php', 'small', true, 0.0, [], true);

    $merged = TestRecords::merge([$first, $second]);

    expect($merged->records['A::a'])->toBe(['/tests/A.php', 'small', true, 2.5, pack('V', 0), true]);
});

it('gives back the records of a single run as they are', function (): void {
    $records = new TestRecords();
    $records->add('A::a', '/tests/A.php', 'small', true, 0.5, ['abc' => pack('V', 1)], true);

    expect(TestRecords::merge([$records]))->toEqual($records);
});

it('keeps whether what a test hit counts for the coverage', function (): void {
    $records = new TestRecords();

    $records->add('A::a', '/tests/A.php', 'small', true, 0.5, ['abc' => pack('V', 1)], false);

    expect($records->records['A::a'][5])->toBeFalse()
        ->and(unserialize(serialize($records))->records['A::a'][5])->toBeFalse();
});

it('joins what two runs recorded of the same test as counting only where both say so, and tells when the merge left it out', function (bool $first, bool $second, bool $counted, bool $leftOutByMerge): void {
    $records = new TestRecords();
    $records->add('A::a', '/tests/A.php', 'small', true, 0.5, ['abc' => pack('V', 1)], $first);

    $other = new TestRecords();
    $other->add('A::a', '/tests/A.php', 'small', true, 0.5, [], $second);

    $merged = TestRecords::merge([$records, $other]);

    expect($merged->records['A::a'][5])->toBe($counted)
        ->and($merged->leftOutByMerge)->toBe($leftOutByMerge);
})->with([
    'both count' => [true, true, true, false],
    'neither counts' => [false, false, false, false],
    'the first leaves it out' => [false, true, false, true],
    'the second leaves it out' => [true, false, false, true],
]);

it('tells that a merge left out a test only for the merge that did, not for a later one', function (): void {
    $child = new TestRecords();
    $child->add('A::a', '/tests/A.php', 'small', true, 0.5, ['abc' => pack('V', 1)], true);

    $parent = new TestRecords();
    $parent->add('A::a', '/tests/A.php', 'small', false, 0.0, [], false);

    $other = new TestRecords();
    $other->add('B::b', '/tests/B.php', 'small', true, 0.5, ['abc' => pack('V', 2)], true);

    $sameAgain = new TestRecords();
    $sameAgain->add('B::b', '/tests/B.php', 'small', true, 0.5, [], true);

    $leftOut = TestRecords::merge([$child, $parent]);

    expect(TestRecords::merge([$leftOut, $other])->leftOutByMerge)->toBeFalse()
        ->and(TestRecords::merge([$leftOut, $other, $sameAgain])->leftOutByMerge)->toBeFalse()
        ->and(TestRecords::merge([$other, $child, $parent])->leftOutByMerge)->toBeTrue();
});

it('tells that a merge left out a test also when tests joined after it count in both records', function (): void {
    $child = new TestRecords();
    $child->add('A::a', '/tests/A.php', 'small', true, 0.5, ['abc' => pack('V', 1)], true);
    $child->add('B::b', '/tests/B.php', 'small', true, 0.5, ['abc' => pack('V', 2)], true);

    $parent = new TestRecords();
    $parent->add('A::a', '/tests/A.php', 'small', false, 0.0, [], false);
    $parent->add('B::b', '/tests/B.php', 'small', true, 0.5, [], true);

    expect(TestRecords::merge([$child, $parent])->leftOutByMerge)->toBeTrue();
});

it('gathers file by file the probes of the tests that count, each once, and none of those left out', function (): void {
    $records = new TestRecords();
    $records->add('A::a', '/tests/A.php', 'small', true, 0.5, ['abc' => pack('V*', 1, 2), 'def' => pack('V', 7)], true);
    $records->add('B::b', '/tests/B.php', 'small', true, 0.5, ['abc' => pack('V*', 2, 3)], true);
    $records->add('C::c', '/tests/C.php', 'small', true, 0.5, ['abc' => pack('V*', 1, 2)], true);
    $records->add('D::d', '/tests/D.php', 'small', false, 0.5, ['abc' => pack('V', 9), 'ghi' => pack('V', 4)], false);

    expect($records->countedHits())->toBe(['abc' => [1 => 1, 2 => 1, 3 => 1], 'def' => [7 => 1]])
        ->and(new TestRecords()->countedHits())->toBe([]);
});

it('refuses records saved by a version of sonda whose records did not say whether they count', function (): void {
    $serialized = 'O:17:"' . TestRecords::class . '":2:{s:7:"records";a:0:{}s:5:"pairs";a:0:{}}';

    expect(fn (): mixed => unserialize($serialized))
        ->toThrow(TypeError::class, 'These test records do not say whether each counts for the coverage.');
});

it('refuses records saved by a version of sonda whose records did not keep what their test files depend on', function (): void {
    $serialized = 'O:17:"' . TestRecords::class . '":2:{s:5:"tests";a:0:{}s:5:"pairs";a:0:{}}';

    expect(fn (): mixed => unserialize($serialized))
        ->toThrow(TypeError::class, 'These test records do not say what their test files depend on.');
});

it('keeps the files each test file depends on, each once, through a save and a merge', function (): void {
    $records = new TestRecords();
    $records->depend('/tests/BigOrderTest.php', ['/tests/OrderTest.php', '/tests/BaseTest.php']);
    $records->depend('/tests/BigOrderTest.php', ['/tests/OrderTest.php']);
    $records->depend('/tests/OtherTest.php', []);

    $other = new TestRecords();
    $other->depend('/tests/BigOrderTest.php', ['/tests/Providers/OrdersTest.php']);
    $other->depend('/tests/CartTest.php', ['/tests/BaseTest.php']);

    /** @var TestRecords $saved */
    $saved = unserialize(serialize($records));

    expect($saved->dependencies)->toBe(['/tests/BigOrderTest.php' => ['/tests/OrderTest.php' => true, '/tests/BaseTest.php' => true]])
        ->and(TestRecords::merge([$saved, $other])->dependencies)->toBe([
            '/tests/BigOrderTest.php' => ['/tests/OrderTest.php' => true, '/tests/BaseTest.php' => true, '/tests/Providers/OrdersTest.php' => true],
            '/tests/CartTest.php' => ['/tests/BaseTest.php' => true],
        ]);
});

it('refuses records saved by a version of sonda whose records did not keep which test files inspect the code', function (): void {
    $serialized = 'O:17:"' . TestRecords::class . '":3:{s:5:"tests";a:0:{}s:5:"pairs";a:0:{}s:12:"dependencies";a:0:{}}';

    expect(fn (): mixed => unserialize($serialized))
        ->toThrow(TypeError::class, 'These test records do not say which test files inspect the code.');
});

it('keeps the test files that inspect the code, each once, through a save and a merge', function (): void {
    $records = new TestRecords();
    $records->inspect('/tests/ArchTest.php');
    $records->inspect('/tests/ArchTest.php');

    $other = new TestRecords();
    $other->inspect('/tests/LayersTest.php');
    $other->inspect('/tests/ArchTest.php');

    /** @var TestRecords $saved */
    $saved = unserialize(serialize($records));

    expect(new TestRecords()->inspecting)->toBe([])
        ->and($saved->inspecting)->toBe(['/tests/ArchTest.php' => true])
        ->and(TestRecords::merge([$saved, $other])->inspecting)->toBe(['/tests/ArchTest.php' => true, '/tests/LayersTest.php' => true]);
});
