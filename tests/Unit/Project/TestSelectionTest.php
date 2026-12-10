<?php

declare(strict_types=1);

use Sonda\Project\TestSelection;
use PHPUnit\TextUI\CliArguments\Builder;

it('tells the test paths from the options, leaving the configuration file out', function (): void {
    $selection = TestSelection::of(['--filter=x', 'tests/Unit', '-c', 'phpunit.xml', 'tests/Feature/ATest.php', '--configuration', 'a.xml', '--configuration=b.xml', '--no-progress']);

    expect($selection->options)->toBe(['--filter=x', '--no-progress'])
        ->and($selection->paths)->toBe(['tests/Unit', 'tests/Feature/ATest.php'])
        ->and($selection->configuration)->toBe('b.xml');
});

it('finds no paths in options alone', function (): void {
    expect(TestSelection::of(['--filter=x']))->toEqual(new TestSelection(['--filter=x'], []))
        ->and(TestSelection::of([]))->toEqual(new TestSelection([], []));
});

it('keeps paths and options after an inline configuration', function (): void {
    expect(TestSelection::of(['--configuration=phpunit.xml', 'tests/Unit', '--stop-on-failure']))
        ->toEqual(new TestSelection(['--stop-on-failure'], ['tests/Unit'], 'phpunit.xml'));
});

it('keeps the configuration supplied to the runner in every supported form', function (array $arguments): void {
    expect(TestSelection::of([...$arguments, 'tests/Unit']))
        ->toEqual(new TestSelection([], ['tests/Unit'], 'custom.xml'));
})->with([
    'short' => [['-c', 'custom.xml']],
    'long' => [['--configuration', 'custom.xml']],
    'inline long' => [['--configuration=custom.xml']],
    'attached short' => [['-ccustom.xml']],
]);

it('rejects configurations without a file', function (array $arguments): void {
    expect(fn (): TestSelection => TestSelection::of($arguments))
        ->toThrow(InvalidArgumentException::class, 'The option --configuration needs a file.');
})->with([
    'short missing' => [['-c']],
    'long missing' => [['--configuration']],
    'short empty' => [['-c', '']],
    'long empty' => [['--configuration', '']],
    'inline empty' => [['--configuration=']],
]);

it('keeps option values together while finding paths on either side', function (): void {
    $selection = TestSelection::of(['tests/Unit', '--filter', 'orders edits', '--group', 'unit', '--processes', '2', 'tests/Feature', '--stop-on-failure']);

    expect($selection->options)->toBe(['--filter', 'orders edits', '--group', 'unit', '--processes', '2', '--stop-on-failure'])
        ->and($selection->paths)->toBe(['tests/Unit', 'tests/Feature']);
});

it('does not treat values that resemble paths or options as test selection', function (string $value): void {
    expect(TestSelection::of(['--filter', $value, '--no-progress']))
        ->toEqual(new TestSelection(['--filter', $value, '--no-progress'], []));
})->with(['tests/Unit', '--configuration', '--configuration=x.xml', '-c', '--', '']);

it('leaves missing values and inline values for the runner to validate', function (): void {
    expect(TestSelection::of(['--filter']))->toEqual(new TestSelection(['--filter'], []))
        ->and(TestSelection::of(['--filter=orders edits', 'tests/Unit']))
        ->toEqual(new TestSelection(['--filter=orders edits'], ['tests/Unit']));
});

it('keeps paths after flags with optional inline values', function (): void {
    expect(TestSelection::of(['--colors', 'tests/Unit', '--coverage-text', 'tests/Feature', '--unknown']))
        ->toEqual(new TestSelection(['--colors', '--coverage-text', '--unknown'], ['tests/Unit', 'tests/Feature']));
});

