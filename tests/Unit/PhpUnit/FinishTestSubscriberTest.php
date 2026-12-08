<?php

declare(strict_types=1);

use Sonda\Hits;
use Sonda\PhpUnit\FinishTestSubscriber;
use PHPUnit\Event\Code\Phpt;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Code\{Test, TestDox, TestMethod};
use PHPUnit\Event\TestData\TestDataCollection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Metadata\{Metadata, MetadataCollection};
use PHPUnit\Metadata\Parser\Registry as MetadataRegistry;
use PHPUnit\TextUI\Configuration\{Configuration, Registry};
use Tests\Fixtures\Dependencies\{BigOrderTest, MoneyTests, OrderCase, OrderProvider, OrderTests, ProviderCase, RootCase};
use Tests\Fixtures\Inherited\{MemoryRepositoryTest, RepositoryContract, SharedTests};
use Tests\Fixtures\Sizes\{LargeSizedTest, MediumSizedTest, OddFilenameTest, OlderPestLikeTest, PestLikeTest, SmallSizedTest, UnsizedTest};

// Test classes whose test methods are declared in other files, which no autoloader of the suite finds.
require_once dirname(__DIR__, 2) . '/Fixtures/Inherited/RepositoryContract.php';
require_once dirname(__DIR__, 2) . '/Fixtures/Inherited/SharedTests.php';
require_once dirname(__DIR__, 2) . '/Fixtures/Inherited/MemoryRepositoryTest.php';

foreach (['RootCase', 'OrderCase', 'MoneyTests', 'OrderTests', 'ProviderCase', 'OrderProvider', 'BigOrderTest'] as $dependency) {
    require_once dirname(__DIR__, 2) . "/Fixtures/Dependencies/{$dependency}.php";
}

/** The end of a test that performed some assertions, without the telemetry the subscriber never reads. */
function finished(Test $test, int $assertions = 1): Finished
{
    $event = testEvent(Finished::class, $test);
    new ReflectionProperty(Finished::class, 'numberOfAssertionsPerformed')->setValue($event, $assertions);

    return $event;
}

it('keeps the probes hit by a finished test, under its id and file', function (): void {
    $test = testMethod(UnsizedTest::class, 'test_it', '/project/tests/UnsizedTest.php');
    Hits::startTest($test->id());
    Hits::$current = ['abc' => [1 => 1]];

    new FinishTestSubscriber()->notify(finished($test));

    expect(Hits::collected())->toBe(['abc' => [1 => 1]])
        ->and(Hits::$current)->toBe(['abc' => []])
        ->and(Hits::tests()->records)->toHaveKey($test->id())
        ->and(recordsOf(Hits::tests())[$test->id()][0])->toBe(new ReflectionClass(UnsizedTest::class)->getFileName())
        ->and(recordsOf(Hits::tests())[$test->id()][4])->toBe(['abc' => pack('V', 1)]);
});

it('carries the size PHPUnit gives the test', function (string $className, string $size): void {
    $test = testMethod($className);

    new FinishTestSubscriber()->notify(finished($test));

    expect(recordsOf(Hits::tests())[$test->id()][1])->toBe($size)
        ->and(Hits::$problems)->toBe([]);
})->with([
    'small' => [SmallSizedTest::class, 'small'],
    'medium' => [MediumSizedTest::class, 'medium'],
    'large' => [LargeSizedTest::class, 'large'],
    'without a size' => [UnsizedTest::class, 'unknown'],
]);

it('gives a test that is not a method no size', function (): void {
    $test = new Phpt('/project/tests/a.phpt');

    new FinishTestSubscriber()->notify(finished($test));

    expect(recordsOf(Hits::tests())[$test->id()][1])->toBe('unknown')
        ->and(recordsOf(Hits::tests())[$test->id()][0])->toBe('/project/tests/a.phpt')
        ->and(Hits::$problems)->toBe([]);
});

