<?php

declare(strict_types=1);

use Sonda\{Hits, Instrumenter, TestRecords};
use SebastianBergmann\GlobalState\{Restorer, Snapshot};

it('starts a test with an empty window, emptying the probes of each file in place', function (): void {
    Hits::$current['a'][1] = 1;
    // What a function of the fast mode binds once per call, and keeps writing to after the window changes.
    $reference = &Hits::$current['a'];

    Hits::startTest('Tests\\OrderTest::test_total');
    $reference[2] = 1;
    $window = Hits::$current;
    unset($window['']);

    expect($window)->toBe(['a' => [2 => 1]]);
});

it('keeps the probes, the failure and the problems of a test, and what the earlier tests hit, out of the backup of static properties that PHPUnit puts back before the test finishes', function (): void {
    // What PHPUnit does with backupStaticProperties, --static-backup or #[BackupStaticProperties(true)],
    // here to Hits alone: the classes of the suite itself, its coverage among them, keep their state.
    $hitsAlone = everyClassBut(Hits::class);

    Hits::startTest('Tests\\OrderTest::test_first');
    Hits::$current['a'][2] = 1;
    Hits::finishTest('Tests\\OrderTest::test_first', '/tests/OrderTest.php', 'unknown');
    Hits::startTest('Tests\\OrderTest::test_total');
    $backup = new Snapshot($hitsAlone, false, true, false, false, false, false, false, false, false);
    Hits::$current['a'][1] = 1;
    Hits::failTest('Tests\\OrderTest::test_total');
    Hits::$problems['Sonda could not instrument a file.'] = true;
    new Restorer()->restoreStaticProperties($backup);

    Hits::finishTest('Tests\\OrderTest::test_total', '/tests/OrderTest.php', 'unknown');

    expect(Hits::collected())->toBe(['a' => [2 => 1, 1 => 1]])
        ->and(Hits::tests()->records['Tests\\OrderTest::test_total'][2])->toBeFalse()
        ->and(Hits::problems())->toBe(['Sonda could not instrument a file.'])
        ->and($backup->staticProperties())->not->toHaveKey(Hits::class);
});

it('keeps nothing of a running test in the properties once it finishes', function (): void {
    Hits::startTest('Tests\\OrderTest::test_total');
    Hits::$current['a'][1] = 1;

    Hits::finishTest('Tests\\OrderTest::test_total', '/tests/OrderTest.php', 'unknown');

    expect(Hits::$current)->toBe(['a' => []])
        ->and(Hits::$failed)->toBe([])
        ->and(Hits::$problems)->toBe([]);
});

it('gives the problems as sentences, also when a test started and never finished', function (): void {
    Hits::$problems['Sonda could not instrument a file.'] = true;
    Hits::startTest('Tests\\OrderTest::test_total');

    expect(Hits::problems())->toBe(['Sonda could not instrument a file.']);
});

it('keeps the same test records from the first test to the last', function (): void {
    $records = Hits::tests();

    expect($records)->toBeInstanceOf(TestRecords::class)
        ->and(Hits::tests())->toBe($records);
});

it('adds the probes of a finished test to the accumulated ones', function (): void {
    Hits::startTest('T::first');
    Hits::$current['a'] = [1 => 1];
    Hits::finishTest('T::first', '/tests/T.php', 'unknown');
    Hits::startTest('T::t');
    Hits::$current['a'] = [2 => 1];
    Hits::$current['b'] = [0 => 1];

    Hits::finishTest('T::t', '/tests/T.php', 'unknown');

    expect(Hits::collected())->toBe(['a' => [1 => 1, 2 => 1], 'b' => [0 => 1]])
        ->and(Hits::$current)->toBe(['a' => [], 'b' => []]);
});

it('collects only the probes of the finished tests, not those hit outside a test', function (): void {
    Hits::startTest('T::t');
    Hits::$current['a'] = [1 => 1];
    Hits::finishTest('T::t', '/tests/T.php', 'unknown');
    Hits::$current['b'] = [0 => 1];

    expect(Hits::collected())->toBe(['a' => [1 => 1]]);
});