it('keeps separate optional values accepted by the parallel runner', function (string $option): void {
    expect(TestSelection::of([$option, 'value', 'tests/Unit'], parallel: true))
        ->toEqual(new TestSelection([$option, 'value'], ['tests/Unit']))
        ->and(TestSelection::of([$option, '', 'tests/Unit'], parallel: true))
        ->toEqual(new TestSelection([$option, ''], ['tests/Unit']))
        ->and(TestSelection::of([$option, 'value'], parallel: true))
        ->toEqual(new TestSelection([$option, 'value'], []));
})->with(['--colors', '--coverage-text']);

it("keeps --shard's value apart as optional in ParaTest, and as required in Pest, which reads it first", function (): void {
    expect(TestSelection::of(['--shard', '1/2', 'tests/Unit'], parallel: true))
        ->toEqual(new TestSelection(['--shard', '1/2'], ['tests/Unit']))
        ->and(TestSelection::of(['--shard', '--filter', 'x', 'tests/Unit'], parallel: true))
        ->toEqual(new TestSelection(['--shard', '--filter', 'x'], ['tests/Unit']))
        ->and(TestSelection::of(['--shard', '--filter', 'x', 'tests/Unit'], pest: true, parallel: true))
        ->toEqual(new TestSelection(['--shard', '--filter'], ['x', 'tests/Unit']));
});

it('takes no next argument as the value of an optional option written with an empty value', function (string $option): void {
    expect(TestSelection::of([$option, 'tests/Unit', 'tests/Feature'], parallel: true))
        ->toEqual(new TestSelection([$option], ['tests/Unit', 'tests/Feature']));
})->with(['--colors=', '--coverage-text=']);

it('does not consume another option or the separator as an optional value', function (): void {
    expect(TestSelection::of(['--colors', '--coverage-text'], parallel: true))
        ->toEqual(new TestSelection(['--colors', '--coverage-text'], []))
        ->and(TestSelection::of(['--colors', '--', 'tests/Unit'], parallel: true))
        ->toEqual(new TestSelection(['--colors'], ['tests/Unit']))
        ->and(TestSelection::of(['--colors=never', 'tests/Unit', '--no-progress'], parallel: true))
        ->toEqual(new TestSelection(['--colors=never', '--no-progress'], ['tests/Unit']))
        ->and(TestSelection::of(['--colors', '--filter', 'orders edits', 'tests/Unit'], parallel: true))
        ->toEqual(new TestSelection(['--colors', '--filter', 'orders edits'], ['tests/Unit']))
        ->and(TestSelection::of(['--coverage-text', 'report-', 'tests/Unit'], parallel: true))
        ->toEqual(new TestSelection(['--coverage-text', 'report-'], ['tests/Unit']));
});

it('distinguishes Pest flags from PHPUnit and ParaTest options with values', function (string $option): void {
    expect(TestSelection::of([$option, 'tests/Unit', '--filter', 'orders edits', 'tests/Feature'], pest: true))
        ->toEqual(new TestSelection([$option, '--filter', 'orders edits'], ['tests/Unit', 'tests/Feature']))
        ->and(TestSelection::of([$option, '2', 'tests/Unit']))
        ->toEqual(new TestSelection([$option, '2'], ['tests/Unit']));
})->with(['-p', '--retry']);

it('drops the suite filters with their values, separate or inline, keeping the paths around them', function (): void {
    $selection = TestSelection::of(['--testsuite', 'Unit', 'tests/Unit', '--exclude-testsuite=Feature', 'tests/Feature', '--testsuite=Unit', '--exclude-testsuite', 'Slow', '--no-progress', '--testsuite']);

    expect($selection->options)->toBe(['--no-progress'])
        ->and($selection->paths)->toBe(['tests/Unit', 'tests/Feature'])
        ->and($selection->suites)->toBe(['--testsuite', 'Unit', '--exclude-testsuite=Feature', '--testsuite=Unit', '--exclude-testsuite', 'Slow', '--testsuite']);
});

it('keeps an option that only starts like a suite filter', function (): void {
    expect(TestSelection::of(['--testsuites', 'tests/Unit']))
        ->toEqual(new TestSelection(['--testsuites'], ['tests/Unit']));
});

