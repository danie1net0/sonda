<?php

declare(strict_types=1);

use Sonda\Run;
use Sonda\Project\{TestFiles, TestMap};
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

/** What a map of this format holds, with the source files given, as the file saves it. */
function savedMap(mixed $sources, mixed $loaded = [], mixed $ranOutside = [], mixed $dependencies = [], mixed $unseen = []): string
{
    $saved = [];
    $saved['format'] = 6;
    $saved['sources'] = $sources;
    $saved['loaded'] = $loaded;
    $saved['ranOutside'] = $ranOutside;
    $saved['dependencies'] = $dependencies;
    $saved['unseen'] = $unseen;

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

it('saves the format of the map with the source files the tests ran and those they only loaded, the test files they depend on and those whose dependencies it cannot see', function (): void {
    $path = TemporaryDirectory::create() . '/tests.map';

    new TestMap(['/project/tests/ATest.php' => ['/project/app/A.php']], ['/project/tests/BTest.php' => ['/project/app/B.php']], ['/project/app/Rates.php'], ['/project/tests/BTest.php' => ['/project/tests/ATest.php']], ['/project/tests/ArchTest.php'])->save($path, '/project');

    expect(file_get_contents($path))->toBe(savedMap(['tests/ATest.php' => ['app/A.php']], ['tests/BTest.php' => ['app/B.php']], ['app/Rates.php'], ['tests/BTest.php' => ['tests/ATest.php']], ['tests/ArchTest.php']));
});

it('reads a map of another format as an empty one, for the run to build it again', function (string $contents): void {
    $path = TemporaryDirectory::create() . '/tests.map';
    file_put_contents($path, $contents);

    expect(TestMap::load($path, '/project')->sources)->toBe([]);
})->with([
    'a map saved before the format had a number' => [serialize(['tests/Contract/RepositoryContract.php' => ['src/MemoryRepository.php']])],
    'an older format' => [serialize(['format' => 1, 'sources' => ['tests/ATest.php' => ['app/A.php']]])],
    'the format that kept no source file only loaded' => [serialize(['format' => 2, 'sources' => ['tests/ATest.php' => ['app/A.php']]])],
    'the format that kept no test file another depends on' => [serialize(['format' => 3, 'sources' => ['tests/ATest.php' => ['app/A.php']], 'loaded' => [], 'ranOutside' => []])],
    'the format that knew test files the whole suite does not run' => [serialize(['format' => 4, 'sources' => ['tests/ATest.php' => ['app/A.php']], 'loaded' => [], 'ranOutside' => [], 'dependencies' => []])],
    'the format that kept no test file whose dependencies it cannot see' => [serialize(['format' => 5, 'sources' => ['tests/ATest.php' => ['app/A.php']], 'loaded' => [], 'ranOutside' => [], 'dependencies' => []])],
    'a newer format' => [serialize(['format' => 7, 'sources' => ['tests/ATest.php' => ['app/A.php']], 'loaded' => [], 'ranOutside' => [], 'dependencies' => []])],
    'a format that is no number' => [serialize(['format' => '6', 'sources' => ['tests/ATest.php' => ['app/A.php']], 'loaded' => [], 'ranOutside' => [], 'dependencies' => []])],
    'no format' => [serialize(['sources' => ['tests/ATest.php' => ['app/A.php']]])],
    'an object with a format and sources' => ['O:8:"stdClass":2:{s:6:"format";i:2;s:7:"sources";a:1:{s:15:"tests/ATest.php";a:1:{i:0;s:9:"app/A.php";}}}'],
]);

it('reads a map of this format without sources as an empty one', function (): void {
    $path = TemporaryDirectory::create() . '/tests.map';
    file_put_contents($path, serialize(['format' => 6]));

    expect(TestMap::load($path, '/project'))->toEqual(new TestMap());
});

it('reads a map whose source files only loaded are anything but test files mapped to lists of paths as an empty one', function (mixed $loaded): void {
    $path = TemporaryDirectory::create() . '/tests.map';
    file_put_contents($path, savedMap(['tests/ATest.php' => ['app/A.php']], $loaded));

    expect(TestMap::load($path, '/project'))->toEqual(new TestMap());
})->with([
    'a test file that is no string' => [[7 => []]],
    'source files that are no list' => [['tests/ATest.php' => ['first' => 'app/A.php']]],
]);

it('reads a map of this format without one of its lists as an empty one', function (string $missing): void {
    $path = TemporaryDirectory::create() . '/tests.map';
    $saved = unserialize(savedMap(['tests/ATest.php' => ['app/A.php']], ['tests/ATest.php' => ['app/B.php']], ['app/C.php'], ['tests/ATest.php' => ['tests/BaseTest.php']], ['tests/ATest.php']));
    unset($saved[$missing]);
    file_put_contents($path, serialize($saved));

    expect(TestMap::load($path, '/project'))->toEqual(new TestMap());
})->with(['sources', 'loaded', 'ranOutside', 'dependencies', 'unseen']);

it('reads a map whose test files it cannot see the dependencies of are no list of paths as an empty one', function (mixed $unseen): void {
    $path = TemporaryDirectory::create() . '/tests.map';
    file_put_contents($path, savedMap(['tests/ATest.php' => ['app/A.php']], [], [], [], $unseen));

    expect(TestMap::load($path, '/project'))->toEqual(new TestMap());
})->with([
    'a path' => ['tests/ATest.php'],
    'paths that are no list' => [['first' => 'tests/ATest.php']],
    'a path that is no string' => [[7]],
]);

it('reads a map whose test files depended on are anything but test files mapped to lists of paths as an empty one', function (mixed $dependencies): void {
    $path = TemporaryDirectory::create() . '/tests.map';
    file_put_contents($path, savedMap(['tests/ATest.php' => ['app/A.php']], [], [], $dependencies));

    expect(TestMap::load($path, '/project'))->toEqual(new TestMap());
})->with([
    'a path' => ['tests/BaseTest.php'],
    'a test file that is no string' => [[7 => []]],
    'test files that are no list' => [['tests/ATest.php' => ['first' => 'tests/BaseTest.php']]],
]);

it('reads a map whose source files run outside the tests are no list of paths as an empty one', function (mixed $ranOutside): void {
    $path = TemporaryDirectory::create() . '/tests.map';
    file_put_contents($path, savedMap(['tests/ATest.php' => ['app/A.php']], [], $ranOutside));

    expect(TestMap::load($path, '/project'))->toEqual(new TestMap());
})->with([
    'a path' => ['app/A.php'],
    'paths that are no list' => [['first' => 'app/A.php']],
    'a path that is no string' => [[7]],
]);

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
    $map = new TestMap(['/project/tests/ATest.php' => ['/project/app/A.php', '/vendor/lib/B.php']], ['/project/tests/ATest.php' => ['/project/app/Status.php']], ['/project/app/Rates.php'], ['/project/tests/ATest.php' => ['/project/tests/BaseTest.php']], ['/project/tests/ArchTest.php']);

    $map->save($directory . '/maps/tests.map', '/project/');

    expect(TestMap::load($directory . '/maps/tests.map', '/project'))->toEqual($map)
        ->and(TestMap::load($directory . '/maps/tests.map', '/checkout/'))->toEqual(new TestMap(['/checkout/tests/ATest.php' => ['/checkout/app/A.php', '/vendor/lib/B.php']], ['/checkout/tests/ATest.php' => ['/checkout/app/Status.php']], ['/checkout/app/Rates.php'], ['/checkout/tests/ATest.php' => ['/checkout/tests/BaseTest.php']], ['/checkout/tests/ArchTest.php']))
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
    'a map object without its properties' => ['a:2:{s:6:"format";i:6;s:7:"sources";O:21:"Sonda\\Project\\TestMap":0:{}}'],
    'a map object with another property' => ['a:2:{s:6:"format";i:6;s:7:"sources";O:21:"Sonda\\Project\\TestMap":1:{s:5:"tests";a:0:{}}}'],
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

it('lists the test files none of whose tests a run recorded, among those that declare tests, which keep it from starting a map', function (): void {
    $directory = TemporaryDirectory::create();
    $files = [];

    foreach (['ATest' => 'final class ATest {}', 'BTest' => 'final class BTest {}', 'CTest' => "it('works');", 'DTest' => 'final class DTest {}', 'BaseTest' => 'abstract class BaseTest {}'] as $name => $code) {
        $files[$name] = $directory . "/{$name}.php";
        file_put_contents($files[$name], "<?php {$code}");
    }

    $run = runOfTests([$files['BTest'] => [], $files['DTest'] => []]);

    expect(TestMap::unrecorded($run, [$files['ATest'], $files['BTest'], $files['BaseTest'], $files['CTest'], $files['DTest']]))->toBe([$files['ATest'], $files['CTest']])
        ->and(TestMap::unrecorded($run, [$files['BTest'], $files['DTest']]))->toBe([]);
});

it('maps each test file of a run to the source files its tests ran, sorted', function (): void {
    $testFiles = existingTestFiles();
    [$firstTest, $secondTest] = $testFiles;

    $map = new TestMap()->updatedWith(runOfTests([$firstTest => ['/app/Z.php', '/app/A.php'], $secondTest => []]), $testFiles);

    expect($map->sources)->toBe([$firstTest => ['/app/A.php', '/app/Z.php'], $secondTest => []]);
});

it('merges the tests of one test file, each source file once', function (): void {
    [$firstTest] = existingTestFiles();
    $run = new Run('/cache', ['x' => ['/app/X.php', 'k'], 'y' => ['/app/Y.php', 'k'], 'z' => ['/app/Z.php', 'k']], [], testRecords([
        $firstTest . '::first' => [$firstTest, 'unknown', true, 0.0, ['x' => pack('V', 0), 'z' => pack('V', 0)]],
        $firstTest . '::second' => [$firstTest, 'unknown', true, 0.0, ['x' => pack('V', 1), 'y' => pack('V', 0)]],
    ]));

    expect(new TestMap()->updatedWith($run, [$firstTest])->sources)->toBe([$firstTest => ['/app/X.php', '/app/Y.php', '/app/Z.php']]);
});

it('keeps apart the source files a test only loaded, which no test runs for a change of them while no test runs their code', function (): void {
    [$firstTest] = existingTestFiles();
    $run = new Run('/cache', ['s' => ['/app/Status.php', 'k'], 'o' => ['/app/Order.php', 'k']], [], testRecords([
        $firstTest . '::first' => [$firstTest, 'unknown', true, 0.0, ['s' => '', 'o' => pack('V', 0)]],
    ]));

    $map = new TestMap()->updatedWith($run, [$firstTest]);

    expect($map->sources)->toBe([$firstTest => ['/app/Order.php']])
        ->and($map->loaded)->toBe([$firstTest => ['/app/Status.php']])
        ->and($map->testsOf('/app/Status.php'))->toBe([]);
});

it('runs for a change of a source file the test files that only loaded it once a test runs its code', function (): void {
    $testFiles = existingTestFiles();
    [$firstTest, $secondTest, $thirdTest] = $testFiles;
    $run = new Run('/cache', ['o' => ['/app/Order.php', 'k'], 'z' => ['/app/Zone.php', 'k']], [], testRecords([
        $thirdTest . '::limit' => [$thirdTest, 'unknown', true, 0.0, ['z' => '', 'o' => '']],
        $secondTest . '::total' => [$secondTest, 'unknown', true, 0.0, ['o' => pack('V', 0)]],
        $firstTest . '::zone' => [$firstTest, 'unknown', true, 0.0, ['z' => '']],
    ]));

    $map = new TestMap()->updatedWith($run, $testFiles);

    expect($map->sources)->toBe([$firstTest => [], $secondTest => ['/app/Order.php'], $thirdTest => []])
        ->and($map->loaded)->toBe([$firstTest => ['/app/Zone.php'], $thirdTest => ['/app/Order.php', '/app/Zone.php']])
        ->and($map->testsOf('/app/Order.php'))->toBe([$secondTest, $thirdTest])
        ->and($map->testsOf('/app/Zone.php'))->toBe([]);
});

it('adds what a test file only loaded to what it loaded before, and forgets the test files gone from disk', function (): void {
    $testFiles = existingTestFiles();
    [$firstTest, $secondTest] = $testFiles;
    $run = new Run('/cache', ['o' => ['/app/Order.php', 'k']], [], testRecords([
        $firstTest . '::limit' => [$firstTest, 'unknown', true, 0.0, ['o' => '']],
    ]));

    $map = new TestMap([], [$firstTest => ['/app/Zone.php'], $secondTest => ['/app/Kept.php'], '/gone/OrderTest.php' => ['/app/Order.php']])->updatedWith($run, $testFiles);

    expect($map->loaded)->toBe([$firstTest => ['/app/Order.php', '/app/Zone.php'], $secondTest => ['/app/Kept.php']]);
});

it('keeps a test file that only loaded a source file, for a change of it to run that test once a later run adds one that runs its code', function (): void {
    $testFiles = existingTestFiles();
    [$firstTest, $secondTest] = $testFiles;
    $root = dirname($firstTest);
    $path = TemporaryDirectory::create() . '/tests.map';
    $limit = new Run('/cache', ['o' => [$root . '/app/Order.php', 'k']], [], testRecords([
        $firstTest . '::limit' => [$firstTest, 'unknown', true, 0.0, ['o' => '']],
    ]));
    $total = new Run('/cache', ['o' => [$root . '/app/Order.php', 'k']], [], testRecords([
        $secondTest . '::total' => [$secondTest, 'unknown', true, 0.0, ['o' => pack('V', 0)]],
    ]));

    new TestMap()->updatedWith($limit, $testFiles)->save($path, $root);

    expect(TestMap::load($path, $root)->testsOf($root . '/app/Order.php'))->toBe([])
        ->and(TestMap::load($path, $root)->updatedWith($total, $testFiles)->testsOf($root . '/app/Order.php'))->toEqualCanonicalizing([$firstTest, $secondTest]);
});

it('adds the source files whose code a run ran outside the tests to those of before, each once and sorted', function (): void {
    $run = new Run('/cache', ['r' => ['/app/Rates.php', 'k'], 'b' => ['/app/Boot.php', 'k'], 'p' => ['/app/Price.php', 'k']], [], ranOutside: ['r' => true, 'b' => true]);

    expect(new TestMap(ranOutside: ['/app/Rates.php', '/app/Zone.php'])->updatedWith($run, [])->ranOutside)->toBe(['/app/Boot.php', '/app/Rates.php', '/app/Zone.php']);
});

it('adds what a test file ran to what it ran before, and keeps the test files the run did not run', function (): void {
    $testFiles = existingTestFiles();
    [$firstTest, $secondTest] = $testFiles;
    $before = new TestMap([$firstTest => ['/app/Kept.php', '/app/Measured.php'], $secondTest => ['/app/Other.php']]);

    $map = $before->updatedWith(runOfTests([$firstTest => ['/app/New.php', '/app/Measured.php']]), $testFiles);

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

    expect(new TestMap()->updatedWith($full, [$firstTest])->updatedWith($filtered, [$firstTest])->testsOf('/app/B.php'))->toBe([$firstTest]);
});

it('forgets the test files the whole suite no longer runs, gone from disk or left out of the suites, and learns none it does not run', function (): void {
    [$firstTest, $secondTest, $thirdTest] = existingTestFiles();
    $run = runOfTests([$secondTest => ['/app/B.php'], $thirdTest => ['/app/C.php']]);
    $run->tests->depend($thirdTest, [$firstTest]);

    $map = new TestMap(['/gone/GoneTest.php' => ['/app/A.php'], $firstTest => ['/app/A.php'], $secondTest => ['/app/A.php']], [$secondTest => ['/app/Z.php']], [], [$secondTest => [$firstTest]])->updatedWith($run, [$firstTest]);

    expect($map)->toEqual(new TestMap([$firstTest => ['/app/A.php']]));
});

it('sorts the test files', function (): void {
    $testFiles = existingTestFiles();
    [$firstTest, $secondTest, $thirdTest] = $testFiles;

    $map = new TestMap([$thirdTest => [], $firstTest => []])->updatedWith(runOfTests([$secondTest => []]), $testFiles);

    expect(array_keys($map->sources))->toBe([$firstTest, $secondTest, $thirdTest]);
});

it('lists the test files whose tests ran a source file', function (): void {
    $map = new TestMap(['/tests/ATest.php' => ['/app/A.php'], '/tests/BTest.php' => ['/app/B.php', '/app/C.php'], '/tests/CTest.php' => ['/app/C.php']]);

    expect($map->testsOf('/app/C.php'))->toBe(['/tests/BTest.php', '/tests/CTest.php'])
        ->and($map->testsOf('/app/A.php'))->toBe(['/tests/ATest.php'])
        ->and($map->testsOf('/app/D.php'))->toBe([]);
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

it('maps each test file of a run to the other test files of the whole suite it depends on, sorted, added to those it depended on', function (): void {
    [$firstTest, $secondTest, $thirdTest] = existingTestFiles();
    $directory = dirname($firstTest);
    touch($directory . '/BaseTest.php');
    touch($directory . '/LeftOutTest.php');
    $run = runOfTests([$firstTest => [], $secondTest => []]);
    $run->tests->depend($firstTest, [$firstTest, $thirdTest, '/vendor/phpunit/phpunit/src/Framework/TestCase.php', $directory . '/Support/Helper.php', $directory . '/LeftOutTest.php', $secondTest]);
    $run->tests->depend($secondTest, [$secondTest]);

    $before = new TestMap([], [], [], [$firstTest => [$directory . '/BaseTest.php'], '/gone/GoneTest.php' => [$secondTest]]);

    $map = $before->updatedWith($run, [$directory . '/BaseTest.php', $firstTest, $secondTest, $thirdTest]);

    expect($map->dependencies)->toBe([$firstTest => [$secondTest, $directory . '/BaseTest.php', $thirdTest], $secondTest => []])
        ->and($map->dependentsOf($thirdTest))->toBe([$firstTest])
        ->and($map->dependentsOf($firstTest))->toBe([]);
});

it('keeps that a test file depends on a test file of the whole suite reached through a symbolic link, by its real path', function (): void {
    $root = TemporaryDirectory::create();
    mkdir($root . '/tests');
    mkdir($root . '/shared');
    file_put_contents($root . '/tests/BigOrderTest.php', '<?php final class BigOrderTest extends OrderTest {}');
    file_put_contents($root . '/shared/OrderTest.php', '<?php class OrderTest {}');
    symlink($root . '/shared', $root . '/tests/Shared');
    $run = runOfTests([$root . '/tests/BigOrderTest.php' => [], $root . '/shared/OrderTest.php' => []]);
    $run->tests->depend($root . '/tests/BigOrderTest.php', [$root . '/tests/BigOrderTest.php', $root . '/shared/OrderTest.php']);

    $map = new TestMap()->updatedWith($run, TestFiles::in([[$root . '/tests', '', 'Test.php', []]]));

    expect($map->dependentsOf($root . '/shared/OrderTest.php'))->toBe([$root . '/tests/BigOrderTest.php']);
});

it('keeps the test files of the whole suite whose dependencies it cannot see, sorted, added to those of before: one with a test that inspects the code, or one that hit no probe', function (): void {
    $directory = TemporaryDirectory::create();
    $testFiles = [];

    foreach (['ArchTest', 'BeforeTest', 'EmptyTest', 'LoadedTest', 'MixedTest', 'RanTest'] as $name) {
        $testFiles[$name] = $directory . "/{$name}.php";
        touch($testFiles[$name]);
    }

    $run = new Run('/cache', ['o' => ['/app/Order.php', 'k'], 's' => ['/app/Status.php', 'k']], [], testRecords([
        'RanTest::total' => [$testFiles['RanTest'], 'unknown', true, 0.0, ['o' => pack('V', 0), 's' => '']],
        'MixedTest::total' => [$testFiles['MixedTest'], 'unknown', true, 0.0, ['o' => pack('V', 0)]],
        'MixedTest::reflects' => [$testFiles['MixedTest'], 'unknown', true, 0.0, ['s' => '']],
        'LoadedTest::status' => [$testFiles['LoadedTest'], 'unknown', true, 0.0, ['s' => '', 'o' => '']],
        'EmptyTest::nothing' => [$testFiles['EmptyTest'], 'unknown', true, 0.0, []],
        'ArchTest::layers' => [$testFiles['ArchTest'], 'unknown', true, 0.0, ['o' => pack('V', 0)]],
        '/elsewhere/OutsideTest.php::nothing' => ['/elsewhere/OutsideTest.php', 'unknown', true, 0.0, []],
    ]));
    $run->tests->inspect($testFiles['ArchTest']);
    $run->tests->inspect('/elsewhere/InspectingTest.php');

    $map = new TestMap(unseen: [$testFiles['BeforeTest'], '/gone/GoneTest.php'])->updatedWith($run, array_values($testFiles));

    expect($map->unseen)->toBe([$testFiles['ArchTest'], $testFiles['BeforeTest'], $testFiles['EmptyTest'], $testFiles['LoadedTest'], $testFiles['MixedTest']]);
});

it('adds test files whose dependencies it cannot see to those it knows, each once and sorted, keeping the rest', function (): void {
    $map = new TestMap(['/project/tests/OrderTest.php' => ['/project/app/Order.php']], ['/project/tests/OrderTest.php' => ['/project/app/Status.php']], ['/project/app/Rates.php'], ['/project/tests/BigTest.php' => ['/project/tests/OrderTest.php']], ['/project/tests/MixedTest.php', '/project/tests/ZoneTest.php']);

    expect($map->withUnseen(['/project/tests/ZoneTest.php', '/project/tests/Arch/LayersTest.php']))->toEqual(new TestMap($map->sources, $map->loaded, $map->ranOutside, $map->dependencies, ['/project/tests/Arch/LayersTest.php', '/project/tests/MixedTest.php', '/project/tests/ZoneTest.php']));
});