it('starts empty', function (): void {
    $default = static fn (string $property): mixed => new ReflectionProperty(Hits::class, $property)->getDefaultValue();

    expect($default('current'))->toBe([])
        ->and($default('accumulated'))->toBe([])
        ->and($default('tests'))->toBeNull()
        ->and($default('failed'))->toBe([])
        ->and($default('problems'))->toBe([])
        ->and($default('runningTest'))->toBeNull()
        ->and($default('runningTestPrepared'))->toBeFalse()
        ->and($default('startedAt'))->toBe(0)
        ->and($default('openForRetriedTest'))->toBeFalse()
        ->and($default('errored'))->toBe([])
        ->and($default('leftOut'))->toBe([])
        ->and($default('runAborted'))->toBeFalse()
        ->and($default('ranOutside'))->toBe([]);
});

it('records that PHPUnit stopped the run before its last test', function (): void {
    expect(Hits::runAborted())->toBeFalse();

    Hits::abortRun();

    expect(Hits::runAborted())->toBeTrue();
});

it('keeps the probes each test hit, with its file, size, outcome and duration', function (): void {
    Hits::startTest('Tests\\OrderTest::test_total');
    Hits::$current['a'] = [3 => 1, 1 => 1];
    Hits::$current['b'] = [0 => 1];
    usleep(1000);

    Hits::finishTest('Tests\\OrderTest::test_total', '/project/tests/OrderTest.php', 'small');

    [$file, $size, $passed, $seconds, $hits] = recordsOf(Hits::tests())['Tests\\OrderTest::test_total'];

    expect($file)->toBe('/project/tests/OrderTest.php')
        ->and($size)->toBe('small')
        ->and($passed)->toBeTrue()
        ->and($seconds)->toBeGreaterThanOrEqual(0.001)->toBeLessThan(60.0)
        ->and($hits)->toBe(['a' => pack('V*', 3, 1), 'b' => pack('V', 0)]);
});

it('keeps a test that hit nothing, with no probes', function (): void {
    Hits::startTest('Tests\\EmptyTest::test_it');

    Hits::finishTest('Tests\\EmptyTest::test_it', '/project/tests/EmptyTest.php', 'unknown');

    expect(recordsOf(Hits::tests())['Tests\\EmptyTest::test_it'][1])->toBe('unknown')
        ->and(recordsOf(Hits::tests())['Tests\\EmptyTest::test_it'][4])->toBe([]);
});

it('marks a test that failed, and forgets the failure once it finishes', function (): void {
    Hits::startTest('Tests\\OrderTest::test_total');
    Hits::failTest('Tests\\OrderTest::test_total');
    $failed = Hits::$failed;
    Hits::finishTest('Tests\\OrderTest::test_total', '/tests/OrderTest.php', 'unknown');
    Hits::startTest('Tests\\OrderTest::test_other');
    Hits::finishTest('Tests\\OrderTest::test_other', '/tests/OrderTest.php', 'unknown');

    expect(Hits::tests()->records['Tests\\OrderTest::test_total'][2])->toBeFalse()
        ->and(Hits::tests()->records['Tests\\OrderTest::test_other'][2])->toBeTrue()
        ->and($failed)->toHaveKey('Tests\\OrderTest::test_total')
        ->and($failed['Tests\\OrderTest::test_total'])->toBeTrue()
        ->and(Hits::$failed)->toBe([]);
});

it('measures the duration of a test in seconds', function (): void {
    Hits::startTest('Tests\\OrderTest::test_total');
    // A start a billion seconds back: a divisor off by one nanosecond moves the duration by a whole second.
    $hits = hitsOfTheRun();
    $startedAt = new ReflectionProperty(Hits::class, 'startedAt');
    $startedAt->setValue($hits, $startedAt->getValue($hits) - 1_000_000_000_000_000_000);

    Hits::finishTest('Tests\\OrderTest::test_total', '/tests/OrderTest.php', 'unknown');

    expect(recordsOf(Hits::tests())['Tests\\OrderTest::test_total'][3])->toBeGreaterThanOrEqual(1e9)->toBeLessThan(1e9 + 0.5);
});

