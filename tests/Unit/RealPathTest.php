<?php

declare(strict_types=1);

use Sonda\RealPath;

it('resolves the links and the dots of a path', function (): void {
    $real = TemporaryDirectory::create();
    mkdir($real . '/nested');
    $link = TemporaryDirectory::create() . '/link';
    symlink($real, $link);

    expect(RealPath::of($link . '/nested/..'))->toBe(realpath($real));
});

it('stops on a path that does not exist, instead of giving false', function (): void {
    expect(fn (): string => RealPath::of('/missing/directory'))
        ->toThrow(RuntimeException::class, 'The path /missing/directory does not exist.');
});
