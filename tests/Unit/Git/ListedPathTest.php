<?php

declare(strict_types=1);

use Sonda\Git\ListedPath;

/**
 * A filesystem of names in memory, counting what is asked of it.
 *
 * @param array<string, list<string>> $entries directory => its entries
 * @param array<string, int>          $inodes  path => inode, none for a path that cannot be read
 *
 * @return array{0: ListedPath, 1: ArrayObject<string, int>} the paths, and the listings and inodes asked
 */
function fakeFilesystem(array $entries, array $inodes): array
{
    $asked = new ArrayObject(['listings' => 0, 'inodes' => 0]);
    $entriesOf = static function (string $directory) use ($entries, $asked): array {
        $asked['listings']++;

        return $entries[$directory] ?? [];
    };
    $inodeOf = static function (string $path) use ($inodes, $asked): int|false {
        $asked['inodes']++;

        return $inodes[$path] ?? false;
    };

    $filesystem = [];
    $filesystem[] = new ListedPath($entriesOf, $inodeOf, static fn (string $name): string => (string) Normalizer::normalize($name));
    $filesystem[] = $asked;

    return $filesystem;
}

it('spells each name of a path by the entry of its own directory equal to it under Unicode normalization', function (): void {
    $precomposed = "A\u{00e7}\u{00e3}o.php";
    $decomposed = "Ac\u{0327}a\u{0303}o.php";
    // macOS opens the decomposed file by its precomposed name.
    [$paths, $asked] = fakeFilesystem(['/' => ['app'], '/app/' => ['.', 'Other.php', $decomposed]], ['/app/' . $precomposed => 7, '/app/' . $decomposed => 7]);

    expect($paths->spelled('/app/' . $precomposed))->toBe('/app/' . $decomposed)
        ->and($asked['inodes'])->toBe(1);
});

it('keeps the name of a file that is gone, though an entry of its directory is equal to it under normalization', function (): void {
    $precomposed = "A\u{00e7}\u{00e3}o.php";
    $decomposed = "Ac\u{0327}a\u{0303}o.php";
    // Linux keeps both spellings as two files: the precomposed one was deleted, the other one stays.
    [$paths] = fakeFilesystem(['/' => ['app'], '/app/' => [$decomposed]], ['/app/' . $decomposed => 7]);

    expect($paths->spelled('/app/' . $precomposed))->toBe('/app/' . $precomposed);
});

it('keeps a name the directory lists without asking any inode, before an entry equal to it under normalization', function (): void {
    $precomposed = "A\u{00e7}\u{00e3}o.php";
    $decomposed = "Ac\u{0327}a\u{0303}o.php";
    // Linux keeps both spellings as two files.
    [$paths, $asked] = fakeFilesystem(['/' => ['app'], '/app/' => [$decomposed, $precomposed, 'b.php']], ['/app/b.php' => 7]);

    expect($paths->spelled('/app/' . $precomposed))->toBe('/app/' . $precomposed)
        ->and($paths->spelled('/app/b.php'))->toBe('/app/b.php')
        ->and($asked['inodes'])->toBe(0);
});

it('lists each directory once for all the paths spelled through it', function (): void {
    [$paths, $asked] = fakeFilesystem(['/' => ['app'], '/app/' => ['a.php', 'b.php']], []);

    expect($paths->spelled('/app/a.php'))->toBe('/app/a.php')
        ->and($paths->spelled('/app/b.php'))->toBe('/app/b.php')
        ->and($asked['listings'])->toBe(2);
});

it('finds a name no entry equals by the first entry with its inode, a hard link included', function (): void {
    [$paths] = fakeFilesystem(['/' => ['app'], '/app/' => ['.', 'Other.php', 'Link.php', 'Moved.php']], ['/app/.' => 2, '/app/Other.php' => 8, '/app/Link.php' => 7, '/app/Moved.php' => 7, '/app/Gone.php' => 7]);

    expect($paths->spelled('/app/Gone.php'))->toBe('/app/Link.php');
});