it('keeps once the probes of a file that several tests hit', function (): void {
    Hits::startTest('first');
    Hits::$current['a'] = [1 => 1, 2 => 1];
    Hits::finishTest('first', '/tests/A.php', 'unknown');
    Hits::startTest('second');
    Hits::$current['a'] = [1 => 1, 2 => 1];
    Hits::finishTest('second', '/tests/A.php', 'unknown');

    expect(Hits::tests()->pairs)->toBe([['a', pack('V*', 1, 2)]])
        ->and(Hits::tests()->records['first'][4])->toBe(Hits::tests()->records['second'][4]);
});

it('gives a test that finishes without having started, as a crashed isolated test does, no probes and no time', function (): void {
    Hits::startTest('Tests\\OrderTest::test_total');
    Hits::$current['a'] = [1 => 1];
    Hits::finishTest('Tests\\OrderTest::test_total', '/tests/OrderTest.php', 'unknown');
    // setUpBeforeClass() of the next class, then a child of an isolated test that crashed.
    Hits::$current['b'] = [0 => 1];
    Hits::failTest('Tests\\CrashTest::test_it');

    Hits::finishTest('Tests\\CrashTest::test_it', '/tests/CrashTest.php', 'unknown');

    [$file, , $passed, $seconds, $hits] = recordsOf(Hits::tests())['Tests\\CrashTest::test_it'];

    expect($file)->toBe('/tests/CrashTest.php')
        ->and($passed)->toBeFalse()
        ->and($seconds)->toBe(0.0)
        ->and($hits)->toBe([])
        ->and(Hits::collected())->toBe(['a' => [1 => 1]])
        ->and(Hits::$current)->toBe(['a' => [], 'b' => [0 => 1]])
        ->and(Hits::$failed)->toBe([]);
});

it('gives a test that finishes after one that started and never finished, as a crashed isolated test after one skipped in its setUp(), no probes and no time', function (): void {
    // PHPUnit does not finish a test it did not prepare.
    Hits::startTest('Tests\\SkippedTest::test_it');
    Hits::$current['a'] = [1 => 1];
    Hits::failTest('Tests\\CrashTest::test_it');

    Hits::finishTest('Tests\\CrashTest::test_it', '/tests/CrashTest.php', 'unknown');
    Hits::startTest('Tests\\OrderTest::test_total');
    Hits::$current['b'] = [0 => 1];
    Hits::finishTest('Tests\\OrderTest::test_total', '/tests/OrderTest.php', 'unknown');

    [, , $passed, $seconds, $hits] = recordsOf(Hits::tests())['Tests\\CrashTest::test_it'];

    expect($passed)->toBeFalse()
        ->and($seconds)->toBe(0.0)
        ->and($hits)->toBe([])
        ->and(recordsOf(Hits::tests())['Tests\\OrderTest::test_total'][4])->toBe(['b' => pack('V', 0)])
        ->and(Hits::collected())->toBe(['b' => [0 => 1]])
        ->and(Hits::tests()->records)->not->toHaveKey('Tests\\SkippedTest::test_it');
});

it('keeps for a test that PHPUnit retries the probes of every attempt, which run before the test starts', function (): void {
    Hits::$current['a'] = [0 => 1];
    Hits::startRetriedTest();
    Hits::$current['a'][1] = 1;
    Hits::$current['a'][2] = 1;
    Hits::startTest('Tests\\OrderTest::test_total (attempt 2 of 2)');
    Hits::finishTest('Tests\\OrderTest::test_total (attempt 2 of 2)', '/tests/OrderTest.php', 'unknown');
    // The next test opens a window of its own.
    Hits::$current['a'][3] = 1;
    Hits::startTest('Tests\\OrderTest::test_other');
    Hits::$current['a'][4] = 1;
    Hits::finishTest('Tests\\OrderTest::test_other', '/tests/OrderTest.php', 'unknown');

    expect(recordsOf(Hits::tests())['Tests\\OrderTest::test_total (attempt 2 of 2)'][4])->toBe(['a' => pack('V*', 1, 2)])
        ->and(recordsOf(Hits::tests())['Tests\\OrderTest::test_other'][4])->toBe(['a' => pack('V', 4)])
        ->and(Hits::collected())->toBe(['a' => [1 => 1, 2 => 1, 4 => 1]]);
});

