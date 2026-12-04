<?php

declare(strict_types=1);

use Sonda\Run;
use Sonda\Project\TestMap;
use Tests\Fixtures\RevivalWitness;

/**
 * A run whose tests in each test file hit the files given.
 *
 * @param array<string, list<string>> $hitsByTestFile test file => source files its single test hit
 */
function runOfTests(array $hitsByTestFile): Run
{
    $files = [];
    $tests = [];

    foreach ($hitsByTestFile as $testFile => $sources) {
        $packed = [];

        foreach ($sources as $source) {
            $fileId = substr(sha1($source), 0, 12);
            $files[$fileId] = [$source, 'key'];
            $packed[$fileId] = pack('V', 0);
        }

        $tests[$testFile . '::test'] = [$testFile, 'unknown', true, 0.0, $packed];
    }

    return new Run('/cache', $files, [], testRecords($tests));
}

/** What a map of this format holds, with the sources given, as the file saves it. */
function savedMap(mixed $sources): string
{
    $saved = [];
    $saved['format'] = 2;
    $saved['sources'] = $sources;

    return serialize($saved);
}

/** Test files that exist, for the map to keep. @return array{0: string, 1: string, 2: string} */
function existingTestFiles(): array
{
    $directory = TemporaryDirectory::create();
    $files = [];
    $files[] = $directory . '/ATest.php';
    $files[] = $directory . '/BTest.php';
    $files[] = $directory . '/CTest.php';

    foreach ($files as $file) {
        touch($file);
    }

    return $files;
}

it('starts empty when nothing was saved, and when the file holds something else', function (): void {
    $path = TemporaryDirectory::create() . '/tests.map';

    expect(TestMap::load($path, '/project')->sources)->toBe([]);

    file_put_contents($path, savedMap(['not' => 'a map']));

    expect(TestMap::load($path, '/project')->sources)->toBe([]);
});

it('saves the format of the map with its sources', function (): void {
    $path = TemporaryDirectory::create() . '/tests.map';

    new TestMap(['/project/tests/ATest.php' => ['/project/app/A.php']])->save($path, '/project');

    expect(file_get_contents($path))->toBe(savedMap(['tests/ATest.php' => ['app/A.php']]));
});

it('reads a map of another format as an empty one, for the run to build it again', function (string $contents): void {
    $path = TemporaryDirectory::create() . '/tests.map';
    file_put_contents($path, $contents);

    expect(TestMap::load($path, '/project')->sources)->toBe([]);
})->with([
    'a map saved before the format had a number' => [serialize(['tests/Contract/RepositoryContract.php' => ['src/MemoryRepository.php']])],
    'an older format' => [serialize(['format' => 1, 'sources' => ['tests/ATest.php' => ['app/A.php']]])],
    'a newer format' => [serialize(['format' => 3, 'sources' => ['tests/ATest.php' => ['app/A.php']]])],
    'a format that is no number' => [serialize(['format' => '2', 'sources' => ['tests/ATest.php' => ['app/A.php']]])],
    'no format' => [serialize(['sources' => ['tests/ATest.php' => ['app/A.php']]])],
    'an object with a format and sources' => ['O:8:"stdClass":2:{s:6:"format";i:2;s:7:"sources";a:1:{s:15:"tests/ATest.php";a:1:{i:0;s:9:"app/A.php";}}}'],
]);

it('reads a map of this format without sources as an empty one', function (): void {
    $path = TemporaryDirectory::create() . '/tests.map';
    file_put_contents($path, serialize(['format' => 2]));

    expect(TestMap::load($path, '/project')->sources)->toBe([]);
});

