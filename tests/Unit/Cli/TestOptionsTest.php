<?php

declare(strict_types=1);

use Sonda\Cli\TestOptions;

it('measures everything, strict, fast and in parallel by default', function (): void {
    expect(TestOptions::parse([]))->toEqual(new TestOptions());
});

it('reads its own options and passes the rest to the runner', function (): void {
    $options = TestOptions::parse([
        '--changed=origin/master', '--files=app/A.php,app/B.php', '--files=app/C.php', '--views=themes/dark,themes/light', '--views=/views', '--html=build/html', '--clover=clover.xml', '--cov=coverage.cov', '--cobertura=cobertura.xml', '--code-quality=gl-code-quality.json', '--map=.sonda/tests.map',
        '--no-strict', '--no-fast', '--no-parallel', '--no-blade', '--text', '--covered-by', '--affected', '--includes', '--min-lines=90', '--min-branches=85,5', '--filter=Order', 'tests/Feature',
    ]);

    expect($options)->toEqual(new TestOptions(
        changed: 'origin/master',
        files: ['app/A.php', 'app/B.php', 'app/C.php'],
        strict: false,
        fast: false,
        parallel: false,
        blade: false,
        views: ['themes/dark', 'themes/light', '/views'],
        text: true,
        coveredBy: true,
        affected: true,
        includes: true,
        minLines: 90.0,
        minBranches: 85.5,
        html: 'build/html',
        clover: 'clover.xml',
        phpReport: 'coverage.cov',
        cobertura: 'cobertura.xml',
        codeQuality: 'gl-code-quality.json',
        map: '.sonda/tests.map',
        runnerArguments: ['--filter=Order', 'tests/Feature'],
    ));
});

it('leaves the configuration file to the runner, which sonda reads its choice from', function (array $arguments): void {
    expect(TestOptions::parse($arguments))->toEqual(new TestOptions(runnerArguments: $arguments));
})->with([
    'short' => [['-c', 'phpunit.ci.xml', '--filter=x']],
    'long' => [['--configuration', 'a.xml']],
    'inline long' => [['--configuration=b.xml', '--filter=y']],
    'short without a file' => [['-c']],
]);

it('passes everything after -- to the runner but its bootstrap, and all after a second -- untouched', function (): void {
    expect(TestOptions::parse(['--no-fast', '--filter=x', '--', '--no-strict', '--changed=x', '--bootstrap', 'a.php', '--', '--bootstrap=b.php', '--boot']))
        ->fast->toBeFalse()
        ->strict->toBeTrue()
        ->changed->toBeNull()
        ->bootstrap->toBe('a.php')
        ->runnerArguments->toBe(['--filter=x', '--no-strict', '--changed=x', '--', '--bootstrap=b.php', '--boot']);
});

it('takes the bootstrap given to the runner after --, with its value apart or after =', function (array $arguments): void {
    expect(TestOptions::parse($arguments))->toEqual(new TestOptions(bootstrap: 'tests/bootstrap.php', runnerArguments: ['--filter=x']));
})->with([
    'apart' => [['--', '--bootstrap', 'tests/bootstrap.php', '--filter=x']],
    'after =' => [['--', '--bootstrap=tests/bootstrap.php', '--filter=x']],
]);

it('refuses an abbreviation of the bootstrap or the configuration, which the runner would expand', function (array $arguments, string $option, string $full): void {
    expect(fn (): TestOptions => TestOptions::parse($arguments))
        ->toThrow(InvalidArgumentException::class, "The option {$option} may stand for {$full}, which Sonda reads before the runner does: write {$full} in full.");
})->with([
    'bootstrap after =' => [['--boot=tests/ci.php'], '--boot', '--bootstrap'],
    'bootstrap apart' => [['--b', 'tests/ci.php'], '--b', '--bootstrap'],
    'bootstrap after --' => [['--', '--bootstra=tests/ci.php'], '--bootstra', '--bootstrap'],
    'configuration' => [['--config=conf/phpunit.xml'], '--config', '--configuration'],
    'configuration after --' => [['--', '--c', 'conf'], '--c', '--configuration'],
]);