it('keeps the probes of the attempts of a retried test out of the backup of static properties that PHPUnit takes for each attempt', function (): void {
    $hitsAlone = everyClassBut(Hits::class);

    Hits::$current['a'] = [];
    Hits::startRetriedTest();
    $backup = new Snapshot($hitsAlone, false, true, false, false, false, false, false, false, false);
    Hits::$current['a'][1] = 1;
    Hits::$problems['Sonda could not instrument a file.'] = true;
    new Restorer()->restoreStaticProperties($backup);
    Hits::startTest('Tests\\OrderTest::test_total');
    Hits::finishTest('Tests\\OrderTest::test_total', '/tests/OrderTest.php', 'unknown');

    expect(Hits::collected())->toBe(['a' => [1 => 1]])
        ->and(Hits::problems())->toBe(['Sonda could not instrument a file.']);
});

it('gives each attempt of a retried test that PHPUnit tells of as it runs a record of its own, and changes nothing when PHPUnit tells again of the last one', function (): void {
    Hits::$current['a'] = [0 => 1];
    Hits::startRetriedTest();
    // The first attempt starts, fails and finishes, then the second, as PHPUnit 13.4.2 tells of them.
    Hits::startTest('Tests\\OrderTest::test_total');
    Hits::$current['a'][1] = 1;
    Hits::failTest('Tests\\OrderTest::test_total');
    Hits::finishTest('Tests\\OrderTest::test_total', '/tests/OrderTest.php', 'unknown');
    Hits::startTest('Tests\\OrderTest::test_total (attempt 2 of 2)');
    Hits::$current['a'][2] = 1;
    Hits::finishTest('Tests\\OrderTest::test_total (attempt 2 of 2)', '/tests/OrderTest.php', 'unknown');
    $records = recordsOf(Hits::tests());
    // The events of the last attempt, sent again once all ran.
    Hits::startTest('Tests\\OrderTest::test_total (attempt 2 of 2)');
    Hits::$current['a'][3] = 1;
    Hits::failTest('Tests\\OrderTest::test_total (attempt 2 of 2)');
    Hits::finishTest('Tests\\OrderTest::test_total (attempt 2 of 2)', '/tests/OrderTest.php', 'unknown');

    expect($records['Tests\\OrderTest::test_total'][2])->toBeFalse()
        ->and($records['Tests\\OrderTest::test_total'][4])->toBe(['a' => pack('V', 1)])
        ->and($records['Tests\\OrderTest::test_total (attempt 2 of 2)'][2])->toBeTrue()
        ->and($records['Tests\\OrderTest::test_total (attempt 2 of 2)'][4])->toBe(['a' => pack('V', 2)])
        ->and(recordsOf(Hits::tests()))->toBe($records)
        ->and(Hits::collected())->toBe(['a' => [1 => 1, 2 => 1]])
        ->and(Hits::$current)->toBe(['a' => [3 => 1]])
        ->and(Hits::$failed)->toBe([]);
});

it('times the first attempt of a retried test from when it starts, not from when the suite of its attempts started', function (): void {
    Hits::startRetriedTest();
    // The suite started a billion seconds back: in a process of its own, the attempt ran its time there.
    $hits = hitsOfTheRun();
    $startedAt = new ReflectionProperty(Hits::class, 'startedAt');
    $startedAt->setValue($hits, $startedAt->getValue($hits) - 1_000_000_000_000_000_000);

    Hits::startTest('Tests\\OrderTest::test_total');
    Hits::finishTest('Tests\\OrderTest::test_total', '/tests/OrderTest.php', 'unknown');

    expect(recordsOf(Hits::tests())['Tests\\OrderTest::test_total'][3])->toBeLessThan(0.5);
});