it('takes the real file of a Pest test, whose class PHPUnit sees as evaluated code', function (): void {
    $test = testMethod(PestLikeTest::class, 'test_it', "/project/vendor/pestphp/pest/src/Factories/TestCaseFactory.php(178) : eval()'d code");

    new FinishTestSubscriber()->notify(finished($test));

    expect(recordsOf(Hits::tests())[$test->id()][0])->toBe('/project/tests/Feature/OrderTest.php');
});

it('takes the file of the class when the property Pest uses holds no file', function (): void {
    $test = testMethod(OddFilenameTest::class, 'test_it', '/project/tests/OddFilenameTest.php');

    new FinishTestSubscriber()->notify(finished($test));

    expect(recordsOf(Hits::tests())[$test->id()][0])->toBe(new ReflectionClass(OddFilenameTest::class)->getFileName());
});

it('takes the file of the test class for a test method declared in another file, of an abstract class or a trait', function (string $methodName, string $declaredIn): void {
    $test = testMethod(MemoryRepositoryTest::class, $methodName, $declaredIn);

    new FinishTestSubscriber()->notify(finished($test));

    expect(recordsOf(Hits::tests())[$test->id()][0])->toBe(new ReflectionClass(MemoryRepositoryTest::class)->getFileName())
        ->and(Hits::$problems)->toBe([]);
})->with([
    'from an abstract class' => ['test_find', (string) new ReflectionClass(RepositoryContract::class)->getFileName()],
    'from a trait' => ['test_shared', (string) new ReflectionClass(SharedTests::class)->getFileName()],
]);

it('takes the real file of a test of Pest before 4.7, which keeps it private', function (): void {
    $test = testMethod(OlderPestLikeTest::class, 'test_it', "/project/vendor/pestphp/pest/src/Factories/TestCaseFactory.php(178) : eval()'d code");

    new FinishTestSubscriber()->notify(finished($test));

    expect(recordsOf(Hits::tests())[$test->id()][0])->toBe('/project/tests/Feature/OlderTest.php');
});

it('keeps the probes of a test whose details cannot be read, and says what went wrong', function (): void {
    $test = testMethod('Tests\\Missing\\GoneTest', 'test_it', '/project/tests/GoneTest.php');
    Hits::startTest($test->id());
    Hits::$current = ['abc' => [2 => 1]];

    new FinishTestSubscriber()->notify(finished($test));

    expect(Hits::collected())->toBe(['abc' => [2 => 1]])
        ->and(recordsOf(Hits::tests())[$test->id()][0])->toBe('/project/tests/GoneTest.php')
        ->and(recordsOf(Hits::tests())[$test->id()][1])->toBe('unknown')
        ->and(Hits::tests()->inspecting)->toBe([])
        // What PHPUnit says of a class it cannot load depends on whether assertions run.
        ->and(array_values(Hits::$problems))->toBe([true])
        ->and((string) array_key_first(Hits::$problems))->toStartWith('Sonda could not read the file or the size of some test; the coverage is the same, but --affected and --covered-by may come out incomplete: ')
        ->not->toEndWith(': ');
});

it('keeps the files the test file depends on: of its class, the classes it extends, their traits and the classes of its data providers', function (): void {
    $test = new TestMethod(BigOrderTest::class, 'test_total', '/project/tests/BigOrderTest.php', 1, new TestDox(BigOrderTest::class, 'test_total', 'test_total'), MetadataRegistry::parser()->forClassAndMethod(BigOrderTest::class, 'test_total'), TestDataCollection::fromArray([]));
    $file = static fn (string $className): string => (string) new ReflectionClass($className)->getFileName();

    new FinishTestSubscriber()->notify(finished($test));

    expect(array_keys(Hits::tests()->dependencies))->toBe([$file(BigOrderTest::class)])
        ->and(array_keys(Hits::tests()->dependencies[$file(BigOrderTest::class)]))->toEqualCanonicalizing(array_map($file, [BigOrderTest::class, OrderTests::class, MoneyTests::class, OrderCase::class, RootCase::class, OrderProvider::class, ProviderCase::class]))
        ->and(Hits::$problems)->toBe([]);
});

