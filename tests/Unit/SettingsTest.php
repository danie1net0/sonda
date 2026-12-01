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

it('gives a path that is not UTF-8 in the JSON array as its bytes in base64, and reads them back whole', function (): void {
    // A name that Linux allows, from a project directory, --files or a file git names.
    $paths = ["/tmp/caf\xe9/src", '/projects/ação/src'];

    expect(Settings::listValue($paths))->toBe('[{"base64":"L3RtcC9jYWbpL3NyYw=="},"/projects/ação/src"]')
        ->and(Settings::fromEnvironment(environment(['SONDA_ONLY' => Settings::listValue($paths)]))->onlyFiles)->toBe($paths);
});

it('reads a list written by hand, its paths separated by PATH_SEPARATOR, where an empty path is none', function (): void {
    $settings = Settings::fromEnvironment(environment([
        'SONDA_TARGET' => 'app' . PATH_SEPARATOR . 'src',
        'SONDA_EXCLUDE' => 'app/Providers',
        'SONDA_ONLY' => PATH_SEPARATOR . 'app/Order.php' . PATH_SEPARATOR . PATH_SEPARATOR,
        'SONDA_VIEWS' => '"resources/views"',
    ]));

    expect($settings)
        ->targetDirectories->toBe(['app', 'src'])
        ->excludedPaths->toBe(['app/Providers'])
        ->onlyFiles->toBe(['app/Order.php'])
        ->viewDirectories->toBe(['"resources/views"']);
});

it('rejects a list that starts as a JSON array and is not one of paths', function (string $name, string $value): void {
    expect(fn (): Settings => Settings::fromEnvironment(environment([$name => $value])))
        ->toThrow(InvalidArgumentException::class, "The environment variable {$name} must hold a JSON array of paths.");
})->with([
    'not JSON' => ['SONDA_TARGET', '[app'],
    'with a number' => ['SONDA_ONLY', '["app", 1]'],
    'with a list' => ['SONDA_VIEWS', '[["app"]]'],
    'with an object of no bytes' => ['SONDA_EXCLUDE', '[{"path": "app"}]'],
    'with bytes that are not a string' => ['SONDA_EXCLUDE', '[{"base64": 1}]'],
    'with bytes that are not base64' => ['SONDA_TARGET', '[{"base64": "a!b"}]'],
]);

it('writes a list of paths into a file and names it, for a list longer than the environment takes', function (): void {
    $directory = TemporaryDirectory::create();
    $paths = ['/projects/a:b/src', "/tmp/caf\xe9/src"];

    expect(Settings::listFile($directory . '/only.json', $paths))->toBe('@' . $directory . '/only.json')
        ->and(file_get_contents($directory . '/only.json'))->toBe(Settings::listValue($paths))
        ->and(fileperms($directory . '/only.json') & 0o777)->toBe(0o600)
        ->and(Settings::fromEnvironment(environment(['SONDA_ONLY' => '@' . $directory . '/only.json']))->onlyFiles)->toBe($paths);
});

it('reads each list from the file that a value starting with @ names', function (): void {
    $directory = TemporaryDirectory::create();
    $settings = Settings::fromEnvironment(environment([
        'SONDA_TARGET' => Settings::listFile($directory . '/target.json', ['app', 'src']),
        'SONDA_EXCLUDE' => Settings::listFile($directory . '/exclude.json', ['app/Providers']),
        'SONDA_ONLY' => Settings::listFile($directory . '/only.json', []),
        'SONDA_VIEWS' => Settings::listFile($directory . '/views.json', ['resources/views']),
    ]));

    expect($settings)
        ->targetDirectories->toBe(['app', 'src'])
        ->excludedPaths->toBe(['app/Providers'])
        ->onlyFiles->toBe([])
        ->viewDirectories->toBe(['resources/views']);
});

it('rejects a file named for a list that does not hold a JSON array of paths', function (string $contents): void {
    $file = TemporaryDirectory::create() . '/target.json';
    file_put_contents($file, $contents);

    expect(fn (): Settings => Settings::fromEnvironment(environment(['SONDA_TARGET' => '@' . $file])))
        ->toThrow(InvalidArgumentException::class, "The file {$file} that SONDA_TARGET names must hold a JSON array of paths.");
})->with([
    'paths written by hand' => ['app' . PATH_SEPARATOR . 'src'],
    'a path that is not a string' => ['["app", 1]'],
]);

it('refuses a file named for a list that cannot be read', function (): void {
    $file = TemporaryDirectory::create() . '/missing.json';

    expect(fn (): Settings => Settings::fromEnvironment(environment(['SONDA_ONLY' => '@' . $file])))
        ->toThrow(RuntimeException::class, "The file {$file} could not be read.");
});