it('leaves to the next test a window of its own once the suite of a retried test ends with no attempt started, as when each crashed in a process of its own', function (): void {
    Hits::$current['a'] = [];
    Hits::startRetriedTest();
    Hits::failTest('Tests\\CrashTest::test_it');
    Hits::finishTest('Tests\\CrashTest::test_it', '/tests/CrashTest.php', 'unknown');
    Hits::finishRetriedTest();
    // setUpBeforeClass() of the next class, then its test.
    Hits::$current['a'][1] = 1;
    Hits::startTest('Tests\\OrderTest::test_total');
    Hits::$current['a'][2] = 1;
    Hits::finishTest('Tests\\OrderTest::test_total', '/tests/OrderTest.php', 'unknown');

    expect(recordsOf(Hits::tests())['Tests\\CrashTest::test_it'][4])->toBe([])
        ->and(recordsOf(Hits::tests())['Tests\\OrderTest::test_total'][4])->toBe(['a' => pack('V', 2)])
        ->and(Hits::collected())->toBe(['a' => [2 => 1]]);
});

it('keeps in the running test a test that runs inside it once it is prepared, as the tests of PHPUnit itself do', function (): void {
    Hits::$current['a'] = [];
    Hits::startTest('Tests\\OuterTest::test_it');
    Hits::prepareTest('Tests\\OuterTest::test_it');
    Hits::$current['a'][1] = 1;
    Hits::startTest('Tests\\InnerTest::test_it');
    Hits::prepareTest('Tests\\InnerTest::test_it');
    Hits::$current['a'][2] = 1;
    Hits::errorTest('Tests\\InnerTest::test_it');
    Hits::leaveOut('Tests\\InnerTest::test_it');
    Hits::finishTest('Tests\\InnerTest::test_it', '/tests/InnerTest.php', 'unknown');
    $failedMeanwhile = Hits::$failed;
    Hits::$current['a'][3] = 1;
    Hits::finishTest('Tests\\OuterTest::test_it', '/tests/OuterTest.php', 'unknown');

    expect(Hits::tests()->records)->not->toHaveKey('Tests\\InnerTest::test_it')
        ->and(Hits::tests()->records['Tests\\OuterTest::test_it'][2])->toBeTrue()
        ->and(Hits::tests()->records['Tests\\OuterTest::test_it'][5])->toBeTrue()
        ->and(recordsOf(Hits::tests())['Tests\\OuterTest::test_it'][4])->toBe(['a' => pack('V*', 1, 2, 3)])
        // The running test stays out of the backup of static properties.
        ->and($failedMeanwhile)->toHaveKey('')
        ->and($failedMeanwhile)->not->toHaveKey('Tests\\InnerTest::test_it')
        ->and(Hits::errored('Tests\\InnerTest::test_it'))->toBeFalse();
});

it('opens a window of its own for a test that starts after one that started and was not prepared, whose setUp() threw', function (): void {
    Hits::$current['a'] = [];
    Hits::startTest('Tests\\BrokenTest::test_it');
    Hits::$current['a'][1] = 1;
    // Another test is prepared meanwhile: what PHPUnit tells of a test that is not the running one.
    Hits::prepareTest('Tests\\OtherTest::test_it');
    Hits::startTest('Tests\\OrderTest::test_total');
    Hits::$current['a'][2] = 1;
    Hits::finishTest('Tests\\OrderTest::test_total', '/tests/OrderTest.php', 'unknown');

    expect(recordsOf(Hits::tests())['Tests\\OrderTest::test_total'][4])->toBe(['a' => pack('V', 2)]);
});

it('keeps the probes of a test whose coverage PHPUnit leaves out in its record, out of the coverage', function (): void {
    Hits::startTest('Tests\\OrderTest::test_first');
    Hits::$current['a'] = [1 => 1];
    Hits::leaveOut('Tests\\OrderTest::test_first');
    Hits::finishTest('Tests\\OrderTest::test_first', '/tests/OrderTest.php', 'unknown');
    Hits::startTest('Tests\\OrderTest::test_total');
    Hits::$current['a'][2] = 1;
    Hits::finishTest('Tests\\OrderTest::test_total', '/tests/OrderTest.php', 'unknown');

    expect(recordsOf(Hits::tests())['Tests\\OrderTest::test_first'][4])->toBe(['a' => pack('V', 1)])
        ->and(Hits::tests()->records['Tests\\OrderTest::test_first'][5])->toBeFalse()
        ->and(Hits::tests()->records['Tests\\OrderTest::test_total'][5])->toBeTrue()
        ->and(Hits::collected())->toBe(['a' => [2 => 1]]);
});