it('keeps a suite filter given as the value of another option', function (): void {
    expect(TestSelection::of(['--filter', '--testsuite', 'tests/Unit']))
        ->toEqual(new TestSelection(['--filter', '--testsuite'], ['tests/Unit']));
});

it('treats every token after the runner separator as a path', function (): void {
    expect(TestSelection::of(['--filter', 'orders edits', '--', '-c', '--filter', '--', 'tests/Unit']))
        ->toEqual(new TestSelection(['--filter', 'orders edits'], ['-c', '--filter', '--', 'tests/Unit']));
});

/** @return Generator<string, array{string}> */
function runnerValueOptions(): Generator
{
    // Check the contract against every installed PHPUnit version in CI, so new options cannot
    // silently become paths. Production code does not depend on PHPUnit's internal constants.
    foreach (new ReflectionClass(Builder::class)->getConstant('LONG_OPTIONS') as $option) {
        // TestOptions takes --bootstrap off the arguments of the runner before they come here; a file of test files and the groups have their own tests.
        if (! str_ends_with($option, '=') || str_ends_with($option, '==') || in_array($option, ['bootstrap=', 'configuration=', 'testsuite=', 'exclude-testsuite=', 'test-files-file=', 'group=', 'exclude-group='], true)) {
            continue;
        }

        $arguments = [];
        $arguments[] = '--' . substr($option, 0, -1);

        yield $option => $arguments;
    }

    foreach (['-d', '--max-batch-size', '-m', '--passthru-php', '--processes', '--max-processes', '--runner', '--tmp-dir', '--shard', '--shard-test-distribution', '--shard-test-distribution-seed', '--min', '--exactly', '--id', '--class', '--ignore', '--issue', '--pr', '--pull-request', '--test-directory', '--assignee', '--ticket'] as $option) {
        $arguments = [];
        $arguments[] = $option;

        yield $option => $arguments;
    }
}

it('keeps separate values for runner selection, output and execution options', function (string $option): void {
    expect(TestSelection::of([$option, 'value', 'tests/Unit', '--no-progress']))
        ->toEqual(new TestSelection([$option, 'value', '--no-progress'], ['tests/Unit']));
})->with(runnerValueOptions());

it('recognizes PHPUnit 13 value options even when the instrumenter uses an older PHPUnit', function (string $option): void {
    expect(TestSelection::of([$option, 'value', 'tests/Unit']))
        ->toEqual(new TestSelection([$option, 'value'], ['tests/Unit']));
})->with(['--coverage-jsonl', '--diff-context', '--repeat', '--retry', '--run-test-id', '--test-id-filter-file', '--timeout', '--random-seed', '--log-json', '--details-limit', '--triggering-tests-limit']);

it('takes the suffixes of the test files from every --test-suffix, the runner its own without one', function (array $arguments, array $suffixes): void {
    expect(TestSelection::of($arguments)->testSuffixes())->toBe($suffixes);
})->with([
    'none' => [['--filter', 'x', 'tests'], ['Test.php', '.phpt']],
    'apart' => [['--test-suffix', 'Spec.php', 'tests'], ['Spec.php']],
    'after =' => [['--test-suffix=Spec.php'], ['Spec.php']],
    'repeated' => [['--test-suffix=Spec.php', '--test-suffix', 'Case.php'], ['Spec.php', 'Case.php']],
    'separated by commas' => [['--test-suffix=Spec.php,,Case.php,'], ['Spec.php', 'Case.php']],
    'without a value' => [['--test-suffix'], ['Test.php', '.phpt']],
    'empty' => [['--test-suffix='], ['Test.php', '.phpt']],
]);