it('keeps the files a test without data providers depends on: of its class, the class it extends and its trait', function (): void {
    $test = testMethod(MemoryRepositoryTest::class, 'test_find', (string) new ReflectionClass(RepositoryContract::class)->getFileName());
    $file = static fn (string $className): string => (string) new ReflectionClass($className)->getFileName();

    new FinishTestSubscriber()->notify(finished($test));

    expect(array_keys(Hits::tests()->dependencies[$file(MemoryRepositoryTest::class)]))->toEqualCanonicalizing(array_map($file, [MemoryRepositoryTest::class, RepositoryContract::class, SharedTests::class]));
});

it('keeps no file a test that is not a method depends on', function (): void {
    new FinishTestSubscriber()->notify(finished(new Phpt('/project/tests/a.phpt')));

    expect(Hits::tests()->dependencies)->toBe([])
        ->and(Hits::$problems)->toBe([]);
});

it('keeps that a test file inspects the code when its test is in the group arch, on its method or on its class, where Pest puts an arch() test', function (object $testCase): void {
    $test = testMethod($testCase::class, 'test_it', '/project/tests/ArchTest.php');

    new FinishTestSubscriber()->notify(finished($test));

    expect(Hits::tests()->inspecting)->toBe([(string) new ReflectionClass($testCase)->getFileName() => true])
        ->and(Hits::tests()->records)->toHaveKey($test->id());
})->with([
    'on its method' => fn (): object => new class() {
        #[Group('arch')]
        public function test_it(): void
        {
        }
    },
    'on its class' => fn (): object => new #[Group('arch')] class {
        public function test_it(): void
        {
        }
    },
]);

it('keeps no test file inspecting the code for a test outside the group arch, or one that is not a method', function (): void {
    $other = new #[Group('architecture')] class {
        public function test_it(): void
        {
        }
    };

    new FinishTestSubscriber()->notify(finished(testMethod(SmallSizedTest::class)));
    new FinishTestSubscriber()->notify(finished(testMethod($other::class)));
    new FinishTestSubscriber()->notify(finished(new Phpt('/project/tests/a.phpt')));

    expect(Hits::tests()->inspecting)->toBe([]);
});

/** A test method of UnsizedTest with the metadata given, as PHPUnit reads it from its class and from itself. */
function testMethodWith(Metadata ...$metadata): TestMethod
{
    return new TestMethod(UnsizedTest::class, 'test_it', '/project/tests/UnsizedTest.php', 1, new TestDox(UnsizedTest::class, 'test_it', 'test_it'), MetadataCollection::fromArray($metadata), TestDataCollection::fromArray([]));
}

/** Runs a callback with the configuration of the running suite, but for whether it reports tests that perform no assertions. */
function withUselessTestsReported(bool $reported, Closure $callback): void
{
    withConfigured('reportUselessTests', $reported, $callback);
}

/** Runs a callback with the configuration of the running suite, but for one of its yes-or-no options, read by the method of its name. */
function withConfigured(string $option, bool $value, Closure $callback): void
{
    $instance = new ReflectionProperty(Registry::class, 'instance');
    $running = $instance->getValue();
    $from = $option . '";b:' . (int) ! $value . ';';
    $to = $option . '";b:' . (int) $value . ';';
    $changed = unserialize(str_replace($from, $to, serialize($running)));
    expect($changed)->toBeInstanceOf(Configuration::class)
        ->and($changed->{$option}())->toBe($value);
    $instance->setValue(null, $changed);

    try {
        $callback();
    } finally {
        $instance->setValue(null, $running);
    }
}

it('leaves out the coverage of a test that covers nothing, on its class or on itself', function (Metadata $coversNothing): void {
    $test = testMethodWith($coversNothing);
    Hits::startTest($test->id());
    Hits::$current = ['abc' => [1 => 1]];

    new FinishTestSubscriber()->notify(finished($test));

    expect(Hits::collected())->toBe([])
        ->and(Hits::tests()->records[$test->id()][5])->toBeFalse()
        ->and(recordsOf(Hits::tests())[$test->id()][4])->toBe(['abc' => pack('V', 1)]);
})->with([
    'on its class' => [Metadata::coversNothingOnClass()],
    'on itself' => [Metadata::coversNothingOnMethod()],
]);

