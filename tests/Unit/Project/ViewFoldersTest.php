<?php

declare(strict_types=1);

use Sonda\Project\ViewFolders;

it('finds resources/views of the project and of the packages and modules kept in it, not of its dependencies', function (): void {
    $root = TemporaryDirectory::create();

    foreach (['resources/views', 'Modules/Blog/resources/views', 'packages/ui/resources/views', 'packages/acme/blog/resources/views', 'app/views', 'resources/js', 'vendor/acme/pkg/resources/views', 'node_modules/x/resources/views', 'storage/framework/views', 'tests/Fixtures/resources/views', 'public/resources/views', 'bootstrap/cache/resources/views', '.git/x/resources/views', 'w/x/y/z/resources/views', 'vendor/pkg/resources/views', 'storage/app/resources/views', 'src/resources/views/nested/resources/views', 'packages/ui/vendor/resources/views', 'Modules/Blog/node_modules/resources/views'] as $directory) {
        mkdir($root . '/' . $directory, 0777, true);
    }

    file_put_contents($root . '/resources/views.txt', '');
    $real = (string) realpath($root);

    expect(ViewFolders::in($root))->toBe([
        $real . '/Modules/Blog/resources/views',
        $real . '/packages/acme/blog/resources/views',
        $real . '/packages/ui/resources/views',
        $real . '/resources/views',
        $real . '/src/resources/views',
    ]);
});

// A file system lists a directory in an order of its own, which for ten modules is hardly the sorted one.
it('sorts the folders whatever the order the file system lists them in', function (): void {
    $root = TemporaryDirectory::create();
    $modules = ['Fig', 'Cherry', 'Jackfruit', 'Apple', 'Grape', 'Date', 'Iceberg', 'Banana', 'Honeydew', 'Elderberry'];

    foreach ($modules as $module) {
        mkdir($root . '/Modules/' . $module . '/resources/views', 0777, true);
    }

    expect(array_map(static fn (string $path): string => basename(dirname($path, 2)), ViewFolders::in($root)))
        ->toBe(['Apple', 'Banana', 'Cherry', 'Date', 'Elderberry', 'Fig', 'Grape', 'Honeydew', 'Iceberg', 'Jackfruit']);
});

it('gives the real paths of the folders when the project is reached through a link', function (): void {
    $root = TemporaryDirectory::create();
    mkdir($root . '/project/resources/views', 0777, true);
    symlink($root . '/project', $root . '/link');

    expect(ViewFolders::in($root . '/link'))->toBe([$root . '/project/resources/views']);
});

it('finds nothing in a project without views', function (): void {
    $root = TemporaryDirectory::create();
    mkdir($root . '/app');

    expect(ViewFolders::in($root))->toBe([]);
});

it('passes over the folders it cannot open, at the top as at the deepest level it opens, and gives the views of the others', function (): void {
    $root = TemporaryDirectory::create();
    $locked = [$root . '/secret', $root . '/docker/mysql/data/mysql', $root . '/packages/locked/resources/views'];

    foreach ([...$locked, $root . '/resources/views', $root . '/secret/resources/views', $root . '/docker/mysql/data/mysql/x'] as $directory) {
        mkdir($directory, 0o777, true);
    }

    array_map(static fn (string $directory): bool => chmod($directory, 0o000), $locked);

    try {
        expect(ViewFolders::in($root))->toBe([$root . '/resources/views']);
    } finally {
        array_map(static fn (string $directory): bool => chmod($directory, 0o700), $locked);
    }
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root opens a folder at mode 000');
