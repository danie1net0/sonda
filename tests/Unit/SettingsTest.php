<?php

declare(strict_types=1);

use Sonda\{Scope, Settings};

/**
 * @param array<string, string> $overrides
 *
 * @return array<string, string>
 */
function environment(array $overrides = []): array
{
    $environment = [];
    $environment['SONDA_AUTOLOAD'] = 'vendor/autoload.php';
    $environment['SONDA_TARGET'] = '["app"]';
    $environment['SONDA_CACHE'] = '/tmp/cache';
    $environment['SONDA_OUT'] = '/tmp/runs';

    return array_merge($environment, $overrides);
}

it('reads the required settings and defaults the optional ones', function (): void {
    expect(Settings::fromEnvironment(environment()))
        ->autoloadPath->toBe('vendor/autoload.php')
        ->targetDirectories->toBe(['app'])
        ->excludedPaths->toBe([])
        ->onlyFiles->toBe([])
        ->cacheDirectory->toBe('/tmp/cache')
        ->outputDirectory->toBe('/tmp/runs')
        ->strict->toBeFalse()
        ->fast->toBeFalse()
        ->chainedBootstrap->toBeNull()
        ->viewDirectories->toBe([]);
});

it('reads the optional settings', function (): void {
    $settings = Settings::fromEnvironment(environment([
        'SONDA_TARGET' => '["app","src"]',
        'SONDA_EXCLUDE' => '["app/Providers","app/Console"]',
        'SONDA_ONLY' => '["app/Order.php"]',
        'SONDA_STRICT' => '1',
        'SONDA_FAST' => '1',
        'SONDA_CHAIN' => 'tests/bootstrap.php',
        'SONDA_VIEWS' => '["resources/views","other/views"]',
        'SONDA_INCLUDES' => '1',
    ]));

    expect($settings)
        ->targetDirectories->toBe(['app', 'src'])
        ->excludedPaths->toBe(['app/Providers', 'app/Console'])
        ->onlyFiles->toBe(['app/Order.php'])
        ->strict->toBeTrue()
        ->fast->toBeTrue()
        ->chainedBootstrap->toBe('tests/bootstrap.php')
        ->viewDirectories->toBe(['resources/views', 'other/views'])
        ->includes->toBeTrue();
});

it('turns on flags only with the value 1', function (): void {
    expect(Settings::fromEnvironment(environment(['SONDA_STRICT' => 'true', 'SONDA_FAST' => '0'])))
        ->strict->toBeFalse()
        ->fast->toBeFalse();
});

it('treats an empty chained bootstrap as none', function (): void {
    expect(Settings::fromEnvironment(environment(['SONDA_CHAIN' => ''])))->chainedBootstrap->toBeNull();
});

it('requires each mandatory setting', function (string $name): void {
    $environment = environment();
    unset($environment[$name]);

    expect(fn (): Settings => Settings::fromEnvironment($environment))
        ->toThrow(InvalidArgumentException::class, "The environment variable {$name} is required.");
})->with(['SONDA_AUTOLOAD', 'SONDA_TARGET', 'SONDA_CACHE', 'SONDA_OUT']);

it('rejects an empty mandatory setting', function (): void {
    expect(fn (): Settings => Settings::fromEnvironment(environment(['SONDA_TARGET' => ''])))
        ->toThrow(InvalidArgumentException::class, 'The environment variable SONDA_TARGET is required.');
});

it('builds the scope of the instrumentation', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/app/Providers', 0777, true);
    file_put_contents($directory . '/app/Order.php', '<?php');
    $settings = Settings::fromEnvironment(environment([
        'SONDA_TARGET' => Settings::listValue([$directory . '/app']),
        'SONDA_EXCLUDE' => Settings::listValue([$directory . '/app/Providers']),
        'SONDA_ONLY' => Settings::listValue([$directory . '/app/Order.php']),
    ]));

    expect($settings->scope())->toEqual(new Scope([$directory . '/app'], [$directory . '/app/Providers'], [$directory . '/app/Order.php']));
});

it('builds a scope that takes the files of the target as well as its directories', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/app');
    file_put_contents($directory . '/helpers.php', '<?php');
    file_put_contents($directory . '/other.php', '<?php');
    $scope = Settings::fromEnvironment(environment(['SONDA_TARGET' => Settings::listValue([$directory . '/app', $directory . '/helpers.php'])]))->scope();

    expect($scope->targetFiles())->toBe([$directory . '/helpers.php'])
        ->and($scope->includes($directory . '/helpers.php'))->toBeTrue()
        ->and($scope->includes($directory . '/other.php'))->toBeFalse();
});

it('leaves the files included by their path alone unless told with the value 1', function (): void {
    expect(Settings::fromEnvironment(environment([]))->includes)->toBeFalse()
        ->and(Settings::fromEnvironment(environment(['SONDA_INCLUDES' => 'true']))->includes)->toBeFalse();
});

it('gives a list of paths as a JSON array, which keeps whole a path with a colon in it', function (): void {
    $paths = ['/projects/a:b/src', '/projects/ação/src'];

    expect(Settings::listValue($paths))->toBe('["/projects/a:b/src","/projects/ação/src"]')
        ->and(Settings::listValue([]))->toBe('[]')
        ->and(Settings::fromEnvironment(environment(['SONDA_TARGET' => Settings::listValue($paths)]))->targetDirectories)->toBe($paths)
        ->and(Settings::fromEnvironment(environment(['SONDA_EXCLUDE' => '[]']))->excludedPaths)->toBe([]);
});

it('rejects a list of paths that is not a JSON array of strings', function (string $name, string $value): void {
    expect(fn (): Settings => Settings::fromEnvironment(environment([$name => $value])))
        ->toThrow(InvalidArgumentException::class, "The environment variable {$name} must hold a JSON array of paths.");
})->with([
    'separated by colons' => ['SONDA_TARGET', 'app:src'],
    'a string' => ['SONDA_EXCLUDE', '"app"'],
    'an object' => ['SONDA_TARGET', '{"a": "app"}'],
    'with a number' => ['SONDA_ONLY', '["app", 1]'],
    'with a list' => ['SONDA_VIEWS', '[["app"]]'],
]);
