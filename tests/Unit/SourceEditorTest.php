<?php

declare(strict_types=1);

use Sonda\{Edit, SourceEditor};

it('returns the code untouched without edits', function (): void {
    expect(SourceEditor::apply('abc', []))->toBe('abc');
});

it('inserts text at byte offsets in sorted order', function (): void {
    $edits = [new Edit(3, true, 0, '<3>'), new Edit(0, true, 0, '<0>'), new Edit(1, true, 0, '<1>')];

    expect(SourceEditor::apply('abc', $edits))->toBe('<0>a<1>bc<3>');
});

it('nests wrappers that start or end at the same offset', function (): void {
    $edits = [
        new Edit(0, true, 2, '[inner '),
        new Edit(0, true, 1, '[outer '),
        new Edit(1, false, -1, ' outer]'),
        new Edit(1, false, -2, ' inner]'),
    ];

    expect(SourceEditor::apply('x', $edits))->toBe('[outer [inner x inner] outer]');
});

it('replaces a range of the original code', function (): void {
    expect(SourceEditor::apply('a__FILE__b', [new Edit(1, true, 0, "'f.php'", 8)]))->toBe("a'f.php'b");
});

it('edits by byte offset, so multibyte text before an edit does not shift it', function (): void {
    $code = "\$mensagem = 'Atenção: ação não concluída';\n\$total = 1;";
    $edit = new Edit((int) strpos($code, '$total'), true, 0, 'probe;');

    expect(SourceEditor::apply($code, [$edit]))->toBe("\$mensagem = 'Atenção: ação não concluída';\nprobe;\$total = 1;");
});

it('refuses an edit that starts inside the range another one replaces, which would cut the code', function (string $code, int $position): void {
    $edits = [new Edit(1, true, 0, "'f.php'", 8), new Edit($position, true, 0, 'x')];

    expect(static fn (): string => SourceEditor::apply($code, $edits))
        ->toThrow(LogicException::class, "Sonda edits the code at offset {$position}, inside the 8 bytes from offset 1 that it replaces.");
})->with([
    'at its start, after it' => ['a__FILE__b', 1],
    'inside it' => ['a__FILE__b', 2],
    'at its last byte' => ['a__FILE__b', 8],
]);

it('applies an edit that starts where a replaced range ends', function (): void {
    expect(SourceEditor::apply('a__FILE__b', [new Edit(1, true, 0, "'f.php'", 8), new Edit(9, true, 0, 'x')]))->toBe("a'f.php'xb");
});
