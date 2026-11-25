<?php

declare(strict_types=1);

use Sonda\Run;
use Sonda\Report\UnparsableFiles;

it('names the files php-parser cannot read, with what it said of each, and keeps the others in order', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/Broken.php', "<?php\n\nfunction broken( {\n");
    file_put_contents($directory . '/Fine.php', "<?php\n\nfunction fine(): int\n{\n    return 1;\n}\n");
    file_put_contents($directory . '/Unclosed.php', "<?php\n\n\$value = [1, 2;\n");
    file_put_contents($directory . '/Other.php', "<?php\n");

    $unparsable = UnparsableFiles::among(new Run('', [], []), [$directory . '/Broken.php', $directory . '/Fine.php', $directory . '/Unclosed.php', $directory . '/Other.php']);

    // The wording of php-parser changes between its versions: the line it names does not.
    expect(array_keys($unparsable->errors))->toBe([$directory . '/Broken.php', $directory . '/Unclosed.php'])
        ->and($unparsable->errors)->each->toMatch('/^Syntax error, .+ on line 3$/')
        ->and($unparsable->readable)->toBe([$directory . '/Fine.php', $directory . '/Other.php']);
});

it('reads again neither a file the run instrumented nor a Blade view, and keeps both', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/Instrumented.php', "<?php\n\nfunction broken( {\n");
    file_put_contents($directory . '/home.blade.php', "<h1>{{ \$title }</h1>\n<?php if ( ?>\n");
    file_put_contents($directory . '/Broken.php', "<?php\n\nfunction broken( {\n");
    $run = new Run('', ['i' => [$directory . '/Instrumented.php', 'key']], []);

    $unparsable = UnparsableFiles::among($run, [$directory . '/home.blade.php', $directory . '/Instrumented.php', $directory . '/Broken.php']);

    expect(UnparsableFiles::among($run, [$directory . '/Instrumented.php', $directory . '/home.blade.php'])->errors)->toBe([])
        ->and(array_keys($unparsable->errors))->toBe([$directory . '/Broken.php'])
        ->and($unparsable->readable)->toBe([$directory . '/home.blade.php', $directory . '/Instrumented.php']);
});

it('tells of each file it leaves out, by its path in the project', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/app');
    file_put_contents($directory . '/app/Broken.php', "<?php\n\nfunction broken( {\n");
    file_put_contents($directory . '/app/Unclosed.php', "<?php\n\n\$value = [1, 2;\n");

    $unparsable = UnparsableFiles::among(new Run('', [], []), [$directory . '/app/Broken.php', $directory . '/app/Unclosed.php']);

    expect(UnparsableFiles::among(new Run('', [], []), [])->warnings($directory))->toBe([])
        ->and($unparsable->warnings($directory))->toHaveCount(2)
        ->and($unparsable->warnings($directory)[0])->toMatch('#^php-parser cannot read app/Broken\.php, so the report leaves it out: Syntax error, .+ on line 3$#')
        ->and($unparsable->warnings($directory)[1])->toStartWith('php-parser cannot read app/Unclosed.php, so the report leaves it out: ');
});
