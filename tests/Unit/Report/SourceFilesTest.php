<?php

declare(strict_types=1);

use Sonda\Report\SourceFiles;

function sourceTree(): string
{
    $directory = TemporaryDirectory::create();

    foreach (['Models/Order.php', 'Actions/Pay.php', 'Providers/AppProvider.php', 'Models/notes.txt', 'Actions/Deep/Refund.php'] as $file) {
        if (! is_dir(dirname($directory . '/' . $file))) {
            mkdir(dirname($directory . '/' . $file), 0777, true);
        }

        file_put_contents($directory . '/' . $file, '<?php');
    }

    return $directory;
}

it('finds the PHP files under a directory, sorted', function (): void {
    $directory = sourceTree();

    expect(SourceFiles::find($directory))->toBe([
        $directory . '/Actions/Deep/Refund.php',
        $directory . '/Actions/Pay.php',
        $directory . '/Models/Order.php',
        $directory . '/Providers/AppProvider.php',
    ]);
});

// A file system lists a directory in an order of its own, which for ten files is hardly the sorted one.
it('sorts the files whatever the order the file system lists them in', function (): void {
    $directory = TemporaryDirectory::create();
    $names = ['Fig', 'Cherry', 'Jackfruit', 'Apple', 'Grape', 'Date', 'Iceberg', 'Banana', 'Honeydew', 'Elderberry'];

    foreach ($names as $name) {
        file_put_contents($directory . '/' . $name . '.php', '<?php');
    }

    expect(array_map(static fn (string $path): string => basename($path, '.php'), SourceFiles::find($directory)))
        ->toBe(['Apple', 'Banana', 'Cherry', 'Date', 'Elderberry', 'Fig', 'Grape', 'Honeydew', 'Iceberg', 'Jackfruit']);
});

it('leaves out the excluded directories', function (): void {
    $directory = sourceTree();

    expect(SourceFiles::find($directory, [$directory . '/Providers', $directory . '/Actions/Deep']))->toBe([
        $directory . '/Actions/Pay.php',
        $directory . '/Models/Order.php',
    ]);
});

it('excludes individual files without excluding files that share their prefix', function (): void {
    $directory = sourceTree();
    $file = $directory . '/Models/Order.php';
    file_put_contents($file . '.php', '<?php');

    expect(SourceFiles::find($directory, [$file, $directory . '/Providers']))->toBe([
        $directory . '/Actions/Deep/Refund.php',
        $directory . '/Actions/Pay.php',
        $file . '.php',
    ]);
});

it('ignores excluded directories that do not exist', function (): void {
    $directory = sourceTree();

    expect(SourceFiles::find($directory, [$directory . '/Console/Commands']))->toHaveCount(4);
});

it('does not exclude a directory that only shares a prefix', function (): void {
    $directory = sourceTree();
    mkdir($directory . '/Model');

    expect(SourceFiles::find($directory, [$directory . '/Model']))->toContain($directory . '/Models/Order.php');
});

it('finds the files of several directories, each once, sorted', function (): void {
    $directory = sourceTree();

    expect(SourceFiles::findAll([$directory . '/Models', $directory, $directory . '/Actions'], [$directory . '/Providers']))->toBe([
        $directory . '/Actions/Deep/Refund.php',
        $directory . '/Actions/Pay.php',
        $directory . '/Models/Order.php',
    ]);
});

it('skips a link that points nowhere', function (): void {
    $directory = sourceTree();
    symlink($directory . '/Models/Gone.php', $directory . '/Models/Broken.php');

    expect(SourceFiles::find($directory))->toBe([
        $directory . '/Actions/Deep/Refund.php',
        $directory . '/Actions/Pay.php',
        $directory . '/Models/Order.php',
        $directory . '/Providers/AppProvider.php',
    ]);
});

it('passes over a directory it cannot open, as PHPUnit does, and gives the files of the others', function (): void {
    $directory = sourceTree();
    $locked = $directory . '/Actions/Deep';
    chmod($locked, 0o000);

    try {
        expect(SourceFiles::find($directory))->toBe([
            $directory . '/Actions/Pay.php',
            $directory . '/Models/Order.php',
            $directory . '/Providers/AppProvider.php',
        ]);
    } finally {
        chmod($locked, 0o700);
    }
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root opens a directory at mode 000');
