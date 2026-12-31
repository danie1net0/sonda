<?php

declare(strict_types=1);

use Sonda\{InstrumentationCache, InstrumentationResult, Probe, Run, TestRecords};

it('saves and loads a run', function (): void {
    $path = TemporaryDirectory::create() . '/run.ser';
    $run = new Run('/cache', ['abc' => ['/app/Order.php', 'key']], ['abc' => [0 => 1]], testRecords(['T::t' => ['/tests/T.php', 'small', true, 0.5, ['abc' => pack('V', 0)]]]));

    $run->save($path);

    expect(Run::load($path))->toEqual($run);
});

it('saves a run private to its owner', function (): void {
    $directory = TemporaryDirectory::create();

    new Run('/cache', ['a' => ['/app/A.php', 'ka']], ['a' => [1 => 1]])->save($directory . '/run.ser');

    expect(fileperms($directory . '/run.ser') & 0o777)->toBe(0o600);
});

it('fails with a message where it cannot write a run whole', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/closed', 0o500);
    $run = new Run('/cache', ['a' => ['/app/A.php', 'ka']], ['a' => [1 => 1]]);

    expect(fn () => $run->save($directory . '/closed/run.ser'))->toThrow(RuntimeException::class, "The directory {$directory}/closed is not writable.");
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root writes anywhere');

it('has no tests nor problems unless given, and was not stopped', function (): void {
    expect(new Run('/cache', [], [])->tests)->toEqual(new TestRecords())
        ->and(new Run('/cache', [], [])->problems)->toBe([])
        ->and(new Run('/cache', [], [])->aborted)->toBeFalse()
        ->and(new Run('/cache', [], [])->ranOutside)->toBe([]);
});

it('merges the files whose code ran outside the tests in every process of a suite', function (): void {
    $merged = Run::merge([new Run('/cache', [], [], ranOutside: ['a' => true, 'b' => true]), new Run('/cache', [], [], ranOutside: ['b' => true, 'c' => true])]);

    expect($merged->ranOutside)->toBe(['a' => true, 'b' => true, 'c' => true]);
});

it('takes a suite as stopped when PHPUnit stopped any of its processes', function (bool $first, bool $second): void {
    $merged = Run::merge([new Run('/cache', [], [], aborted: $first), new Run('/cache', [], [], aborted: $second)]);

    expect($merged->aborted)->toBe($first || $second);
})->with([
    'neither' => [false, false],
    'the first' => [true, false],
    'the second' => [false, true],
    'both' => [true, true],
]);

it('saves and loads whether PHPUnit stopped the run', function (): void {
    $path = TemporaryDirectory::create() . '/run.ser';

    new Run('/cache', [], [], aborted: true)->save($path);

    expect(Run::load($path)->aborted)->toBeTrue();
});

it('merges the problems of every process of a suite, each once', function (): void {
    $merged = Run::merge([new Run('/cache', [], [], problems: ['a', 'b']), new Run('/cache', [], [], problems: ['b', 'c'])]);

    expect($merged->problems)->toBe(['a', 'b', 'c']);
});

it('takes the cache directory of the first run in name order when loading a directory', function (): void {
    $directory = TemporaryDirectory::create();
    new Run('/first-cache', [], [])->save($directory . '/run-a.ser');
    new Run('/second-cache', [], [])->save($directory . '/run-b.ser');

    expect(Run::loadDirectory($directory)->cacheDirectory)->toBe('/first-cache');
});

it('merges the runs of a directory by the number of their process, for the tests to come in the order they ran', function (): void {
    $directory = TemporaryDirectory::create();
    $parentRecords = new TestRecords();
    $parentRecords->add('T::calculates', '/tests/T.php', 'unknown', true, 0.1, ['a' => pack('V', 1)], true);
    $parentRecords->add('T::isolated', '/tests/T.php', 'unknown', true, 0.1, [], true);
    $parentRecords->add('T::calculatesAgain', '/tests/T.php', 'unknown', true, 0.1, ['a' => pack('V', 1)], true);

    $childRecords = new TestRecords();
    $childRecords->add('T::isolated', '/tests/T.php', 'unknown', true, 0.1, ['a' => pack('V', 2)], true);
    // By name, the child of process 13 comes before its parent, process 9.
    new Run('/cache', ['a' => ['/app/A.php', 'ka']], ['a' => [1 => 1]], $parentRecords)->save($directory . '/run-9-ffffffff.ser');
    new Run('/cache', ['a' => ['/app/A.php', 'ka']], ['a' => [2 => 1]], $childRecords)->save($directory . '/run-13-00000000.ser');

    expect(array_keys(Run::loadDirectory($directory)->tests->records))->toBe(['T::calculates', 'T::isolated', 'T::calculatesAgain']);
});

it('keeps once the probes that the tests of different processes hit', function (): void {
    $directory = TemporaryDirectory::create();
    // Made at run time: unserialize() would reuse an interned literal instead of copying it.
    $packed = bin2hex(random_bytes(5000));

    for ($process = 0; $process < 50; $process++) {
        new Run('/cache', [], [], testRecords(["T::t{$process}" => ['/tests/T.php', 'small', true, 0.5, ['file' => $packed]]]))->saveIn($directory);
    }

    $before = memory_get_usage();
    $run = Run::loadDirectory($directory);

    // One copy of the 10 KB list per process would take 500 KB.
    expect(memory_get_usage() - $before)->toBeLessThan(200_000)
        ->and($run->tests->records)->toHaveCount(50)
        ->and($run->tests->pairs)->toBe([['file', $packed]]);
});

it('merges the tests of every process of a suite', function (): void {
    $first = ['/tests/A.php', 'unknown', true, 0.1, ['a' => pack('V', 0)]];
    $second = ['/tests/B.php', 'unknown', false, 0.2, ['b' => pack('V', 1)]];

    $merged = Run::merge([new Run('/cache', [], [], testRecords(['A::a' => $first])), new Run('/cache', [], [], testRecords(['B::b' => $second]))]);

    expect(recordsOf($merged->tests))->toBe(['A::a' => $first, 'B::b' => $second]);
});

it('takes out of the totals what a test hit in the child of an isolated test when the parent leaves the test out, as PHPUnit discards what the child ran', function (): void {
    $directory = TemporaryDirectory::create();
    $childRecords = new TestRecords();
    $childRecords->add('T::noisy', '/tests/T.php', 'unknown', true, 0.1, ['a' => pack('V*', 1, 2)], true);

    $parentRecords = new TestRecords();
    $parentRecords->add('T::noisy', '/tests/T.php', 'unknown', false, 0.0, [], false);
    $parentRecords->add('T::quiet', '/tests/T.php', 'unknown', true, 0.1, ['a' => pack('V', 2), 'b' => pack('V', 5)], true);
    new Run('/cache', ['a' => ['/app/A.php', 'ka']], ['a' => [1 => 1, 2 => 1]], $childRecords)->save($directory . '/run-1-child.ser');
    new Run('/cache', ['a' => ['/app/A.php', 'ka'], 'b' => ['/app/B.php', 'kb']], ['a' => [2 => 1], 'b' => [5 => 1]], $parentRecords)->save($directory . '/run-2-parent.ser');

    $run = Run::loadDirectory($directory);

    expect($run->hits)->toBe(['a' => [2 => 1], 'b' => [5 => 1]])
        ->and($run->tests->records['T::noisy'][5])->toBeFalse()
        ->and($run->tests->records['T::noisy'][2])->toBeFalse();
});

it('keeps the totals of the runs as they are when every test counts where each run counts it', function (): void {
    $first = new TestRecords();
    $first->add('T::a', '/tests/T.php', 'unknown', true, 0.1, ['a' => pack('V', 1)], true);

    $second = new TestRecords();
    $second->add('T::a', '/tests/T.php', 'unknown', true, 0.1, [], true);

    // Probes with no record to come from: the totals of the runs, not the records, make the merge.
    $merged = Run::merge([new Run('/cache', [], ['a' => [1 => 1, 3 => 1]], $first), new Run('/cache', [], ['z' => [0 => 1]], $second)]);

    expect($merged->hits)->toBe(['a' => [1 => 1, 3 => 1], 'z' => [0 => 1]]);
});

it('fails to load a file that is not a run', function (): void {
    $path = TemporaryDirectory::create() . '/run.ser';
    file_put_contents($path, serialize(['not', 'a', 'run']));

    expect(fn (): Run => Run::load($path))
        ->toThrow(RuntimeException::class, "The file {$path} does not hold a sonda run.");
});

it('fails to load a run that another version of sonda saved, with its test records in another shape', function (): void {
    $path = TemporaryDirectory::create() . '/run.ser';
    file_put_contents($path, 'O:9:"' . Run::class . '":5:{s:14:"cacheDirectory";s:6:"/cache";s:5:"files";a:0:{}s:4:"hits";a:0:{}s:5:"tests";a:0:{}s:8:"problems";a:0:{}}');

    expect(fn (): Run => Run::load($path))
        ->toThrow(RuntimeException::class, "The file {$path} holds a run of another version of sonda; run the tests again.");
});

it('fails to load a run that an earlier version of sonda saved, whose test records did not say whether they count', function (): void {
    $path = TemporaryDirectory::create() . '/run.ser';
    file_put_contents($path, 'O:9:"' . Run::class . '":5:{s:14:"cacheDirectory";s:6:"/cache";s:5:"files";a:0:{}s:4:"hits";a:0:{}s:5:"tests";O:17:"' . TestRecords::class . '":2:{s:7:"records";a:0:{}s:5:"pairs";a:0:{}}s:8:"problems";a:0:{}}');

    expect(fn (): Run => Run::load($path))
        ->toThrow(RuntimeException::class, "The file {$path} holds a run of another version of sonda; run the tests again.");
});

it('keeps the error of the records of another version of sonda behind its own', function (): void {
    $path = TemporaryDirectory::create() . '/run.ser';
    file_put_contents($path, 'O:9:"' . Run::class . '":1:{s:5:"tests";O:17:"' . TestRecords::class . '":2:{s:7:"records";a:0:{}s:5:"pairs";a:0:{}}}');

    expect(fn (): Run => Run::load($path))->toThrow(static function (RuntimeException $exception): void {
        expect($exception->getPrevious())->toBeInstanceOf(TypeError::class)
            ->and($exception->getPrevious()?->getMessage())->toBe('These test records do not say whether each counts for the coverage.');
    });
});

it('fails to load a run that sonda 1.0 to 1.10 saved, before runs kept their test records', function (string $serialized): void {
    $path = TemporaryDirectory::create() . '/run.ser';
    file_put_contents($path, $serialized);

    expect(fn (): Run => Run::load($path))
        ->toThrow(RuntimeException::class, "The file {$path} holds a run of another version of sonda; run the tests again.");
})->with([
    'without test records nor problems' => ['O:9:"' . Run::class . '":3:{s:14:"cacheDirectory";s:6:"/cache";s:5:"files";a:0:{}s:4:"hits";a:0:{}}'],
    'with problems, without test records' => ['O:9:"' . Run::class . '":4:{s:14:"cacheDirectory";s:6:"/cache";s:5:"files";a:0:{}s:4:"hits";a:0:{}s:8:"problems";a:0:{}}'],
]);

it('fails to load a missing file', function (): void {
    expect(fn (): Run => Run::load('/missing/run.ser'))
        ->toThrow(RuntimeException::class, 'The file /missing/run.ser could not be read.');
});

it('reads the probes of a file from its cache', function (): void {
    $directory = TemporaryDirectory::create();
    $probes = [0 => new Probe(1, true, 'f', 1, 1)];
    new InstrumentationCache($directory)->store('key', new InstrumentationResult('<?php', $probes));

    expect(new Run($directory, [], [])->probesOf('key'))->toEqual($probes);
});

it('does not revive objects other than runs', function (): void {
    $path = TemporaryDirectory::create() . '/run.ser';
    file_put_contents($path, serialize(new Run('/cache', [], ['abc' => [new ArrayObject()]])));

    expect(Run::load($path)->hits['abc'][0])->toBeInstanceOf(__PHP_Incomplete_Class::class);
});

it('saves under a name of its own in a directory it creates', function (): void {
    $directory = TemporaryDirectory::create() . '/coverage/runs';
    $run = new Run('/cache', ['abc' => ['/app/Order.php', 'key']], ['abc' => [0 => 1]]);

    $first = $run->saveIn($directory);
    $second = $run->saveIn($directory);

    expect($first)->not->toBe($second)
        ->and(fileperms($directory) & 0o777)->toBe(0o700)
        ->and(dirname($first))->toBe($directory)
        ->and(basename($first))->toMatch('/^run-' . getmypid() . '-[0-9a-f]{8}\.ser$/')
        ->and(Run::load($first))->toEqual($run)
        ->and(Run::load($second))->toEqual($run);
});

it('merges the runs of every process of a suite', function (): void {
    $directory = TemporaryDirectory::create();
    new Run('/cache', ['a' => ['/app/A.php', 'ka']], ['a' => [0 => 1]])->saveIn($directory);
    new Run('/cache', ['a' => ['/app/A.php', 'ka'], 'b' => ['/app/B.php', 'kb']], ['a' => [2 => 1], 'b' => [1 => 1]])->saveIn($directory);
    new Run('/cache', ['c' => ['/app/C.php', 'kc']], [])->saveIn($directory);
    file_put_contents($directory . '/notes.txt', 'not a run');

    $run = Run::loadDirectory($directory);
    $firstFileHits = $run->hits['a'];
    ksort($firstFileHits);

    expect($run->cacheDirectory)->toBe('/cache')
        ->and($run->files)->toEqualCanonicalizing(['a' => ['/app/A.php', 'ka'], 'b' => ['/app/B.php', 'kb'], 'c' => ['/app/C.php', 'kc']])
        ->and($firstFileHits)->toBe([0 => 1, 2 => 1])
        ->and($run->hits['b'])->toBe([1 => 1])
        ->and($run->hits)->toHaveCount(2);
});

it('fails to load a directory without runs', function (): void {
    $directory = TemporaryDirectory::create();

    expect(fn (): Run => Run::loadDirectory($directory))
        ->toThrow(RuntimeException::class, "The directory {$directory} has no sonda runs.");
});

it('loads the runs of a directory whose path holds the characters of a glob pattern', function (): void {
    $directory = TemporaryDirectory::create() . '/runs [ci] *?';
    new Run('/cache', ['a' => ['/app/A.php', 'ka']], ['a' => [0 => 1]])->saveIn($directory);

    expect(Run::loadDirectory($directory)->hits)->toBe(['a' => [0 => 1]]);
});

it('loads only the files named as runs, next to the lists and the other files of the directory', function (): void {
    $directory = TemporaryDirectory::create();
    new Run('/cache', ['a' => ['/app/A.php', 'ka']], [])->save($directory . '/run-1.ser');
    file_put_contents($directory . '/loaded-1.ser', 'not a run');
    file_put_contents($directory . '/run-1.list', 'not a run');

    expect(Run::loadDirectory($directory)->files)->toBe(['a' => ['/app/A.php', 'ka']]);
});

it('fails to load a directory that is not there', function (): void {
    $directory = TemporaryDirectory::create() . '/missing';

    expect(fn (): Run => Run::loadDirectory($directory))
        ->toThrow(RuntimeException::class, "The directory {$directory} has no sonda runs.");
});

it('keeps the cache directory of the first run when merging', function (): void {
    $merged = Run::merge([new Run('/first', [], []), new Run('/second', [], [])]);

    expect($merged->cacheDirectory)->toBe('/first');
});

it('reads the line map and the analysis copy of a view from its cache', function (): void {
    $directory = TemporaryDirectory::create();
    new InstrumentationCache($directory)->store('view', new InstrumentationResult('<?php', [], [1 => 4], '<?php clean();'));
    $run = new Run($directory, [], []);

    expect($run->lineMapOf('view'))->toBe([1 => 4])
        ->and($run->lineMapOf('missing'))->toBeNull()
        ->and($run->analysisPathOf('view'))->toBe($directory . '/view.view.php');
});
