<?php

declare(strict_types=1);

use Sonda\Run;
use Sonda\Report\UnparsableFiles;

it('names the files php-parser cannot read, with what it said of each', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/Broken.php', "<?php\n\nfunction broken( {\n");
    file_put_contents($directory . '/Fine.php', "<?php\n\nfunction fine(): int\n{\n    return 1;\n}\n");
    file_put_contents($directory . '/Unclosed.php', "<?php\n\n\$value = [1, 2;\n");

    $unparsable = UnparsableFiles::among(new Run('', [], []), [$directory . '/Broken.php', $directory . '/Fine.php', $directory . '/Unclosed.php']);

    // The wording of php-parser changes between its versions: the line it names does not.
    expect(array_keys($unparsable))->toBe([$directory . '/Broken.php', $directory . '/Unclosed.php'])
        ->and($unparsable)->each->toMatch('/^Syntax error, .+ on line 3$/');
});

it('reads again neither a file the run instrumented nor a Blade view', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/Instrumented.php', "<?php\n\nfunction broken( {\n");
    file_put_contents($directory . '/home.blade.php', "<h1>{{ \$title }</h1>\n<?php if ( ?>\n");
    file_put_contents($directory . '/Broken.php', "<?php\n\nfunction broken( {\n");
    $run = new Run('', ['i' => [$directory . '/Instrumented.php', 'key']], []);

    expect(UnparsableFiles::among($run, [$directory . '/Instrumented.php', $directory . '/home.blade.php']))->toBe([])
        ->and(array_keys(UnparsableFiles::among($run, [$directory . '/home.blade.php', $directory . '/Instrumented.php', $directory . '/Broken.php'])))->toBe([$directory . '/Broken.php']);
});