it('refuses an abbreviation of an option whose value comes apart, which the runner expands and Sonda would take for a test path', function (string $abbreviation, string $expansions): void {
    expect(fn (): TestSelection => TestSelection::of(['--no-progress', $abbreviation, 'Short', 'tests/Unit']))
        ->toThrow(InvalidArgumentException::class, "The option {$abbreviation} may stand for {$expansions}, whose value Sonda must tell apart from the test paths: write the option in full.");
})->with([
    ['--filt', '--filter'],
    ['--testdox-h', '--testdox-html'],
    ['--testsu', '--testsuite'],
    ['--exclude-g', '--exclude-group'],
    ['--exclude-test', '--exclude-testsuite'],
    ['--log-j', '--log-junit or --log-json'],
    ['--random', '--random-order-seed or --random-seed'],
    ['--random-s', '--random-seed'],
    ['--details', '--details-limit'],
    ['--triggering', '--triggering-tests-limit'],
    ['--shard-test-distribution-s', '--shard-test-distribution-seed'],
    ['--test-s', '--test-suffix'],
    ['--exclude-', '--exclude-group or --exclude-filter or --exclude-testsuite'],
]);

it('keeps an abbreviation whose value is inline, which goes with it whatever the runner expands it to', function (): void {
    expect(TestSelection::of(['--filt=Short', 'tests/Unit']))->toEqual(new TestSelection(['--filt=Short'], ['tests/Unit']));
});

it('refuses an abbreviation of an option whose value Sonda reads, inline too, which the runner expands and Sonda would miss', function (string $abbreviation, string $expansions): void {
    expect(fn (): TestSelection => TestSelection::of(['--no-progress', $abbreviation . '=Unit', 'tests/Unit']))
        ->toThrow(InvalidArgumentException::class, "The option {$abbreviation} may stand for {$expansions}, which Sonda reads before the runner does: write the option in full.");
})->with([
    ['--testsu', '--testsuite'],
    ['--exclude-t', '--exclude-testsuite'],
    ['--test-suf', '--test-suffix'],
    ['--test-files', '--test-files-file'],
    ['--test', '--testsuite or --test-suffix or --test-files-file'],
    ['--exclude-', '--exclude-testsuite or --exclude-group'],
    ['--gro', '--group'],
    ['--exclude-g', '--exclude-group'],
]);

it('tells whether the runner gets a file of the test files to run, which choose the tests as paths do', function (array $arguments, bool $listsTestFiles): void {
    expect(TestSelection::of([...$arguments, 'tests/Unit']))->toEqual(new TestSelection($arguments, ['tests/Unit'], listsTestFiles: $listsTestFiles));
})->with([
    'apart' => [['--test-files-file', 'tests.txt'], true],
    'inline' => [['--no-progress', '--test-files-file=tests.txt'], true],
    'before other options' => [['--test-files-file=tests.txt', '--no-progress', '--test-suffix=Spec.php'], true],
    'none' => [['--test-suffix=Spec.php'], false],
    'as the value of another option' => [['--filter', '--test-files-file'], false],
    'another option that begins like it' => [['--test-files-files=tests.txt'], false],
]);

it('keeps an inline option that is no abbreviation of one whose value Sonda reads', function (string $argument): void {
    expect(TestSelection::of([$argument, 'tests/Unit']))->toEqual(new TestSelection([$argument], ['tests/Unit']));
})->with(['--test-suffix=Spec.php', '--testsuites=Unit', '--groups=slow', '--=Unit', '-=Unit']);

it('tells whether the runner gets groups to run or to leave out, which take the place of those of the configuration', function (array $arguments, bool $choosesGroups): void {
    expect(TestSelection::of([...$arguments, 'tests/Unit']))->toEqual(new TestSelection($arguments, ['tests/Unit'], choosesGroups: $choosesGroups));
})->with([
    'a group, apart' => [['--group', 'slow'], true],
    'a group, inline' => [['--group=slow'], true],
    'a group left out, apart' => [['--exclude-group', 'slow'], true],
    'a group left out, inline' => [['--exclude-group=slow'], true],
    'before other options' => [['--group=slow', '--no-progress', '--test-suffix=Spec.php'], true],
    'none' => [['--filter', 'slow'], false],
    'as the value of another option' => [['--filter', '--group'], false],
    'options that begin like them' => [['--groups=slow', '--exclude-groups=slow'], false],
]);