it('marks a test that errored as failed, and forgets the error once it finishes', function (): void {
    Hits::startTest('Tests\\OrderTest::test_total');
    Hits::errorTest('Tests\\OrderTest::test_total');
    $erroredMeanwhile = Hits::errored('Tests\\OrderTest::test_total');
    $failedMeanwhile = Hits::$failed;
    Hits::finishTest('Tests\\OrderTest::test_total', '/tests/OrderTest.php', 'unknown');

    expect($erroredMeanwhile)->toBeTrue()
        ->and($failedMeanwhile)->toHaveKey('Tests\\OrderTest::test_total')
        ->and(Hits::errored('Tests\\OrderTest::test_total'))->toBeFalse()
        ->and(Hits::errored('Tests\\OrderTest::test_other'))->toBeFalse()
        ->and(Hits::tests()->records['Tests\\OrderTest::test_total'][2])->toBeFalse();
});

it('counts for the test that resumes it a generator of the fast mode started in an earlier test', function (): void {
    $source = TemporaryDirectory::create() . '/rows.php';
    $code = "<?php\nreturn static function (): Generator {\n    yield 1;\n    yield 2;\n};\n";
    $instrumented = TemporaryDirectory::create() . '/rows.php';
    file_put_contents($instrumented, new Instrumenter(fast: true)->instrumentCode($code, $source, 'rows')->code);
    $rows = require $instrumented;

    Hits::startTest('Tests\\A::test_it');
    $generator = $rows();
    $generator->current();
    Hits::finishTest('Tests\\A::test_it', '/tests/A.php', 'unknown');
    Hits::startTest('Tests\\B::test_it');
    $generator->next();
    $resumed = Hits::$current['rows'];
    Hits::finishTest('Tests\\B::test_it', '/tests/B.php', 'unknown');

    // Probe 0 is the return of the file, which ran before the tests; 1 the first yield, 2 the second.
    expect($resumed)->toBe([2 => 1])
        ->and(recordsOf(Hits::tests())['Tests\\A::test_it'][4])->toBe(['rows' => pack('V', 1)])
        ->and(recordsOf(Hits::tests())['Tests\\B::test_it'][4])->toBe(['rows' => pack('V', 2)])
        ->and(Hits::collected())->toBe(['rows' => [1 => 1, 2 => 1]]);
});

it('keeps no probes for a file that the test did not hit, though an earlier one did', function (): void {
    Hits::startTest('Tests\\A::test_it');
    Hits::$current['a'] = [1 => 1];
    Hits::finishTest('Tests\\A::test_it', '/tests/A.php', 'unknown');
    Hits::startTest('Tests\\B::test_it');
    Hits::$current['b'] = [2 => 1];
    Hits::finishTest('Tests\\B::test_it', '/tests/B.php', 'unknown');

    expect(recordsOf(Hits::tests())['Tests\\B::test_it'][4])->toBe(['b' => pack('V', 2)])
        ->and(Hits::tests()->pairs)->toBe([['a', pack('V', 1)], ['b', pack('V', 2)]]);
});

it('records the non-null outcome of ?-> and passes the value through', function (): void {
    $value = new stdClass();

    expect(Hits::nullsafe('a', 1, 2, $value))->toBe($value)
        ->and(Hits::$current)->toBe(['a' => [1 => 1]]);
});

it('records the null outcome of ?-> when it counts', function (): void {
    expect(Hits::nullsafe('a', 1, 2, null))->toBeNull()
        ->and(Hits::$current)->toBe(['a' => [2 => 1]]);
});

it('records nothing for a null value when only the non-null outcome counts', function (): void {
    expect(Hits::nullsafe('a', 1, null, null))->toBeNull()
        ->and(Hits::$current)->toBe([]);
});

it('records the left operand of a conjunction deciding alone and passes it through', function (): void {
    expect(Hits::shortCircuit('a', 1, false, 0))->toBe(0)
        ->and(Hits::shortCircuit('a', 2, false, ''))->toBe('')
        ->and(Hits::shortCircuit('a', 3, false, null))->toBeNull()
        ->and(Hits::$current)->toBe(['a' => [1 => 1, 2 => 1, 3 => 1]]);
});

