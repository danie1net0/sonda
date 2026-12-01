<?php

declare(strict_types=1);

namespace Sonda\PhpUnit;

use ReflectionClass;
use ReflectionProperty;
use Throwable;
use Sonda\Hits;
use PHPUnit\Event\Code\{Test, TestMethod};
use PHPUnit\Event\Test\{Finished, FinishedSubscriber};
use PHPUnit\Metadata\Api\Groups;
use PHPUnit\TextUI\Configuration\Registry;

use function in_array;
use function property_exists;

final class FinishTestSubscriber implements FinishedSubscriber
{
    /**
     * The yes-or-no options of the configuration that make PHPUnit collect the coverage of every test
     * whatever its metadata says, by whether the configuration has them: only PHPUnit 13 has one,
     * `--disable-coverage-targeting`.
     */
    private const array TARGETING_OPTIONS = [[], ['disableCoverageTargeting']];

    public function notify(Finished $event): void
    {
        $this->finish($event->test(), $event->numberOfAssertionsPerformed());
    }

    /**
     * Records the end of a test that performed some assertions: also of one that PHPUnit does not
     * finish, which its error ends (see ErroredTestSubscriber).
     */
    public function finish(Test $test, int $assertions): void
    {
        if ($this->leftOutByPhpUnit($test, $assertions)) {
            Hits::leaveOut($test->id());
        }

        $this->record($test);
    }

    /**
     * Records the end of a test whose coverage PHPUnit leaves out whatever it did: the parent of an
     * isolated test reports it errored once it discarded what the child ran (see ErroredTestSubscriber).
     */
    public function finishLeftOut(Test $test): void
    {
        Hits::leaveOut($test->id());
        $this->record($test);
    }

    /** Records the end of a test, with its file and its size. */
    private function record(Test $test): void
    {
        // An exception here would reach PHPUnit as a mere warning and lose the probes of the test:
        // the details of the test give way, the probes are kept, and the command says what went wrong.
        try {
            $file = $this->file($test);
            $size = $this->size($test);
        } catch (Throwable $throwable) {
            Hits::$problems["Sonda could not read the file or the size of some test; the coverage is the same, but --affected and --covered-by may come out incomplete: {$throwable->getMessage()}"] = true;
            $file = $test->file();
            $size = 'unknown';
        }

        Hits::finishTest($test->id(), $file, $size);
    }

    /**
     * Whether PHPUnit leaves out the coverage of a test for what only its end tells: the test covers
     * nothing (`#[CoversNothing]`, on its class or on itself), unless PHPUnit is told to collect the
     * coverage of every test whatever its metadata says, or it errored without performing an
     * assertion, which PHPUnit considers risky without saying so, unless the test is not expected to
     * perform assertions or the configuration does not ask for them (`beStrictAboutTestsThatDoNotTestAnything`).
     */
    private function leftOutByPhpUnit(Test $test, int $assertions): bool
    {
        if (! $test instanceof TestMethod) {
            return false;
        }

        if ($test->metadata()->isCoversNothing()->isNotEmpty() && ! $this->coverageTargetingDisabled()) {
            return true;
        }

        return Hits::errored($test->id())
            && $assertions === 0
            && $test->metadata()->isDoesNotPerformAssertions()->isEmpty()
            && Registry::get()->reportUselessTests();
    }

    /**
     * Whether PHPUnit collects the coverage of every test whatever its coverage metadata says
     * (`--disable-coverage-targeting`, an option of PHPUnit 13).
     */
    private function coverageTargetingDisabled(): bool
    {
        $configuration = Registry::get();
        // A lookup, not a condition: each test run sees one version, and a branch would show one side
        // untested. The answer is the index, false 0 and true 1.
        $options = self::TARGETING_OPTIONS[in_array('disableCoverageTargeting', get_class_methods($configuration), true)];
        $answers = array_map(static fn (string $option): mixed => $configuration->{$option}(), $options);

        return $answers === [true];
    }

    /**
     * The file of the test: the file of its class, which `--affected` hands the runner. PHPUnit names
     * the file that declares the method, an abstract class or a trait for a test method the class
     * inherits. Pest builds each test class with eval, so the class names the evaluated code; it
     * keeps the real file in its static property `$__filename`.
     */
    private function file(Test $test): string
    {
        if (! $test instanceof TestMethod) {
            return $test->file();
        }

        if (! property_exists($test->className(), '__filename')) {
            return $this->fileOfClass($test->className());
        }

        // Public since Pest 4.7, private before: reflection reads both.
        $filename = new ReflectionProperty($test->className(), '__filename')->getValue();

        // A class of another origin may hold anything in a property of that name.
        return is_string($filename) ? $filename : $this->fileOfClass($test->className());
    }

    /** @param class-string $className */
    private function fileOfClass(string $className): string
    {
        /** @var string $file a test class is declared in a file, never by PHP itself */
        $file = new ReflectionClass($className)->getFileName();

        return $file;
    }

    /** @return 'small'|'medium'|'large'|'unknown' the size PHPUnit gives the test's coverage */
    private function size(Test $test): string
    {
        if (! $test instanceof TestMethod) {
            return 'unknown';
        }

        $size = new Groups()->size($test->className(), $test->methodName());

        if ($size->isSmall()) {
            return 'small';
        }

        if ($size->isMedium()) {
            return 'medium';
        }

        return $size->isLarge() ? 'large' : 'unknown';
    }
}