it('keeps a name no entry is, by name or by inode, and one whose inode cannot be read', function (): void {
    [$paths] = fakeFilesystem(['/' => ['app', 'locked'], '/app/' => ['Other.php'], '/locked/' => ['.', 'Other.php']], ['/app/Other.php' => 8, '/app/Gone.php' => 7]);

    // A directory that can be listed but not searched gives no inode for any entry.
    expect($paths->spelled('/app/Gone.php'))->toBe('/app/Gone.php')
        ->and($paths->spelled('/locked/Gone.php'))->toBe('/locked/Gone.php')
        ->and($paths->spelled('/nowhere/Gone.php'))->toBe('/nowhere/Gone.php');
});

it('spells each directory of a path and its file as listed, a hard link and an ASCII name kept', function (): void {
    $root = realpath(TemporaryDirectory::create());
    mkdir($root . '/relatórios');
    file_put_contents($root . '/relatórios/a.php', '<?php');
    link($root . '/relatórios/a.php', $root . '/relatórios/b.php');

    expect(ListedPath::onDisk()->of($root . '/relatórios/b.php'))->toBe($root . '/relatórios/b.php');
});

it('keeps the name in a directory it cannot list, and keeps quiet about it', function (): void {
    $root = realpath(TemporaryDirectory::create());
    mkdir($root . '/locked');
    file_put_contents($root . '/locked/a.php', '<?php');
    chmod($root . '/locked', 0311);
    error_clear_last();

    try {
        expect(ListedPath::onDisk()->of($root . '/locked/a.php'))->toBe($root . '/locked/a.php')
            ->and(error_get_last())->toBeNull();
    } finally {
        chmod($root . '/locked', 0755);
    }
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root lists anything');

it('compares names under normalization with intl, and by inode alone without it', function (): void {
    $root = realpath(TemporaryDirectory::create());
    $decomposed = "cafe\u{0301}.php";
    file_put_contents($root . '/' . $decomposed, '<?php');
    // Sorted before the decomposed name: the first entry with the inode.
    link($root . '/' . $decomposed, $root . '/a-link.php');
    $precomposed = $root . "/caf\u{00e9}.php";

    // Only macOS opens the precomposed name, by the inode of the decomposed one. Elsewhere the
    // precomposed name is another file, which is not there.
    $isMacOs = PHP_OS_FAMILY === 'Darwin';

    expect(ListedPath::onDiskNormalizing(true)->of($precomposed))->toBe($isMacOs ? $root . '/' . $decomposed : $precomposed)
        ->and(ListedPath::onDiskNormalizing(false)->of($precomposed))->toBe($isMacOs ? $root . '/a-link.php' : $precomposed);
});

it('compares names precomposed when it normalizes, and as they are when it does not', function (): void {
    expect(ListedPath::precomposer(true)("cafe\u{0301}.php"))->toBe("caf\u{00e9}.php")
        ->and(ListedPath::precomposer(false)("cafe\u{0301}.php"))->toBe("cafe\u{0301}.php");
});

it('precomposes a name, and keeps one that is no UTF-8 as it is, which Normalizer refuses', function (): void {
    expect(ListedPath::precomposedForm("cafe\u{0301}.php"))->toBe("caf\u{00e9}.php")
        ->and(ListedPath::precomposedForm("\xff.php"))->toBe("\xff.php");
});

it('takes the decomposed spelling a macOS directory keeps for the precomposed name git lists', function (): void {
    $root = realpath(TemporaryDirectory::create());
    $decomposed = "Ac\u{0327}a\u{0303}o.php";
    file_put_contents($root . '/' . $decomposed, '<?php');

    expect(ListedPath::onDisk()->of($root . "/A\u{00e7}\u{00e3}o.php"))->toBe($root . '/' . $decomposed);
})->skip(PHP_OS_FAMILY !== 'Darwin', 'only macOS opens a decomposed name by its precomposed one');