it('records nothing for a conjunction when the right operand still runs', function (): void {
    $value = new stdClass();

    expect(Hits::shortCircuit('a', 1, false, $value))->toBe($value)
        ->and(Hits::shortCircuit('a', 2, false, '0.0'))->toBe('0.0')
        ->and(Hits::$current)->toBe([]);
});

it('records the left operand of a disjunction deciding alone and passes it through', function (): void {
    expect(Hits::shortCircuit('a', 1, true, [0]))->toBe([0])
        ->and(Hits::shortCircuit('a', 2, true, 'x'))->toBe('x')
        ->and(Hits::shortCircuit('a', 3, true, '0'))->toBe('0')
        ->and(Hits::$current)->toBe(['a' => [1 => 1, 2 => 1]]);
});

it('puts off a read once, for the probe that asks for it', function (): void {
    expect(Hits::isReadPutOff('a', 1))->toBeFalse()
        ->and(Hits::putOffRead('a', 1))->toBeNull()
        ->and(Hits::isReadPutOff('a', 2))->toBeFalse()
        ->and(Hits::isReadPutOff('b', 1))->toBeFalse()
        ->and(Hits::isReadPutOff('a', 1))->toBeTrue()
        ->and(Hits::isReadPutOff('a', 1))->toBeFalse();
});

it('treats false and zero as values, not as null', function (): void {
    expect(Hits::nullsafe('a', 1, 2, false))->toBeFalse()
        ->and(Hits::nullsafe('a', 3, 4, 0))->toBe(0)
        ->and(Hits::$current)->toBe(['a' => [1 => 1, 3 => 1]]);
});

it('takes the reference of the fast mode out of the variables of a function', function (): void {
    $variables = [];
    $variables['first'] = 1;
    $variables['__sonda'] = [0 => 1];
    $variables['second'] = 'two';

    expect(Hits::definedVariables($variables))->toBe(['first' => 1, 'second' => 'two'])
        ->and(Hits::definedVariables(['only' => true]))->toBe(['only' => true]);
});

it('ends with its error a running test that PHPUnit has not prepared, and no other', function (): void {
    Hits::startTest('Tests\\OrderTest::test_total');
    $unprepared = Hits::endsWithError('Tests\\OrderTest::test_total');
    $another = Hits::endsWithError('Tests\\OrderTest::test_other');
    Hits::prepareTest('Tests\\OrderTest::test_total');

    expect($unprepared)->toBeTrue()
        ->and($another)->toBeFalse()
        ->and(Hits::endsWithError('Tests\\OrderTest::test_total'))->toBeFalse();
});

it('leaves the end of a test whose setUp() errored to the child, when the events are those of an isolated test', function (): void {
    Hits::startChildProcess();
    Hits::startTest('Tests\\OrderTest::test_total');

    expect(Hits::endsWithError('Tests\\OrderTest::test_total'))->toBeFalse();
});

it('takes a test that errored with no event of its own while a child process runs as discarded by PHPUnit', function (): void {
    $beforeTheChild = Hits::discarded('Tests\\OrderTest::test_total');
    Hits::startChildProcess();
    $whileItRuns = Hits::discarded('Tests\\OrderTest::test_total');
    Hits::finishChildProcess();

    expect($beforeTheChild)->toBeFalse()
        ->and($whileItRuns)->toBeTrue()
        ->and(Hits::discarded('Tests\\OrderTest::test_total'))->toBeFalse();
});

it('takes as discarded the test of a child process while an earlier test that never finished still holds the window', function (): void {
    // Skipped in its setUp(): PHPUnit never prepared it, nor finished it.
    Hits::startTest('Tests\\OrderTest::test_skipped');
    Hits::startChildProcess();

    expect(Hits::discarded('Tests\\OrderTest::test_total'))->toBeTrue();
});

it('does not take as discarded the test of a child process whose events PHPUnit sent, one that ran inside a test, or one recorded already', function (): void {
    Hits::startChildProcess();
    Hits::startTest('Tests\\OrderTest::test_sent');
    $sent = Hits::discarded('Tests\\OrderTest::test_sent');
    Hits::prepareTest('Tests\\OrderTest::test_sent');
    $inside = Hits::discarded('Tests\\OrderTest::test_inner');
    Hits::finishTest('Tests\\OrderTest::test_sent', '/tests/OrderTest.php', 'unknown');

    expect($sent)->toBeFalse()
        ->and($inside)->toBeFalse()
        ->and(Hits::discarded('Tests\\OrderTest::test_sent'))->toBeFalse()
        ->and(Hits::discarded('Tests\\OrderTest::test_total'))->toBeTrue();
});

