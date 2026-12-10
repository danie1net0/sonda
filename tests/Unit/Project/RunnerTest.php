<?php

declare(strict_types=1);

use Sonda\Project\Runner;

/** @param list<string> $files */
function projectWith(array $files): string
{
    $root = TemporaryDirectory::create();

    foreach ($files as $file) {
        if (! is_dir(dirname($root . '/' . $file))) {
            mkdir(dirname($root . '/' . $file), 0777, true);
        }

        file_put_contents($root . '/' . $file, '');
    }

    return $root;
}

it('runs a Laravel project through artisan, in parallel when ParaTest is installed', function (): void {
    expect(Runner::command(projectWith(['artisan', 'vendor/bin/pest', 'vendor/bin/paratest']), true))
        ->toBe([PHP_BINARY, 'artisan', 'test', '--parallel'])
        ->and(Runner::command(projectWith(['artisan', 'vendor/bin/phpunit']), true))
        ->toBe([PHP_BINARY, 'artisan', 'test'])
        ->and(Runner::command(projectWith(['artisan', 'vendor/bin/paratest']), false))
        ->toBe([PHP_BINARY, 'artisan', 'test']);
});

it('runs a Pest project through pest', function (): void {
    expect(Runner::command(projectWith(['vendor/bin/pest', 'vendor/bin/paratest']), true))
        ->toBe([PHP_BINARY, 'vendor/bin/pest', '--parallel'])
        ->and(Runner::command(projectWith(['vendor/bin/pest']), true))
        ->toBe([PHP_BINARY, 'vendor/bin/pest']);
});

it('runs a PHPUnit project through paratest or phpunit', function (): void {
    expect(Runner::command(projectWith(['vendor/bin/phpunit', 'vendor/bin/paratest']), true))
        ->toBe([PHP_BINARY, 'vendor/bin/paratest'])
        ->and(Runner::command(projectWith(['vendor/bin/phpunit', 'vendor/bin/paratest']), false))
        ->toBe([PHP_BINARY, 'vendor/bin/phpunit'])
        ->and(Runner::command(projectWith(['vendor/bin/phpunit']), true))
        ->toBe([PHP_BINARY, 'vendor/bin/phpunit']);
});

it('fails when no runner is installed', function (): void {
    $root = projectWith([]);

    expect(fn (): array => Runner::command($root, true))
        ->toThrow(RuntimeException::class, "No test runner in {$root}: expected artisan, vendor/bin/pest or vendor/bin/phpunit.");
});

it('puts the arguments after the command, as given', function (): void {
    $command = Runner::command(projectWith(['vendor/bin/phpunit']), false);
    $artisan = Runner::command(projectWith(['artisan', 'vendor/bin/phpunit']), false);

    expect(Runner::withArguments([...$command, '--no-coverage'], ['--without-tty', 'tests/Unit']))
        ->toBe([PHP_BINARY, 'vendor/bin/phpunit', '--no-coverage', '--without-tty', 'tests/Unit'])
        ->and(Runner::withArguments([...$artisan, '--no-coverage'], ['--filter', 'Order', 'tests/Unit']))
        ->toBe([PHP_BINARY, 'artisan', 'test', '--no-coverage', '--filter', 'Order', 'tests/Unit']);
});

it('puts --without-tty right after test under artisan, the one place Collision looks for it', function (bool $parallel, array $expected): void {
    $command = Runner::command(projectWith(['artisan', 'vendor/bin/paratest']), $parallel);

    expect(Runner::withArguments([...$command, '--no-coverage', '--bootstrap=sonda.php'], ['--filter', 'Order', '--without-tty', 'tests/Unit']))
        ->toBe($expected);
})->with([
    'serial' => [false, [PHP_BINARY, 'artisan', 'test', '--without-tty', '--no-coverage', '--bootstrap=sonda.php', '--filter', 'Order', 'tests/Unit']],
    'parallel' => [true, [PHP_BINARY, 'artisan', 'test', '--without-tty', '--parallel', '--no-coverage', '--bootstrap=sonda.php', '--filter', 'Order', 'tests/Unit']],
]);