it('tells whether the runner runs the tests the configuration leaves out (--all)', function (array $arguments, bool $runsAll): void {
    expect(TestSelection::of([...$arguments, 'tests/Unit']))->toEqual(new TestSelection($arguments, ['tests/Unit'], runsAll: $runsAll));
})->with([
    'alone' => [['--all'], true],
    'before other options' => [['--all', '--no-progress'], true],
    'none' => [['--no-progress'], false],
    'as the value of another option' => [['--filter', '--all'], false],
    'an option that begins like it' => [['--allow'], false],
]);

it('refuses an abbreviation of --all, which the runner expands and Sonda would miss', function (): void {
    expect(fn (): TestSelection => TestSelection::of(['--no-progress', '--al', 'tests/Unit']))
        ->toThrow(InvalidArgumentException::class, 'The option --al may stand for --all, which Sonda reads before the runner does: write the option in full.');
});

it('tells whether the runner leaves the configuration aside (--no-configuration)', function (array $arguments, bool $ignoresConfiguration): void {
    expect(TestSelection::of([...$arguments, 'tests/Unit']))->toEqual(new TestSelection($arguments, ['tests/Unit'], ignoresConfiguration: $ignoresConfiguration));
})->with([
    'alone' => [['--no-configuration'], true],
    'before other options' => [['--no-configuration', '--no-progress'], true],
    'none' => [['--no-progress'], false],
    'as the value of another option' => [['--filter', '--no-configuration'], false],
    'an option that begins like it' => [['--no-configurations'], false],
]);

it('tells whether the runner reads a configuration: unless --no-configuration leaves it aside, but for the one named or the one php artisan test names, which the runner reads anyway', function (array $arguments, bool $artisan, bool $readsConfiguration): void {
    expect(TestSelection::of([...$arguments, 'tests/Unit'], artisan: $artisan)->readsConfiguration())->toBe($readsConfiguration);
})->with([
    'no options' => [[], false, true],
    'with --no-configuration' => [['--no-configuration'], false, false],
    'with --no-configuration and one named' => [['--no-configuration', '-c', 'phpunit.xml'], false, true],
    'with one named' => [['--configuration=phpunit.xml'], false, true],
    'with --no-configuration under php artisan test' => [['--no-configuration'], true, true],
    'no options under php artisan test' => [[], true, true],
]);

it('keeps under php artisan test that --no-configuration was given, which still sets --affected aside', function (): void {
    expect(TestSelection::of(['--no-configuration', 'tests/Unit'], artisan: true))->toEqual(new TestSelection(['--no-configuration'], ['tests/Unit'], ignoresConfiguration: true, artisan: true));
});

it('refuses an abbreviation of --no-configuration, which the runner expands and Sonda would miss', function (): void {
    expect(fn (): TestSelection => TestSelection::of(['--no-progress', '--no-conf', 'tests/Unit']))
        ->toThrow(InvalidArgumentException::class, 'The option --no-conf may stand for --no-configuration, which Sonda reads before the runner does: write the option in full.');
});

/** @return Generator<string, array{string}> */
function runnerFlags(): Generator
{
    // Every flag of the installed PHPUnit, some spelled like an abbreviation of an option with a value (--testdox, --list-tests).
    foreach (new ReflectionClass(Builder::class)->getConstant('LONG_OPTIONS') as $option) {
        // --all and --no-configuration have their own tests.
        if (! str_ends_with($option, '=') && ! in_array($option, ['all', 'no-configuration'], true)) {
            yield $option => ['--' . $option];
        }
    }

    // Pest's, a single dash, and options of the runners Sonda does not know.
    foreach (['--coverage', '--parallel', '-', '-v', '--unknown'] as $option) {
        yield $option => [$option];
    }
}

it('takes a flag of the runner for no abbreviation, even one spelled like one', function (string $flag): void {
    expect(TestSelection::of([$flag, 'tests/Unit']))->toEqual(new TestSelection([$flag], ['tests/Unit']));
})->with(runnerFlags());