it('gives a test the files it loaded and hit no probe of, with no probes, and leaves them out of what the tests hit', function (): void {
    Hits::load('before');
    Hits::startTest('Tests\\OrderTest::test_first');
    Hits::load('status');
    Hits::load('order');
    Hits::$current['order'][3] = 1;
    Hits::finishTest('Tests\\OrderTest::test_first', '/tests/OrderTest.php', 'unknown');
    Hits::startTest('Tests\\OrderTest::test_second');
    Hits::finishTest('Tests\\OrderTest::test_second', '/tests/OrderTest.php', 'unknown');
    Hits::load('between');
    Hits::startTest('Tests\\OrderTest::test_third');
    Hits::finishTest('Tests\\OrderTest::test_third', '/tests/OrderTest.php', 'unknown');

    $records = recordsOf(Hits::tests());

    expect($records['Tests\\OrderTest::test_first'][4])->toBe(['order' => pack('V', 3), 'status' => ''])
        ->and($records['Tests\\OrderTest::test_second'][4])->toBe([])
        ->and($records['Tests\\OrderTest::test_third'][4])->toBe([])
        ->and(Hits::collected())->toBe(['order' => [3 => 1]]);
});

it('gives a test whose coverage PHPUnit leaves out the files it loaded, without adding them to what the tests hit', function (): void {
    Hits::startTest('Tests\\OrderTest::test_skipped');
    Hits::load('status');
    Hits::leaveOut('Tests\\OrderTest::test_skipped');
    Hits::finishTest('Tests\\OrderTest::test_skipped', '/tests/OrderTest.php', 'unknown');

    expect(recordsOf(Hits::tests())['Tests\\OrderTest::test_skipped'][4])->toBe(['status' => ''])
        ->and(Hits::collected())->toBe([]);
});

it('keeps the files whose code ran outside the window of a test that finished, out of the coverage', function (): void {
    // A data provider, before the first test.
    Hits::$current['provider'][0] = 1;
    Hits::load('status');
    Hits::startTest('Tests\\OrderTest::test_first');
    Hits::$current['order'][1] = 1;
    Hits::finishTest('Tests\\OrderTest::test_first', '/tests/OrderTest.php', 'unknown');
    // setUpBeforeClass() of the next class, which hits again a file an earlier test hit.
    Hits::$current['rates'][2] = 1;
    Hits::$current['order'][4] = 1;
    // A test skipped in its setUp(), which never finishes, and one that runs after it.
    Hits::startTest('Tests\\RatesTest::test_skipped');
    Hits::$current['skipped'][0] = 1;
    Hits::startTest('Tests\\RatesTest::test_vat');
    Hits::finishTest('Tests\\RatesTest::test_vat', '/tests/RatesTest.php', 'unknown');
    // tearDownAfterClass() of the last class.
    Hits::$current['teardown'][0] = 1;

    expect(Hits::ranOutsideTests())->toBe(['provider' => true, 'order' => true, 'rates' => true, 'skipped' => true, 'teardown' => true])
        ->and(Hits::collected())->toBe(['order' => [1 => 1]]);
});

it('takes as run outside the tests what a test that never finishes hit, once the run ends inside it', function (): void {
    Hits::startTest('Tests\\OrderTest::test_exit');
    Hits::$current['order'][0] = 1;
    Hits::load('status');

    expect(Hits::ranOutsideTests())->toBe(['order' => true]);
});

it('takes nothing as run outside the tests when only the tests ran code', function (): void {
    Hits::startTest('Tests\\OrderTest::test_total');
    Hits::$current['order'][0] = 1;
    Hits::finishTest('Tests\\OrderTest::test_total', '/tests/OrderTest.php', 'unknown');
    Hits::startTest('Tests\\OrderTest::test_second');

    expect(Hits::ranOutsideTests())->toBe([]);
});
