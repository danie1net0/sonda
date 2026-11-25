<?php

declare(strict_types=1);

use Sonda\Report\Compat\V11ViewFileAnalyser;
use SebastianBergmann\CodeCoverage\StaticAnalysis\ParsingFileAnalyser;

beforeEach(function (): void {
    if (onCoverage12()) {
        $this->markTestSkipped('php-code-coverage 11 only');
    }
});

it('reads a view through its analysis copy and any other file as it is, for every question but its lines of code', function (): void {
    $root = TemporaryDirectory::create();
    $code = "<?php\n// @codeCoverageIgnoreStart\n\$ignored = 1;\n// @codeCoverageIgnoreEnd\n\nfunction view(): int\n{\n    return 1;\n}\n\nfinal class Order\n{\n    public function total(): int\n    {\n        return 2;\n    }\n\n    /** @deprecated */\n    public function old(): int\n    {\n        return 3;\n    }\n}\n\ntrait Named\n{\n}\n";
    file_put_contents($root . '/home.blade.php', "{{-- The title. --}}\n<h1>{{ \$title }}</h1>\n");
    file_put_contents($root . '/copy.php', $code);
    file_put_contents($root . '/Same.php', $code);
    $analyser = new V11ViewFileAnalyser([$root . '/home.blade.php' => $root . '/copy.php']);
    $plain = new ParsingFileAnalyser(true, false);

    foreach (['classesIn', 'traitsIn', 'functionsIn', 'executableLinesIn', 'ignoredLinesFor'] as $question) {
        expect($analyser->{$question}($root . '/home.blade.php'))->toEqual($plain->{$question}($root . '/copy.php'), $question)
            ->and($analyser->{$question}($root . '/Same.php'))->toEqual($plain->{$question}($root . '/Same.php'), $question);
    }

    // The lines of code of the view are those of its template; those of any other file its own.
    expect($analyser->linesOfCodeFor($root . '/home.blade.php'))->toBe(['linesOfCode' => 3, 'commentLinesOfCode' => 1, 'nonCommentLinesOfCode' => 2])
        ->and($analyser->linesOfCodeFor($root . '/Same.php'))->toEqual($plain->linesOfCodeFor($root . '/Same.php'));

    expect(array_keys($analyser->functionsIn($root . '/home.blade.php')))->toBe(['view'])
        ->and(array_keys($analyser->classesIn($root . '/home.blade.php')))->toBe(['Order'])
        ->and(array_keys($analyser->traitsIn($root . '/home.blade.php')))->toBe(['Named'])
        ->and($analyser->ignoredLinesFor($root . '/home.blade.php'))->toContain(3)
        // As php-code-coverage builds its own analyser: deprecated code still counts.
        ->and($analyser->ignoredLinesFor($root . '/home.blade.php'))->not->toContain(21);
});