it('keeps the coverage of a test that covers nothing where PHPUnit 13 collects the coverage of every test whatever its metadata says', function (): void {
    $test = testMethodWith(Metadata::coversNothingOnClass());
    Hits::startTest($test->id());
    Hits::$current = ['abc' => [1 => 1]];

    withConfigured('disableCoverageTargeting', true, static function () use ($test): void {
        new FinishTestSubscriber()->notify(finished($test));
    });

    expect(Hits::collected())->toBe(['abc' => [1 => 1]])
        ->and(Hits::tests()->records[$test->id()][5])->toBeTrue();
})->skip(! method_exists(Configuration::class, 'disableCoverageTargeting'), 'PHPUnit 11 and 12 have no --disable-coverage-targeting');

it('leaves out the coverage of a test that covers nothing and errored without performing an assertion where PHPUnit 13 collects the coverage of every test', function (): void {
    $test = testMethodWith(Metadata::coversNothingOnMethod());
    Hits::startTest($test->id());
    Hits::$current = ['abc' => [1 => 1]];
    Hits::errorTest($test->id());

    withConfigured('disableCoverageTargeting', true, static function () use ($test): void {
        new FinishTestSubscriber()->notify(finished($test, 0));
    });

    expect(Hits::collected())->toBe([])
        ->and(Hits::tests()->records[$test->id()][5])->toBeFalse();
})->skip(! method_exists(Configuration::class, 'disableCoverageTargeting'), 'PHPUnit 11 and 12 have no --disable-coverage-targeting');

it('leaves out the coverage of a test that errored without performing an assertion, which PHPUnit considers risky', function (): void {
    $test = testMethodWith();
    Hits::startTest($test->id());
    Hits::$current = ['abc' => [1 => 1]];
    Hits::errorTest($test->id());

    new FinishTestSubscriber()->notify(finished($test, 0));

    expect(Hits::collected())->toBe([])
        ->and(Hits::tests()->records[$test->id()][5])->toBeFalse();
});

it('keeps the coverage of a test that errored after an assertion, of one that performed none without erroring, and of one not expected to perform any', function (Closure $outcome, int $assertions, array $metadata): void {
    $test = testMethodWith(...$metadata);
    Hits::startTest($test->id());
    Hits::$current = ['abc' => [1 => 1]];
    $outcome($test->id());

    new FinishTestSubscriber()->notify(finished($test, $assertions));

    expect(Hits::collected())->toBe(['abc' => [1 => 1]])
        ->and(Hits::tests()->records[$test->id()][5])->toBeTrue();
})->with([
    'errored after an assertion' => [Hits::errorTest(...), 1, []],
    // PHPUnit says it is risky, and the subscriber of that leaves it out (see RiskyTestSubscriber).
    'passed without assertions' => [static fn (string $testId): null => null, 0, []],
    'failed without assertions' => [Hits::failTest(...), 0, []],
    'errored, not expected to perform assertions' => [Hits::errorTest(...), 0, [Metadata::doesNotPerformAssertionsOnMethod()]],
]);

it('keeps the coverage of a test that errored without performing an assertion where the configuration does not ask for assertions', function (): void {
    $test = testMethodWith();
    Hits::startTest($test->id());
    Hits::$current = ['abc' => [1 => 1]];
    Hits::errorTest($test->id());

    withUselessTestsReported(false, static function () use ($test): void {
        new FinishTestSubscriber()->notify(finished($test, 0));
    });

    expect(Hits::collected())->toBe(['abc' => [1 => 1]])
        ->and(Hits::tests()->records[$test->id()][5])->toBeTrue();
});

it('keeps the coverage of a test that is not a method and errored without assertions', function (): void {
    $test = new Phpt('/project/tests/a.phpt');
    Hits::errorTest($test->id());

    new FinishTestSubscriber()->notify(finished($test, 0));

    expect(Hits::tests()->records[$test->id()][5])->toBeTrue();
});
