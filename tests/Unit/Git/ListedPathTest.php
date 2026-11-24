<?php

declare(strict_types=1);

use Sonda\Git\ListedPath;

it('spells a name as the directory lists the file it opens, as macOS keeps a decomposed name it opens precomposed', function (): void {
    $precomposed = "A\u{00e7}\u{00e3}o.php";
    $decomposed = "Ac\u{0327}a\u{0303}o.php";
    $inodes = ['.' => 1, $precomposed => 7, $decomposed => 7, 'Other.php' => 8];
    $inodeOf = static fn (string $name): int => $inodes[$name];

    expect(ListedPath::nameAmong($precomposed, ['.', 'Other.php', $decomposed], $inodeOf))->toBe($decomposed)
        ->and(ListedPath::nameAmong($precomposed, ['Other.php', $precomposed], $inodeOf))->toBe($precomposed);
});

it('keeps a name the directory lists, before a hard link beside it, and one it cannot list', function (): void {
    $inodeOf = static fn (string $name): int => 7;

    expect(ListedPath::nameAmong('b.php', ['a.php', 'b.php'], $inodeOf))->toBe('b.php')
        ->and(ListedPath::nameAmong('b.php', [], $inodeOf))->toBe('b.php');
});

it('spells each name of a path by the entries of its own directory', function (): void {
    $precomposed = "A\u{00e7}\u{00e3}o.php";
    $decomposed = "Ac\u{0327}a\u{0303}o.php";
    $entries = ['/' => ['app'], '/app/' => ['.', 'Other.php', $decomposed]];
    $inodes = ['/app' => 2, '/app/.' => 2, '/app/' . $precomposed => 7, '/app/' . $decomposed => 7, '/app/Other.php' => 8];

    expect(ListedPath::spelled('/app/' . $precomposed, static fn (string $directory): array => $entries[$directory], static fn (string $path): int|false => $inodes[$path] ?? false))
        ->toBe('/app/' . $decomposed);
});

it('spells each directory of a path and its file as listed, a hard link and an ASCII name kept', function (): void {
    $root = realpath(TemporaryDirectory::create());
    mkdir($root . '/relatórios');
    file_put_contents($root . '/relatórios/a.php', '<?php');
    link($root . '/relatórios/a.php', $root . '/relatórios/b.php');

    expect(ListedPath::of($root . '/relatórios/b.php'))->toBe($root . '/relatórios/b.php');
});

it('keeps the name in a directory it cannot list, and keeps quiet about it', function (): void {
    $root = realpath(TemporaryDirectory::create());
    mkdir($root . '/locked');
    file_put_contents($root . '/locked/a.php', '<?php');
    chmod($root . '/locked', 0311);
    error_clear_last();

    try {
        expect(ListedPath::of($root . '/locked/a.php'))->toBe($root . '/locked/a.php')
            ->and(error_get_last())->toBeNull();
    } finally {
        chmod($root . '/locked', 0755);
    }
})->skip(getmyuid() === 0, 'root lists anything');

it('takes the decomposed spelling a macOS directory keeps for the precomposed name git lists', function (): void {
    $root = realpath(TemporaryDirectory::create());
    $decomposed = "Ac\u{0327}a\u{0303}o.php";
    file_put_contents($root . '/' . $decomposed, '<?php');

    expect(ListedPath::of($root . "/A\u{00e7}\u{00e3}o.php"))->toBe($root . '/' . $decomposed);
})->skip(PHP_OS_FAMILY !== 'Darwin', 'only macOS opens a decomposed name by its precomposed one');