it('starts empty when the file cannot be read', function (): void {
    $path = TemporaryDirectory::create() . '/tests.map';
    new TestMap(['/project/tests/OrderTest.php' => ['/project/app/Order.php']])->save($path, '/project');
    chmod($path, 0o000);
    set_error_handler(static fn (): bool => true);

    try {
        $sources = TestMap::load($path, '/project')->sources;
    } finally {
        restore_error_handler();
        chmod($path, 0o600);
    }

    expect($sources)->toBe([]);
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root reads anything');

it('saves and loads a map, leaving no temporary file behind', function (): void {
    $directory = TemporaryDirectory::create();
    $map = new TestMap(['/project/tests/ATest.php' => ['/project/app/A.php', '/vendor/lib/B.php']]);

    $map->save($directory . '/maps/tests.map', '/project/');

    expect(TestMap::load($directory . '/maps/tests.map', '/project'))->toEqual($map)
        ->and(TestMap::load($directory . '/maps/tests.map', '/checkout/'))->toEqual(new TestMap(['/checkout/tests/ATest.php' => ['/checkout/app/A.php', '/vendor/lib/B.php']]))
        ->and((string) file_get_contents($directory . '/maps/tests.map'))->toContain('"tests/ATest.php"')->toContain('"app/A.php"')->not->toContain('/project')
        ->and(glob($directory . '/maps/*'))->toBe([$directory . '/maps/tests.map']);
});

it('saves a map in a directory it creates, leaving no temporary file behind', function (): void {
    $directory = TemporaryDirectory::create();
    $map = new TestMap(['/tests/ATest.php' => ['/app/A.php']]);

    $map->save($directory . '/tests.map', '/project');

    expect(TestMap::load($directory . '/tests.map', '/project'))->toEqual($map)
        ->and(glob($directory . '/*'))->toBe([$directory . '/tests.map']);
});

it('reads a map holding objects as an empty one, without reviving them', function (): void {
    $path = TemporaryDirectory::create() . '/tests.map';
    file_put_contents($path, savedMap(['tests/ATest.php' => [new RevivalWitness()]]));
    RevivalWitness::$revived = false;

    expect(TestMap::load($path, '/project')->sources)->toBe([])
        ->and(RevivalWitness::$revived)->toBeFalse();
});

it('reads anything but test files mapped to lists of source files as an empty map, without a warning', function (string $contents): void {
    $path = TemporaryDirectory::create() . '/tests.map';
    file_put_contents($path, $contents);
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $sources = TestMap::load($path, '/project')->sources;
    } finally {
        restore_error_handler();
    }

    expect($sources)->toBe([])
        ->and($warnings)->toBe([]);
})->with([
    'no serialization' => ['not serialized'],
    'a cut file' => [substr(savedMap(['tests/ATest.php' => ['app/A.php']]), 0, 40)],
    'a scalar' => [savedMap('tests/ATest.php')],
    'a list of paths' => [savedMap(['tests/ATest.php'])],
    'a map object without its properties' => ['a:2:{s:6:"format";i:2;s:7:"sources";O:21:"Sonda\\Project\\TestMap":0:{}}'],
    'a map object with another property' => ['a:2:{s:6:"format";i:2;s:7:"sources";O:21:"Sonda\\Project\\TestMap":1:{s:5:"tests";a:0:{}}}'],
    'a map object with its sources' => [savedMap(new TestMap(['tests/ATest.php' => ['app/A.php']]))],
    'a whole map object' => [serialize(new TestMap(['tests/ATest.php' => ['app/A.php']]))],
    'sources that are no array' => [savedMap(['tests/ATest.php' => 'app/A.php'])],
    'a test file that is no string' => [savedMap([7 => []])],
    'a source file that is no string' => [savedMap(['tests/ATest.php' => [['app/A.php']]])],
    'source files that are no list' => [savedMap(['tests/ATest.php' => ['first' => 'app/A.php']])],
    'a null source file' => [savedMap(['tests/ATest.php' => [null]])],
]);

it('starts only from a run of the whole suite that passed, and grows from any run', function (): void {
    $map = new TestMap(['/project/tests/ATest.php' => []]);

    expect(new TestMap()->learnsFrom(true))->toBeTrue()
        ->and(new TestMap()->learnsFrom(false))->toBeFalse()
        ->and($map->learnsFrom(true))->toBeTrue()
        ->and($map->learnsFrom(false))->toBeTrue();
});

it('lists the test files none of whose tests a run recorded, which keep it from starting a map', function (): void {
    $run = runOfTests(['/tests/BTest.php' => [], '/tests/DTest.php' => []]);

    expect(TestMap::unrecorded($run, ['/tests/ATest.php', '/tests/BTest.php', '/tests/CTest.php', '/tests/DTest.php']))->toBe(['/tests/ATest.php', '/tests/CTest.php'])
        ->and(TestMap::unrecorded($run, ['/tests/BTest.php', '/tests/DTest.php']))->toBe([]);
});

it('maps each test file of a run to the source files its tests ran, sorted', function (): void {
    [$firstTest, $secondTest] = existingTestFiles();

    $map = new TestMap()->updatedWith(runOfTests([$firstTest => ['/app/Z.php', '/app/A.php'], $secondTest => []]));

    expect($map->sources)->toBe([$firstTest => ['/app/A.php', '/app/Z.php'], $secondTest => []]);
});

it('merges the tests of one test file, each source file once', function (): void {
    [$firstTest] = existingTestFiles();
    $run = new Run('/cache', ['x' => ['/app/X.php', 'k'], 'y' => ['/app/Y.php', 'k'], 'z' => ['/app/Z.php', 'k']], [], testRecords([
        $firstTest . '::first' => [$firstTest, 'unknown', true, 0.0, ['x' => pack('V', 0), 'z' => pack('V', 0)]],
        $firstTest . '::second' => [$firstTest, 'unknown', true, 0.0, ['x' => pack('V', 1), 'y' => pack('V', 0)]],
    ]));

    expect(new TestMap()->updatedWith($run)->sources)->toBe([$firstTest => ['/app/X.php', '/app/Y.php', '/app/Z.php']]);
});

it('maps no test file to a source file its tests only loaded, which a later test uses unseen', function (): void {
    [$firstTest] = existingTestFiles();
    $run = new Run('/cache', ['s' => ['/app/Status.php', 'k'], 'o' => ['/app/Order.php', 'k']], [], testRecords([
        $firstTest . '::first' => [$firstTest, 'unknown', true, 0.0, ['s' => '', 'o' => pack('V', 0)]],
    ]));

    expect(new TestMap()->updatedWith($run)->sources)->toBe([$firstTest => ['/app/Order.php']]);
});

it('maps the test file that only loaded a source file to it once a test runs its code, for a change of it to run both', function (): void {
    [$firstTest, $secondTest] = existingTestFiles();
    $run = new Run('/cache', ['o' => ['/app/Order.php', 'k'], 'z' => ['/app/Zone.php', 'k']], [], testRecords([
        $firstTest . '::limit' => [$firstTest, 'unknown', true, 0.0, ['z' => '', 'o' => '']],
        $secondTest . '::total' => [$secondTest, 'unknown', true, 0.0, ['o' => pack('V', 0)]],
    ]));

    $map = new TestMap()->updatedWith($run);

    expect($map->sources)->toBe([$firstTest => ['/app/Order.php'], $secondTest => ['/app/Order.php']])
        ->and($map->testsOf(['/app/Order.php']))->toBe([$firstTest, $secondTest]);
});

it('maps the test file that only loaded a source file to it when the map already knows a test that runs its code', function (): void {
    [$firstTest, $secondTest] = existingTestFiles();
    $run = new Run('/cache', ['o' => ['/app/Order.php', 'k']], [], testRecords([
        $firstTest . '::limit' => [$firstTest, 'unknown', true, 0.0, ['o' => '']],
    ]));

    $map = new TestMap([$secondTest => ['/app/Order.php']])->updatedWith($run);

    expect($map->sources)->toBe([$firstTest => ['/app/Order.php'], $secondTest => ['/app/Order.php']]);
});

it('maps no test file to a source file it only loaded when the test that ran its code is gone', function (): void {
    [$firstTest] = existingTestFiles();
    $run = new Run('/cache', ['o' => ['/app/Order.php', 'k']], [], testRecords([
        $firstTest . '::limit' => [$firstTest, 'unknown', true, 0.0, ['o' => '']],
    ]));

    $map = new TestMap(['/gone/OrderTest.php' => ['/app/Order.php']])->updatedWith($run);

    expect($map->sources)->toBe([$firstTest => []]);
});

it('adds what a test file ran to what it ran before, and keeps the test files the run did not run', function (): void {
    [$firstTest, $secondTest] = existingTestFiles();
    $before = new TestMap([$firstTest => ['/app/Kept.php', '/app/Measured.php'], $secondTest => ['/app/Other.php']]);

    $map = $before->updatedWith(runOfTests([$firstTest => ['/app/New.php', '/app/Measured.php']]));

    expect($map->sources)->toBe([$firstTest => ['/app/Kept.php', '/app/Measured.php', '/app/New.php'], $secondTest => ['/app/Other.php']]);
});

it('keeps what the tests of a file ran when a run ran only some of them', function (): void {
    [$firstTest] = existingTestFiles();
    $full = new Run('/cache', ['a' => ['/app/A.php', 'k'], 'b' => ['/app/B.php', 'k']], [], testRecords([
        $firstTest . '::first' => [$firstTest, 'unknown', true, 0.0, ['a' => pack('V', 0)]],
        $firstTest . '::second' => [$firstTest, 'unknown', true, 0.0, ['b' => pack('V', 0)]],
    ]));
    $filtered = new Run('/cache', ['a' => ['/app/A.php', 'k']], [], testRecords([
        $firstTest . '::first' => [$firstTest, 'unknown', true, 0.0, ['a' => pack('V', 0)]],
    ]));

    expect(new TestMap()->updatedWith($full)->updatedWith($filtered)->testsOf(['/app/B.php']))->toBe([$firstTest]);
});

it('forgets the test files gone from disk', function (): void {
    [$firstTest] = existingTestFiles();

    $map = new TestMap(['/gone/GoneTest.php' => ['/app/A.php'], $firstTest => ['/app/A.php']])->updatedWith(runOfTests([]));

    expect($map->sources)->toBe([$firstTest => ['/app/A.php']]);
});

it('sorts the test files', function (): void {
    [$firstTest, $secondTest, $thirdTest] = existingTestFiles();

    $map = new TestMap([$thirdTest => [], $firstTest => []])->updatedWith(runOfTests([$secondTest => []]));

    expect(array_keys($map->sources))->toBe([$firstTest, $secondTest, $thirdTest]);
});

it('lists the test files whose tests ran any of the source files', function (): void {
    $map = new TestMap(['/tests/ATest.php' => ['/app/A.php'], '/tests/BTest.php' => ['/app/B.php', '/app/C.php'], '/tests/CTest.php' => ['/app/C.php']]);

    expect($map->testsOf(['/app/C.php']))->toBe(['/tests/BTest.php', '/tests/CTest.php'])
        ->and($map->testsOf(['/app/A.php', '/app/B.php']))->toBe(['/tests/ATest.php', '/tests/BTest.php'])
        ->and($map->testsOf([]))->toBe([]);
});

it('leaves no error behind for the error handlers that come after its own', function (): void {
    $path = TemporaryDirectory::create() . '/tests.map';
    file_put_contents($path, 'not serialized');
    $displayed = (string) ini_get('display_errors');
    ini_set('display_errors', '0');
    error_clear_last();

    try {
        $sources = TestMap::load($path, '/project')->sources;
    } finally {
        ini_set('display_errors', $displayed);
    }

    expect($sources)->toBe([])
        ->and(error_get_last())->toBeNull();
});