it('passes on the runner arguments that abbreviate nothing Sonda reads', function (): void {
    $arguments = ['--configuration=conf', '--colors', '--bail', '-', '', '-c', 'conf'];

    expect(TestOptions::parse($arguments))->runnerArguments->toBe($arguments)
        ->and(TestOptions::parse(['--', ...$arguments]))->runnerArguments->toBe($arguments);
});

it('runs the affected tests only with something that says what changed', function (): void {
    expect(TestOptions::parse(['--affected', '--files=a.php']))->affected->toBeTrue()
        ->and(fn (): TestOptions => TestOptions::parse(['--affected']))
        ->toThrow(InvalidArgumentException::class, 'The option --affected needs --changed or --files: they say what changed.');
});

it('ignores empty entries in the file and view lists', function (): void {
    expect(TestOptions::parse(['--files=a.php,,b.php,']))->files->toBe(['a.php', 'b.php'])
        ->and(TestOptions::parse(['--views=,a,']))->views->toBe(['a']);
});

it('refuses an option of its own whose value comes apart, which the runner would take for its own', function (string $option): void {
    expect(fn (): TestOptions => TestOptions::parse([$option, 'value']))
        ->toThrow(InvalidArgumentException::class, "The option {$option} takes its value after =: {$option}=<value>.");
})->with(['--changed', '--html', '--files', '--views', '--min-lines', '--min-branches']);

it('requires a value for the options that take one', function (string $argument, string $message): void {
    expect(fn (): TestOptions => TestOptions::parse([$argument]))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    ['--changed=', 'The option --changed needs a value.'],
    ['--html=', 'The option --html needs a value.'],
]);

it('accepts the ends of the range for the floors', function (): void {
    expect(TestOptions::parse(['--min-lines=0', '--min-branches=100']))->minLines->toBe(0.0)
        ->and(TestOptions::parse(['--min-lines=0', '--min-branches=100']))->minBranches->toBe(100.0);
});

it('requires a percentage from 0 to 100 for the floors', function (string $argument, string $option): void {
    expect(fn (): TestOptions => TestOptions::parse([$argument]))
        ->toThrow(InvalidArgumentException::class, "The option {$option} needs a number from 0 to 100.");
})->with([
    ['--min-lines=abc', '--min-lines'],
    ['--min-lines=101', '--min-lines'],
    ['--min-branches=-1', '--min-branches'],
]);

it('decides the includes by itself unless told to, either way', function (): void {
    expect(TestOptions::parse([])->includes)->toBeNull()
        ->and(TestOptions::parse(['--includes'])->includes)->toBeTrue()
        ->and(TestOptions::parse(['--no-includes'])->includes)->toBeFalse();
});

it('has a floor when either percentage is asked for', function (array $arguments, bool $hasFloor): void {
    expect(TestOptions::parse($arguments)->hasFloor())->toBe($hasFloor);
})->with([
    'none' => [[], false],
    'lines' => [['--min-lines=90'], true],
    'branches' => [['--min-branches=80'], true],
]);

it('takes the bootstrap given to the runner, with its value apart or after =', function (array $arguments): void {
    expect(TestOptions::parse($arguments))->toEqual(new TestOptions(bootstrap: 'tests/bootstrap.php', runnerArguments: ['--filter=x']));
})->with([
    'apart' => [['--bootstrap', 'tests/bootstrap.php', '--filter=x']],
    'after =' => [['--filter=x', '--bootstrap=tests/bootstrap.php']],
]);

it('requires a file for the bootstrap given to the runner', function (array $arguments): void {
    expect(fn (): TestOptions => TestOptions::parse($arguments))
        ->toThrow(InvalidArgumentException::class, 'The option --bootstrap needs a value.');
})->with([
    'apart' => [['--bootstrap']],
    'after =' => [['--bootstrap=']],
]);
