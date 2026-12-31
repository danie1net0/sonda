<?php

declare(strict_types=1);

use Sonda\{Hits, Instrumenter, Probe};

/** Instrumented code with its probes on the file `t`, to run it: the expected sources keep `f`. */
function withRunnableProbes(string $code): string
{
    return str_replace("'f'", "'t'", $code);
}

/** Runs instrumented code, its probes on the file `t`, and gives what it returns. */
function runInstrumented(string $code): mixed
{
    return eval('?>' . withRunnableProbes($code));
}

/** What instrumented code prints when it runs, its probes on the file `t`. */
function outputOfInstrumented(string $code): string
{
    ob_start();
    runInstrumented($code);

    return (string) ob_get_clean();
}

/**
 * The line, outcome, function and lines of a probe, which a strict comparison can find in a list.
 *
 * @return array{?int, bool, string, int, int}
 */
function probeFields(Probe $probe): array
{
    $fields = [];
    $fields[] = $probe->line;
    $fields[] = $probe->isBranch;
    $fields[] = $probe->functionName;
    $fields[] = $probe->lineStart;
    $fields[] = $probe->lineEnd;

    return $fields;
}

/**
 * The lines past its own each statement of the lines given runs, from the probes on its line, by line.
 *
 * @param array<int, Probe> $probes
 * @param list<int>         $lines
 *
 * @return array<int, list<int>>
 */
function statementEndLines(array $probes, array $lines): array
{
    $endLines = [];

    foreach ($probes as $probe) {
        if (in_array($probe->line, $lines, true) && ($probe->extraLines !== [] || ! isset($endLines[$probe->line]))) {
            $endLines[$probe->line] = $probe->extraLines;
        }
    }

    ksort($endLines);

    return $endLines;
}

/** A switch on `$x` whose first case is a condition, and its second a literal. */
function switchOn(string $condition): string
{
    return "switch (\$x) {\n    case {$condition}:\n        break;\n    case 'zz':\n        break;\n}";
}

/**
 * The first case of the instrumented code, as Sonda probes it: `«` and `»` around what it probes,
 * on the line of the case, where PHP compares it there.
 */
function firstCaseOf(string $code): string
{
    [$instrumented] = instrumentCode($code);
    preg_match('/case (.*):\n/', $instrumented, $case);

    return (string) preg_replace('/\(!\(\\\\Sonda\\\\Hits::\$current\[\'f\'\]\[\d+\]=1\) \? null : \((.*?)\)\)/', '«$1»', $case[1]);
}

it('puts a probe before each statement', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $a = 1;
    $b = 2;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$a = 1;
    {p1}$b = 2;
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
        ]);
});

it('skips declarations, use, const and comments', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    declare(strict_types=1);
    namespace App;
    use Foo\Bar;
    use Foo\{Baz, Qux};
    const LIMIT = 1;
    // comment
    function helper(): void
    {
        echo 1;
    }
    class Order
    {
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    declare(strict_types=1);
    namespace App;
    use Foo\Bar;
    use Foo\{Baz, Qux};
    const LIMIT = 1;
    // comment
    function helper(): void
    {
        {p0}echo 1;
    }
    class Order
    {
    }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(10, true, 'App\\helper', 10, 10),
        ]);
});

it('probes inline HTML in a PHP tag of its own, as the echo it is', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php echo 1; ?>
    <p>html</p>
    <?php echo 2;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php {p0}echo 1; ?>
    <?php {p1} ?><p>html</p>
    <?php {p2}echo 2;
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(1, false, '{main}', 0, 0),
            1 => new Probe(2, false, '{main}', 0, 0),
            2 => new Probe(3, false, '{main}', 0, 0),
        ]);
});

it('prints the newline the closing tag of the probe eats before inline HTML, so no line moves', function (): void {
    [$unix] = instrumentCode("\n<p>x</p>\n<?php echo 1;\n");
    [$windows] = instrumentCode("\r\n<p>x</p>\r\n<?php echo 1;\r\n");
    [$classicMac] = instrumentCode("\r<p>x</p>\n<?php echo 1;\n");
    [$middle] = instrumentCode("<?php \$a = 1; ?>\n\n<p>x</p>\n<?php echo 1;\n");
    [$plain] = instrumentCode("<p>x</p>\n<?php echo 1;\n");

    expect($unix)->toBe(expected("<?php {p0} echo \"\\n\"; ?>\n<p>x</p>\n<?php {p1}echo 1;\n"))
        ->and($windows)->toBe(expected("<?php {p0} echo \"\\r\\n\"; ?>\r\n<p>x</p>\r\n<?php {p1}echo 1;\r\n"))
        ->and($classicMac)->toBe(expected("<?php {p0} echo \"\\r\"; ?>\r<p>x</p>\n<?php {p1}echo 1;\n"))
        ->and($middle)->toBe(expected("<?php {p0}\$a = 1; ?>\n<?php {p1} echo \"\\n\"; ?>\n<p>x</p>\n<?php {p2}echo 1;\n"))
        ->and($plain)->toBe(expected("<?php {p0} ?><p>x</p>\n<?php {p1}echo 1;\n"));
});

it('counts inline HTML on the line its text starts where code follows on its last line, which php-code-coverage shows its lines with', function (string $code, array $lines): void {
    [, $probes] = instrumentCode($code);

    expect(array_values(array_map(static fn (Probe $probe): ?int => $probe->line, $probes)))->toBe($lines);
})->with([
    'a newline first' => ["\n<p>x</p>\n<?php echo 1;\n", [2, 3]],
    'a newline first, at the end of a file that does not end in one' => ["\n<p>x</p>", [2]],
    'whitespace only' => ["\n \n<?php echo 1;\n", [1, 3]],
    'text first' => ["<p>x</p>\n", [1]],
    'text first, alone on the one line of the file' => ['<p>x</p>', [1]],
]);

it('counts inline HTML that starts with a newline on the line PHP prints it where no code follows on its last line: php-code-coverage leaves that line out and shows the HTML with no code', function (string $code, array $lines): void {
    // PCOV: `ECHO` on line 2, which holds no text, and nothing on the `<?php }` of line 4: no line of the HTML.
    [, $probes] = instrumentCode($code);

    expect(array_values(array_map(static fn (Probe $probe): ?int => $probe->line, $probes)))->toBe($lines);
})->with([
    'blank lines first' => ["\n\n  \n<p>x</p>\n", [1]],
    'a Windows newline first' => ["\r\n<p>x</p>\r\n", [1]],
    'after a closing tag, at the end of the file' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n", [1, 2]],
    'at the end of a body, before the brace' => ["<?php \$a = 1; if (\$a) { ?>\n\n<p>x</p>\n<?php }\n", [1, 1, 2]],
    'before a while whose condition is on a later line' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php while (\n\$a--) { echo 5; }\n", [1, 2, null, 5]],
    'before a switch PHP compares on the line of its case' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php switch (\$a) {\ncase 1: echo 5; }\n", [1, 2, null, 5, 5]],
    'before an echo of a value on a later line' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php echo\n\$a;\n", [1, 2, 5]],
    'before a statement on a later line' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php\necho 2;\n", [1, 2, 5]],
    'at the end of a function that returns on a later line' => ["<?php function f() { ?>\n\n<p>x</p>\n<?php\n}\n", [2]],
    'before a catch on the line of the finally' => ["<?php try { ?>\n\n<p>x</p>\n<?php } catch (Exception \$e) { echo 2; } finally { echo 1; }\n", [null, 2, 4, 4, 4]],
    'before a finally on a later line' => ["<?php try { ?>\n\n<p>x</p>\n<?php }\nfinally { echo 1; }\n", [null, 2, 5]],
    'at the end of a body, at the end of a file whose last line holds blanks alone' => ["<?php \$a = 1; if (\$a) { ?>\n\n<p>x</p>\n<?php }\n  ", [1, 1, 2]],
    'at the end of a file whose last line, where it ends, holds blanks alone' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n  ", [1, 2]],
    'ending on a line before the last of a file whose last line a lone carriage return starts' => ["<?php \$a = 1; ?>\n\n<p>x</p>\r<b>y</b>", [1, 2]],
    'starting with a lone carriage return, on a line before the last of the file' => ["<?php \$a = 1; ?>\n\r<p>x</p>\r<b>y</b>", [1, 2]],
]);

it('counts inline HTML that starts with a newline on the line its text starts where code follows on its last line, which php-code-coverage shows the HTML with', function (string $code, array $lines): void {
    // PCOV: `ECHO` on line 2, and the code of line 4, which php-code-coverage shows with line 3.
    [, $probes] = instrumentCode($code);

    expect(array_values(array_map(static fn (Probe $probe): ?int => $probe->line, $probes)))->toBe($lines);
})->with([
    'before a statement that gives code there' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php echo 2;\n", [1, 3, 4]],
    'at the end of a function, which returns there' => ["<?php function f() { ?>\n\n<p>x</p>\n<?php }\n", [3]],
    'before a finally PHP calls there' => ["<?php try { ?>\n\n<p>x</p>\n<?php } finally { echo 1; }\n", [null, 3, 4]],
    'at the end of a catch, before a finally PHP calls there, past a catch on another line' => ["<?php try { echo 0; } catch (Exception \$e) { ?>\n\n<p>x</p>\n<?php } finally { echo 1; }\n", [1, 1, 3, 1, 4]],
    'at the end of a file that does not end in a newline, which returns there' => ["<?php \$a = 1; if (\$a) { ?>\n\n<p>x</p>\n<?php }", [1, 1, 3, 4]],
    'on the last line of a file of Windows newlines, which returns there' => ["<?php \$a = 1; ?>\r\n\r\n<p>x</p>\r\n<b>y</b>", [1, 3]],
    'at the end of a body, on the last line of a file a lone carriage return starts, which returns there' => ["<?php \$a = 1; if (\$a) { ?>\n\n<p>x</p>\r<?php }", [1, 1, 3, 4]],
]);

it('counts inline HTML that starts with a newline on the line PHP prints it where code on its last line starts a group of lines of its own in php-code-coverage, out of the group of the HTML', function (string $code, array $lines): void {
    // PCOV: `ECHO` on line 2 alone; php-code-coverage counts line 4 in the group the code there starts, so line 3 gets no data.
    [, $probes] = instrumentCode($code);

    expect(array_values(array_map(static fn (Probe $probe): ?int => $probe->line, $probes)))->toBe($lines);
})->with([
    'before an if, its condition there' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php if (\$a) { echo 5; }\n", [1, 2, 4, 4]],
    'before a for, its init alone there' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php for (\$i = 0;\n\$i < 1; \$i++) { echo \$i; }\n", [1, 2, 4, 5]],
    'before an elseif there' => ["<?php \$a = 1; \$b = 0; if (\$b) { echo 0; ?>\n\n<p>x</p>\n<?php echo 1; } elseif (\$a) { echo 5; }\n", [1, 1, 1, 1, 2, 4, 4, 4]],
    'before a while, its condition there' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php while (\$a--) { echo 5; }\n", [1, 2, 4, 4]],
    'before a do, its condition there' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php do { echo 5; } while (--\$a);\n", [1, 2, 4, 4, 4]],
    'before a for, its initialization there' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php for (\$i = 0; \$i < 1; \$i++) { echo 5; }\n", [1, 2, 4, 4]],
    'before a for, its condition alone there' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php for (; \$a < 2;) { echo 5; break; }\n", [1, 2, 4, 4, 4]],
    'before a for, its step alone there' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php for (;; \$a++) { echo 5; break; }\n", [1, 2, 4, 4, 4]],
    'before a foreach, its subject there' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php foreach ([1] as \$q) { echo \$q; }\n", [1, 2, 4, 4]],
    'before a switch, its first case there' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php switch (\$a) { case 1: echo 5; }\n", [1, 2, null, 4, 4]],
    'before the next case' => ["<?php switch (1) { case 1: echo \"a\"; ?>\n\n<p>x</p>\n<?php break; case 2: echo 2; }\n", [null, 1, 1, 2, 4, 4, 4]],
    'before a catch there' => ["<?php try { ?>\n\n<p>x</p>\n<?php echo 2; } catch (Exception \$e) { }\n", [null, 2, 4, 4]],
    'before a throw, its value ending there' => ["<?php function t() { ?>\n\n<p>x</p>\n<?php throw new Exception(); }\ntry { t(); } catch (Exception \$e) {}\n", [5, 2, 4, 5, 5]],
    'before a match, an arm there' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php \$b = match (\$a) { 1 => 2, default => 3 }; echo \$b;\n", [1, 2, 4, 4, 4, 4, 4]],
    'before a closure, a statement of it there' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php \$f = function () { echo 5; }; \$f();\n", [1, 2, 4, 4, 4]],
    'before a closure, a statement of it there past a comment' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php \$f = function () { /* c */ echo 5; }; \$f();\n", [1, 2, 4, 4, 4]],
    'before an anonymous class, a method of it there' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php \$o = new class { function m() { return 1; } }; echo \$o->m();\n", [1, 2, 4, 4, 4]],
    'before a class, a property of it there past a comment' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php echo 1; class A { /* c */ public \$p = 1; }\n", [1, 2, 4]],
    'before an enum, a case of it there' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php echo 1; enum B { case C; }\n", [1, 2, 4]],
    'before a trait, a method of it there' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php echo 1; trait T { function m() { return 1; } }\n", [1, 2, 4, 4]],
    'before a function declared there, a statement of it there' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php echo 1; function g() { echo 5; }\n", [1, 2, 4, 4]],
    'before a statement that gives code there, an if after it' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php echo 2; if (\$a) { echo 3; }\n", [1, 2, 4, 4, 4]],
]);

it('counts inline HTML that starts with a newline on the line its text starts where the code on its last line starts no group of its own in php-code-coverage', function (string $code, array $lines): void {
    // PCOV: `ECHO` on line 2, and the code of line 4, which php-code-coverage shows with line 3.
    [, $probes] = instrumentCode($code);

    expect(array_values(array_map(static fn (Probe $probe): ?int => $probe->line, $probes)))->toBe($lines);
})->with([
    'a call' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php printf('%d', \$a);\n", [1, 3, 4]],
    'an anonymous class whose method is on a later line' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php \$o = new class {\nfunction m() { return 1; } };\n", [1, 3, 4, 5]],
    'an anonymous class without members' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php \$o = new class { /* c */ };\n", [1, 3, 4]],
    'a do whose condition is on a later line' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php do { echo 5; }\nwhile (--\$a);\n", [1, 3, 4, 5, 4]],
    'a for without parts' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php for (;;) { echo 5; break; }\n", [1, 3, 4, 4, 4]],
    'a switch whose first case is the default' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php switch (\$a) { default: echo 5; }\n", [1, 3, 4, 4]],
    'a catch whose types are on a later line' => ["<?php try { ?>\n\n<p>x</p>\n<?php echo 2; } catch (\nException \$e) { }\n", [null, 3, 4, 4]],
    'a throw whose value ends on a later line' => ["<?php function t() { ?>\n\n<p>x</p>\n<?php throw new Exception(\n); }\ntry { t(); } catch (Exception \$e) {}\n", [6, 3, 4, 6, 6]],
    'a match whose arms are on later lines' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php \$b = match (\$a) {\n1 => 2, default => 3 }; echo \$b;\n", [1, 3, 4, 5, 5, 5, 5]],
    'a closure whose statements are on later lines' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php \$f = function () {\necho 5; }; \$f();\n", [1, 3, 4, 5, 5]],
    'a closure that holds a comment alone' => ["<?php \$a = 1; ?>\n\n<p>x</p>\n<?php \$f = function () { /* c */ }; \$f();\n", [1, 3, 4, 4, 4]],
]);

it('counts inline HTML of blanks alone at the end of its list on the line it ends on where the function or the file returns there, which php-code-coverage shows the HTML with', function (string $code, array $lines): void {
    // PCOV: `ECHO` on the blank line the HTML starts on, which php-code-coverage leaves out, and `RETURN` on the line it ends on.
    [, $probes] = instrumentCode($code);

    expect(array_values(array_map(static fn (Probe $probe): ?int => $probe->line, $probes)))->toBe($lines);
})->with([
    'at the end of a closure' => ["<?php \$f = function () { echo \"a\"; ?>\n\n<?php };\n\$f();\n", [1, 4, 1, 3]],
    'at the end of a closure never called' => ["<?php \$f = function () { echo \"a\"; ?>\n\n<?php };\n", [1, 1, 3]],
    'at the end of a method' => ["<?php \$o = new class {\npublic function m() {\necho \"a\"; ?>\n\n<?php }\n}; \$o->m();\n", [1, 6, 3, 5]],
    'of spaces too, at the end of a function' => ["<?php function f() { echo \"a\"; ?>\n  \n<?php }\nf();\n", [4, 1, 3]],
    'at the end of a file that does not end in a newline' => ["<?php \$a = 1; ?>\n\n<?php ?>", [1, 3]],
    'at the end of a function that returns on a later line, on the line it starts on' => ["<?php function f() { echo \"a\"; ?>\n\n<?php\n}\nf();\n", [5, 1, 2]],
    'before a statement on the line the function returns, on the line it starts on' => ["<?php function f() { echo \"a\"; ?>\n\n<?php echo 2; }\nf();\n", [4, 1, 2, 3]],
]);

it('counts inline HTML that starts with a newline in a view as in a file: on the line its text starts only where code follows on its last line', function (string $code, array $lines): void {
    [, $probes] = instrumentCode($code, mainScope: 'view');

    expect(array_values(array_map(static fn (Probe $probe): ?int => $probe->line, $probes)))->toBe($lines);
})->with([
    'at the end of the body of an @if' => ["<?php if (\$n === 0): ?>\n\n  a\n<?php elseif (\$n === 1): ?>\n  x\n<?php endif; ?>\n", [1, 2, 4, 5]],
    'before a statement that gives code there' => ["<?php if (\$n === 0): ?>\n\n  a\n<?php echo 1; endif; ?>\n", [1, 3, 4]],
    'before an @if, which starts a group of lines of its own in php-code-coverage' => ["<?php if (\$n === 0): ?>\n  a\n<?php endif; ?>\n\n<p>x</p>\n<?php if (\$n === 1): ?>\n  b\n<?php endif; ?>\n", [1, 4, 6, 2, 7]],
]);

it('counts inline HTML that starts with a newline Blade writes a second time after an echo tag past it, on the next line, as the template written in PHP does, and on the line it starts on elsewhere', function (string $code, array $doubledNewlines, array $lines): void {
    $probes = new Instrumenter()->instrumentCode($code, '/project/src/File.php', 'f', 'view', $doubledNewlines)->probes;

    expect(array_values(array_map(static fn (Probe $probe): ?int => $probe->line, $probes)))->toBe($lines);
})->with([
    'its text past that newline' => ["<p>\n<?php echo e(\$flag); ?>\n\n</p>\n", [3 => 3], [1, 2, 4]],
    'a blank line of the template past that newline' => ["<?php echo e(\$a); ?>\n\n\nx\n", [2 => 2], [1, 3]],
    'a newline of the template, after an echo Blade writes no newline after' => ["<p>\n<?php echo e(\$flag); ?>\n\n</p>\n", [], [1, 2, 3]],
    'that newline on another line' => ["<p>\n<?php echo e(\$flag); ?>\n\n</p>\n", [4 => 4], [1, 2, 3]],
]);

it('probes __halt_compiler, which the file returns on, and stops there', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    echo 1;
    __halt_compiler();
    raw
    PHP);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}echo 1;
    {p1}__halt_compiler();
    raw
    PHP))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
        ]);
});

it('probes __halt_compiler only when the file returns on its lines', function (string $source, string $instrumented): void {
    [$code] = instrumentCode($source);

    expect($code)->toBe(expected($instrumented));
})->with([
    'on the semicolon of the next line' => ["<?php\n__halt_compiler()\n;raw", "<?php\n{p0}__halt_compiler()\n;raw"],
    'on a closing tag with no newline' => ["<?php\n__halt_compiler() ?>raw", "<?php\n{p0}__halt_compiler() ?>raw"],
    'after a closing tag that eats \\n' => ["<?php\n__halt_compiler() ?>\nraw", "<?php\n__halt_compiler() ?>\nraw"],
    'after a closing tag that eats \\r\\n' => ["<?php\n__halt_compiler() ?>\r\nraw", "<?php\n__halt_compiler() ?>\r\nraw"],
    'after a closing tag that eats \\r' => ["<?php\n__halt_compiler() ?>\rraw", "<?php\n__halt_compiler() ?>\rraw"],
]);

it('gives __COMPILER_HALT_OFFSET__ the offset of the data in the original file', function (): void {
    $source = <<<'PHP'
    <?php
    $data = substr(file_get_contents(__FILE__), __COMPILER_HALT_OFFSET__);
    $other = OTHER_CONSTANT;
    __halt_compiler();raw data
    PHP;

    [$code] = instrumentCode($source);
    [$closed] = instrumentCode("<?php\necho __COMPILER_HALT_OFFSET__;\n__halt_compiler() ?>\nraw\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$data = substr(file_get_contents('/project/src/File.php'), 120);
    {p1}$other = OTHER_CONSTANT;
    {p2}__halt_compiler();raw data
    PHP))
        ->and(substr($source, 120))->toBe('raw data')
        ->and($closed)->toBe(expected("<?php\n{p0}echo 58;\n__halt_compiler() ?>\nraw\n"));
});

it('gives __COMPILER_HALT_OFFSET__ the offset in the original file inside constant expressions too', function (): void {
    $source = <<<'PHP'
    <?php
    const AT = __COMPILER_HALT_OFFSET__;
    #[Offset(__COMPILER_HALT_OFFSET__)]
    class Reader
    {
        const OFFSET = __COMPILER_HALT_OFFSET__;
        public int $offset = __COMPILER_HALT_OFFSET__;
        public function read(int $offset = __COMPILER_HALT_OFFSET__): int
        {
            return $offset;
        }
    }
    enum Place: int
    {
        case Data = __COMPILER_HALT_OFFSET__;
    }
    __halt_compiler();raw data
    PHP;
    $offset = (string) (strlen($source) - strlen('raw data'));

    [$code] = instrumentCode($source);

    expect($code)->toBe(expected(str_replace(['__COMPILER_HALT_OFFSET__', 'return', '__halt_compiler'], [$offset, '{p1}return', '{p0}__halt_compiler'], $source)))
        ->and(substr_count($code, $offset))->toBe(6);
});

it('probes the bodies of the closures that constant expressions hold, as code of their own', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    const GREET = static function (string $name): string {
        return $name;
    };
    #[Retry(static function (int $attempt): bool { return $attempt < 3; })]
    class Shape
    {
        const AREAS = [static function (int $side): int {
            if ($side > 0) {
                return $side * $side;
            }

            return 0;
        }];
        public $path = static function (): string { return __FILE__; };
        public function draw($callback = static function () { return static fn () => 1; }) {}
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    const GREET = static function (string $name): string {
        {p0}return $name;
    };
    #[Retry(static function (int $attempt): bool { {p1}return $attempt < 3; })]
    class Shape
    {
        const AREAS = [static function (int $side): int {
            {p2}if ($side > 0) {
                {p4}return $side * $side;
            }

            {p3}return 0;
        }];
        public $path = static function (): string { {p5}return '/project/src/File.php'; };
        public function draw($callback = static function () { {p7}return static fn () => {o8}1{c}; }) {{p6}}
    }
    PHP . "\n"))
        ->and(branchLinesOf($probes))->toBe([3, 5, 9, 10, 15, 16]);
});

it('leaves __COMPILER_HALT_OFFSET__ alone in a file without __halt_compiler', function (): void {
    [$code] = instrumentCode("<?php\n\$offset = __COMPILER_HALT_OFFSET__;\n");

    expect($code)->toBe(expected("<?php\n{p0}\$offset = __COMPILER_HALT_OFFSET__;\n"));
});

it('takes its own reference out of the variables a function asks for, not out of a callable that asks for them', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    function scope(int $first): array
    {
        $names = array_keys(get_defined_vars());
        $again = \Get_Defined_Vars();
        $others = \App\get_defined_vars() + $callable() + compact('first');
        $callback = get_defined_vars(...);

        return $names;
    }
    PHP . "\n", fast: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    function scope(int $first): array
    {{ref}
        {l0}$names = array_keys(\Sonda\Hits::definedVariables(get_defined_vars()));
        {l1}$again = \Sonda\Hits::definedVariables(\Get_Defined_Vars());
        {l2}$others = \App\get_defined_vars() + $callable() + compact('first');
        {l3}$callback = get_defined_vars(...);

        {l4}return $names;
    }
    PHP . "\n"));
});

it('keeps the lines of a call to get_defined_vars that spans several', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    function scope(): array
    {
        return get_defined_vars(
        );
    }
    PHP . "\n", fast: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    function scope(): array
    {{ref}
        {l0}return \Sonda\Hits::definedVariables(get_defined_vars(
        ));
    }
    PHP . "\n"));
});

it('names methods after their namespaced class and marks the entry branch', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    namespace App;

    final class Order
    {
        public function total(int $quantity = 1): int
        {
            $total = $quantity * 2;

            return $total;
        }
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    namespace App;

    final class Order
    {
        public function total(int $quantity = 1): int
        {
            {p0}$total = $quantity * 2;

            {p1}return $total;
        }
    }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(8, true, 'App\\Order->total', 8, 10),
            1 => new Probe(10, false, 'App\\Order->total', 0, 0),
        ]);
});

it('names functions of the global namespace block', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    namespace {
        function helper(): int
        {
            return 1;
        }
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    namespace {
        function helper(): int
        {
            {p0}return 1;
        }
    }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(5, true, 'helper', 5, 5),
        ]);
});

it('leaves abstract and interface methods alone', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    abstract class Shape
    {
        abstract public function area(): float;
    }
    interface Named
    {
        public function name(): string;
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    abstract class Shape
    {
        abstract public function area(): float;
    }
    interface Named
    {
        public function name(): string;
    }
    PHP . "\n"))
        ->and($probes)->toEqual([
        ]);
});

it('names methods of anonymous classes', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $object = new class {
        public function run(): int
        {
            return 1;
        }
    };
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$object = new class {
        public function run(): int
        {
            {p1}return 1;
        }
    };
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(5, true, 'class@anonymous->run', 5, 5),
        ]);
});

it('probes the closing brace of empty and comment-only bodies', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    function nothing(): void
    {
    }
    function onlyComment(): void
    {
        // todo
    }
    $closure = function (): void {
    };
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    function nothing(): void
    {
    {p1}}
    function onlyComment(): void
    {
        // todo
    {p2}}
    {p0}$closure = function (): void {
    {p3}};
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(9, false, '{main}', 0, 0),
            1 => new Probe(4, true, 'nothing', 4, 4),
            2 => new Probe(8, true, 'onlyComment', 8, 8),
            3 => new Probe(10, true, '{closure}', 10, 10),
        ]);
});

it('probes closures', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $double = function (int $value): int {
        return $value * 2;
    };
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$double = function (int $value): int {
        {p1}return $value * 2;
    };
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, true, '{closure}', 3, 3),
        ]);
});

it('wraps the body of arrow functions', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $double = fn (int $value): int => $value * 2;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$double = fn (int $value): int => {o1}$value * 2{c};
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(2, true, '{closure}', 2, 2, [2]),
        ]);
});

it('gives a multi-line arrow function every line but those of nested functions', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $build = fn (array $row): array => [
        'name' => $row['name'],
        'map' => fn ($x) =>
            $x,
        'total' => 1,
    ];
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$build = fn (array $row): array => {o1}[
        'name' => $row['name'],
        'map' => fn ($x) =>
            {o2}$x{c},
        'total' => 1,
    ]{c};
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(2, true, '{closure}', 2, 7, [2, 3, 4, 6, 7]),
            2 => new Probe(5, true, '{closure}', 5, 5, [5]),
        ]);
});

it('keeps in a multi-line arrow function the line of a nested one that fits on it, and the line after', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $f = fn () => array_map(
        fn ($x) => $x,
        $items,
    );
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$f = fn () => {o1}array_map(
        fn ($x) => {o2}$x{c},
        $items,
    ){c};
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(2, true, '{closure}', 2, 5, [2, 3, 4, 5]),
            2 => new Probe(3, true, '{closure}', 3, 3, [3]),
        ]);
});

it('leaves out of an arrow function the lines only an operand evaluated on some paths holds, but its last one', function (): void {
    [, $probes] = instrumentCode(<<<'PHP'
    <?php
    $ternary = fn ($c) => $c
        ? 'a'
        : 'b';
    $match = fn ($x) => match ($x) {
        1 => 'one',
        default => 'other',
    };
    $shortCircuit = fn ($a, $b) => $a
        && $b
        || $a;
    $shared = fn ($a, $b) => f($a ? 1 : 2,
        $b ? 3
        : 4);
    $nested = fn ($c) => fn () => $c
        ? 'a'
        : 'b';
    $sum = fn () => [1,
        $a
        + $b,
        2];
    $and = fn () => [1,
        $a
        && $b,
        2];
    PHP . "\n");

    $bodies = array_filter($probes, static fn (Probe $probe): bool => $probe->extraLines !== []);

    // php -p: the `RETURN` of the match on line 7, its last arm, nothing on line 8, its `}`.
    expect(array_values(array_map(static fn (Probe $probe): array => $probe->extraLines, $bodies)))->toBe([
        [2, 4],
        [5],
        [9, 11],
        [12, 13, 14],
        [15, 17],
        [15, 17],
        [18, 19, 20, 21],
        [22, 23, 25],
    ]);
});

it('gives a function whose expression ends with a match no line past the one PHP compiles the end of the match on, where its `}` stands', function (string $code, array $lines): void {
    // php -p, for `fn ($v) => match ($v) {...};`: `RETURN` on line 4, the last arm, nothing on line 5.
    [, $probes] = instrumentCode("<?php\n{$code}\n");
    $bodies = array_values(array_filter($probes, static fn (Probe $probe): bool => $probe->isBranch && $probe->extraLines !== []));

    expect($bodies[0]->extraLines)->toBe($lines);
})->with([
    'an arrow function' => ["\$f = fn (\$v) => match (\$v) {\n    1 => 'a',\n    default => 'b',\n};", [2]],
    'a ternary that ends with a match' => ["\$f = fn (\$v) => \$v ? 'a' : match (\$v) {\n    1 => 'a',\n    default => 'b',\n};", [2]],
    'a short-circuit that ends with a match' => ["\$f = fn (\$v) => \$v ?? match (\$v) {\n    1 => 'a',\n    default => 'b',\n};", [2]],
    'a match whose last arm is a closure, whose lines are its own' => ["\$f = fn (\$v) => match (\$v) {\n    1 => 'a',\n    default => function () {\n        return 1;\n    },\n};", [2]],
    'a short hook' => ["final class K {\n    public string \$name { get => match (\$this->name) {\n        'a' => 'b',\n        default => 'c',\n    }; }\n}", [3]],
    'a match without arms, which ends where it ends' => ["\$f = fn (\$v) => match (\$v) {\n};", [2, 3]],
]);

it('counts the line where a function a statement calls in place ends as a line of the statement, where PHP calls it', function (string $function, int $line): void {
    // php -p, for `$r = (fn () => match ($x) {...})();`: `INIT_DYNAMIC_CALL` and `DO_FCALL` on line 6, past the `}` of the match.
    [, $probes] = instrumentCode("<?php\nfunction f(\$x) {\n    \$r = ({$function})();\n    return \$r;\n}\n");

    expect($probes[0]->extraLines)->toContain($line)
        ->and($probes[0]->line)->toBe(3);
})->with([
    'an arrow function that ends with a match' => ["fn () => match (\$x) {\n        1 => 1,\n        default => 2,\n    }", 6],
    'an arrow function, on the line of the token after it' => ["fn () => \$x\n    ", 4],
    'a closure' => ["function () use (\$x) {\n        return \$x;\n    }", 5],
]);

it('counts the line where an arrow function passed to a call ends as a line of the statement, where PHP compiles more of the call there', function (string $statement, array $lines): void {
    // PCOV, the arrow function never called: `SEND_VAL_EX`, a later `SEND_VAR`, `COUNT`, `TYPE_CHECK`, `ADD`, `INIT_ARRAY`, `ECHO` count on
    // the line of the token after the function; `SEND_VAL` to a function of PHP, of the function or of a later literal, `SEND_UNPACK`,
    // `DO_ICALL`, `FRAMELESS_ICALL`, `ASSIGN`, `FREE` do not. Past a later literal, PHP compiles the code that takes the value on its line.
    // `DECLARE_LAMBDA_FUNCTION` counts on the line where the function starts, the line it ends on when it takes one.
    [, $probes] = instrumentCode("<?php\nfunction f(array \$l, \$o, \$g, \$y) {\n    {$statement}\n}\n");

    expect($probes[0]->extraLines)->toBe($lines);
})->with([
    'a method' => ["\$a = \$o->m(fn (\$v) =>\n        \$v);", [4]],
    'a nullsafe method, which runs only when the value is not null' => ["\$a = \$o?->m(fn (\$v) =>\n        \$v);", []],
    'a constructor' => ["\$a = new O(fn (\$v) =>\n        \$v);", [4]],
    'a function by a variable' => ["\$a = \$g(fn (\$v) =>\n        \$v);", [4]],
    'a function of the user' => ["\$a = userFunction(fn (\$v) =>\n        \$v);", [4]],
    'a static method of a class PHP does not know while compiling' => ["\$a = O::m(fn (\$v) =>\n        \$v);", [4]],
    'a function of PHP, the value assigned' => ["\$a = array_filter(\$l, fn (\$v) =>\n        \$v);", []],
    'a function of PHP by a named argument' => ["\$a = array_filter(\$l, callback: fn (\$v) =>\n        \$v);", []],
    'a function of PHP by arguments named out of order, which PHP checks after them' => ["\$a = array_filter(mode: 0, array: [], callback: fn (\$v) =>\n        \$v);", [4]],
    'a function of PHP by an argument named as no parameter' => ["\$a = array_filter([], nothing: fn (\$v) =>\n        \$v);", [4]],
    'a function of PHP by a named argument after arguments unpacked' => ["\$a = array_filter(...[[]], callback: fn (\$v) =>\n        \$v);", [4]],
    'a function of PHP, the value sent to one without a frame by a named argument' => ["\$a = in_array(needle: 1, haystack: array_filter(\$l, fn (\$v) =>\n        \$v));", [4]],
    'a function of PHP, the value sent to one without a frame with a named argument after it' => ["\$a = in_array(1, array_filter(\$l, fn (\$v) =>\n        \$v), strict: true);", [4]],
    'a function of PHP, the value unpacked into one without a frame' => ["\$a = in_array(1, ...array_filter(\$l, fn (\$v) =>\n        \$v));", [4]],
    'a function of PHP, an argument after it on that line' => ["\$a = array_map(fn (\$v) =>\n        \$v, \$l);", [4]],
    'a function of PHP, an argument after it on another line' => ["\$a = array_map(fn (\$v) =>\n        \$v,\n        \$l);", []],
    'a function of PHP, literals after it, the last on another line, past which PHP returns the value' => ["return array_map(fn (\$v) =>\n        \$v, [1],\n        [2]);", []],
    'a function of PHP, a literal after it, which PHP sends as a constant' => ["\$a = array_map(fn (\$v) =>\n        \$v, []);", []],
    'a function of PHP, a constant of PHP after it' => ["\$a = array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, PHP_INT_MAX);", []],
    'a function of PHP, a literal by a name after it' => ["\$a = array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, initial: 5);", []],
    'a function of PHP, a concatenation of literals after it' => ["\$a = array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, 'a' . 'b');", []],
    'a function of PHP, a literal unpacked after it' => ["\$a = array_map(fn (\$v) =>\n        \$v, ...[[]]);", [4]],
    'a function of PHP, a literal unpacked after it, a named argument on another line' => ["\$a = array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, ...[],\n        initial: 5);", []],
    'a function of PHP, a variable unpacked after it, a named argument on another line' => ["\$a = array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, ...\$l,\n        initial: 5);", []],
    'a function of PHP, a call unpacked after it, a named argument on another line' => ["\$a = array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, ...array_slice(\$l, 0),\n        initial: 5);", [4]],
    'a function of PHP, an array of a variable unpacked after it, a named argument on another line' => ["\$a = array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, ...[\$l],\n        initial: 5);", [4]],
    'a function of PHP, an operation it folds after it that ends on another line, the value echoed' => ["echo array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, 1\n        + 1);", []],
    'a function of PHP, a negative literal after it on another line, the value echoed' => ["echo array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, -\n        1);", []],
    'a function of PHP, a positive literal after it on another line, the value echoed' => ["echo array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, +\n        1);", []],
    'a function of PHP, a literal negated after it on another line, the value echoed' => ["echo array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, !\n        1);", []],
    'a function of PHP, a literal inverted after it on another line, the value echoed' => ["echo array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, ~\n        1);", []],
    'a function of PHP, a negative literal after it, the value echoed' => ["echo array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, -1);", [4]],
    'a function of PHP, an arrow function on one line, the last argument, which PHP declares there' => ["\$a = array_filter(\$l,\n        fn (\$v) => \$v);", [4]],
    'a function of PHP, an arrow function on one line, a literal after it, which PHP declares there' => ["\$a = array_map(\n        fn (\$v) => \$v, []);", [4]],
    'a function of PHP, an empty array after it that ends on another line, the value echoed' => ["echo array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, [\n        ]);", []],
    'a function of PHP, an empty array unpacked after it that ends on another line, the value echoed' => ["echo array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, 1, ...[\n        ]);", []],
    'a function of PHP, a concatenation of literals after it, the token after it on another line, the value echoed' => ["echo array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, 'a' . 'b'\n    );", []],
    'a function of PHP, a literal then a variable after it' => ["\$a = array_map(fn (\$v) =>\n        \$v, [], \$l);", [4]],
    'a function of PHP, a literal after it, the value counted on that line' => ["\$a = count(array_map(fn (\$v) =>\n        \$v, []));", [4]],
    'a function of PHP, a literal after it on another line, the value counted there' => ["\$a = count(array_reduce(\$l, fn (\$c, \$v) =>\n        \$c,\n        'x'));", []],
    'a function of PHP, a concatenation of literals after it that ends on another line, the value counted there' => ["\$a = count(array_reduce(\$l, fn (\$c, \$v) =>\n        \$c, 'a'\n        . 'b'));", []],
    'a function of PHP, the value dropped' => ["array_filter(\$l, fn (\$v) =>\n        \$v);", []],
    'a function of PHP, the value counted' => ["\$a = count(array_filter(\$l, fn (\$v) =>\n        \$v));", [4]],
    'a function of PHP, the value sent to a method' => ["\$a = \$o->m(array_filter(\$l, fn (\$v) =>\n        \$v));", [4]],
    'a function of PHP, the value sent' => ["\$a = json_encode(array_filter(\$l, fn (\$v) =>\n        \$v));", [4]],
    'a function of PHP, the value sent to one PHP calls without a frame' => ["\$a = implode(',', array_filter(\$l, fn (\$v) =>\n        \$v));", []],
    'a function of PHP, the value sent to one PHP calls without a frame but by its count of arguments' => ["\$a = max(array_filter(\$l, fn (\$v) =>\n        \$v));", [4]],
    'a function of PHP, the value sent to one PHP calls without a frame, before another argument' => ["\$a = in_array(array_filter(\$l, fn (\$v) =>\n        \$v), [1]);", []],
    'a function of PHP, the value sent to one PHP calls without a frame, then counted' => ["\$a = strlen(implode(',', array_filter(\$l, fn (\$v) =>\n        \$v)));", [4]],
    'a function of PHP, the value unpacked' => ["\$a = array_merge(...array_filter(\$l, fn (\$v) =>\n        \$v));", [4]],
    'a function of PHP, the value echoed' => ["echo json_encode(array_filter(\$l, fn (\$v) =>\n        \$v));", [4]],
    'a function of PHP, the value added' => ["\$a = \$y + array_filter(\$l, fn (\$v) =>\n        \$v);", [4]],
    'a function of PHP, the value added to a compound assignment' => ["\$y += array_filter(\$l, fn (\$v) =>\n        \$v);", [4]],
    'a function of PHP, the value added to a compound assignment to an element' => ["\$y[0] += array_filter(\$l, fn (\$v) =>\n        \$v);", []],
    'a function of PHP, the value destructured' => ["[\$a] = array_filter(\$l, fn (\$v) =>\n        \$v);", [4]],
    'a function of PHP, the value destructured past a skipped item' => ["[, \$a] = array_filter(\$l, fn (\$v) =>\n        \$v);", [4]],
    'a function of PHP, the value destructured into a list first' => ["[[\$a], \$b] = array_filter(\$l, fn (\$v) =>\n        \$v);", [4]],
    'a function of PHP, the value destructured by a key first' => ["['k' => \$a] = array_filter(\$l, fn (\$v) =>\n        \$v);", []],
    'a function of PHP, the value destructured by list()' => ["list(\$a) = array_filter(\$l, fn (\$v) =>\n        \$v);", [4]],
    'a function of PHP, the value destructured and assigned' => ["\$a = [\$b] = array_filter(\$l, fn (\$v) =>\n        \$v);", [4]],
    'a function of PHP, the value destructured into an empty list, which PHP does not compile' => ["[] = array_filter(\$l, fn (\$v) =>\n        \$v);", []],
    'a function of PHP, the value put in an element' => ["\$y[] = array_filter(\$l, fn (\$v) =>\n        \$v);", []],
    'a function of PHP, the value read by a key on that line' => ["\$a = array_filter(\$l, fn (\$v) =>\n        \$v)[0];", [4]],
    'a function of PHP, the value read by a key on another line' => ["\$a = array_filter(\$l, fn (\$v) =>\n        \$v)\n        [0];", []],
    'an arrow function an array holds, which PHP adds to it there' => ["\$a = [fn (\$v) =>\n        \$v];", [4]],
    'an arrow function an array holds by a key, before another item' => ["\$a = ['k' => fn (\$v) =>\n        \$v, 'z' => 2];", [4]],
    'an arrow function an array in an array holds' => ["\$a = [[fn (\$v) =>\n        \$v]];", [4]],
    'an arrow function assigned' => ["\$a = fn (\$v) =>\n        \$v;", []],
    'an arrow function on the right of an operator' => ["\$a = \$y xor fn (\$v) =>\n        \$v;", [4]],
    'an arrow function on the left of an operator whose right operand ends on that line' => ["\$a = (fn (\$v) =>\n        \$v) === \$y;", [4]],
    'an arrow function on the left of an operator whose right operand ends on another line' => ["\$a = (fn (\$v) =>\n        \$v) === \$y\n        . 'a';", []],
    'an arrow function checked against a class by name' => ["\$a = (fn (\$v) =>\n        \$v) instanceof Closure;", [4]],
    'an arrow function checked against a class on that line' => ["\$a = (fn (\$v) =>\n        \$v) instanceof \$y;", [4]],
    'an arrow function checked against a class on another line' => ["\$a = (fn (\$v) =>\n        \$v)\n        instanceof \$y;", []],
    'an arrow function cast' => ["\$a = (bool) fn (\$v) =>\n        \$v;", [4]],
    'an arrow function negated' => ["\$a = !fn (\$v) =>\n        \$v;", [4]],
    'an arrow function under ~' => ["\$a = ~fn (\$v) =>\n        \$v;", [4]],
    'an arrow function under -' => ["\$a = -fn (\$v) =>\n        \$v;", [4]],
    'an arrow function under +' => ["\$a = +fn (\$v) =>\n        \$v;", [4]],
    'an arrow function under @' => ["\$a = @fn (\$v) =>\n        \$v;", [4]],
    'an arrow function cloned' => ["\$a = clone fn (\$v) =>\n        \$v;", [4]],
    'an arrow function printed' => ["print fn (\$v) =>\n        \$v;", [4]],
    'an arrow function yielded' => ["yield fn (\$v) =>\n        \$v;", [4]],
    'an arrow function yielded by a key' => ["yield 'k' => fn (\$v) =>\n        \$v;", [4]],
    'an arrow function yielded as the key of a value on that line' => ["yield fn (\$v) =>\n        \$v => \$y;", [4]],
    'an arrow function yielded as the key of a value on another line' => ["yield (fn (\$v) =>\n        \$v)\n        => \$y;", []],
    'a closure on the right of an operator' => ["\$a = \$y xor function (\$v) {\n        return \$v;\n    };", [5]],
    'a closure on the left of an operator whose right operand starts on another line' => ["\$a = (function (\$v) {\n        return \$v;\n    })\n        === \$y;", []],
    'an arrow function that ends with a match, past the line PHP returns on' => ["\$a = array_map(static fn (\$v) => match (\$v) {\n        1 => 'one',\n        default => 'other',\n    }, \$l);", [6]],
    'an arrow function that ends with a match, to a method' => ["\$a = \$o->m(fn (\$v) => match (\$v) {\n        1 => 'one',\n        default => 'other',\n    });", [6]],
]);

it('counts the line where an arrow function a pipe takes ends as a line of the statement, where PHP sends or calls it there', function (string $statement): void {
    // php -p, the arrow function never called: the call of the pipe, `INIT_FCALL` and `DO_ICALL` to a function, `INIT_DYNAMIC_CALL` and
    // `DO_FCALL` to the arrow function itself, on the line of the token after the function.
    [, $probes] = instrumentCode("<?php\nfunction f(\$y) {\n    {$statement}\n}\n");

    expect($probes[0]->extraLines)->toBe([4]);
})->with([
    'an arrow function piped to a function' => ["\$a = (fn (\$v) =>\n        \$v) |> is_callable(...);"],
    'an arrow function a pipe calls' => ["\$a = \$y |> (fn (\$v) =>\n        \$v);"],
])->skip(PHP_VERSION_ID < 80500, 'PHP has the pipe operator from 8.5 on');

it('gives no line to the operands of a short-circuit PHP folds to a value, which gives no code on the line where an arrow function ends', function (string $expression, bool $folds): void {
    // PCOV, the arrow function never called: `SEND_VAL` of the folded value to a function of PHP, which PCOV skips; a short-circuit PHP
    // does not fold gives `JMPNZ_EX`, `BOOL` there.
    foreach ([false, true] as $strict) {
        [$code, $probes] = instrumentCode("<?php\nfunction f(\$y) {\n    \$a = array_reduce([], fn (\$c, \$v) =>\n        \$c, {$expression});\n}\n", $strict);
        $lines = array_map(static fn (Probe $probe): ?int => $probe->line, array_filter($probes, static fn (Probe $probe): bool => $probe->functionName === 'f'));

        expect(in_array(4, $lines, true))->toBe(! $folds)
            ->and(str_contains($code, expected($strict ? '{o4}' : '{o3}')))->toBe(! $folds);
    }
})->with([
    'true or anything' => ['true || $y', true],
    'false and anything' => ['false && $y', true],
    'a value and a value' => ['1 and 0', true],
    'a value or a value' => ['false or 1', true],
    'constants of PHP compared' => ["PHP_OS_FAMILY === 'Windows' || PHP_INT_SIZE === 4", true],
    'a variable first' => ['$y || true', false],
]);

it('counts the line where an arrow function an operand evaluated on some paths gives ends when PHP takes the operand, which it does there', function (string $body, string $arguments, array $expected): void {
    // PCOV: `QM_ASSIGN`, `BOOL`, `INIT_ARRAY` on the line of the token after the arrow function, which never runs, when PHP takes the operand.
    expect(linesRunByClosure('', $body, $arguments))->toBe($expected);
})->with([
    'the right operand of `?:`, taken' => ["\$g = \$a ?: fn () =>\n        1;", '0, null', [3, 4, 5, 7]],
    'the right operand of `?:`, not taken' => ["\$g = \$a ?: fn () =>\n        1;", '1, null', [3, 4, 7]],
    'the right operand of `??`, taken' => ["\$g = \$a ?? fn () =>\n        1;", 'null, null', [3, 4, 5, 7]],
    'the right operand of `??`, not taken' => ["\$g = \$a ?? fn () =>\n        1;", '0, null', [3, 4, 7]],
    'an array in the right operand of `??`' => ["\$g = \$a ?? [1, fn () =>\n        1];", 'null, null', [3, 4, 5, 7]],
    'the last operand of a ternary' => ["\$g = \$a ? 1 : fn () =>\n        1;", '0, null', [3, 4, 5, 7]],
    'the right operand of `&&`' => ["\$g = \$a && fn () =>\n        1;", '1, null', [3, 4, 5, 7]],
    'the right operand of `&&`, not taken' => ["\$g = \$a && fn () =>\n        1;", '0, null', [3, 4, 7]],
    'an arm of a match' => ["\$g = match (\$a) {\n        1 => fn () =>\n            1,\n        default => 2,\n    };", '1, null', [3, 4, 5, 6, 10]],
    'a closure, the right operand of `??`, taken' => ["\$g = \$a ?? function () {\n        return 1;\n    };", 'null, null', [3, 4, 6, 8]],
    'a closure, the right operand of `??`, not taken' => ["\$g = \$a ?? function () {\n        return 1;\n    };", '0, null', [3, 4, 8]],
]);

it('counts the line where an arrow function passed to a call in a static initializer ends the first time the statement runs, where PHP binds the value', function (string $statement, array $probe): void {
    // php -p: `BIND_STATIC` on the line of the token after the function, past `BIND_INIT_STATIC_OR_JMP`, which jumps over it after the first time.
    [, $probes] = instrumentCode("<?php\nfunction f(array \$l) {\n    {$statement}\n}\n");

    expect(array_values(array_filter($probes, static fn (Probe $found): bool => ! $found->isBranch && $found->extraLines !== [])))->toEqual($probe);
})->with([
    'the initializer of the first variable' => ["static \$m = array_filter(\$l, fn (\$v) =>\n        \$v);", [new Probe(3, false, 'f', 3, 3, [4])]],
    'the initializer of a later variable' => ["static \$p = 1, \$m = array_filter(\$l, fn (\$v) =>\n        \$v);", [new Probe(3, false, 'f', 3, 3, [4])]],
    'an initializer whose code starts past the variable' => ["static \$m =\n        array_filter(\$l, fn (\$v) =>\n        \$v);", [new Probe(4, false, 'f', 4, 4, [5])]],
    'an initializer that ends on the line of the variable' => ["static \$m = array_filter(\$l, fn (\$v) => \$v);", []],
]);

it('takes a function of PHP called by an unqualified name in a namespace as one without a frame, which PHP calls so when the namespace has no function of that name', function (string $statement, array $lines): void {
    // php -p: `JMP_FRAMELESS` to `FRAMELESS_ICALL` on the line of the call, past the call by the name in the namespace, whose sends on the
    // line of the token after the arrow function never run; any other function goes by that name (`INIT_NS_FCALL_BY_NAME`, `SEND_VAL_EX`).
    [, $probes] = instrumentCode("<?php\nnamespace App;\nfunction f(array \$l) {\n    {$statement}\n}\n");

    expect($probes[0]->extraLines)->toBe($lines);
})->with([
    'the value sent' => ["\$c = in_array(1, \\array_filter(\$l, fn (\$v) =>\n        \$v));", []],
    'the arrow function passed' => ["\$c = in_array(fn (\$v) =>\n        \$v, []);", []],
    'a function of PHP PHP calls with a frame' => ["\$c = array_filter(\$l, fn (\$v) =>\n        \$v);", [5]],
    'more arguments than PHP calls it without a frame with' => ["\$c = in_array(1, \\array_filter(\$l, fn (\$v) =>\n        \$v), true, 4);", [5]],
    'a function of the user' => ["\$c = userFunction(fn (\$v) =>\n        \$v);", [5]],
]);

it('counts no line where an arrow function passed to the method it is in ends, which PHP knows while it compiles the method', function (): void {
    // php -p: `SEND_VAL`, which PCOV skips, to the method itself by `self::` and by the name of its class (`INIT_STATIC_METHOD_CALL`
    // with the name resolved); `SEND_VAL_EX` to a method of the class declared after it.
    [, $probes] = instrumentCode(<<<'PHP'
    <?php
    final class Recursive
    {
        public static function again($f)
        {
            $a = self::again(fn ($v) =>
                $v);
            $b = Recursive::again(fn ($v) =>
                $v);
            $c = self::later(fn ($v) =>
                $v);
        }
        public static function later($f) { return $f; }
    }
    PHP);

    expect(statementEndLines($probes, [6, 8, 10]))->toBe([6 => [], 8 => [], 10 => [11]]);
});

it('takes a class in the braces of a block at the top of the file as one PHP binds while it compiles the file', function (): void {
    // php -p: `SEND_VAL`, which PCOV skips, to a static method of a class declared in braces at the top of the file, nested too, as PHP
    // compiles them as the top; `SEND_VAL_EX` to one of a class declared in a function.
    [, $probes] = instrumentCode(<<<'PHP'
    <?php
    {
        class InBlock { public static function s($f) { return $f; } }
        {
            class Deeper { public static function s($f) { return $f; } }
        }
    }
    function f()
    {
        $a = InBlock::s(fn ($v) =>
            $v);
        $b = Deeper::s(fn ($v) =>
            $v);
        $c = InFunction::s(fn ($v) =>
            $v);
    }
    function g() { class InFunction { public static function s($f) { return $f; } } }
    PHP);

    expect(statementEndLines($probes, [10, 12, 14]))->toBe([10 => [], 12 => [], 14 => [15]]);
});

it('counts the line where an arrow function passed to a static method ends where PHP does not know the method while compiling', function (): void {
    // php -p: `SEND_VAL`, which PCOV skips, to a public method of a class PHP bound before the call, of its own or at the top of the file,
    // with those it inherits, and to a method declared above in the class PHP compiles, by its name or by `self::` where PHP knows the
    // class; `SEND_VAL_EX`, which counts, to `static::`, to `self::` in a closure or a trait, and to any other method or class: a class of
    // another file the process has loaded too (PHP without opcache resolves it, a known limit).
    [, $probes] = instrumentCode(<<<'PHP'
    <?php
    class Base { public static function s($f) { return $f; } protected static function hidden($f) { return $f; } } interface Shape { public static function make($f); }
    final class Known extends Base
    {
        public static function above($f) { return $f; }
        private static function secret($f) { return $f; }
        public function inside()
        {
            $a = self::above(fn ($v) =>
                $v);
            $b = self::secret(fn ($v) =>
                $v);
            $c = self::s(fn ($v) =>
                $v);
            $d = Known::above(fn ($v) =>
                $v);
            $e = static::above(fn ($v) =>
                $v);
            $g = function () {
                $r = self::above(fn ($v) =>
                    $v);
            };
            $h = Known::after(fn ($v) =>
                $v);
            $i = $v::above(fn ($v) =>
                $v);
            $j = Known::{'ab' . 'ove'}(fn ($v) =>
                $v);
            $k = Known::{$v}(fn ($v) =>
                $v);
        }
        public static function after($f) { return $f; }
    }
    class Implementing implements Countable { public static function s($f) { return $f; } public function count(): int { return 0; } }
    class Orphan extends LaterParent { public static function own($f) { return $f; } }
    class OrphanChild extends Orphan { }
    trait T
    {
        public static function a($f) { return $f; }
        public function b()
        {
            $x = self::a(fn ($v) =>
                $v);
            $y = T::a(fn ($v) =>
                $v);
        }
    }
    function f()
    {
        $a = Known::above(fn ($v) =>
            $v);
        $b = Known::s(fn ($v) =>
            $v);
        $c = Base::hidden(fn ($v) =>
            $v);
        $d = \Closure::fromCallable(fn ($v) =>
            $v);
        $e = Implementing::s(fn ($v) =>
            $v);
        $g = Orphan::s(fn ($v) =>
            $v);
        $h = Later::s(fn ($v) =>
            $v);
        $i = OrphanChild::s(fn ($v) =>
            $v);
        $j = \ArrayObject::STD_PROP_LIST(fn ($v) =>
            $v);
        $k = Shape::make(fn ($v) =>
            $v);
        $l = \Pest\TestSuite::getInstance(fn ($v) =>
            $v);
        $m = Orphan::own(fn ($v) =>
            $v);
        $n = Known::{'AB' . 'OVE'}(fn ($v) =>
            $v);
        $o = new class {
            public function m() { $r = Later::s(fn ($v) =>
                $v); }
        };
    }
    class LaterParent { public static function s($f) { return $f; } }
    final class Later { public static function s($f) { return $f; } }
    PHP);

    $endLines = [];

    foreach ($probes as $probe) {
        if ($probe->extraLines !== [] || ! isset($endLines[$probe->line])) {
            $endLines[$probe->line] = $probe->extraLines;
        }
    }

    $statementLines = array_intersect_key($endLines, array_flip([9, 11, 13, 15, 17, 20, 23, 25, 27, 29, 42, 44, 50, 52, 54, 56, 58, 60, 62, 64, 66, 68, 70, 72, 74, 77]));
    ksort($statementLines);

    expect($statementLines)->toBe([
        9 => [],
        11 => [],
        13 => [14],
        15 => [],
        17 => [18],
        20 => [21],
        23 => [24],
        25 => [26],
        27 => [],
        29 => [30],
        42 => [43],
        44 => [],
        50 => [],
        52 => [],
        54 => [55],
        56 => [],
        58 => [59],
        60 => [61],
        62 => [63],
        64 => [65],
        66 => [67],
        68 => [],
        70 => [71],
        72 => [73],
        74 => [],
        77 => [78],
    ]);
});

it('knows by `self::` in an anonymous class only the methods of that class, not those of the class it is declared in', function (): void {
    // php -p: `SEND_VAL_EX`, which counts, on line 12 for a method of the class around the anonymous one; `SEND_VAL` on line 14 for one of its own,
    // and on line 18 for one of the class around, past the anonymous one.
    [, $probes] = instrumentCode(<<<'PHP'
    <?php
    final class Outer
    {
        public static function above($f) { return $f; }
        public function m()
        {
            $o = new class {
                public static function own($f) { return $f; }
                public function n()
                {
                    $a = self::above(fn ($v) =>
                        $v);
                    $b = self::own(fn ($v) =>
                        $v);
                }
            };
            $c = self::above(fn ($v) =>
                $v);
        }
    }
    PHP);

    $endLines = [];

    foreach ($probes as $probe) {
        if (in_array($probe->line, [11, 13, 17], true)) {
            $endLines[$probe->line] = $probe->extraLines;
        }
    }

    ksort($endLines);

    expect($endLines)->toBe([11 => [12], 13 => [], 17 => []]);
});

it('loads no class while it decides whether PHP knows a static method, which it tells of the classes the file declares and those of PHP alone', function (): void {
    $requested = [];
    $autoloader = static function (string $class) use (&$requested): void {
        $requested[] = $class;
    };
    spl_autoload_register($autoloader);

    try {
        instrumentCode("<?php\nfunction f() {\n    \$a = Never\\Loaded::m(fn (\$v) =>\n        \$v);\n}\n");
    } finally {
        spl_autoload_unregister($autoloader);
    }

    expect($requested)->toBe([]);
});

it('takes a function a namespace imports by the name of a function of PHP as a function of the user, which PHP calls by that name with a frame', function (): void {
    // php -p: `INIT_FCALL_BY_NAME string("Other\\in_array")` and `SEND_VAL_EX` on line 6, the line of the token after the arrow function.
    [, $probes] = instrumentCode("<?php\nnamespace App;\nuse function Other\\in_array;\nfunction f(array \$l) {\n    \$c = in_array(fn (\$v) =>\n        \$v, []);\n}\n");

    expect($probes[0]->extraLines)->toBe([6]);
});

it('gives a concatenation of literals the line of the token after it, where the parser folds it into a value', function (): void {
    // php -p: `QM_ASSIGN string("ab")` on the line of `)`, `CASE` there, `QM_ASSIGN string("xy")` and `BIND_STATIC` on the line of `:`.
    [, $probes] = instrumentCode("<?php\nfunction f(\$x) {\n    \$d = \$x ?: ('a'\n        . 'b'\n    );\n    switch (\$x) {\n        case ('a'\n            . 'b'):\n            break;\n    }\n    static \$e = g() ?? (true\n        ? 'x' . 'y'\n        : 'z');\n}\n");

    expect($probes[3])->toEqual(new Probe(5, true, 'f', 3, 4))
        ->and($probes[4])->toEqual(new Probe(8, false, 'f', 7, 8))
        ->and($probes[6])->toEqual(new Probe(13, false, 'f', 13, 13))
        ->and($probes[7])->toEqual(new Probe(13, true, 'f', 11, 13));
});

it('counts none of the lines of a concatenation of literals, a value on the line of the token after it', function (string $body, string $arguments, array $expected): void {
    // PCOV: no line of `'a'\n. 'b'` counts, the code that takes the value (`RETURN string("ab")`, `QM_ASSIGN`, `ECHO`) is on the line after it.
    expect(linesRunByClosure('', $body, $arguments))->toBe($expected);
})->with([
    'the expression of an arrow function' => ["\$c = fn () => (\n        'a'\n        . 'b'\n    );\n    return \$c();", 'null, null', [3, 4, 7, 8, 10]],
    'the right operand of `??` echoed' => ["ob_start();\n    echo \$a ?? 'a'\n        . 'b'\n    ;\n    ob_end_clean();", 'null, null', [3, 4, 5, 7, 8, 10]],
    'the right operand of `??` an arrow function returns' => ["\$g = fn () => \$a ?? 'a'\n        . 'b'\n    ;\n    return \$g();", 'null, null', [3, 4, 6, 7, 9]],
    'the right operand of `??` not taken' => ["\$g = fn () => \$a ?? 'a'\n        . 'b'\n    ;\n    return \$g();", '1, null', [3, 4, 6, 7, 9]],
]);

it('counts none of the lines inside each concatenation of literals an arrow function returns, past the first', function (): void {
    // PCOV: `RETURN array(...)` on line 7, nothing on the lines of `. 'b'` and `. 'e'`, nor on those of 'a' and 'd'.
    $lines = linesRunByClosure('', "\$c = fn () => [\n        'a'\n        . 'b'\n        . 'c',\n        'd'\n        . 'e'\n        . 'f',\n    ];\n    return \$c();", 'null, null');

    expect($lines)->not->toContain(6)
        ->and($lines)->not->toContain(9)
        ->and($lines)->toContain(7);
});

it('turns a by-reference arrow function with only parameters into a closure without a use clause', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $get = fn &(array &$items) => $items;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$get = function &(array &$items) { {p1} return  $items; };
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(2, true, '{closure}', 2, 2, [2]),
        ]);
});

it('leaves constant expressions untouched', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    #[Attribute(1 ?: 2)]
    class Config
    {
        public const LIMIT = 1 ?: 2;
        public int $size = 1 ?: 2;

        public function run(int $value = 1 ?: 2): void
        {
            static $cache = 1 ?: 2;
        }
    }
    enum Status: int
    {
        case Active = 1 << 1;
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    #[Attribute(1 ?: 2)]
    class Config
    {
        public const LIMIT = 1 ?: 2;
        public int $size = 1 ?: 2;

        public function run(int $value = 1 ?: 2): void
        {
            {p0}static $cache = 1 ?: 2;
        }
    }
    enum Status: int
    {
        case Active = 1 << 1;
    }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(10, true, 'Config->run', 10, 10),
        ]);
});

it('probes property hooks with a block body, an expression body, and one returning by reference as a block', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    class Person
    {
        public string $name {
            get {
                return 'x';
            }
            set => strtoupper($value);
        }
        public array $items {
            &get => $this->items;
        }
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    class Person
    {
        public string $name {
            get {
                {p0}return 'x';
            }
            set => {o1}strtoupper($value){c};
        }
        public array $items {
            &get { {p2} return  $this->items; }
        }
    }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(6, true, '{hook}', 6, 6),
            1 => new Probe(8, true, '{hook}', 8, 8, [8]),
            2 => new Probe(11, true, '{hook}', 11, 11, [11]),
        ]);
});

it('probes the property hooks of a promoted parameter and leaves the default values alone', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    class Point
    {
        public function __construct(
            public int $x { get => $this->x * 2; },
            public int $y = 1 ?: 2 { get { return $this->y; } },
        ) {
        }
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    class Point
    {
        public function __construct(
            public int $x { get => {o1}$this->x * 2{c}; },
            public int $y = 1 ?: 2 { get { {p2}return $this->y; } },
        ) {
        {p0}}
    }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(8, true, 'Point->__construct', 8, 8),
            1 => new Probe(5, true, '{hook}', 5, 5, [5]),
            2 => new Probe(6, true, '{hook}', 6, 6),
        ]);
});

it('probes a static variable that starts from code, which runs once, and leaves a constant one alone', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    function cache(int $seed): void
    {
        static $called = load() ?: fallback();
        static $read = $seed ?: 1;
        static $built = function (): int { return 1; };
        static $object = new Box(1 ?: 2);
        static $empty;
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    function cache(int $seed): void
    {
        {p0}static $called = load() ?: {o5}fallback(){c};
        {p1}static $read = $seed ?: {o6}1{c};
        {p2}static $built = function (): int { {p7}return 1; };
        {p3}static $object = new Box(1 ?: {o8}2{c});
        {p4}static $empty;
    }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(4, true, 'cache', 4, 8),
            1 => new Probe(5, false, 'cache', 0, 0),
            2 => new Probe(6, false, 'cache', 0, 0),
            3 => new Probe(7, false, 'cache', 0, 0),
            4 => new Probe(8, false, 'cache', 0, 0),
            5 => new Probe(4, true, 'cache', 4, 4),
            6 => new Probe(5, true, 'cache', 5, 5),
            7 => new Probe(6, true, '{closure}', 6, 6),
            8 => new Probe(7, true, 'cache', 7, 7),
        ]);
});

it('leaves alone a static variable that PHP evaluates ahead, made of literals, constants, operators, casts and arrays', function (string $initializer): void {
    [$code] = instrumentCode("<?php\nfunction cache(): void\n{\n    static \$value = {$initializer};\n}\n");

    expect($code)->toBe(expected("<?php\nfunction cache(): void\n{\n    {p0}static \$value = {$initializer};\n}\n"));
})->with([
    'ternary' => '1 ? 2 : 3',
    'operator' => "'a' . 'b' ?: 2",
    'coalesce' => 'null ?? 2',
    'not' => '!0 ?: 2',
    'bitwise not' => '~0 ?: 2',
    'minus' => '-1 ?: 2',
    'plus' => '+1 ?: 2',
    'array' => '[1 ?: 2]',
    'element' => '[1, 2][0] ?: 2',
    'constant' => 'PHP_EOL ?: 2',
    'class name' => 'Box::class ?: 2',
    'magic constant' => '__FUNCTION__ ?: 2',
]);

it('probes a static variable that starts from a constant PHP leaves to the call, which it fetches with the statement', function (string $initializer): void {
    // php -p: BIND_INIT_STATIC_OR_JMP, then FETCH_CONSTANT (FETCH_CLASS_CONSTANT) and JMP_SET; getStaticVariables() gives null before the call.
    [$code] = instrumentCode("<?php\nnamespace App;\nfunction cache(): void\n{\n    static \$value = {$initializer} ?: 2;\n    static \$folded = \\PHP_INT_SIZE ?: 2;\n}\n");

    expect($code)->toBe(expected("<?php\nnamespace App;\nfunction cache(): void\n{\n    {p0}static \$value = {$initializer} ?: {o2}2{c};\n    {p1}static \$folded = \\PHP_INT_SIZE ?: 2;\n}\n"));
})->with([
    'a constant of the user' => 'DEBUG',
    'an element of a constant of the user' => 'ITEMS[0]',
    'a constant of PHP the namespace makes it look up' => 'PHP_INT_SIZE',
    'a constant of a class of another file' => 'Box::LIMIT',
    'a case of an enum' => '\\Suit::Hearts',
]);

it('probes a static variable that starts from `__CLASS__` or `self::` in a trait, which name the class that uses it', function (): void {
    [$code] = instrumentCode("<?php\ntrait Named\n{\n    public function name(): void\n    {\n        static \$class = __CLASS__ ?: 2;\n        static \$key = self::K ?: 2;\n        static \$trait = __TRAIT__ ?: 2;\n    }\n}\n");

    expect($code)->toBe(expected("<?php\ntrait Named\n{\n    public function name(): void\n    {\n        {p0}static \$class = __CLASS__ ?: {o3}2{c};\n        {p1}static \$key = self::K ?: {o4}2{c};\n        {p2}static \$trait = __TRAIT__ ?: 2;\n    }\n}\n"));
});

it('leaves alone a static variable of a cast PHP folds from 8.5 on, which evaluates it ahead, and probes it before, where the statement runs it', function (string $cast): void {
    // getStaticVariables() before the first call: the value on 8.5 (php -p: BIND_STATIC alone), null on 8.4.
    [$code] = instrumentCode("<?php\nfunction cache(): void\n{\n    static \$value = {$cast} ?: 2;\n}\n");
    $initializer = PHP_VERSION_ID >= 80500 ? "{$cast} ?: 2" : "{$cast} ?: {o1}2{c}";

    expect($code)->toBe(expected("<?php\nfunction cache(): void\n{\n    {p0}static \$value = {$initializer};\n}\n"));
})->with([
    'a string to an int' => "(int) '1'",
    'a fractional float to an int' => '(int) 1.5',
    'an int to an array' => '(array) 1',
    'null to an array' => '(array) null',
    'an array to a bool' => '(bool) []',
    'a cast of a cast PHP folds' => '(string) (int) 1.5',
    'a constant of PHP' => '(string) PHP_INT_MAX',
]);

it('probes a static variable of a cast PHP does not fold, which the statement runs, from 8.5 on too', function (string $cast): void {
    // php -p on 8.5: BIND_INIT_STATIC_OR_JMP, then the CAST (BOOL for a bool), with the statement.
    [$code] = instrumentCode("<?php\nfunction cache(): void\n{\n    static \$value = {$cast} ?: 2;\n}\n");

    expect($code)->toBe(expected("<?php\nfunction cache(): void\n{\n    {p0}static \$value = {$cast} ?: {o1}2{c};\n}\n"));
})->with([
    'an object' => '(object) []',
    'a float to a string, which depends on the precision of the run' => '(string) 1.5',
    'an array to a string, which warns' => '(string) []',
    'a float too large for an int, which warns' => '(int) 1e100',
    'NAN to an int' => '(int) NAN',
    'NAN to a bool, which warns' => '(bool) NAN',
    'NAN to a float, which does not warn' => '[(float) NAN]',
    'a constant of the user' => '(int) LIMIT',
    'a cast of a cast PHP does not fold' => '(int) (string) 1.5',
]);

it('probes a static variable that starts from what PHP runs with the statement', function (string $initializer): void {
    [$code] = instrumentCode("<?php\nfunction cache(): void\n{\n    static \$value = {$initializer} ?: 2;\n}\n");

    expect($code)->toBe(expected("<?php\nfunction cache(): void\n{\n    {p0}static \$value = {$initializer} ?: {o1}2{c};\n}\n"));
})->with([
    'new' => 'new Box()',
    'isset' => 'isset(ITEMS[0])',
    'empty' => 'empty(ITEMS)',
    'print' => "(print 'a')",
    'include' => "(include 'x.php')",
    'instanceof' => '(ITEMS instanceof Countable)',
    'clone' => '(clone ITEMS)',
    'enum property' => 'Suit::Hearts->value',
    'first-class callable' => 'strlen(...)',
    'static property' => 'Box::$limit',
    'interpolation' => "\"{\$name}\"",
]);

it('probes a static variable that matches, throws or exits as it starts', function (): void {
    [$code] = instrumentCode("<?php\nfunction cache(): void\n{\n    static \$name = match (PHP_OS_FAMILY) {\n        'Darwin' => 'mac',\n        default => 'other',\n    };\n    static \$limit = LIMIT ?: throw new Error();\n    static \$exit = LIMIT ?: exit(1);\n}\n");

    expect($code)->toBe(expected("<?php\nfunction cache(): void\n{\n    {p0}static \$name = match ({a}PHP_OS_FAMILY{z3}) {\n        {o4}'Darwin'{c} => {o5}'mac'{c},\n        default => {o6}'other'{c},\n    };\n    {p1}static \$limit = LIMIT ?: {o7}throw new Error(){c};\n    {p2}static \$exit = LIMIT ?: {o8}exit(1){c};\n}\n"));
});

it('runs the initializer of a static variable once, probes included, and keeps a constant one known before the call', function (): void {
    $source = <<<'PHP'
    <?php
    function sondaStaticCounter(): int
    {
        static $count = random_int(0, 0) ?: 10;
        static $limit = 1 ?: 2;

        return ++$count;
    }

    $before = new ReflectionFunction('sondaStaticCounter')->getStaticVariables();

    return [$before['limit'], sondaStaticCounter(), sondaStaticCounter()];
    PHP . "\n";
    [$code, $probes] = instrumentCode($source);
    Hits::$current['t'] = [];

    // The probes of the file, then those of the function, and last the one of the right side of `?:`.
    expect(runInstrumented($code))->toBe([1, 11, 12])
        ->and($probes[5])->toEqual(new Probe(4, true, 'sondaStaticCounter', 4, 4))
        ->and(Hits::$current['t'])->toEqual([0 => 1, 1 => 1, 2 => 1, 3 => 1, 4 => 1, 5 => 1]);
});

it('leaves alone a static variable PHP folds from a constant of one of its own classes, known before the first call as in the original', function (): void {
    // php -p: BIND_STATIC alone, the value in place; getStaticVariables() gives it before the call.
    $source = static fn (string $name): string => <<<PHP
    <?php
    function {$name}(): array
    {
        static \$flag =
            ArrayObject::STD_PROP_LIST;
        static \$formats = [
            'atom' => DateTimeInterface::ATOM,
        ];

        return [\$flag, \$formats];
    }

    return [new ReflectionFunction('{$name}')->getStaticVariables(), {$name}()];
    PHP . "\n";
    [$code] = instrumentCode($source('sondaInternalConstantCopy'));
    Hits::$current['t'] = [];
    $formats = [];
    $formats['atom'] = DateTimeInterface::ATOM;
    $before = [];
    $before['flag'] = 1;
    $before['formats'] = $formats;

    expect($code)->toContain(expected("    {p1}static \$flag =\n        ArrayObject::STD_PROP_LIST;\n    {p2}static \$formats = [\n        'atom' => DateTimeInterface::ATOM,\n    ];\n"))
        ->and(runInstrumented($code))->toBe([$before, [1, $formats]])
        ->and(eval('?>' . $source('sondaInternalConstantOriginal')))->toBe([$before, [1, $formats]]);
});

it('folds in a switch the constants of the classes and the interfaces of PHP itself, but a deprecated one and an enum case', function (string $code, string $case): void {
    expect(firstCaseOf($code))->toBe($case);
})->with([
    'a constant of a class' => ["<?php\n" . switchOn('ArrayObject::STD_PROP_LIST'), 'ArrayObject::STD_PROP_LIST'],
    'a constant of an interface' => ["<?php\n" . switchOn('DateTimeInterface::ATOM'), 'DateTimeInterface::ATOM'],
    'a constant a class inherits from one of PHP' => ["<?php\nclass Bag extends ArrayObject {}\n" . switchOn('Bag::ARRAY_AS_PROPS'), 'Bag::ARRAY_AS_PROPS'],
    'a class of the namespace by the same name' => ["<?php\nnamespace App;\n" . switchOn('ArrayObject::STD_PROP_LIST'), '«ArrayObject::STD_PROP_LIST»'],
    'an enum case' => ["<?php\n" . switchOn('RoundingMode::HalfAwayFromZero'), '«RoundingMode::HalfAwayFromZero»'],
    'a deprecated constant, from 8.5 on' => ["<?php\n" . switchOn('DateTime::RFC7231'), PHP_VERSION_ID >= 80500 ? '«DateTime::RFC7231»' : 'DateTime::RFC7231'],
]);

it('probes the statements of a declare block', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    declare(ticks=1) {
        echo 1;
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    declare(ticks=1) {
        {p0}echo 1;
    }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(3, false, '{main}', 0, 0),
        ]);
});

it('marks each if, elseif and else body as a branch and probes the elseif condition', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    function grade(int $score): string
    {
        if ($score > 8) {
            return 'A';
        } elseif ($score > 5) {
            return 'B';
        } else {
            return 'C';
        }
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    function grade(int $score): string
    {
        {p0}if ($score > 8) {
            {p1}return 'A';
        } elseif ({o2}$score > 5{c}) {
            {p3}return 'B';
        } else {
            {p4}return 'C';
        }
    }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(4, true, 'grade', 4, 10),
            1 => new Probe(5, true, 'grade', 5, 5),
            2 => new Probe(6, false, 'grade', 6, 6),
            3 => new Probe(7, true, 'grade', 7, 7),
            4 => new Probe(9, true, 'grade', 9, 9),
        ]);
});

it('adds braces to unbraced bodies', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    if ($a) echo 1;
    else if ($b) echo 2;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}if ($a) { {p1}echo 1; }
    else { {p2}if ($b) { {p3}echo 2; } }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(2, true, '{main}', 2, 2),
            2 => new Probe(3, true, '{main}', 3, 3),
            3 => new Probe(3, true, '{main}', 3, 3),
        ]);
});

it('keeps the alternative syntax', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    if ($a):
        echo 1;
    elseif ($b):
        echo 2;
    else:
        echo 3;
    endif;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}if ($a):
        {p1}echo 1;
    elseif ({o2}$b{c}):
        {p3}echo 2;
    else:
        {p4}echo 3;
    endif;
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, true, '{main}', 3, 3),
            2 => new Probe(4, false, '{main}', 4, 4),
            3 => new Probe(5, true, '{main}', 5, 5),
            4 => new Probe(7, true, '{main}', 7, 7),
        ]);
});

it('probes empty bodies as outcomes without a line, in braces, in the alternative syntax and in a do', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    if ($a) {
    } elseif ($b) {
    } else {
    }
    while ($a) {}
    for (;;) {}
    foreach ($a as $b) {}
    do {} while ($a);
    if ($a):
    elseif ($b):
    else:
    endif;
    while ($a): endwhile;
    for (;;): endfor;
    foreach ($a as $b): endforeach;
    if ($a);
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}if ($a) {
    {p10}} elseif ({o11}$b{c}) {
    {p12}} else {
    {p13}}
    {p1}while ($a) {{p14}}
    {p2}for (;;) {{p15}}
    {p3}foreach ($a as $b) {{p16}}
    {p4}do {{p18}} while ({o17}$a{c});
    {p5}if ($a):{p19}
    elseif ({o20}$b{c}):{p21}
    else:{p22}
    endif;
    {p6}while ($a): {p23}endwhile;
    {p7}for (;;): {p24}endfor;
    {p8}foreach ($a as $b): {p25}endforeach;
    {p9}if ($a);
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(6, false, '{main}', 0, 0),
            2 => new Probe(7, false, '{main}', 0, 0),
            3 => new Probe(8, false, '{main}', 0, 0),
            4 => new Probe(null, false, '{main}', 0, 0),
            5 => new Probe(10, false, '{main}', 0, 0),
            6 => new Probe(14, false, '{main}', 0, 0),
            7 => new Probe(15, false, '{main}', 0, 0),
            8 => new Probe(16, false, '{main}', 0, 0),
            9 => new Probe(17, false, '{main}', 0, 0),
            10 => new Probe(null, true, '{main}', 3, 3),
            11 => new Probe(3, false, '{main}', 3, 3),
            12 => new Probe(null, true, '{main}', 4, 4),
            13 => new Probe(null, true, '{main}', 5, 5),
            14 => new Probe(null, true, '{main}', 6, 6),
            15 => new Probe(null, true, '{main}', 7, 7),
            16 => new Probe(null, true, '{main}', 8, 8),
            17 => new Probe(9, false, '{main}', 9, 9),
            18 => new Probe(null, true, '{main}', 9, 9),
            19 => new Probe(null, true, '{main}', 10, 10),
            20 => new Probe(11, false, '{main}', 11, 11),
            21 => new Probe(null, true, '{main}', 11, 11),
            22 => new Probe(null, true, '{main}', 12, 12),
            23 => new Probe(null, true, '{main}', 14, 14),
            24 => new Probe(null, true, '{main}', 15, 15),
            25 => new Probe(null, true, '{main}', 16, 16),
        ]);
});

it('probes bodies holding only comments as the empty bodies they are', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    if ($a) { // todo
    }
    if ($b) {
        // one
    } elseif ($c) { /* two */ } else { # three
    }
    while ($a) { /* wait */ }
    do { /* wait */ } while ($a);
    foreach ($a as $b): // each
    endforeach;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}if ($a) { // todo
    {p5}}
    {p1}if ($b) {
        // one
    {p6}} elseif ({o7}$c{c}) { /* two */ {p8}} else { # three
    {p9}}
    {p2}while ($a) { /* wait */ {p10}}
    {p3}do {{p12} /* wait */ } while ({o11}$a{c});
    {p4}foreach ($a as $b): // each
    {p13}endforeach;
    PHP . "\n"))
        ->and(branchLinesOf($probes))->toBe([3, 6, 7, 8, 9, 11]);
});

it('probes the outcome of a body that only declares, which has no line of its own', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    if ($a) {
        function legacy(): int { return 1; }
    } else { class Legacy {} }
    while ($a): interface Old {}
        enum Older {} endwhile;
    do declare(ticks=1); while ($a);
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}if ($a) {{p3}
        function legacy(): int { {p4}return 1; }
    } else {{p5} class Legacy {} }
    {p1}while ($a):{p6} interface Old {}
        enum Older {} endwhile;
    {p2}do { {p8}declare(ticks=1); } while ({o7}$a{c});
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(5, false, '{main}', 0, 0),
            2 => new Probe(null, false, '{main}', 0, 0),
            3 => new Probe(null, true, '{main}', 3, 3),
            4 => new Probe(3, true, 'legacy', 3, 3),
            5 => new Probe(null, true, '{main}', 4, 4),
            6 => new Probe(null, true, '{main}', 5, 6),
            7 => new Probe(7, false, '{main}', 7, 7),
            8 => new Probe(null, true, '{main}', 7, 7),
        ]);
});

it('gives no outcome to a body of declarations that Blade wrote around the template', function (): void {
    [$code, $probes] = instrumentCode("<?php\nif (isset(\$component)) { function helper() {} }\nif (isset(\$attributes)) declare(ticks=1);\n", mainScope: 'view');

    expect($code)->toBe(expected("<?php\n{p0}if (isset(\$component)) { function helper() {{p2}} }\n{p1}if (isset(\$attributes)) declare(ticks=1);\n"))
        ->and(branchLinesOf(array_filter($probes, static fn (Probe $probe): bool => $probe->functionName === 'view')))->toBe([]);
});

it('keeps valid an if whose last body only declares before the closing tag that ends it, in strict mode', function (string $source): void {
    [$code] = instrumentCode($source, strict: true);
    $path = TemporaryDirectory::create() . '/declarations.php';
    file_put_contents($path, $code);
    exec(sprintf('%s -l %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($path)), $lint, $status);

    expect($status)->toBe(0, implode("\n", $lint) . "\n" . $code);
})->with([
    "<?php if (\$a) declare(ticks=1) ?>x",
    "<?php if (\$a) echo 1; elseif (\$b) declare(ticks=1) ?>x",
    "<?php if (\$a) ?>x",
]);

it('keeps valid what the closing tag at the end of the file ends, with no newline after it, in strict mode', function (string $source): void {
    [$code] = instrumentCode($source, strict: true);
    $path = TemporaryDirectory::create() . '/end.php';
    file_put_contents($path, $code);
    exec(sprintf('%s -l %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($path)), $lint, $status);

    expect($status)->toBe(0, implode("\n", $lint) . "\n" . $code);
})->with([
    'an if' => ["<?php \$a = true; if (\$a) ?>"],
    'an elseif' => ["<?php \$a = true; if (! \$a) echo 1; elseif (\$a) ?>"],
    'an if before a comment' => ["<?php \$a = true; if (\$a) // c\n?>"],
    'a statement in an unbraced body' => ['<?php $a = true; if ($a) echo 1 ?>'],
    'an alternative if' => ['<?php $a = true; if ($a): echo 1; endif ?>'],
    'a statement before an open tag' => ['<?php echo 1 ?><?php '],
]);

it('probes the end of a file that returns on its last line, which holds more than blanks: PCOV counts the RETURN 1 of the file there, the code of the line run or not', function (string $source, string $end): void {
    // PCOV: line 2 run for `function f() { return 1; }` on the last line, by the `RETURN 1` of the file there.
    [$code, $probes] = instrumentCode($source);
    $id = array_key_last($probes);

    expect($code)->toEndWith(str_replace('{end}', expected('{p' . $id . '}'), $end))
        ->and($probes[$id])->toEqual(new Probe(substr_count($source, "\n") + 1, false, '{main}', 0, 0));
})->with([
    'past a function' => ["<?php\nfunction f() { return 1; }", 'return 1; } ?><?php {end}'],
    'past an else' => ["<?php \$a = 1; if (\$a) { echo 'a';\n} else { echo 9; }", 'echo 9; } ?><?php {end}'],
    'past an unbraced body, outside the braces it gets' => ["<?php \$a = 0; if (\$a)\necho 9;", 'echo 9; } ?><?php {end}'],
    'past blanks' => ["<?php\nfunction f() { return 1; }   ", 'return 1; }    ?><?php {end}'],
    'past a comment' => ["<?php\nfunction f() { return 1; } // end", 'return 1; } // end ?><?php {end}'],
    'past a comment in a block' => ["<?php\nfunction f() { return 1; } /* end */", 'return 1; } /* end */ ?><?php {end}'],
    'past a closing tag' => ["<?php\nfunction f() { return 1; } ?>", 'return 1; } ?><?php {end}'],
    'past a closing tag that ends a statement' => ["<?php\necho 2 ?>", 'echo 2 ?><?php {end}'],
    'in the namespace with braces that ends the file' => ["<?php\nnamespace A {\nfunction f() { return 1; } }", 'return 1; } {end}}'],
    'in the namespace with braces before a comment' => ["<?php\nnamespace A {\nfunction f() { return 1; } } // end", 'return 1; } {end}} // end'],
    'past a namespace without braces' => ["<?php\nnamespace A;\nfunction f() { return 1; }", 'return 1; } ?><?php {end}'],
    'past code inside PHP after inline HTML' => ["<?php if (true) { ?>\n<p>x</p>\n<?php }", '<?php } ?><?php {end}'],
]);

it('probes no end of a file that returns past its last line, before it, in inline HTML, or holds no code', function (string $source): void {
    expect(instrumentCode($source)[1])->toEqual(instrumentCode($source . "\n")[1]);
})->with([
    'a newline at the end' => ["<?php\nfunction f() { return 1; }\n"],
    'blanks alone on the last line' => ["<?php\nfunction f() { return 1; }\n   "],
    'inline HTML at the end' => ["<?php echo 1; ?>\n<p>x</p>"],
    'inline HTML the last code before a comment' => ["<?php echo 1; ?>\n<p>x</p><?php // end"],
    '__halt_compiler' => ["<?php\necho 1;\n__halt_compiler();\nraw"],
    'a return before the end' => ["<?php\nreturn 1;\nfunction f() { return 1; }"],
    'a comment alone' => ["<?php // end"],
]);

it('probes no end of a view, whose code runs in a function', function (): void {
    [, $probes] = instrumentCode("<?php\nfunction f() { return 1; }", mainScope: 'view');

    expect(array_map(static fn (Probe $probe): ?int => $probe->line, $probes))->toBe([2]);
});

it('gives no line to the end of a file that returns before it, on a last line with code and no newline after it', function (): void {
    // PCOV: line 2 run, line 3 no data, since PHP never reaches the RETURN 1 of the file there.
    [, $probes] = instrumentCode("<?php\nreturn 1;\necho 2;");

    expect(array_merge(...array_map(static fn (Probe $probe): array => $probe->lines(), array_values($probes))))->toBe([2]);
});

it('gives an if whose body holds only a comment both outcomes in strict mode', function (): void {
    [$code, $probes] = instrumentCode("<?php\nif (\$a) { // todo\n}\n", strict: true);

    expect($code)->toBe(expected("<?php\n{p0}if (\$a) { // todo\n{p1}} else { {p2} }\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(null, true, '{main}', 3, 3),
            2 => new Probe(null, true, '{main}', 3, 3),
        ]);
});

it('probes a lone ; body of the alternative syntax after its colon, inside it, before an elseif or else too', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    if ($a): ; else: run(); endif;
    if ($a): ; elseif ($b): ; else: ; endif;
    if ($a) ; else run();
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}if ($a):{p3} ; else: {p4}run(); endif;
    {p1}if ($a):{p5} ; elseif ({o6}$b{c}):{p7} ; else:{p8} ; endif;
    {p2}if ($a) ; else { {p9}run(); }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
            2 => new Probe(4, false, '{main}', 0, 0),
            3 => new Probe(null, true, '{main}', 2, 2),
            4 => new Probe(2, true, '{main}', 2, 2),
            5 => new Probe(null, true, '{main}', 3, 3),
            6 => new Probe(3, false, '{main}', 3, 3),
            7 => new Probe(null, true, '{main}', 3, 3),
            8 => new Probe(null, true, '{main}', 3, 3),
            9 => new Probe(4, true, '{main}', 4, 4),
        ]);
});

it('keeps the probe of a lone ; body in its own branch when strict mode adds the else', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    if ($a): ; elseif ($b): run(); endif;
    PHP . "\n", strict: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}if ($a):{p1} ; elseif ({o3}$b{c}): {p4}run(); else: {p2} endif;
    PHP . "\n"));
});

it('adds an else to ifs without one in strict mode, alternative syntax included', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    if ($a) {
        echo 1;
    }
    if ($b) echo 2;
    if ($c) {
        echo 3;
    } else {
        echo 4;
    }
    if (($d)):
        echo 5;
    endif;
    PHP . "\n", strict: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}if ($a) {
        {p4}echo 1;
    } else { {p5} }
    {p1}if ($b) { {p6}echo 2; } else { {p7} }
    {p2}if ($c) {
        {p8}echo 3;
    } else {
        {p9}echo 4;
    }
    {p3}if (($d)):
        {p10}echo 5;
    else: {p11} endif;
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(5, false, '{main}', 0, 0),
            2 => new Probe(6, false, '{main}', 0, 0),
            3 => new Probe(11, false, '{main}', 0, 0),
            4 => new Probe(3, true, '{main}', 3, 3),
            5 => new Probe(null, true, '{main}', 4, 4),
            6 => new Probe(5, true, '{main}', 5, 5),
            7 => new Probe(null, true, '{main}', 5, 5),
            8 => new Probe(7, true, '{main}', 7, 7),
            9 => new Probe(9, true, '{main}', 9, 9),
            10 => new Probe(12, true, '{main}', 12, 12),
            11 => new Probe(null, true, '{main}', 13, 13),
        ]);
});

it('nests the synthetic elses of unbraced ifs', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    if ($a) if ($b) echo 1;
    PHP . "\n", strict: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}if ($a) { {p1}if ($b) { {p3}echo 1; } else { {p4} } } else { {p2} }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(2, true, '{main}', 2, 2),
            2 => new Probe(null, true, '{main}', 2, 2),
            3 => new Probe(2, true, '{main}', 2, 2),
            4 => new Probe(null, true, '{main}', 2, 2),
        ]);
});

it('marks loop bodies as branches and probes the do-while condition', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    while ($a) {
        $a--;
    }
    for ($i = 0; $i < 3; $i++) echo $i;
    foreach ($items as $item) {
        echo $item;
    }
    do {
        $b--;
    } while ($b > 0);
    while ($c);
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}while ($a) {
        {p5}$a--;
    }
    {p1}for ($i = 0; $i < 3; $i++) { {p6}echo $i; }
    {p2}foreach ($items as $item) {
        {p7}echo $item;
    }
    {p3}do {
        {p9}$b--;
    } while ({o8}$b > 0{c});
    {p4}while ($c);
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(5, false, '{main}', 0, 0),
            2 => new Probe(6, false, '{main}', 0, 0),
            3 => new Probe(null, false, '{main}', 0, 0),
            4 => new Probe(12, false, '{main}', 0, 0),
            5 => new Probe(3, true, '{main}', 3, 3),
            6 => new Probe(5, true, '{main}', 5, 5),
            7 => new Probe(7, true, '{main}', 7, 7),
            8 => new Probe(11, false, '{main}', 11, 11),
            9 => new Probe(10, true, '{main}', 10, 10),
        ]);
});

it('probes case bodies and the line of the cases PHP compares there', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP_WRAP'
    <?php
    class Range
    {
        const TWO = 2;

        public function name($value)
        {
            switch ($value) {
                case 1:
                case self::TWO:
                    echo 'low';
                    break;
                case PHP_INT_MAX:
                    echo 'max';
                    break;
                case $other:
                    echo 'other';
                    break;
                default:
                    echo 'default';
            }
        }
    }
    PHP_WRAP . "\n");

    expect($code)->toBe(expected(<<<'PHP_WRAP'
    <?php
    class Range
    {
        const TWO = 2;

        public function name($value)
        {
            {p0}switch ($value) {
                case {o1}1{c}:
                case self::TWO:
                    {p2}echo 'low';
                    {p3}break;
                case PHP_INT_MAX:
                    {p4}echo 'max';
                    {p5}break;
                case {r6:$value,$other}: {w6:$other};
                    {p7}echo 'other';
                    {p8}break;
                default:
                    {p9}echo 'default';
            }
        }
    }
    PHP_WRAP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(null, true, 'Range->name', 8, 21),
            1 => new Probe(9, false, 'Range->name', 9, 9),
            2 => new Probe(11, true, 'Range->name', 11, 12),
            3 => new Probe(12, false, 'Range->name', 0, 0),
            4 => new Probe(14, true, 'Range->name', 14, 15),
            5 => new Probe(15, false, 'Range->name', 0, 0),
            6 => new Probe(16, false, 'Range->name', 16, 16),
            7 => new Probe(17, true, 'Range->name', 17, 18),
            8 => new Probe(18, false, 'Range->name', 0, 0),
            9 => new Probe(20, true, 'Range->name', 20, 20),
        ]);
});

it('leaves alone the cases PHP folds while compiling, operands included, and probes the literals', function (): void {
    [$code] = instrumentCode(<<<'PHP_WRAP'
    <?php
    switch ($value) {
        case -1:
        case 2 * 3:
        case PHP_INT_MAX:
        case __LINE__:
        case PHP_INT_SIZE > 4
            && PHP_INT_MAX > 5:
        case 7:
            break;
    }
    PHP_WRAP . "\n");

    expect($code)->toBe(expected(<<<'PHP_WRAP'
    <?php
    {p0}switch ($value) {
        case -1:
        case 2 * 3:
        case PHP_INT_MAX:
        case __LINE__:
        case PHP_INT_SIZE > 4
            && PHP_INT_MAX > 5:
        case {o1}7{c}:
            {p2}break;
    }
    PHP_WRAP . "\n"));
});

it('probes every case after the one that ends the folding: a value of another type, a numeric string, one no jump table holds', function (): void {
    [$code] = instrumentCode(<<<'PHP_WRAP'
    <?php
    switch ($value) {
        case -1:
        case 'x' . 'y':
        case -2:
            break;
    }
    switch ($value) {
        case 'a':
        case '5':
        case -1:
            break;
    }
    switch ($value) {
        case -1:
        case true:
        case -2:
            break;
    }
    PHP_WRAP . "\n");

    expect($code)->toBe(expected(<<<'PHP_WRAP'
    <?php
    {p0}switch ($value) {
        case -1:
        case {o3}'x' . 'y'{c}:
        case {o4}-2{c}:
            {p5}break;
    }
    {p1}switch ($value) {
        case {o6}'a'{c}:
        case {o7}'5'{c}:
        case {o8}-1{c}:
            {p9}break;
    }
    {p2}switch ($value) {
        case -1:
        case true:
        case {o10}-2{c}:
            {p11}break;
    }
    PHP_WRAP . "\n"));
});

it('probes the literal a folded ternary or ?? of a case comes down to, on its own line', function (): void {
    [$code] = instrumentCode(<<<'PHP_WRAP'
    <?php
    switch ($value) {
        case PHP_INT_SIZE > 4
            ? 8
            : 4:
        case null
            ?? 7:
        case true
            ? -3
            : 4:
            break;
    }
    PHP_WRAP . "\n");

    expect($code)->toBe(expected(<<<'PHP_WRAP'
    <?php
    {p0}switch ($value) {
        case PHP_INT_SIZE > 4
            ? {o1}8{c}
            : 4:
        case null
            ?? {o2}7{c}:
        case true
            ? -3
            : 4:
            {p3}break;
    }
    PHP_WRAP . "\n"));
});

it('probes every case from a constant PHP cannot fold while compiling on', function (): void {
    [$code] = instrumentCode(<<<'PHP_WRAP'
    <?php
    class Rates
    {
        public static function name($value)
        {
            switch ($value) {
                case static::LOW:
                case -1:
                    break;
            }
            switch ($value) {
                case UNKNOWN:
                case -1:
                    break;
            }
            switch ($value) {
                case Status::Active:
                case -1:
                    break;
            }
        }
    }
    PHP_WRAP . "\n");

    expect($code)->toBe(expected(<<<'PHP_WRAP'
    <?php
    class Rates
    {
        public static function name($value)
        {
            {p0}switch ($value) {
                case {o3}static::LOW{c}:
                case {o4}-1{c}:
                    {p5}break;
            }
            {p1}switch ($value) {
                case {o6}UNKNOWN{c}:
                case {o7}-1{c}:
                    {p8}break;
            }
            {p2}switch ($value) {
                case {o9}Status::Active{c}:
                case {o10}-1{c}:
                    {p11}break;
            }
        }
    }
    PHP_WRAP . "\n"));
});

it('keeps the probes inside a case PHP compares as written', function (): void {
    [$code] = instrumentCode(<<<'PHP_WRAP'
    <?php
    switch ($value) {
        case $a
            && $b:
            break;
    }
    PHP_WRAP . "\n");

    expect($code)->toBe(expected(<<<'PHP_WRAP'
    <?php
    {p0}switch ($value) {
        case {o1}{a}$a
            && {o4}$b{c}{z3}{c}:
            {p2}break;
    }
    PHP_WRAP . "\n"));
});

it('keeps the line PHP gives the warning of the comparison of a case, its output with it, as without probes', function (string $condition): void {
    // php -p: PHP compiles the comparison (`IS_EQUAL`) on the line of the last part of the case it compiles.
    $source = "<?php\nreturn (static function (\$value, \$object) {\n    switch (\$value) {\n        case -1:\n            return 'minus';\n        case {$condition}:\n            return 'object';\n    }\n\n    return 'none';\n})(-2, new stdClass());\n";
    [$code] = instrumentCode($source);
    $warningLines = static function (callable $run): array {
        $lines = [];
        set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$lines): bool {
            $lines[] = $line;

            return true;
        });

        try {
            $lines[] = $run();
        } finally {
            restore_error_handler();
        }

        return $lines;
    };

    expect($warningLines(static fn (): mixed => runInstrumented($code)))->toBe($warningLines(static fn (): mixed => eval('?>' . $source)))
        ->and($warningLines(static fn (): mixed => runInstrumented($code)))->toContain('none');
})->with([
    'a variable' => ['$object'],
    'a variable on lines of its own' => ["\n            \$object\n        "],
    'a cast' => ["(object)\n            []"],
    'a call' => ["current([\n            \$object,\n        ])"],
    'a short ternary' => ["\$object\n            ?: 1"],
    'an element' => ["[\$object]\n            [0]"],
]);

it('probes every case after one that runs code, which PHP compares on its own line, constants included', function (): void {
    [$code] = instrumentCode(<<<'PHP_WRAP'
    <?php
    switch ($value) {
        case -1:
        case $other:
        case 2 * 3:
        case PHP_INT_MAX:
        case self::TWO:
            break;
        default:
    }
    PHP_WRAP . "\n");

    expect($code)->toBe(expected(<<<'PHP_WRAP'
    <?php
    {p0}switch ($value) {
        case -1:
        case {r1:$value,$other}: {w1:$other};
        case {o2}2 * 3{c}:
        case {o3}PHP_INT_MAX{c}:
        case {o4}self::TWO{c}:
            {p5}break;
        default:
    }
    PHP_WRAP . "\n"));
});

it('probes catch lines, empty catches and finally', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    try {
        run();
    } catch (RuntimeException $exception) {
        report($exception);
    } catch (LogicException) {
        // ignored
    } catch (Error) {
    } finally {
        cleanup();
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}try {
        {p1}run();
    } catch (RuntimeException $exception) {{p3}
        {p2}report($exception);
    } catch (LogicException) {{p4}
        // ignored
    } catch (Error) {{p5}
    } finally {
        {p6}cleanup();
    }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(null, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
            2 => new Probe(5, true, '{main}', 5, 5),
            3 => new Probe(4, false, '{main}', 4, 6),
            4 => new Probe(6, true, '{main}', 6, 8),
            5 => new Probe(8, true, '{main}', 8, 9),
            6 => new Probe(10, true, '{main}', 10, 10),
        ]);
});

it('gives a statement the line PHP runs first when it is not the line of the keyword', function (string $source, array $extraLines): void {
    [, $probes] = instrumentCode("<?php\n" . $source . "\n");

    expect($probes[0]->extraLines)->toBe($extraLines);
})->with([
    'an if, which counts on the line of its condition' => ["if (\n    strlen(\$value) > 1\n) {\n    echo 1;\n}", []],
    'a while' => ["while (\n    \$value > 0\n) {\n    \$value--;\n}", [3]],
    'a foreach' => ["foreach (\n    \$items as \$item\n) {\n    echo \$item;\n}", [3]],
    'a for from its first initializer' => ["for (\n    \$index = 0;\n    \$index < 2;\n    \$index++\n) {\n    echo \$index;\n}", [3, 4]],
    'a for without initializer from its first condition' => ["for (;\n    \$index < 2;\n    \$index++\n) {\n    echo \$index;\n}", [3]],
    'a for with its loop expression alone' => ["for (;;\n    \$index++\n) {\n    break;\n}", []],
    'a switch' => ["switch (\n    strlen(\$value)\n) {\n    case 2:\n        echo 2;\n}", [3]],
    'a throw' => ["throw\n    new RuntimeException('x');", [3]],
    'an echo' => ["echo\n    strlen(\$value);", []],
    'a do-while, whose condition waits for its body' => ["do {\n    \$value--;\n} while (\n    \$value > 0\n);", []],
]);

it('gives a catch the line its types start on when it is not the line of the keyword', function (): void {
    [, $probes] = instrumentCode(<<<'PHP'
    <?php
    try {
        run();
    } catch (
        RuntimeException $exception
    ) {
        report($exception);
    } catch (LogicException) {
    }
    PHP . "\n");

    expect($probes[3])->toEqual(new Probe(4, false, '{main}', 4, 8, [5]))
        ->and($probes[4])->toEqual(new Probe(8, true, '{main}', 8, 9));
});

it('marks the line PHP jumps past the catches from, the last one it compiled of the body, where the body ends in a statement that goes on without running it', function (string $body, int $line): void {
    // PCOV: `JMP` past the catches on the last line of the body of an if not taken.
    expect(linesRunByClosure('', "try {\n    {$body}\n    } catch (\\LogicException) {\n    }\n    return 1;", '0, 0'))->toContain($line);
})->with([
    'an if' => ["if (\$a) {\n    echo 1;\n    }", 6],
    'an if past a comment' => ["if (\$a) {\n    echo 1;\n    // two\n    }\n    // three", 6],
    'an if whose body is empty' => ["if (\$v) { echo 1; } elseif (\$a\n    ) {\n    }", 6],
    'an if with an empty body alone' => ["if (\$a\n    ) {\n    }", 6],
    'the last elseif' => ["if (\$a) {\n    echo 1;\n    } elseif (\$v) {\n    echo 2;\n    } elseif (\$a) {\n    echo 3;\n    }", 10],
    'an if with an empty body past a ternary' => ["if (\$a\n    ? 1\n    : 0\n    ) {\n    }", 8],
    'the last elseif, its body empty past a ternary' => ["if (\$v) { echo 1; } elseif (\$a\n    ? 1\n    : 0\n    ) {\n    }", 8],
    'an else' => ["if (! \$a) {\n    \$a++;\n    } else {\n    echo 2;\n    }", 8],
    'an else whose body is empty' => ["if (! \$a) {\n    \$a++;\n    } else\n    {\n    }", 8],
    'an if in an if' => ["if (\$a) {\n    if (\$v) {\n    echo 1;\n    }\n    }", 7],
    'a return' => ["if (\$a) {\n    return;\n    }", 6],
    'a return of a value that ends on a later line' => ["if (\$a) {\n    return \$v\n    && \$a;\n    }", 7],
    'an echo of a value that ends on a later line' => ["if (\$a) {\n    echo 1, \$v\n    ? 2\n    : 3;\n    }", 8],
    'a compound assignment, computed past its value' => ["if (\$a) {\n    \$a .= \$v\n    ? 2\n    : 3;\n    }", 8],
    'a ??=, on the line of its variable' => ["if (\$a) {\n    \$a ??= \$v\n    ? 2\n    : 3;\n    }", 6],
    'a while, on the line of its condition' => ["if (\$a) {\n    while (\n    \$v) {\n    echo 1;\n    }\n    }", 7],
    'a do, on the line of its condition' => ["if (\$a) {\n    do {\n    echo 1;\n    } while (\$v);\n    }", 8],
    'a foreach, on the line it starts' => ["if (\$a) {\n    foreach ([1]\n    as \$v) {\n    echo 1;\n    }\n    }", 6],
    'a for, on the line of its last condition' => ["if (\$a) {\n    for (;\n    \$v,\n    \$a;\n    \$a++) {\n    echo 1;\n    }\n    }", 8],
    'a for without conditions, on the line of its last loop expression' => ["if (\$a) {\n    for (;;\n    \$v++,\n    \$a++) {\n    break;\n    }\n    }", 8],
    'a for without either, on the last line of its body' => ["for (;;) {\n    if (! \$a) { break; }\n    echo 1;\n    }", 7],
    'a for whose body is empty' => ["if (\$a) {\n    for (;;) {\n    }\n    }", 6],
    'a switch' => ["switch (\$a) {\n    case 1:\n    echo 1;\n    }", 7],
    'a switch whose last case is empty' => ["switch (\$a) {\n    case 0: break;\n    case 1:\n    }", 7],
    'a switch whose last case is empty past a ternary' => ["switch (\$a) {\n    case 0: break;\n    case \$v\n    ? 1\n    : 2\n    :\n    }", 10],
    'a switch whose default is empty' => ["switch (\$a) {\n    case 0: break;\n    default:\n    }", 7],
    'a switch without cases' => ["if (\$a) {\n    switch (\$v) {\n    }\n    }", 6],
    'a try, on the last line of its last catch' => ["try {\n    \$a++;\n    } catch (\\LogicException) {\n    echo 1;\n    } catch (\\Error) {\n    echo 2;\n    }", 10],
    'a try whose catch is empty' => ["try {\n    \$a++;\n    } catch (\\LogicException) {\n    }", 7],
    'a try, on the last line of its finally' => ["try {\n    \$a++;\n    } catch (\\LogicException) {\n    } finally {\n    if (\$a > 1) {\n    echo 1;\n    }\n    }", 10],
    'a block' => ["{\n    if (\$a) {\n    echo 1;\n    }\n    }", 7],
    'a declare with a body' => ["declare(ticks=1) {\n    if (\$a) {\n    echo 1;\n    }\n    }", 7],
    'a declare without a body' => ["if (\$a) {\n    declare(ticks=1);\n    }", 6],
    'a statement that gives no code' => ["\$a++;\n    \$v;", 6],
    'a function it declares, on the line the function ends' => ["if (\$a) {\n    function sondaDeclaredInTry() {\n    return 1; }\n    }", 7],
    'a class it declares, on the line the class starts' => ["if (\$a) {\n    class SondaDeclaredInTry { const A = 1;\n    }\n    }", 6],
]);

it('marks the line PHP jumps past the next catches from at the end of a catch, but the last', function (): void {
    $body = "try {\n    throw new \\LogicException();\n    } catch (\\LogicException) {\n    if (\$a) {\n    echo 1;\n    }\n    } catch (\\Error) {\n    if (\$a) {\n    echo 2;\n    }\n    }";
    [$code, $probes] = instrumentCode("<?php\n{$body}\n");

    expect(linesRunByClosure('', $body, '0, 0'))->toContain(8)
        ->and($probes)->toContainEqual(new Probe(6, false, '{main}', 0, 0))
        ->and(preg_match_all('/=1;\}(?= catch|$)/m', $code))->toBe(1);
});

it('marks the jump past the catches before the brace of the body, right past the one of its last statement', function (): void {
    [$code] = instrumentCode("<?php\ntry {if (\$a) {\necho 1;}} catch (LogicException) {}\n");

    expect($code)->toBe(expected("<?php\n{p0}try {{p1}if (\$a) {\n{p3}echo 1;}{p2}} catch (LogicException) {{p4}}\n"));
});

it('takes the `;` that opens an empty case for its line, where PHP jumps past the catches from it', function (): void {
    [, $probes] = instrumentCode("<?php\ntry {\n    switch (\$a) {\n        case 0: break;\n        case 1\n        ;\n    }\n} catch (LogicException) {\n}\n");

    expect($probes)->toContainEqual(new Probe(6, false, '{main}', 0, 0));
});

it('gives the body of a try no probe of its own end where PHP does not jump from it past a catch, or runs the line it jumps from anyway', function (string $code): void {
    [$instrumented] = instrumentCode("<?php\nfunction f(\$a) {\n    {$code}\n}\n");

    expect($instrumented)->not->toMatch('/=1;\} (?:catch|finally)/');
})->with([
    'no catch' => ["try {\n    if (\$a) { echo 1; }\n    } finally {\n    }"],
    'an empty body' => ["try {\n    } catch (\\LogicException) {\n    }"],
    'a body that ends in a statement that runs its line' => ["try {\n    echo 1;\n    } catch (\\LogicException) {\n    }"],
    'a body that ends in a loop with a condition' => ["try {\n    for (; \$a--;) { echo 1; }\n    } catch (\\LogicException) {\n    }"],
    'a body that does not run to its end' => ["try {\n    if (\$a) { return 1; } else { return 2; }\n    } catch (\\LogicException) {\n    }"],
    'a try PHP cannot reach' => ["return 1;\n    try {\n    if (\$a) { echo 1; }\n    } catch (\\LogicException) {\n    }"],
]);

it('keeps the probe of a catch line in PHP mode when its first statement is a <?= echo', function (bool $strict, bool $fast): void {
    $source = <<<'PHP'
    <?php try { throw new Exception("boom"); } catch (Exception $e) { ?>
    <?= $e->getMessage() ?>
    <?php } ?>
    PHP;
    [$code] = instrumentCode($source, $strict, $fast);

    expect(outputOfInstrumented($code))->toBe('boom');
})->with([
    'plain' => [false, false],
    'strict and fast' => [true, true],
]);

it('probes the statements of a standalone block, which counts on no line of its own', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    {
        echo 1;
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}{
        {p1}echo 1;
    }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(null, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
        ]);
});

it('wraps the right operand of short-circuit operators', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $a = $b && $c;
    $d = $e || $f;
    $g = $h and $i;
    $j = $k or $l;
    $m = $n ?? $o;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$a = $b && {o5}$c{c};
    {p1}$d = $e || {o6}$f{c};
    {p2}$g = $h and {o7}$i{c};
    {p3}$j = $k or {o8}$l{c};
    {p4}$m = $n ?? {o9}$o{c};
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
            2 => new Probe(4, false, '{main}', 0, 0),
            3 => new Probe(5, false, '{main}', 0, 0),
            4 => new Probe(6, false, '{main}', 0, 0),
            5 => new Probe(2, true, '{main}', 2, 2),
            6 => new Probe(3, true, '{main}', 3, 3),
            7 => new Probe(4, true, '{main}', 4, 4),
            8 => new Probe(5, true, '{main}', 5, 5),
            9 => new Probe(6, true, '{main}', 6, 6),
        ]);
});

it('probes the left operand deciding alone in strict mode, except for ??', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $a = $b && $c;
    $d = $e || $f;
    $g = $h and $i;
    $j = $k or $l;
    $m = $n ?? $o;
    PHP . "\n", strict: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$a = {s6:false}$b) && {o5}$c{c};
    {p1}$d = {s8:true}$e) || {o7}$f{c};
    {p2}{s10:false}$g = $h) and {o9}$i{c};
    {p3}{s12:true}$j = $k) or {o11}$l{c};
    {p4}$m = $n ?? {o13}$o{c};
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
            2 => new Probe(4, false, '{main}', 0, 0),
            3 => new Probe(5, false, '{main}', 0, 0),
            4 => new Probe(6, false, '{main}', 0, 0),
            5 => new Probe(2, true, '{main}', 2, 2),
            6 => new Probe(null, true, '{main}', 2, 2),
            7 => new Probe(3, true, '{main}', 3, 3),
            8 => new Probe(null, true, '{main}', 3, 3),
            9 => new Probe(4, true, '{main}', 4, 4),
            10 => new Probe(null, true, '{main}', 4, 4),
            11 => new Probe(5, true, '{main}', 5, 5),
            12 => new Probe(null, true, '{main}', 5, 5),
            13 => new Probe(6, true, '{main}', 6, 6),
        ]);
});

it('nests the short-circuit pass-through around a chained left operand and its line probe', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $valid =
        $a !== '' &&
        $b &&
        $c;
    PHP . "\n", strict: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$valid =
        {s2:false}{a}{s5:false}{o6}$a !== ''{c}) &&
        {o4}$b{c}{z3}) &&
        {o1}$c{c};
    PHP . "\n"))
        ->and($probes[1])->toEqual(new Probe(5, true, '{main}', 5, 5))
        ->and($probes[2])->toEqual(new Probe(null, true, '{main}', 3, 4))
        ->and($probes[3])->toEqual(new Probe(4, false, '{main}', 4, 4))
        ->and($probes[4])->toEqual(new Probe(4, true, '{main}', 4, 4))
        ->and($probes[5])->toEqual(new Probe(null, true, '{main}', 3, 3))
        ->and($probes[6])->toEqual(new Probe(3, false, '{main}', 3, 3));
});

it('probes the leftmost operand when it has a line of its own', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $valid =
        $a !== '' &&
        $b &&
        $c;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$valid =
        {a}{o4}$a !== ''{c} &&
        {o3}$b{c}{z2} &&
        {o1}$c{c};
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(5, true, '{main}', 5, 5),
            2 => new Probe(4, false, '{main}', 4, 4),
            3 => new Probe(4, true, '{main}', 4, 4),
            4 => new Probe(3, false, '{main}', 3, 3),
        ]);
});

it('counts an if on the line PHP compiles its condition on, which a unary operator or a cast takes from its operand', function (string $condition, int $line): void {
    [$code, $probes] = instrumentCode("<?php\nif ({$condition}) {\n    echo 1;\n}\n");

    expect($probes[0])->toEqual(new Probe($line, false, '{main}', 0, 0))
        ->and(array_filter($probes, static fn (Probe $probe): bool => $probe->line !== null && $probe->line < $line))->toBe([])
        ->and($code)->toStartWith(expected("<?php\n{p0}if ("));
})->with([
    'on the line of the keyword' => ['$a && $b', 2],
    'on a line of its own' => ["\n    \$a\n    && \$b\n", 3],
    'a not' => ["!\n    \$a", 3],
    'a bitwise not' => ["~\n    \$a", 3],
    'a minus' => ["-\n    count(\$a)", 3],
    'a plus' => ["+\n    count(\$a)", 3],
    'a cast' => ["(bool)\n    \$a", 3],
    'a silenced call' => ["@\n    count(\$a)", 3],
    'a clone' => ["clone\n    \$a", 3],
    'a print' => ["print\n    \$a", 3],
    'an increment' => ["++\n    \$a", 3],
    'a decrement' => ["--\n    \$a", 3],
    'an include' => ["include\n    \$a", 3],
    'nested ones' => ["!\n    -\n    \$a", 4],
    'one on the left of an operation' => ["!\n    \$a && \$b", 3],
    'one in the condition of a ternary' => ["!\n    \$a ? \$b : \$c", 3],
    'one in an instanceof' => ["!\n    \$a instanceof Countable", 3],
    'one on the left of an instanceof' => ["(!\n    \$a) instanceof Countable", 3],
    'a property, on the line of its name' => ["\$a\n    ->b", 3],
    'a property of a call, on the line of the call' => ["\$a()\n    ->b", 2],
    'a static property, on the line of its name' => ["A::\n    \$b", 3],
    'an element, on the line of its key' => ["\$a[\n    0]", 3],
    'an element whose key is on a line of its own' => ["\$a\n    [0]", 3],
    'an element of an element, on the line of the first key' => ["\$a[0]\n    [1]", 2],
    'an element of a property, on the line of its name' => ["\$a\n    ->b[0]", 3],
    'an isset' => ["isset(\n    \$a)", 3],
    'an isset of an element' => ["isset(\$a\n    [0])", 3],
    'an isset of more than one' => ["isset(\$a, \$b\n    [0])", 2],
    'an empty' => ["empty(\n    \$a)", 3],
    'an operation on a variable, on the line of its right operand' => ["\$a\n    + 1", 3],
    'an operation on a call, on the line of the call' => ["count(\$a)\n    + 1", 2],
    'an interpolation of a literal and a variable, on the line of the variable' => ["\"c\n    \$a\" === 'z'", 3],
    'an interpolation of a newline and a variable, on the line of the variable' => ["\"\n    {\$a}\" === 'z'", 3],
    'an interpolation of a variable and a literal, on the line of the literal' => ["\"\$a\n    c\" === 'z'", 2],
    'an interpolation of a variable and a literal on the next line, on the line of the literal' => ["\"{\$a\n    }c\" === 'z'", 3],
    'an interpolation of a property and a literal on the next line, on the line of the property' => ["\"{\$a->b\n    }c\" === 'z'", 2],
    'an interpolation of three parts, on the line of the first' => ["\"c\n    \$a d\" === 'z'", 2],
    'an operation on a literal, on the line of its right operand' => ["'b'\n    . \$a", 3],
    'an operation on a number, on the line of its right operand' => ["2\n    * \$a", 3],
    'an operation on a constant PHP folds, on the line of its right operand' => ["PHP_EOL\n    . \$a", 3],
    'an operation on a constant PHP does not fold, on the line of the constant' => ["A\n    . \$a", 2],
    'an operation on a concatenation with a literal on its left, on the line of the variable' => ["'d'\n    . \$a\n    . 'e'", 3],
    'a ?? on a variable, on the line of the variable' => ["\$a\n    ?? 1", 2],
    'an element of a variable variable, on the line of the variable' => ["\$\$a\n    [0]", 2],
    'an element of a superglobal, on the line of the superglobal' => ["\$_SERVER\n    ['argc']", 2],
    'an element of $GLOBALS, on the line of its key' => ["\$GLOBALS\n    ['a']", 3],
    'an element of $GLOBALS named by a literal, on the line of its key' => ["\${'GLOBALS'}\n    ['a']", 3],
    'an element of $this, on the line of $this' => ["\$this\n    [0]", 2],
    'a static property of a class in a variable, on the line of the variable' => ["\$a\n    ::\$b", 2],
    'an operation on a variable variable, on the line of the variable' => ["\$\$a\n    + 1", 2],
    'an operation on a superglobal, on the line of the superglobal' => ["\$_GET\n    + []", 2],
    'an operation on $this, on the line of $this' => ["\$this\n    === \$a", 2],
    'a property of a variable variable, on the line of the variable' => ["\$\$a\n    ->b", 2],
    'a property of $this, on the line of its name' => ["\$this\n    ->b", 3],
    'a property of $this named by a literal, on the line of its name' => ["\${'this'}\n    ->b", 3],
    'an isset of an element of a variable variable' => ["isset(\$\$a\n    [0])", 2],
    'an increment after, on the line of its variable' => ["\$a\n    [0]++", 3],
    'a decrement after, on the line of its variable' => ["\$a\n    ->b--", 3],
    'a nullsafe property, on the line of what it reads' => ["\$a\n    ->b\n    ?->c", 3],
    'a nullsafe call, on the line of what it reads' => ["\$a\n    ->b\n    ?->c()", 3],
    'a compound assignment to a variable, on the line of its value' => ["\$a\n    += 2", 3],
    'a compound assignment to an element, on the line of its key' => ["\$a\n    [0] .= 'x'", 3],
    'a ??= on a variable, on the line of the variable' => ["\$a\n    ??= \$b[0]", 2],
    'an assignment of a literal to a variable, on the line of the variable' => ["\$a\n    = 5", 2],
    'an assignment of a variable to a variable, on the line of the variable' => ["\$a\n    = \$b", 2],
    'an assignment of a literal to an element, on the line of its key' => ["\$a\n    [0] = 5", 3],
    'an assignment of a literal to an element appended, on the line of the variable' => ["\$a\n    [] = 5", 2],
    'an assignment of a literal array, on the line of the variable' => ["\$a\n    = [1, 'k' => 2, ...[3]]", 2],
    'an element of a literal array, on the line of its key' => ["[1, 2]\n    [\$a]", 3],
    'a property of an element, on the line of its key' => ["\$a\n    [0]->b", 3],
]);

it('counts an assignment of an operation PHP folds whole on the line of its variable, where PHP writes the value it folded', function (): void {
    [, $probes] = instrumentCode("<?php\n\$value = 1\n    + 2;\n");

    expect($probes[0])->toEqual(new Probe(2, false, '{main}', 0, 0));
});

it('counts an if whose condition assigns what code gives on the line of that code, and on the line where it writes, when that is another', function (): void {
    $probeOf = static fn (string $statement): Probe => instrumentCode("<?php\n{$statement} {\n    echo 1;\n}\n")[1][0];

    expect($probeOf("if (\$row\n    = \$items[0])"))->toEqual(new Probe(3, false, '{main}', 0, 0, [2]))
        ->and($probeOf("if (\$items\n    [] = f())"))->toEqual(new Probe(3, false, '{main}', 0, 0, [2]))
        ->and($probeOf("if (\$label\n    = \"x{\$a}\")"))->toEqual(new Probe(3, false, '{main}', 0, 0, [2]))
        ->and($probeOf("if (\$order\n    ->total = f())"))->toEqual(new Probe(3, false, '{main}', 0, 0))
        ->and($probeOf('if ($row = $items[0])'))->toEqual(new Probe(2, false, '{main}', 0, 0))
        ->and($probeOf("if (\$total\n    += f())"))->toEqual(new Probe(3, false, '{main}', 0, 0))
        ->and($probeOf("while (\$row\n    = \$items[0])"))->toEqual(new Probe(2, false, '{main}', 0, 0))
        ->and($probeOf("if (\$row\n    = [\$a])"))->toEqual(new Probe(3, false, '{main}', 0, 0, [2]))
        ->and($probeOf("if (\$row\n    = [\$a => 1])"))->toEqual(new Probe(3, false, '{main}', 0, 0, [2]))
        ->and($probeOf("if (\$row\n    = [1 => [\$a]])"))->toEqual(new Probe(3, false, '{main}', 0, 0, [2]));
});

it('counts an elseif or a do whose condition assigns what code gives on the line where it writes too', function (string $source, int $line, int $written): void {
    [, $probes] = instrumentCode($source);
    $conditions = array_values(array_filter($probes, static fn (Probe $probe): bool => ! $probe->isBranch && $probe->line === $line));

    expect($conditions)->toHaveCount(1)
        ->and($conditions[0]->extraLines)->toBe([$written]);
})->with([
    // php -p: the call on the line of `f()`, the `ASSIGN` on the line of the variable.
    'an elseif' => ["<?php\nif (\$x) {\n    echo 1;\n} elseif (\$y\n    = f()) {\n    echo 2;\n}\n", 5, 4],
    'a do' => ["<?php\ndo {\n    echo 1;\n} while (\$y\n    = f());\n", 5, 4],
    // php -p: the call on the line of `f()`, the `ASSIGN_DIM_OP`, `ASSIGN_OBJ_OP` or `ASSIGN_STATIC_PROP_OP` on the line of what it writes.
    'an elseif that compound-assigns an element' => ["<?php\nif (\$x) {\n    echo 1;\n} elseif (\$r['k']\n    += f()) {\n    echo 2;\n}\n", 5, 4],
    'an elseif that compound-assigns a property' => ["<?php\nif (\$x) {\n    echo 1;\n} elseif (\$o->p\n    .= f()) {\n    echo 2;\n}\n", 5, 4],
    'an elseif that compound-assigns a static property' => ["<?php\nif (\$x) {\n    echo 1;\n} elseif (D::\$s\n    *= f()) {\n    echo 2;\n}\n", 5, 4],
    'an if that compound-assigns an element' => ["<?php\nif (\$r['k']\n    += f()) {\n    echo 2;\n}\n", 3, 2],
]);

it('counts an assignment by reference on the line of what it refers to, where PHP compiles it, and not on the line of its variable', function (): void {
    // php -p: `ASSIGN_REF` on the line of `&$p`, nothing on the line of `$a`.
    $probeOf = static fn (string $statement): Probe => instrumentCode("<?php\n{$statement} {\n    echo 1;\n}\n")[1][0];

    expect($probeOf("if (\$a\n    = &\$p)"))->toEqual(new Probe(3, false, '{main}', 0, 0))
        ->and($probeOf("if (\$a\n    = &\$list[\n    'k'])"))->toEqual(new Probe(4, false, '{main}', 0, 0))
        ->and($probeOf("if ((\$a\n    = &\$p) ? 1 : 0)"))->toEqual(new Probe(3, false, '{main}', 0, 0));
});

it('gives the folded parts of the condition that ends the run of a match the line of the subject only through what PHP folds through', function (string $condition, int $line): void {
    [, $probes] = instrumentCode("<?php\nreturn match (\$v) {\n    1 => 'one',\n    {$condition} => 'c',\n    default => 'none',\n};\n");
    $compared = array_values(array_filter($probes, static fn (Probe $probe): bool => ! $probe->isBranch && $probe->lineStart === 4 && $probe->lineEnd === 5));

    expect($compared)->toHaveCount(1)
        ->and($compared[0]->line)->toBe($line);
})->with([
    // php -p: the CONCAT of `$w` and the folded `PHP_INT_SIZE`, or the FETCH, on the line of the match, or on its own.
    // PHP 8.4 folds no cast, nor what is under one: the CONCAT on the line of `PHP_INT_SIZE`.
    'a cast' => ["(string) (\$w\n    . PHP_INT_SIZE)", PHP_VERSION_ID >= 80500 ? 2 : 5],
    'a unary minus' => ["-(\$w\n    . PHP_INT_SIZE)", 2],
    'a unary plus' => ["+(\$w\n    . PHP_INT_SIZE)", 2],
    'a not' => ["!(\$w\n    . PHP_INT_SIZE)", 2],
    'a bitwise not' => ["~(\$w\n    . PHP_INT_SIZE)", 2],
    'an operation' => ["\$w\n    . PHP_INT_SIZE", 2],
    'a ternary' => ["(\$w\n    . PHP_INT_SIZE) ? 1 : 2", 2],
    'an element' => ["\$w[\n    PHP_INT_SIZE]", 2],
    // php -p: `FETCH_OBJ_R CV($w) string("Darwin")` on the line of the match, the name folded.
    'a property by a name PHP folds' => ["\$w->{\n    PHP_OS_FAMILY}", 2],
    'a property' => ["(\$w\n    . PHP_INT_SIZE)->p", 2],
    'a property after ?->' => ["(\$w\n    . PHP_INT_SIZE)?->p", 2],
    // php -p: BEGIN_SILENCE first, on the line of what it silences.
    'an @' => ["@(\$w\n    . PHP_INT_SIZE)", 4],
    'a print' => ["print (\$w\n    . PHP_INT_SIZE)", 5],
    'an isset' => ["isset(\$w[\n    PHP_INT_SIZE])", 5],
    'an instanceof' => ["(\$w\n    . PHP_INT_SIZE) instanceof X", 5],
    'an assignment' => ["\$x = \$w\n    . PHP_INT_SIZE", 5],
    'an increment' => ["\$w[\n    PHP_INT_SIZE]++", 5],
    'a method after ?->' => ["(\$w\n    . PHP_INT_SIZE)?->m()", 5],
    // php -p: `FETCH_DIM_IS array(...) int(5)` on the line of `[5]`: the folded `[[1]][0]` is a value, read by its key.
    'an element of a folded container' => ["[[1]][0][5]\n    ?? 'q'", 4],
]);

it('reads an element of what folds as code of its own out of a condition PHP folds, where PHP compiles it as written', function (): void {
    // php -p: `FETCH_DIM_R array(...) int(0)` on the line of `[[1, 2]][0]`, then the read by `$i` on the line of `$i`.
    $probe = instrumentCode("<?php\nif ([[1, 2]][0]\n    [\$i]) {\n    echo 1;\n}\n")[1][0];

    expect($probe)->toEqual(new Probe(2, false, '{main}', 0, 0));
});

/**
 * The warnings code gives as it runs, each with its line, and what it returns or throws at the end.
 *
 * @return list<string>
 */
function warningsAndOutcomeOf(string $code): array
{
    $outcome = [];
    set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$outcome): bool {
        $outcome[] = $line . ' ' . $message;

        return true;
    });

    try {
        $outcome[] = 'returns ' . var_export(eval('?>' . $code), true);
    } catch (Throwable $throwable) {
        $outcome[] = 'throws ' . $throwable->getMessage();
    } finally {
        restore_error_handler();
    }

    return $outcome;
}

it('gives the warnings of the variables a switch or a match compares in the order PHP gives them, once each', function (string $body): void {
    $source = "<?php\nreturn (static function (\$one, \$nothing) {\n{$body}\n})(1, null);\n";
    $original = warningsAndOutcomeOf($source);

    foreach ([[false, false], [true, false], [false, true], [true, true]] as [$strict, $fast]) {
        [$code] = instrumentCode($source, $strict, $fast);

        expect(warningsAndOutcomeOf(withRunnableProbes($code)))->toBe($original);
    }
})->with([
    'neither defined' => ["switch (\$value) {\n case -1:\n case \$other:\n return 'other';\n }"],
    'the case alone defined' => ["switch (\$value) {\n case -1:\n case \$one:\n return 'one';\n case \$other:\n return 'other';\n }"],
    'the subject alone defined' => ["switch (\$one) {\n case \$other:\n return 'other';\n case 1:\n return 'one';\n }"],
    'null and undefined' => ["switch (\$nothing) {\n case \$other:\n return 'other';\n }"],
    'undefined and null' => ["switch (\$value) {\n case \$nothing:\n return 'nothing';\n }"],
    'a case the one before it goes on into' => ["switch (\$value) {\n case 0:\n case \$other:\n return 'zero';\n }"],
    'a switch that puts a read off twice' => ["\$found = '';\n foreach ([1, 2] as \$_) {\n switch (\$value) {\n case \$other:\n \$found .= 'o';\n }\n }\n return \$found;"],
    'a case in parentheses' => ["switch (\$value) {\n case (\$other): return 'other';\n }"],
    'a colon on a later line' => ["switch (\$value) {\n case \$nothing\n :\n return 'nothing';\n }"],
    'an element of the subject' => ["switch (\$value) {\n case \$other[0]:\n return 'other';\n }"],
    'a case of a subject that is no variable' => ["switch (\$value + 0) {\n case \$other:\n return 'other';\n }"],
    'the arm of a match' => ["return match (\$value) {\n -1 => 'minus',\n \$other => 'other',\n default => 'none',\n };"],
    'an arm of several conditions' => ["return match (\$value) {\n -1, \$one, \$other, \$last => 'other',\n };"],
    'an arm that throws' => ["return match (\$value) {\n \$other => throw new RuntimeException('thrown'),\n };"],
    'an arm whose body starts on another line' => ["return match (\$value) {\n \$other =>\n [\$one,\n 2],\n };"],
    'an arm whose body has a probe after it' => ["return match (\$value) {\n \$other => match (\$one) {\n 1 => [\n 'one',\n ],\n default => 2,\n },\n };"],
    'no arm taken' => ["return match (\$one) {\n \$other => 'other',\n };"],
]);

it('leaves the read of a case in its probe where the statements start on another line, or past a closing tag', function (string $code): void {
    expect(instrumentCode($code)[0])->not->toContain('putOffRead');
})->with([
    'a colon on a later line' => ["<?php\nswitch (\$value) {\n    case \$other\n    :\n        echo 1;\n}\n"],
    'a closing tag' => ["<?php\nswitch (\$value) {\n    case \$other ?>\nx\n<?php }\n"],
    'an arrow on a later line' => ["<?php\n\$x = match (\$value) {\n    \$other\n    => 1,\n};\n"],
]);

it('reads the variable of a case past the semicolon that ends it', function (): void {
    [$code] = instrumentCode("<?php\nswitch (\$value) {\n    case \$other; echo 1;\n}\n");

    expect($code)->toContain(expected('{r1:$value,$other}; {w1:$other}; '));
});

it('leaves as written a condition PHP folds by the integer its string offset starts with: the copy prints what the original prints, without the warning of the run', function (): void {
    $source = <<<'PHP'
    <?php
    $pick = static function ($v) {
        switch ($v) {
            case 1:
                return 'one';
            case 'abc'['2x']:
                return 'c';
            case 'z':
                return 'z';
        }

        return 'none';
    };
    $match = static fn ($v, $other) => match ($v) {
        1 => 'one',
        'abc'['1abc'] . 'abc'[' 0x1'] => 'ba',
        $other => 'other',
        default => 'none',
    };

    echo $pick(1), $pick('c'), $pick('z'), $pick(0), $match(1, 'o'), $match('ba', 'o'), $match('o', 'o'), $match(0, 'o');
    PHP . "\n";
    [$code] = instrumentCode($source);
    ob_start();
    eval('?>' . $source);
    $original = (string) ob_get_clean();

    expect($original)->toBe('onecznoneonebaothernone')
        ->and(outputOfInstrumented($code))->toBe($original)
        ->and($code)->toContain("case 'abc'[2]:")
        ->and($code)->toContain("'abc'[1] . 'abc'[0] => ");
});

it('gives as the integer PHP folds it by a key in the parts PHP folds of the condition that ends the run, and leaves the others as written: the copy warns where the original does', function (string $condition): void {
    $warnings = static function (string $code): array {
        $messages = [];
        set_error_handler(static function (int $level, string $message) use (&$messages): bool {
            $messages[] = $message;

            return true;
        });

        ob_start();

        try {
            (static function (string $__code): void {
                eval('?>' . $__code);
            })($code);
        } finally {
            ob_end_clean();
            restore_error_handler();
        }

        return $messages;
    };
    $source = <<<PHP
    <?php
    \$object = new class { public \$b = 'p'; };
    \$match = static fn (\$v, \$y, \$k = 0) => match (\$v) {
        1 => 'one',
        {$condition} => 'x',
        'abc'['2z'] . \$y => 'z',
        default => 'none',
    };
    \$switch = static function (\$v, \$y, \$k = 0) use (\$object) {
        switch (\$v) {
            case 1:
                return 'one';
            case {$condition}:
                return 'x';
            case 'abc'['2z'] . \$y:
                return 'z';
        }

        return 'none';
    };
    echo \$match(0, 'y'), \$match(0, null), \$switch(0, 'y'), \$switch(0, null);
    PHP . "\n";

    foreach ([false, true] as $strict) {
        [$code] = instrumentCode($source, $strict);

        expect($warnings(withRunnableProbes($code)))->toBe($warnings($source));
    }
})->with([
    'a concatenation' => ["'abc'['1x'] . \$y"],
    'a key of code the copy would probe' => ["'abc'[\$k === 0 ? '1x' : '2x'] . 'abc'[true ? '1x' : '2x'] . \$y"],
    'a ternary of a variable condition' => ["(\$y ? 'abc'['1x'] : 'abc'['2x'])"],
    'a short ternary' => ["(\$y ?: 'abc'['1x'])"],
    'a ternary of a constant condition' => ["('abc'['1x'] ? \$y : 2)"],
    'a ternary of a constant condition that picks the else' => ["('abc'['0x'] === 'z' ? 2 : 'abc'['1x'] . \$y)"],
    'a ?? of a variable left side' => ["\$y ?? 'abc'['1x']"],
    'a ?? of a null left side' => ["null ?? 'abc'['1x'] . \$y"],
    'a key of a variable' => ["\$k['abc'['1x']]"],
    'a property' => ["\$object->{'abc'['1x']}"],
    'a property after ?->' => ["\$object?->{'abc'['1x']}"],
    'a negation' => ["-'012'['1x'] . \$y"],
    'a cast' => ["(int) 'abc'['1x'] . \$y"],
    'an && whose left side does not decide' => ["(true && 'abc'['1x']) . \$y"],
    'a call, which PHP does not fold through' => ["strval('abc'['1x']) . \$y"],
    'isset, which PHP does not fold through' => ["isset(\$y['abc'['1x']])"],
]);

it('keeps the lines of a key on several lines it gives as the integer PHP folds it by: the code after it keeps its lines', function (): void {
    $source = <<<'PHP'
    <?php
    $match = static fn ($v) => match ($v) {
        1 => 'one',
        'abc'['1'
            . 'x'] => 'b',
        'abc'["2
    y"] => 'c',
        default => __LINE__,
    };

    echo $match(1), $match('b'), $match('c'), $match(0), ' ', __LINE__;
    PHP . "\n";
    [$code] = instrumentCode($source);
    ob_start();
    eval('?>' . $source);
    $original = (string) ob_get_clean();

    expect($original)->toBe('onebc8 11')
        ->and(outputOfInstrumented($code))->toBe($original)
        ->and($code)->toContain("\n    'abc'[1\n] => ")
        ->and($code)->toContain("\n    'abc'[2\n] => ");
});

it('gives a key holding __FILE__ or __DIR__ as the integer PHP folds it by, once: the path inside it is not replaced again, and the copy runs as the original', function (bool $strict): void {
    $source = <<<'PHP'
    <?php
    $match = static fn ($v) => match ($v) {
        1 => 'one',
        'abc'['1' . __FILE__] => 'b',
        default => __LINE__,
    };
    $switch = static function ($v) {
        switch ($v) {
            case 1:
                return 'one';
            case 'abc'['2'
                . __DIR__]:
                return 'c';
        }

        return __LINE__;
    };

    echo $match(1), $match('b'), $match(0), $switch(1), $switch('c'), $switch(0), ' ', __LINE__;
    PHP . "\n";
    [$code] = instrumentCode($source, $strict);
    ob_start();
    eval('?>' . $source);
    $original = (string) ob_get_clean();

    expect($original)->toBe('oneb5onec16 19')
        ->and(outputOfInstrumented($code))->toBe($original)
        ->and($code)->toContain("    'abc'[1] => ")
        ->and($code)->toContain("        case 'abc'[2\n]:");
})->with([
    'plain' => [false],
    'strict' => [true],
]);

it('probes the condition PHP compares with parts it folded on the line it gives those parts, where the subject ends, and the conditions after it where they are', function (): void {
    [, $probes] = instrumentCode(<<<'PHP'
    <?php
    echo match ($v) {
        'abc'
            [-1] => 1,
        $limit
            + (2 * 3) => 2,
        default => 3,
    };
    switch (
        $v
    ) {
        case $limit
            + (2 * 3):
            break;
    }
    PHP . "\n");

    expect($probes[3])->toEqual(new Probe(2, false, '{main}', 3, 4, [2]))
        ->and($probes[5])->toEqual(new Probe(6, false, '{main}', 5, 6))
        ->and($probes[8])->toEqual(new Probe(10, false, '{main}', 12, 13));
});

it('takes as the condition PHP compares with parts it folded the one that ends the run a switch or a match folds', function (): void {
    [, $probes] = instrumentCode(<<<'PHP'
    <?php
    switch ($v) {
        case 1:
        case 'a':
        case $x
            + (2 * 3):
            break;
    }
    echo match ($v) {
        1, 'a', $x
            + (2 * 3) => 1,
        default => 2,
    };
    PHP . "\n");

    expect($probes[4])->toEqual(new Probe(6, false, '{main}', 5, 6))
        ->and($probes[9])->toEqual(new Probe(9, false, '{main}', 10, 11, [9]));
});

it('probes an operation whose left operand PHP folded in the condition that ends the run on the line of its right operand, where PHP computes it', function (string $condition, int $line): void {
    // php -p: `CONCAT string("1") CV($y)` on the line of `$y`, the folded `[1][0]` a value.
    $probes = instrumentCode("<?php\nswitch (\$v) {\n    case 5:\n        break;\n    case {$condition}:\n        break;\n}\n")[1];
    $conditions = array_values(array_filter($probes, static fn (Probe $probe): bool => ! $probe->isBranch && $probe->lineStart === 5));

    expect($conditions[0]->line)->toBe($line);
})->with([
    'a read of a literal array' => ['[1][0] . $y', 5],
    'a negation' => ['-PHP_INT_SIZE . $y', 5],
    'a cast' => ['(string) PHP_INT_SIZE . $y', 5],
    'a chain of concatenations' => ["PHP_INT_SIZE . 'a' . \$y . 'z'", 5],
    'a read by a key PHP only starts with an integer' => ["'abc'['1x'] . \$y", 5],
    'a right operand on the next line' => ["[1][0]\n        . \$y", 6],
    // php -p: `BOOL CV($y)` on the line of `$y`: a folded left side that does not decide leaves the right one.
    'a short-circuit' => ["[1][0]\n        && \$y", 6],
    'a ??' => ["[null][0]\n        ?? \$y", 6],
]);

it('probes no line of a left operand of && or || PHP folded in the condition that ends the run, where it compiles nothing', function (string $source): void {
    // php -p: `BOOL CV($y)` on the line of `$y`, and no code on the line of the folded left operand.
    [, $probes] = instrumentCode($source);
    $lines = array_merge(...array_map(static fn (Probe $probe): array => $probe->lines(), array_values($probes)));

    expect($lines)->not->toContain(5)->toContain(6);
})->with([
    'a read of a literal array' => ["<?php\nswitch (\$v) {\n    case 5:\n        break;\n    case [1][0]\n        && \$y:\n        break;\n}\n"],
    'a comparison of a constant' => ["<?php\nswitch (\$v) {\n    case 5:\n        break;\n    case PHP_INT_SIZE > 4\n        && \$y:\n        break;\n}\n"],
    'an || of a match' => ["<?php\necho match (\$v) {\n    5 => 1,\n    'a' => 2,\n    PHP_INT_SIZE < 4\n        || \$y => 3,\n    default => 4,\n};\n"],
    'under a not' => ["<?php\nswitch (\$v) {\n    case 5:\n        break;\n    case !([1][0]\n        && \$y):\n        break;\n}\n"],
]);

it('probes the line of a left operand of && that PHP compiles as written, or folds outside the condition that ends the run, with a probe of its own', function (string $source, int $line): void {
    [, $probes] = instrumentCode($source);
    $leftProbes = array_filter($probes, static fn (Probe $probe): bool => ! $probe->isBranch && $probe->lineStart === $line && $probe->lineEnd === $line);

    expect(array_values($leftProbes))->toEqual([new Probe($line, false, '{main}', $line, $line)]);
})->with([
    'a variable in the condition' => ["<?php\nswitch (\$v) {\n    case 5:\n        break;\n    case f(\$c)\n        . (\$x\n        && \$y):\n        break;\n}\n", 6],
    'a call in the condition' => ["<?php\nswitch (\$v) {\n    case 5:\n        break;\n    case f(\$c)\n        . (g()\n        && \$y):\n        break;\n}\n", 6],
    'a fold in an argument of the condition, which PHP does not fold through' => ["<?php\nswitch (\$v) {\n    case 5:\n        break;\n    case f(\$z,\n        [1][0]\n        && \$y):\n        break;\n}\n", 6],
    'a fold outside a switch' => ["<?php\n\$r = f(\n    \$z,\n    \$w,\n    [1][0]\n    && \$y);\n", 5],
]);

it('probes a case and a match condition PHP compares on its own line where it compiles them, on the line of the name of a property', function (): void {
    [, $probes] = instrumentCode(<<<'PHP'
    <?php
    switch ($c) {
        case $d
            ->p:
            echo 1;
    }
    echo match ($c) {
        $d
            ->q => 2,
        default => 3,
    };
    PHP . "\n");

    // php -p: the switch compiles nothing on line 2, nor the echo of the match on line 7, their comparisons on lines 4 and 9.
    expect(array_map(static fn (Probe $probe): ?int => $probe->line, $probes))->toBe([null, null, 4, 5, 10, 9, 9, 10]);
});

it('probes on the line PHP compiles it on an elseif and a case PHP compares on its own line, past their operator', function (): void {
    [, $probes] = instrumentCode(<<<'PHP'
    <?php
    if ($a) {
        echo 1;
    } elseif (!
        $b) {
        echo 2;
    }
    switch ($c) {
        case $d:
        case -
            $e:
            echo 3;
    }
    PHP . "\n");

    expect(array_map(static fn (Probe $probe): ?int => $probe->line, $probes))->toBe([2, null, 3, 5, 6, 9, 11, 12]);
});

it('probes a left operand on a line whose only probes are in operands evaluated on some paths', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    $r = [$y = $x && ($c
        ? 1
        : 2), $a
        || $b];
    PHP . "\n");

    // The value of the assignment is written on the line of its variable: line 4 has no probe of the code around it.
    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$r = [$y = $x && ({o1}{a}$c
        ? {o3}1{c}
        : {o4}2{c}{z2}{c}), {a}{o7}$a{c}
        || {o6}$b{c}{z5}];
    PHP . "\n"));
});

it('probes a left operand in a function whose line only the code around it has probed', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    f($c
        ? 1
        : function () { return [1,
            $b || $d]; });
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}f({a}$c
        ? {o2}1{c}
        : {o3}function () { {p4}return [1,
            {o6}$b{c} || {o5}$d{c}]; }{c}{z1});
    PHP . "\n"));
});

it('wraps the whole ?? when its left side has a line of its own, keeping that side silent', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $tone = $overrides['tone']
        ?? $defaults['tone']
        ?? 'neutral';
    $label = (
        $names[$id]
        ?? 'none'
    );
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$tone = $overrides['tone']
        ?? {o2}{a}$defaults['tone']
        ?? {o4}'neutral'{c}{z3}{c};
    {p1}$label = (
        {o6}$names[$id]
        ?? {o5}'none'{c}{c}
    );
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(5, false, '{main}', 0, 0),
            2 => new Probe(3, true, '{main}', 3, 4),
            3 => new Probe(4, false, '{main}', 4, 4),
            4 => new Probe(4, true, '{main}', 4, 4),
            5 => new Probe(7, true, '{main}', 7, 7),
            6 => new Probe(6, false, '{main}', 6, 7),
        ]);
});
it('wraps the right side of ??=', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $cache ??= load();
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$cache ??= {o1}load(){c};
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(2, true, '{main}', 2, 2),
        ]);
});

it('wraps both arms of ternaries', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $a = $b ? $c : $d;
    $e = $f ?: $g;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$a = $b ? {o2}$c{c} : {o3}$d{c};
    {p1}$e = $f ?: {o4}$g{c};
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
            2 => new Probe(2, true, '{main}', 2, 2),
            3 => new Probe(2, true, '{main}', 2, 2),
            4 => new Probe(3, true, '{main}', 3, 3),
        ]);
});

it('probes the line where a ternary or ?? ends over several, on which PHP uses its value whichever operand it takes', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    echo $a
        ? 'a'
        : 'b';
    echo g($c
        ?: 'c');
    echo $d
        ?? 'd';
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}echo {a}$a
        ? {o4}'a'{c}
        : {o5}'b'{c}{z3};
    {p1}echo g({a}$c
        ?: {o7}'c'{c}{z6});
    {p2}echo {a}$d
        ?? {o9}'d'{c}{z8};
    PHP . "\n"))
        ->and($probes[3])->toEqual(new Probe(4, false, '{main}', 4, 4))
        ->and($probes[6])->toEqual(new Probe(6, false, '{main}', 6, 6))
        ->and($probes[8])->toEqual(new Probe(8, false, '{main}', 8, 8));
});

it('runs the probe of the line a ternary, ?? or match ends on only once what PHP evaluates first did not throw', function (string $source, int $line): void {
    [$code, $probes] = instrumentCode($source);
    $lineProbe = array_find_key($probes, static fn (Probe $probe): bool => $probe->line === $line && ! $probe->isBranch);
    Hits::$current['t'] = [];

    expect(static fn (): mixed => runInstrumented($code))->toThrow(DivisionByZeroError::class)
        ->and($lineProbe)->toBeInt()
        ->and(Hits::$current['t'])->not->toHaveKey($lineProbe);
})->with([
    'a ternary' => ["<?php\nreturn intdiv(1, 0) ? 'p'\n    : 'q';\n", 3],
    'a short ternary' => ["<?php\nreturn intdiv(1, 0)\n    ?: 'q';\n", 3],
    'a ??' => ["<?php\nreturn [intdiv(1, 0)][1]\n    ?? 'q';\n", 3],
    'a match' => ["<?php\nreturn match (intdiv(1, 0)) {\n    1 => 'a',\n    2 => 'b',\n};\n", 4],
    'what goes on past a match whose arm throws' => ["<?php\nreturn match (1) { 1 => intdiv(1, 0), default => 2 }\n    + 1;\n", 3],
]);

it('runs the probe of that line after the value is known, which stays a value, as the reference of a foreach takes it', function (): void {
    $source = <<<'PHP'
    <?php
    $items = null;
    $names = [];
    foreach ($items
        ?? ['a', 'b'] as &$item) {
        $item .= '!';
        $names[] = $item;
    }

    return [$names, 0 ? 'p'
        : 'q', match (2) {
            1 => 'a',
            2 => 'b',
        }];
    PHP . "\n";
    [$code, $probes] = instrumentCode($source);
    Hits::$current['t'] = [];

    expect(runInstrumented($code))->toBe([['a!', 'b!'], 'q', 'b']);

    foreach ([5, 11, 13] as $line) {
        $lineProbe = array_find_key($probes, static fn (Probe $probe): bool => $probe->line === $line && ! $probe->isBranch);

        expect(Hits::$current['t'])->toHaveKey($lineProbe);
    }
});

it('closes the probe of that line outside the probes of the node around it that close there too', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    $f = fn () => $a
        ? 'p'
        : 'q';
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$f = fn () => {o1}{a}$a
        ? {o3}'p'{c}
        : {o4}'q'{c}{z2}{c};
    PHP . "\n"));
});

it('leaves that line alone in an assignment a statement only runs, in a ternary that is a statement and in the subject of a match, not in a destructuring', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    $a = $b = $c
        ? 'c'
        : 'd';
    $e
        ? f()
        : g();
    $h = $i
        ?? 'i';
    $j = match ($k
        ?: 'k') {
        default => 1,
    };
    [$l] = $m
        ?: [1];
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$a = $b = $c
        ? {o5}'c'{c}
        : {o6}'d'{c};
    {p1}$e
        ? {o7}f(){c}
        : {o8}g(){c};
    {p2}$h = $i
        ?? {o9}'i'{c};
    {p3}$j = match ($k
        ?: {o11}'k'{c}) {
        default => {o10}1{c},
    };
    {p4}[$l] = {a}$m
        ?: {o13}[1]{c}{z12};
    PHP . "\n"));
});

it('leaves that line alone in a `??=` a statement only runs, which assigns on the line of its variable', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    $a ??= $c
        ? 'c'
        : 'd';
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$a ??= {o1}$c
        ? {o2}'c'{c}
        : {o3}'d'{c}{c};
    PHP . "\n"));
});

it('wraps match arms and the conditions PHP compares on a line of their own', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $label = match ($status) {
        1, 2 => 'low',
        $limit => 'limit',
        Status::Active => 'active',
        default => 'other',
    };
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$label = match ($status) {
        {o1}1{c}, {o2}2{c} => {o3}'low'{c},
        {r4:$status,$limit} => ({w4:$limit} ? null : null) ?? ( {o5}'limit'{c}),
        {o6}Status::Active{c} => {o7}'active'{c},
        default => {o8}'other'{c},
    };
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 3, 3),
            2 => new Probe(3, false, '{main}', 3, 3),
            3 => new Probe(3, true, '{main}', 3, 3),
            4 => new Probe(4, false, '{main}', 4, 4),
            5 => new Probe(4, true, '{main}', 4, 4),
            6 => new Probe(5, false, '{main}', 5, 5),
            7 => new Probe(5, true, '{main}', 5, 5),
            8 => new Probe(6, true, '{main}', 6, 6),
        ]);
});

it('leaves alone every condition of a match PHP makes a jump table of, operands included', function (): void {
    [$code] = instrumentCode(<<<'PHP_WRAP'
    <?php
    $label = match ($status) {
        -1
            => 'negative',
        1, 'a' . 'b', PHP_INT_MAX => 'folded',
        2 * 3, __LINE__, Status::class => 'more',
        PHP_INT_SIZE > 4
            ? 8
            : 4 => 'size',
        default => 'other',
    };
    PHP_WRAP . "\n");

    expect($code)->toBe(expected(<<<'PHP_WRAP'
    <?php
    {p0}$label = match ($status) {
        -1
            => {o1}'negative'{c},
        1, 'a' . 'b', PHP_INT_MAX => {o2}'folded'{c},
        2 * 3, __LINE__, Status::class => {o3}'more'{c},
        PHP_INT_SIZE > 4
            ? 8
            : 4 => {o4}'size'{c},
        default => {o5}'other'{c},
    };
    PHP_WRAP . "\n"));
});

it('probes the match conditions PHP compares on a line of their own: literals without a jump table, and every one from what ends the folding on', function (): void {
    [$code] = instrumentCode(<<<'PHP_WRAP'
    <?php
    $label = match ($status) {
        -1, 1 => 'a',
        Status::Active => 'b',
        -2, 2 * 3 => 'c',
        default => 'd',
    };
    $flag = match ($value) {
        true => 'yes',
        -1 => 'no',
        default => 'other',
    };
    $single = match ($value) {
        'active' => 'yes',
        default => 'no',
    };
    PHP_WRAP . "\n");

    expect($code)->toBe(expected(<<<'PHP_WRAP'
    <?php
    {p0}$label = match ($status) {
        -1, {o3}1{c} => {o4}'a'{c},
        {o5}Status::Active{c} => {o6}'b'{c},
        {o7}-2{c}, {o8}2 * 3{c} => {o9}'c'{c},
        default => {o10}'d'{c},
    };
    {p1}$flag = match ($value) {
        true => {o11}'yes'{c},
        {o12}-1{c} => {o13}'no'{c},
        default => {o14}'other'{c},
    };
    {p2}$single = match ($value) {
        {o15}'active'{c} => {o16}'yes'{c},
        default => {o17}'no'{c},
    };
    PHP_WRAP . "\n"));
});

it('probes the literal a folded ternary of a match condition comes down to, on its own line', function (): void {
    [$code] = instrumentCode(<<<'PHP_WRAP'
    <?php
    $label = match ($value) {
        PHP_INT_SIZE > 4
            ? 8
            : 4 => 'size',
        $other => 'other',
    };
    PHP_WRAP . "\n");

    expect($code)->toBe(expected(<<<'PHP_WRAP'
    <?php
    {p0}$label = match ($value) {
        PHP_INT_SIZE > 4
            ? {o1}8{c}
            : 4 => {o2}'size'{c},
        {r3:$value,$other} => ({w3:$other} ? null : null) ?? ( {o4}'other'{c}),
    };
    PHP_WRAP . "\n"));
});

it('folds the self:: constants of a class in its methods, not in another class, a closure or a trait', function (): void {
    [$code] = instrumentCode(<<<'PHP_WRAP'
    <?php
    class Rates
    {
        const LOW = 1;

        public function rate($value)
        {
            $inner = new class {
                public function rate($value)
                {
                    return match ($value) {
                        self::LOW => 'low',
                        -1 => 'none',
                    };
                }
            };

            return [match ($value) {
                self::LOW => 'low',
                -1 => 'none',
            }, fn () => match ($value) {
                self::LOW => 'low',
                -1 => 'none',
            }];
        }
    }
    trait Rated
    {
        const LOW = 1;

        public function rate($value)
        {
            return match ($value) {
                self::LOW => 'low',
                -1 => 'none',
            };
        }
    }
    PHP_WRAP . "\n");

    expect($code)->toBe(expected(<<<'PHP_WRAP'
    <?php
    class Rates
    {
        const LOW = 1;

        public function rate($value)
        {
            {p0}$inner = new class {
                public function rate($value)
                {
                    {p2}return {a}match ($value) {
                        {o4}self::LOW{c} => {o5}'low'{c},
                        {o6}-1{c} => {o7}'none'{c},
                    }{z3};
                }
            };

            {p1}return {a}[{a}{a}match ($value) {
                self::LOW => {o11}'low'{c},
                -1 => {o12}'none'{c},
            }{z8}{z9}, fn () => {o13}{a}match ($value) {
                {o15}self::LOW{c} => {o16}'low'{c},
                {o17}-1{c} => {o18}'none'{c},
            }{z14}{c}]{z10};
        }
    }
    trait Rated
    {
        const LOW = 1;

        public function rate($value)
        {
            {p19}return {a}match ($value) {
                {o21}self::LOW{c} => {o22}'low'{c},
                {o23}-1{c} => {o24}'none'{c},
            }{z20};
        }
    }
    PHP_WRAP . "\n"));
});

it('folds the constants of the classes declared before that PHP binds while compiling the file', function (): void {
    [$code] = instrumentCode(<<<'PHP_WRAP'
    <?php
    namespace App;

    class Rates { const LOW = 1; }
    class Child extends Rates { const HIGH = 2; }
    class Orphan extends Unknown { const LOW = 1; }
    class Contract implements Shape { const LOW = 1; }
    class Traited { use Helpers; const LOW = 1; }
    interface Limits { const LOW = 1; }
    interface Wider extends Limits { const LOW = 1; }
    enum Level: int { const LOW = 1; }
    trait Helpers { const LOW = 1; }
    if ($ready) {
        class Hidden { const LOW = 1; }
    }
    switch ($value) {
        case Rates::LOW:
        case Child::LOW:
        case Child::HIGH:
        case Limits::LOW:
        case -1:
            break;
    }
    switch ($value) {
        case Orphan::LOW:
        case Contract::LOW:
            break;
    }
    switch ($value) {
        case Traited::LOW:
        case Wider::LOW:
            break;
    }
    switch ($value) {
        case Level::LOW:
        case Helpers::LOW:
            break;
    }
    switch ($value) {
        case Hidden::LOW:
            break;
    }
    PHP_WRAP . "\n");

    expect($code)->toBe(expected(<<<'PHP_WRAP'
    <?php
    namespace App;

    class Rates { const LOW = 1; }
    class Child extends Rates { const HIGH = 2; }
    class Orphan extends Unknown { const LOW = 1; }
    class Contract implements Shape { const LOW = 1; }
    class Traited { use Helpers; const LOW = 1; }
    interface Limits { const LOW = 1; }
    interface Wider extends Limits { const LOW = 1; }
    enum Level: int { const LOW = 1; }
    trait Helpers { const LOW = 1; }
    {p0}if ($ready) {{p6}
        class Hidden { const LOW = 1; }
    }
    {p1}switch ($value) {
        case Rates::LOW:
        case Child::LOW:
        case Child::HIGH:
        case Limits::LOW:
        case -1:
            {p7}break;
    }
    {p2}switch ($value) {
        case {o8}Orphan::LOW{c}:
        case {o9}Contract::LOW{c}:
            {p10}break;
    }
    {p3}switch ($value) {
        case {o11}Traited::LOW{c}:
        case {o12}Wider::LOW{c}:
            {p13}break;
    }
    {p4}switch ($value) {
        case {o14}Level::LOW{c}:
        case {o15}Helpers::LOW{c}:
            {p16}break;
    }
    {p5}switch ($value) {
        case {o17}Hidden::LOW{c}:
            {p18}break;
    }
    PHP_WRAP . "\n"));
});

it('folds the magic constants PHP gives a value where the code is, and tells a name from an empty one', function (string $code, string $case): void {
    expect(firstCaseOf($code))->toBe($case);
})->with([
    'the class in a method' => ["<?php\nclass A { function f(\$x) { " . switchOn('__CLASS__') . ' } }', '__CLASS__'],
    'the class in a trait, which names the class that uses it' => ["<?php\ntrait T { function f(\$x) { " . switchOn('__CLASS__') . ' } }', '«__CLASS__»'],
    'the class in a closure of a trait' => ["<?php\ntrait T { function f() { return function (\$x) { " . switchOn('__CLASS__') . ' }; } }', '«__CLASS__»'],
    'the class in a closure of a class' => ["<?php\nclass A { function f() { return function (\$x) { " . switchOn("__CLASS__ ? 'a' : 'b'") . ' }; } }', "__CLASS__ ? «'a'» : 'b'"],
    'no class in a function' => ["<?php\nfunction f(\$x) { " . switchOn("__CLASS__ ? 'a' : 'b'") . ' }', "__CLASS__ ? 'a' : «'b'»"],
    'no class in a function a method declares' => ["<?php\nclass A { function f() { function g(\$x) { " . switchOn("__CLASS__ ? 'a' : 'b'") . ' } } }', "__CLASS__ ? 'a' : «'b'»"],
    'the function at the top of the file' => ["<?php\n" . switchOn("__FUNCTION__ ? 'a' : 'b'"), "__FUNCTION__ ? 'a' : «'b'»"],
    'the function in a closure' => ["<?php\n\$f = function (\$x) { " . switchOn("__FUNCTION__ ? 'a' : 'b'") . ' };', "__FUNCTION__ ? «'a'» : 'b'"],
    'the method at the top of the file' => ["<?php\n" . switchOn("__METHOD__ ? 'a' : 'b'"), "__METHOD__ ? 'a' : «'b'»"],
    'the method in a function' => ["<?php\nfunction f(\$x) { " . switchOn("__METHOD__ ? 'a' : 'b'") . ' }', "__METHOD__ ? «'a'» : 'b'"],
    'no method right in a class' => ["<?php\nclass A { const M = __METHOD__ ? FOO : 'b'; function f(\$x) { " . switchOn('self::M') . ' } }', 'self::M'],
    'no method right in a class a function declares' => ["<?php\nfunction f() { return new class { const M = __METHOD__ ? FOO : 'b'; function f(\$x) { " . switchOn('self::M') . ' } }; }', 'self::M'],
    'the method right in a class a method declares' => ["<?php\nclass O { function m() { return new class { const M = __METHOD__ ? 'a' : FOO; function f(\$x) { " . switchOn('self::M') . ' } }; } }', 'self::M'],
    'the property in a hook' => ["<?php\nclass A { public int \$p { get { " . switchOn("__PROPERTY__ ? 'a' : 'b'") . ' return 1; } } }', "__PROPERTY__ ? «'a'» : 'b'"],
    'no property in a method' => ["<?php\nclass A { function f(\$x) { " . switchOn("__PROPERTY__ ? 'a' : 'b'") . ' } }', "__PROPERTY__ ? 'a' : «'b'»"],
    'the trait in a trait' => ["<?php\ntrait T { function f(\$x) { " . switchOn("__TRAIT__ ? 'a' : 'b'") . ' } }', "__TRAIT__ ? «'a'» : 'b'"],
    'no trait in a class' => ["<?php\nclass A { function f(\$x) { " . switchOn("__TRAIT__ ? 'a' : 'b'") . ' } }', "__TRAIT__ ? 'a' : «'b'»"],
    'the namespace' => ["<?php\nnamespace App;\n" . switchOn("__NAMESPACE__ ? 'a' : 'b'"), "__NAMESPACE__ ? «'a'» : 'b'"],
    'the global namespace' => ["<?php\n" . switchOn("__NAMESPACE__ ? 'a' : 'b'"), "__NAMESPACE__ ? 'a' : «'b'»"],
    'the file' => ["<?php\n" . switchOn("__FILE__ ? 'a' : 'b'"), "'/project/src/File.php' ? «'a'» : 'b'"],
    'the directory' => ["<?php\n" . switchOn("__DIR__ ? 'a' : 'b'"), "'/project/src' ? «'a'» : 'b'"],
    'the file, by its path' => ["<?php\n" . switchOn("__FILE__ === '/project/src/File.php' ? 'a' : 'b'"), "'/project/src/File.php' === '/project/src/File.php' ? «'a'» : 'b'"],
    'the directory, by its path' => ["<?php\n" . switchOn("__DIR__ === '/project/src' ? 'a' : 'b'"), "'/project/src' === '/project/src' ? «'a'» : 'b'"],
]);

/**
 * A switch on `$x` whose first case compares a name of where the code is to a value, and that case
 * as Sonda probes it when they are equal.
 *
 * @return list<string>
 */
function comparingCase(string $name, string $value): array
{
    $condition = "{$name} === " . var_export($value, true) . " ? 'a' : 'b'";
    $parts = [];
    $parts[] = switchOn($condition);
    $parts[] = str_replace("? 'a'", "? «'a'»", $condition);

    return $parts;
}

it('folds the names of where the code is to the values PHP gives them', function (string $code, string $case): void {
    expect(firstCaseOf($code))->toBe($case);
})->with(function (): array {
    $cases = [];
    $cases['the namespace'] = ['namespace App;', '__NAMESPACE__', 'App', ''];
    $cases['the global namespace'] = ['', '__NAMESPACE__', '', ''];
    $cases['the class in a method'] = ['namespace App;', '__CLASS__', 'App\\A', 'class A { function f($x) { %s } }'];
    $cases['the class in a closure of a method'] = ['', '__CLASS__', 'A', 'class A { function f() { return function ($x) { %s }; } }'];
    $cases['an anonymous class'] = ['', '__CLASS__', 'class@anonymous', '$a = new class { function f($x) { %s } };'];
    $cases['the trait'] = ['namespace App;', '__TRAIT__', 'App\\T', 'trait T { function f($x) { %s } }'];
    $cases['a function of a namespace'] = ['namespace App;', '__FUNCTION__', 'App\\f', 'function f($x) { %s }'];
    $cases['the method of a function'] = ['namespace App;', '__METHOD__', 'App\\f', 'function f($x) { %s }'];
    $cases['a method'] = ['namespace App;', '__FUNCTION__', 'f', 'class A { function f($x) { %s } }'];
    $cases['the method of a method'] = ['namespace App;', '__METHOD__', 'App\\A::f', 'class A { function f($x) { %s } }'];
    $cases['a hook'] = ['', '__FUNCTION__', '$p::get', 'class A { public int $p { get { %s return 1; } } }'];
    $cases['the method of a hook'] = ['', '__METHOD__', 'A::$p::get', 'class A { public int $p { get { %s return 1; } } }'];
    $cases['the property of a hook'] = ['', '__PROPERTY__', 'p', 'class A { public int $p { get { %s return 1; } } }'];
    $cases['the property of a promoted hook'] = ['', '__PROPERTY__', 'q', 'class A { function __construct(public int $q { set { %s } }) {} }'];
    $cases['a closure of the file'] = ['', '__FUNCTION__', '{closure:/project/src/File.php:2}', '$f = function ($x) { %s };'];
    $cases['the method of a closure'] = ['', '__METHOD__', '{closure:/project/src/File.php:2}', '$f = function ($x) { %s };'];
    $cases['a closure of a function'] = ['namespace App;', '__FUNCTION__', '{closure:App\\f():3}', 'function f() { return function ($x) { %s }; }'];
    $cases['a closure of a method'] = ['namespace App;', '__FUNCTION__', '{closure:App\\A::f():3}', 'class A { function f() { return function ($x) { %s }; } }'];
    $cases['a closure of a closure'] = ['', '__FUNCTION__', '{closure:{closure:/project/src/File.php:2}:3}', "\$f = function () {\nreturn function (\$x) { %s }; };"];
    $cases['a closure of an arrow function'] = ['', '__FUNCTION__', '{closure:{closure:/project/src/File.php:2}:3}', "\$f = fn () =>\nfunction (\$x) { %s };"];
    $cases['a closure on the line of its keyword'] = ['', '__FUNCTION__', '{closure:/project/src/File.php:3}', "\$f = static\nfunction (\$x) { %s };"];
    $cases['self'] = ['namespace App;', 'self::class', 'App\\A', 'class A { function f($x) { %s } }'];
    $cases['parent'] = ['namespace App; use Lib\\Base;', 'parent::class', 'Lib\\Base', 'class A extends Base { function f($x) { %s } }'];
    $data = [];

    foreach ($cases as $description => [$prelude, $name, $value, $around]) {
        [$switch, $case] = comparingCase($name, $value);
        $code = $around === '' ? $switch : str_replace('%s', $switch, $around);
        $data[$description] = ["<?php\n" . ($prelude === '' ? '' : $prelude . "\n") . $code, $case];
    }

    return $data;
});

it('folds self::class and parent::class where PHP knows the class, as for its constants', function (string $code, string $case): void {
    expect(firstCaseOf($code))->toBe($case);
})->with([
    'self in a method' => ["<?php\nclass A { function f(\$x) { " . switchOn("self::class ? 'a' : 'b'") . ' } }', "self::class ? «'a'» : 'b'"],
    'self out of a class' => ["<?php\nfunction f(\$x) { " . switchOn('self::class') . ' }', '«self::class»'],
    'self in an anonymous class' => ["<?php\n\$a = new class { function f(\$x) { " . switchOn('self::class') . ' } };', 'self::class'],
    'self in a closure' => ["<?php\nclass A { function f() { return function (\$x) { " . switchOn('self::class') . ' }; } }', '«self::class»'],
    'self in a trait' => ["<?php\ntrait T { function f(\$x) { " . switchOn('self::class') . ' } }', '«self::class»'],
    'parent in a method' => ["<?php\nclass A extends B { function f(\$x) { " . switchOn("parent::class ? 'a' : 'b'") . ' } }', "parent::class ? «'a'» : 'b'"],
    'parent of a class without one' => ["<?php\nclass A { function f(\$x) { " . switchOn('parent::class') . ' } }', '«parent::class»'],
    'parent in a closure' => ["<?php\nclass A extends B { function f() { return function (\$x) { " . switchOn('parent::class') . ' }; } }', '«parent::class»'],
]);

it('folds a constant and a class by the name their imports give them, and not a deprecated constant of PHP', function (string $code, string $case): void {
    expect(firstCaseOf($code))->toBe($case);
})->with([
    'a constant imported' => ["<?php\nnamespace App;\nuse const E_WARNING;\n" . switchOn('E_WARNING'), 'E_WARNING'],
    'a constant imported by an alias' => ["<?php\nnamespace App;\nuse const PHP_INT_MAX as BIG;\n" . switchOn("BIG ? 'a' : 'b'"), "BIG ? «'a'» : 'b'"],
    'a constant a namespace makes PHP look up at run time' => ["<?php\nnamespace App;\n" . switchOn('E_WARNING'), '«E_WARNING»'],
    'a class imported by an alias' => ["<?php\nnamespace App;\nuse App\\Kinds as K;\nclass Kinds { const A = 'a'; }\n" . switchOn('K::A'), 'K::A'],
    'a class of the namespace' => ["<?php\nnamespace App;\nclass Kinds { const A = 'a'; }\n" . switchOn('Kinds::A'), 'Kinds::A'],
    'a class of another namespace by the same name' => ["<?php\nnamespace App;\nuse Other\\Kinds;\nclass Kinds2 { const A = 'a'; }\n" . switchOn('Kinds::A'), '«Kinds::A»'],
    'a deprecated constant of PHP' => ["<?php\n" . switchOn('E_STRICT'), '«E_STRICT»'],
]);

it('folds by name the public constants of a class declared before, and by self:: its own, but no deprecated one', function (string $code, string $case): void {
    expect(firstCaseOf($code))->toBe($case);
})->with([
    'a public constant' => ["<?php\nclass A { public const X = 'x'; }\n" . switchOn('A::X'), 'A::X'],
    'a private constant' => ["<?php\nclass A { private const X = 'x'; }\n" . switchOn('A::X'), '«A::X»'],
    'a protected constant' => ["<?php\nclass A { protected const X = 'x'; }\n" . switchOn('A::X'), '«A::X»'],
    'a private constant a child does not inherit' => ["<?php\nclass A { private const X = 'x'; }\nclass B extends A {}\n" . switchOn('B::X'), '«B::X»'],
    'a deprecated constant' => ["<?php\nclass A { #[\\Deprecated] const X = 'x'; }\n" . switchOn('A::X'), '«A::X»'],
    'a private constant by self::' => ["<?php\nclass A { private const X = 'x'; function f(\$x) { " . switchOn('self::X') . ' } }', 'self::X'],
    'a constant by self:: that one before it in its declaration folds' => ["<?php\nclass A { const X = 'x', Y = self::X . 'y'; function f(\$x) { " . switchOn('self::Y') . ' } }', 'self::Y'],
    'a deprecated constant by self::' => ["<?php\nclass A { #[\\Deprecated] const X = 'x'; function f(\$x) { " . switchOn('self::X') . ' } }', '«self::X»'],
]);

it('keeps the constants of an anonymous class a closure makes, which its methods fold, though its own declarations do not', function (): void {
    expect(firstCaseOf("<?php\n\$make = function () { return new class { const A = 'a'; const B = 'b'; function f(\$x) { " . switchOn('self::A') . ' } }; };'))->toBe('self::A')
        ->and(firstCaseOf("<?php\n\$make = function () { return new class { const A = 'a'; const C = self::A; function f(\$x) { " . switchOn('self::C') . ' } }; };'))->toBe('«self::C»');
});

it('leaves to the run a constant a class declares again over one it inherits, though PHP folded that one', function (): void {
    expect(firstCaseOf("<?php\nclass A { const Y = 'y'; }\nclass B extends A { const Y = FOO; }\n" . switchOn('B::Y')))->toBe('«B::Y»')
        ->and(firstCaseOf("<?php\nclass A { const Y = 'y'; }\nclass B extends A { const Z = FOO; }\n" . switchOn('B::Y')))->toBe('B::Y');
});

it('folds the constants of a class declared before in a file without a namespace', function (): void {
    [$code] = instrumentCode(<<<'PHP_WRAP'
    <?php
    class Rates { const LOW = 1; }
    switch ($value) {
        case Rates::LOW:
        case Later::LOW:
            break;
    }
    class Later { const LOW = 1; }
    PHP_WRAP . "\n");

    expect($code)->toBe(expected(<<<'PHP_WRAP'
    <?php
    class Rates { const LOW = 1; }
    {p0}switch ($value) {
        case Rates::LOW:
        case {o1}Later::LOW{c}:
            {p2}break;
    }
    class Later { const LOW = 1; }
    PHP_WRAP . "\n"));
});

it('probes every match condition after one that runs code, which PHP compares on its own line, and the literals before it', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    $label = match ($status) {
        -1, 1 => 'before',
        $limit => 'limit',
        -2, 2, 'x' . 'y' => 'after',
    };
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$label = match ($status) {
        -1, {o1}1{c} => {o2}'before'{c},
        {r3:$status,$limit} => ({w3:$limit} ? null : null) ?? ( {o4}'limit'{c}),
        {o5}-2{c}, {o6}2{c}, {o7}'x' . 'y'{c} => {o8}'after'{c},
    };
    PHP . "\n"));
});

it('probes right after a match gives its value the lines past it where the expression around it goes on', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $x = match ($a) { 1 => 1, default => 2 }
        + 1;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$x = {a}match ($a) { {o2}1{c} => {o3}1{c}, default => {o4}2{c} }{z1}
        + 1;
    PHP . "\n"))
        ->and($probes[1])->toEqual(new Probe(3, false, '{main}', 3, 3));
});

it('leaves out of the lines past a match those of the code around the function it is the body of', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    $f = g(fn () => match ($a) { 1 => 1, default => 2 },
        $b);
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$f = g(fn () => {o1}{o2}match ($a) { {o3}1{c} => {o4}1{c}, default => {o5}2{c} }{c}{c},
        $b);
    PHP . "\n"));
});

it('leaves out of the lines past a match those inside nested functions, and of operands evaluated on some paths', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    return g(match ($a) { 1 => 1, default => 2 },
        function () {
            return 1;
        },
        $c);
    $y = match ($a) { 1 => 1, default => 2 }
        && $b;
    match ($a) { 1 => 1, default => 2 };
    PHP . "\n");

    expect($probes[4])->toEqual(new Probe(3, false, '{main}', 3, 3, [6]))
        ->and($probes[5])->toEqual(new Probe(5, false, '{main}', 5, 5))
        ->and(instrumentCode("<?php\nreturn \$c ? g(match (\$a) { 1 => 1, default => 2 },\n    \$a) : 0;\n")[1][5])->toEqual(new Probe(3, false, '{main}', 3, 3))
        ->and($code)->toContain(expected("{p1}\$y = {o11}match (\$a)"))
        ->and($code)->toContain(expected("{p2}match (\$a) { {o15}1{c} => {o16}1{c}, default => {o17}2{c} };"));
});

it('probes the line a match ends on where a part of the expression around it starts after the match, not another part', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    echo match ($a) {
        1 => 'one',
        default => 'other',
    } . 'x';
    $y = match ($a) {
        1 => true,
        default => false,
    } && $b;
    $z = match ($a) {
        1 => 'one',
        default => 'other',
    }
        . 'x';
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}echo {a}match ($a) {
        {o4}1{c} => {o5}'one'{c},
        default => {o6}'other'{c},
    }{z3} . 'x';
    {p1}$y = {o8}match ($a) {
        {o9}1{c} => {o10}true{c},
        default => {o11}false{c},
    }{c} && {o7}$b{c};
    {p2}$z = {a}match ($a) {
        {o13}1{c} => {o14}'one'{c},
        default => {o15}'other'{c},
    }{z12}
        . 'x';
    PHP . "\n"))
        ->and($probes[3])->toEqual(new Probe(5, false, '{main}', 5, 5))
        ->and($probes[12])->toEqual(new Probe(14, false, '{main}', 14, 14));
});

it('takes no line of the subject of a match on lines of its own for a line past it', function (): void {
    [$code] = instrumentCode("<?php\nreturn match (\n    \$a\n) {\n    1 => 'x',\n    default => 'y',\n};\n");

    expect($code)->toBe(expected("<?php\n{p0}return {o1}match (\n    \$a\n) {\n    {o2}1{c} => {o3}'x'{c},\n    default => {o4}'y'{c},\n}{c};\n"));
});

it('probes the lines past a match of the expressions an echo goes on with', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    echo match ($a) {
        1 => 'one',
        default => 'other',
    }, "\n";
    echo match ($a) { 1 => 'one', default => 'other' }
        , 'z';
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}echo {a}{o2}match ($a) {
        {o4}1{c} => {o5}'one'{c},
        default => {o6}'other'{c},
    }{c}{z3}, "\n";
    {p1}echo {a}{o7}match ($a) { {o9}1{c} => {o10}'one'{c}, default => {o11}'other'{c} }{c}{z8}
        , 'z';
    PHP . "\n"))
        ->and($probes[3])->toEqual(new Probe(5, false, '{main}', 5, 5))
        ->and($probes[8])->toEqual(new Probe(7, false, '{main}', 7, 7));
});

it('probes the line past a match where a nested function ends after the code around it, and runs that probe only once that code gives its value', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $a = 0;
    return implode('', [match ($a) {
        0 => 'zero',
        default => 'other',
    }, intdiv(1, $a), function () {
    }
    ]);
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$a = 0;
    {p1}return {a}implode('', [{a}{o2}match ($a) {
        {o5}0{c} => {o6}'zero'{c},
        default => {o7}'other'{c},
    }{c}{z3}, intdiv(1, $a), function () {
    {p8}}
    ]){z4};
    PHP . "\n"))
        ->and($probes[3])->toEqual(new Probe(6, false, '{main}', 6, 6))
        ->and($probes[4])->toEqual(new Probe(7, false, '{main}', 7, 7))
        ->and(static fn (): mixed => runInstrumented($code))->toThrow(DivisionByZeroError::class)
        ->and(Hits::$current['t'])->toHaveKey(3)
        ->and(Hits::$current['t'])->not->toHaveKey(4);
});

it('probes those lines right after the match where the code around it must stay a variable or a reference, or gives no value back', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    foreach ($lists[match ($a) { 1 => 'one', default => 'other' }][fn () => 1
        ] as &$value) {
    }
    foreach ($lists[match ($a) { 1 => 'one', default => 'other' }][fn () => 1
        ] as $value) {
    }
    foreach ($items as $map[match ($a) { 1 => 'one', default => 'other' }][fn () => 1
        ]) {
    }
    unset($map[match ($a) { 1 => 'one', default => 'other' }][fn () => 1
        ]);
    return $map[match ($a) { 1 => 'one', default => 'other' }][fn () => 1
        ];
    function &reference(array &$map, $a)
    {
        return $map[match ($a) { 1 => 'one', default => 'other' }][fn () => 1
            ];
    }
    function value(array $map, $a)
    {
        static $first = [match ($a) { 1 => 'one', default => 'other' }, fn () => 1
            ];

        return $map[match ($a) { 1 => 'one', default => 'other' }][fn () => 1
            ];
    }
    $reference = fn &(array &$map) => $map[match ($a) { 1 => 'one', default => 'other' }][fn () => 1
        ];
    $value = fn (array $map) => $map[match ($a) { 1 => 'one', default => 'other' }][fn () => 1
        ];
    function generate($a)
    {
        yield [match ($a) { 1 => 'one', default => 'other' }, fn () => 1
            ];
        yield from [match ($a) { 1 => 'one', default => 'other' }, fn () => 1
            ];
    }
    echo match ($a) { 1 => 'one', default => 'other' }, implode('', ['x', fn () => 1
        ]);
    echo 'x', implode('', [match ($a) { 1 => 'one', default => 'other' }, fn () => 1
        ]);
    throw new Exception(match ($a) { 1 => 'one', default => 'other' }, fn () => 1
        );
    exit([match ($a) { 1 => 'one', default => 'other' }, fn () => 1
        ]);
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}foreach ($lists[{a}{o12}match ($a) { {o14}1{c} => {o15}'one'{c}, default => {o16}'other'{c} }{c}{z13}][fn () => {o17}1{c}
        ] as &$value) {
    {p11}}
    {p1}foreach ({a}$lists[{o19}match ($a) { {o21}1{c} => {o22}'one'{c}, default => {o23}'other'{c} }{c}][fn () => {o24}1{c}
        ]{z20} as $value) {
    {p18}}
    {p2}foreach ($items as $map[{a}{o26}match ($a) { {o28}1{c} => {o29}'one'{c}, default => {o30}'other'{c} }{c}{z27}][fn () => {o31}1{c}
        ]) {
    {p25}}
    {p3}unset($map[{a}{o32}match ($a) { {o34}1{c} => {o35}'one'{c}, default => {o36}'other'{c} }{c}{z33}][fn () => {o37}1{c}
        ]);
    {p4}return {a}$map[{o38}match ($a) { {o40}1{c} => {o41}'one'{c}, default => {o42}'other'{c} }{c}][fn () => {o43}1{c}
        ]{z39};
    function &reference(array &$map, $a)
    {
        {p44}return $map[{a}{o45}match ($a) { {o47}1{c} => {o48}'one'{c}, default => {o49}'other'{c} }{c}{z46}][fn () => {o50}1{c}
            ];
    }
    function value(array $map, $a)
    {
        {p51}static $first = {o53}[{a}{o54}match ($a) { {o56}1{c} => {o57}'one'{c}, default => {o58}'other'{c} }{c}{z55}, fn () => {o59}1{c}
            ]{c};

        {p52}return {a}$map[{o60}match ($a) { {o62}1{c} => {o63}'one'{c}, default => {o64}'other'{c} }{c}][fn () => {o65}1{c}
            ]{z61};
    }
    {p5}$reference = @function &(array &$map) use ($a) { {p66} return  $map[{a}{o67}match ($a) { {o69}1{c} => {o70}'one'{c}, default => {o71}'other'{c} }{c}{z68}][fn () => {o72}1{c}
        ]; };
    {p6}$value = fn (array $map) => {o73}{a}$map[{o74}match ($a) { {o76}1{c} => {o77}'one'{c}, default => {o78}'other'{c} }{c}][fn () => {o79}1{c}
        ]{z75}{c};
    function generate($a)
    {
        {p80}yield [{a}{o82}match ($a) { {o84}1{c} => {o85}'one'{c}, default => {o86}'other'{c} }{c}{z83}, fn () => {o87}1{c}
            ];
        {p81}yield from [{a}{o88}match ($a) { {o90}1{c} => {o91}'one'{c}, default => {o92}'other'{c} }{c}{z89}, fn () => {o93}1{c}
            ];
    }
    {p7}echo {o94}match ($a) { {o96}1{c} => {o97}'one'{c}, default => {o98}'other'{c} }{c}, {a}implode('', ['x', fn () => {o99}1{c}
        ]){z95};
    {p8}echo 'x', {a}implode('', [{o100}match ($a) { {o102}1{c} => {o103}'one'{c}, default => {o104}'other'{c} }{c}, fn () => {o105}1{c}
        ]){z101};
    {p9}throw new Exception({a}{o106}match ($a) { {o108}1{c} => {o109}'one'{c}, default => {o110}'other'{c} }{c}{z107}, fn () => {o111}1{c}
        );
    {p10}exit([{a}{o112}match ($a) { {o114}1{c} => {o115}'one'{c}, default => {o116}'other'{c} }{c}{z113}, fn () => {o117}1{c}
        ]);
    PHP . "\n"));
});

it('wraps the code around a match outside the edits the code makes at its start or end, inside those of its statement', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    if ($o?->f(match ($a) { 1 => 'one', default => 'other' }, function () {
    })) {
    }
    return g(match ($a) { 1 => 'one', default => 'other' }, function () {
    })
        && $b;
    return g(match ($a) { 1 => 'one', default => 'other' }, function () {
    })
        ?? 'z';
    PHP . "\n", strict: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}if ({a}\Sonda\Hits::nullsafe('f', 5, 6, $o)?->f({o7}match ($a) { {o9}1{c} => {o10}'one'{c}, default => {o11}'other'{c} }{c}, function () {
    {p12}}){z8}) {
    {p3}} else { {p4} }
    {p1}return {a}{a}{s15:false}g({o16}match ($a) { {o18}1{c} => {o19}'one'{c}, default => {o20}'other'{c} }{c}, function () {
    {p21}}))
        && {o14}$b{c}{z13}{z17};
    {p2}return {a}{a}g({o24}match ($a) { {o26}1{c} => {o27}'one'{c}, default => {o28}'other'{c} }{c}, function () {
    {p29}})
        ?? {o23}'z'{c}{z22}{z25};
    PHP . "\n"));
});

it('probes no line past a match where only a part PHP compiles no code for starts: the class an instanceof names, a literal an assignment writes', function (string $source, int $line): void {
    [, $probes] = instrumentCode($source);
    $lines = array_merge(...array_map(static fn (Probe $probe): array => $probe->lines(), array_values($probes)));

    expect($lines)->not->toContain($line);
})->with([
    // php -p: `INSTANCEOF` and `RETURN` on the line of `default => ...`; `ASSIGN_DIM` on the line of the key, the 5 in its `OP_DATA`.
    'the class of an instanceof on the line the match ends' => ["<?php\nreturn match (\$a) {\n    1 => new A(),\n    default => new B(),\n} instanceof A;\n", 5],
    'the class of an instanceof past a match on a line' => ["<?php\nreturn match (\$a) { 1 => new A(), default => new B() }\n    instanceof A;\n", 3],
    'the class of an instanceof past the match' => ["<?php\nreturn match (\$a) {\n    1 => new A(),\n    default => new B(),\n}\n    instanceof A;\n", 6],
    'a literal assigned to an element a match picks' => ["<?php\n\$list[match (\$a) { 1 => 'one', default => 'other' }\n    ] = 5;\n", 3],
    'a literal compound-assigned to an element a match picks' => ["<?php\n\$list[match (\$a) { 1 => 'one', default => 'other' }\n    ] .= 'x';\n", 3],
    'a literal assigned to a variable variable a match names' => ["<?php\n\${match (\$a) { 1 => 'one', default => 'other' }} =\n    'x';\n", 3],
]);

it('probes the line of a literal ??= assigns to a variable past a match only as the right side of ??=, which PHP evaluates on some paths', function (): void {
    // php -p: `COALESCE`, then `ASSIGN V6 string("x")` on the line of the variable, which `??=` reads first.
    [, $probes] = instrumentCode("<?php\n\${match (\$a) { 1 => 'one', default => 'other' }} ??=\n    'x';\n");
    $probesOfTheLine = array_filter($probes, static fn (Probe $probe): bool => in_array(3, $probe->lines(), true));

    expect($probesOfTheLine)->toEqual([1 => new Probe(3, true, '{main}', 3, 3)]);
});

it('probes the line past a match where a compound assignment to a variable takes a literal, which it computes there', function (string $source, int $line): void {
    // php -p: `ASSIGN_OP (CONCAT) V7 string("x")` on the line of `'x'`, after the variable the match names.
    [, $probes] = instrumentCode($source);
    $lines = array_merge(...array_map(static fn (Probe $probe): array => $probe->lines(), array_values($probes)));

    expect($lines)->toContain($line);
})->with([
    'a variable variable' => ["<?php\n\${match (\$a) {\n    1 => 'one',\n    default => 'two',\n}} .=\n    'x';\n", 6],
    'a variable variable on a line' => ["<?php\n\${match (\$a) { 1 => 'one', default => 'two' }} .=\n    'x';\n", 3],
]);

it('probes the line past a match where an assignment computes its value, where an operation takes a literal, and where instanceof reads a class from a value', function (): void {
    // php -p: `INIT_FCALL_BY_NAME` and `DO_FCALL` on the line of `g()`, `CONCAT` on the line of `'x'`, `FETCH_CLASS` and `INSTANCEOF` on the line of `$class`.
    [, $probes] = instrumentCode("<?php\n\$list[match (\$a) { 1 => 'one', default => 'other' }\n    ] = g();\necho match (\$a) { 1 => 'one', default => 'other' }\n    . 'x';\necho match (\$a) { 1 => 'one', default => 'other' }\n    instanceof\n    \$class;\n");
    $lines = array_merge(...array_map(static fn (Probe $probe): array => $probe->lines(), array_values($probes)));

    expect($lines)->toContain(3)->toContain(5)->toContain(8);
});

it('probes no line past a match that holds only closing parentheses or brackets, where PHP compiles nothing', function (string $source): void {
    [, $probes] = instrumentCode($source);
    $lines = array_merge(...array_map(static fn (Probe $probe): array => $probe->lines(), array_values($probes)));

    expect($lines)->not->toContain(3);
})->with([
    'a call' => ["<?php\nreturn g(\$list[match (\$a) { 1 => 'one', default => 'other' }]\n    );\n"],
    'a method call' => ["<?php\nreturn \$o->m(\$list[match (\$a) { 1 => 'one', default => 'other' }]\n    );\n"],
    'a new' => ["<?php\nreturn new A(\$list[match (\$a) { 1 => 'one', default => 'other' }]\n    );\n"],
    'an array' => ["<?php\nreturn [\$list[match (\$a) { 1 => 'one', default => 'other' }]\n    ];\n"],
    'an element' => ["<?php\nreturn \$list[match (\$a) { 1 => 'one', default => 'other' }\n    ];\n"],
    'an isset' => ["<?php\nreturn isset(\$list[match (\$a) { 1 => 'one', default => 'other' }]\n    );\n"],
    'an empty' => ["<?php\nreturn empty(\$list[match (\$a) { 1 => 'one', default => 'other' }]\n    );\n"],
    'an unset' => ["<?php\nunset(\$list[match (\$a) { 1 => 'one', default => 'other' }]\n    );\n"],
    'a throw' => ["<?php\nthrow new Exception(match (\$a) { 1 => 'one', default => 'other' }\n    );\n"],
    'a yield' => ["<?php\nfunction g(\$a) { yield [match (\$a) { 1 => 'one', default => 'other' }\n    ];\n}\n"],
    'the array of a foreach' => ["<?php\nforeach (\$lists[match (\$a) { 1 => 'one', default => 'other' }\n    ] as &\$value) {\n}\n"],
    'the target of a foreach' => ["<?php\nforeach (\$items as \$map[match (\$a) { 1 => 'one', default => 'other' }\n    ]) {\n}\n"],
    'an argument by reference' => ["<?php\nsort(\$lists[match (\$a) { 1 => 'one', default => 'other' }\n    ]);\n"],
]);

it('probes the line past a match where a nested closure ends, and the one of the token after an arrow function, where PHP compiles the code after it', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    echo g(match ($a) { 1 => 'one', default => 'other' }, function () {
        return 'f';
    }
    );
    echo g(match ($a) { 1 => 'one', default => 'other' }, fn () =>
        'f'
    );
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}echo {a}g({o2}match ($a) { {o4}1{c} => {o5}'one'{c}, default => {o6}'other'{c} }{c}, function () {
        {p7}return 'f';
    }
    ){z3};
    {p1}echo {a}g({o8}match ($a) { {o10}1{c} => {o11}'one'{c}, default => {o12}'other'{c} }{c}, fn () =>
        {o13}'f'{c}
    ){z9};
    PHP . "\n"))
        ->and($probes[3])->toEqual(new Probe(4, false, '{main}', 4, 4))
        ->and($probes[9])->toEqual(new Probe(8, false, '{main}', 8, 8));
});

it('probes a line where a nested function ends past a match once, with the part that starts there, and leaves out one the match ends on and the body of a nested class', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    echo g(match ($a) { 1 => 'one', default => 'other' }, function () {
    }, $b, function () {
    }
    );
    echo g(function () {
    }, match ($a) { 1 => 'one', default => 'other' }, $b
    );
    echo g(match ($a) { 1 => 'one', default => 'other' }, new class {
        public function v() { return 1; }
    }, $b);
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}echo {a}g({a}{o3}match ($a) { {o6}1{c} => {o7}'one'{c}, default => {o8}'other'{c} }{c}{z4}, function () {
    {p9}}, $b, function () {
    {p10}}
    ){z5};
    {p1}echo g(function () {
    {p11}}, {o12}match ($a) { {o13}1{c} => {o14}'one'{c}, default => {o15}'other'{c} }{c}, $b
    );
    {p2}echo g({a}{o16}match ($a) { {o18}1{c} => {o19}'one'{c}, default => {o20}'other'{c} }{c}{z17}, new class {
        public function v() { {p21}return 1; }
    }, $b);
    PHP . "\n"))
        ->and($probes[4])->toEqual(new Probe(3, false, '{main}', 3, 3))
        ->and($probes[5])->toEqual(new Probe(4, false, '{main}', 4, 4))
        ->and($probes[17])->toEqual(new Probe(11, false, '{main}', 11, 11));
});

it('keeps a foreach by reference over an element a match picks working on the array itself', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    $lists = ['one' => [1, 2], 'other' => [3]];
    $a = 1;
    foreach ($lists[match ($a) { 1 => 'one', default => 'other' }
        ] as &$value) {
        $value++;
    }

    return $lists;
    PHP . "\n");

    expect(runInstrumented($code))->toBe(['one' => [2, 3], 'other' => [3]]);
});

it('marks the line of the last arm of a match without a default arm whenever the match gives a value, where what uses its value is compiled right after it', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    echo match ($status) {
        Status::Active => 'success',
        Status::Suspended => 'danger',
    };
    $none = match ($value) {};
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}echo {a}match ($status) {
        {o3}Status::Active{c} => {o4}'success'{c},
        {o5}Status::Suspended{c} => {o6}'danger'{c},
    }{z2};
    {p1}$none = match ($value) {};
    PHP . "\n"))
        ->and($probes)->toEqual([
            // php -p: nothing on line 2, the comparisons on the lines of the arms; `JMP` on line 6, the match without arms.
            0 => new Probe(null, false, '{main}', 0, 0),
            1 => new Probe(6, false, '{main}', 0, 0),
            2 => new Probe(4, false, '{main}', 4, 4),
            3 => new Probe(3, false, '{main}', 3, 3),
            4 => new Probe(3, true, '{main}', 3, 3),
            5 => new Probe(4, false, '{main}', 4, 4),
            6 => new Probe(4, true, '{main}', 4, 4),
        ]);
});

it('compares the arms of a match with the variable it is on as it stands then, which an arm may change: the probe of the last arm goes before the match', function (): void {
    $source = <<<'PHP'
    <?php
    $changed = static function (): string {
        $x = 1;

        return match ($x) {
            $x++ => 'changed',
            default => 'kept',
        };
    };
    $byReference = static function (&$x): string {
        return match ($x) {
            $x++ => 'post',
            default => 'other',
        };
    };
    $value = 1;

    echo $changed(), ' ', $byReference($value), $value;
    PHP . "\n";
    [$code, $probes] = instrumentCode($source);
    ob_start();
    eval('?>' . $source);
    $original = (string) ob_get_clean();

    expect($original)->toBe('kept other2')
        ->and(outputOfInstrumented($code))->toBe($original)
        ->and($code)->toContain(expected("return {o6}match (\$x) {"))
        ->and($probes[6])->toEqual(new Probe(7, false, '{closure}', 7, 7));
});

it('keeps the line of the last arm, and the line a ternary ends on, where a pipe takes the value on its left: PHP sends it as an argument on that line', function (): void {
    // php -p: `L0005 SEND_VAL T1 1` and `L0005 ECHO V2` on the line of `: 'y'`, the call on the line of `|>`.
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    echo match ($a) {
        1 => 'one',
        default => 'other',
    }
        |> strtoupper(...);
    echo ($a
        ? 'x'
        : 'y')
        |> strtoupper(...);
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}echo {a}{o2}match ($a) {
        {o4}1{c} => {o5}'one'{c},
        default => {o6}'other'{c},
    }{c}{z3}
        |> strtoupper(...);
    {p1}echo ({a}$a
        ? {o8}'x'{c}
        : {o9}'y'{c}{z7})
        |> strtoupper(...);
    PHP . "\n"))
        ->and($probes[2])->toEqual(new Probe(4, false, '{main}', 4, 4))
        ->and($probes[7])->toEqual(new Probe(9, false, '{main}', 9, 9));
})->skip(PHP_VERSION_ID < 80500, 'PHP has the pipe operator from 8.5 on');

it('leaves the line of the last arm and the one a ternary ends on to their own code where PHP compiles another operand or the write after the value', function (string $source): void {
    [, $probes] = instrumentCode($source);
    $lineProbes = array_filter($probes, static fn (Probe $probe): bool => ! $probe->isBranch && $probe->line === 4);

    expect($lineProbes)->toBe([]);
})->with([
    // php -p: the ASSIGN on the line of the variable, the ASSIGN_DIM_OP and ASSIGN_OBJ_OP on that of the element or property.
    'an assignment returned' => ["<?php\nreturn \$x = match (\$a) {\n    1 => 'one',\n    default => 'other',\n};\n"],
    'an assignment passed' => ["<?php\nreturn g(\$x = match (\$a) {\n    1 => 'one',\n    default => 'other',\n});\n"],
    'an assignment as a condition' => ["<?php\nif (\$x = match (\$a) {\n    1 => 'one',\n    default => 'other',\n}) {\n}\n"],
    'an assignment in an array' => ["<?php\nreturn [\$x = match (\$a) {\n    1 => 'one',\n    default => 'other',\n}, 'k'];\n"],
    'a ternary assigned and returned' => ["<?php\nreturn \$x = \$a\n    ? 'x'\n    : 'y';\n"],
    'a ??= returned' => ["<?php\nreturn \$x ??= match (\$a) {\n    1 => 'one',\n    default => 'other',\n};\n"],
    'a compound assignment to an element' => ["<?php\n\$list['k'] .= match (\$a) {\n    1 => 'one',\n    default => 'other',\n};\n"],
    'a compound assignment to a property' => ["<?php\n\$o->p .= match (\$a) {\n    1 => 'one',\n    default => 'other',\n};\n"],
    'a ternary compound-assigned to an element' => ["<?php\n\$list['k'] .= \$a\n    ? 'x'\n    : 'y';\n"],
    // php -p: FETCH_DIM_R, FETCH_OBJ_R and INIT_METHOD_CALL on the line of the key or the name.
    'an element read by a key past it' => ["<?php\nreturn (match (\$a) {\n    1 => 'one',\n    default => 'other',\n})['k'];\n"],
    'an element of a ternary read by a key past it' => ["<?php\nreturn (\$a\n    ? ['k' => 'x']\n    : ['k' => 'y'])[\n    'k'];\n"],
    'a property past it' => ["<?php\nreturn (match (\$a) {\n    1 => 'one',\n    default => 'other',\n})\n    ->p;\n"],
    'a method past it' => ["<?php\nreturn (match (\$a) {\n    1 => 'one',\n    default => 'other',\n})\n    ->count();\n"],
    // php -p: INIT_ARRAY and YIELD on the line of the value, compiled after the key.
    'the key of an array item' => ["<?php\nreturn [match (\$a) {\n    1 => 'one',\n    default => 'other',\n} => 'x'];\n"],
    'the key of a yield' => ["<?php\nfunction g(\$a) { yield match (\$a) {\n    1 => 'one',\n    default => 'other',\n} => 'v'; }\n"],
    // php -p: `CASE` on the line of the first case, where the switch compares its subject first.
    'the subject of a switch with a case' => ["<?php\nswitch (match (\$a) {\n    1 => 'one',\n    default => 'other',\n}) {\n    case 'one':\n        break;\n}\n"],
    'the ternary subject of a switch with a case past it' => ["<?php\nswitch (\$a\n    ? 'x'\n    : 'y') {\n    default:\n    case\n        \$b:\n        break;\n}\n"],
    // php -p: `FETCH_CLASS` and `INSTANCEOF` on the line of the class, compiled after the value.
    'an instanceof of a class past it' => ["<?php\nreturn match (\$a) {\n    1 => new A(),\n    default => new B(),\n} instanceof\n    \$class;\n"],
    'a ternary instanceof of a class past it' => ["<?php\nreturn (\$a\n    ? new A()\n    : new B()) instanceof\n    \$o->class;\n"],
]);

it('keeps the line of the last arm where PHP compiles right after the value what uses it: a compound assignment to a variable, a `?->`, a key on that line', function (string $source): void {
    [, $probes] = instrumentCode($source);
    $lineProbes = array_filter($probes, static fn (Probe $probe): bool => ! $probe->isBranch && $probe->line === 4);

    expect($lineProbes)->not->toBe([]);
})->with([
    // php -p: ASSIGN_OP, JMP_NULL and FETCH_DIM_R on the line of `default => ...`.
    'a compound assignment to a variable' => ["<?php\n\$s .= match (\$a) {\n    1 => 'one',\n    default => 'other',\n};\n"],
    'a ?-> past it' => ["<?php\nreturn (match (\$a) {\n    1 => 'one',\n    default => 'other',\n})\n    ?->p;\n"],
    'an element read by a key on that line' => ["<?php\nreturn (match (\$a) {\n    1 => ['k' => 'one'],\n    default => ['k' => 'other'] })['k'];\n"],
    'the key of a destructured item' => ["<?php\n[match (\$a) {\n    1 => 'one',\n    default => 'other',\n} => \$x] = \$source;\n"],
    'the value of an array item' => ["<?php\nreturn ['k' => match (\$a) {\n    1 => 'one',\n    default => 'other',\n}];\n"],
    // php -p: the `JMP` to the default right after the subject; `CASE` on the line the subject ends, of a case PHP folds to a value.
    'the subject of a switch with only a default' => ["<?php\nswitch (match (\$a) {\n    1 => 'one',\n    default => 'other',\n}) {\n    default:\n        break;\n}\n"],
    'the ternary subject of a switch whose first case PHP folds' => ["<?php\nswitch (\$a\n    ? 8\n    : 4) {\n    case PHP_INT_SIZE:\n        break;\n}\n"],
    'the ternary subject of a switch whose first case is on that line' => ["<?php\nswitch (\$a\n    ? 'x'\n    : 'y') { case \$b:\n        break;\n}\n"],
    // php -p: `INSTANCEOF` right after the value, of a class on that line or of one by name, which PHP takes as a constant.
    'a ternary instanceof of a class on that line' => ["<?php\nreturn (\$a\n    ? new A()\n    : new B()) instanceof \$class;\n"],
    'an instanceof of a class by name past it' => ["<?php\nreturn match (\$a) {\n    1 => new A(),\n    default => new B(),\n} instanceof\n    A;\n"],
]);

it('leaves the line of the last arm, and the line a ternary or a `??` ends on, to their own code where what uses the value is compiled elsewhere', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    $color = match ($status) {
        1 => 'a',
        default => 'b',
    };
    match ($status) {
        1 => 'a',
        default => 'b',
    };
    $label = match ($status) {
        1 => 'a',
        default => 'b',
    }
        . 'x';
    $label = ($a
        ? 'x'
        : 'y')
        . 'z';
    $label = ($b
        ?? 'y')
        . 'z';
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$color = match ($status) {
        {o5}1{c} => {o6}'a'{c},
        default => {o7}'b'{c},
    };
    {p1}match ($status) {
        {o8}1{c} => {o9}'a'{c},
        default => {o10}'b'{c},
    };
    {p2}$label = {a}match ($status) {
        {o12}1{c} => {o13}'a'{c},
        default => {o14}'b'{c},
    }{z11}
        . 'x';
    {p3}$label = ($a
        ? {o15}'x'{c}
        : {o16}'y'{c})
        . 'z';
    {p4}$label = ($b
        ?? {o17}'y'{c})
        . 'z';
    PHP . "\n"));
});

it('keeps the line of the last arm, and the line a ternary or a `??` ends on, where what uses the value is compiled on it', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    return [match ($status) {
        1 => 'a',
        default => 'b' } . 'x', ($a
        ? 'x'
        : 'y') . 'z', ($b
        ?? 'y') . 'z', match ($status) {
        1 => 'a',
        default => 'b',
    }
        && $c];
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}return [{a}{o1}match ($status) {
        {o3}1{c} => {o4}'a'{c},
        default => {o5}'b'{c} }{c}{z2} . 'x', ({a}$a
        ? {o7}'x'{c}
        : {o8}'y'{c}{z6}) . 'z', ({a}$b
        ?? {o10}'y'{c}{z9}) . 'z', {a}{o13}match ($status) {
        {o14}1{c} => {o15}'a'{c},
        default => {o16}'b'{c},
    }{c}
        && {o12}$c{c}{z11}];
    PHP . "\n"));
});

it('marks the line a multi-line `&&` or `||` ends on whenever it gives a value, where PHP compiles what uses it: the jump of an if, a return', function (bool $strict): void {
    // php -p: `JMPZ_EX` on line 3, then `IS_SMALLER` and `BOOL` on line 4 and the `JMPZ` of the if there too; PCOV counts line 4 when the left operand decides alone.
    $source = <<<'PHP'
    <?php
    $between = static function ($value) {
        if ($value > 10
            && $value < 20) {
            return 'in';
        }

        return $value < 0
            || $value > 9;
    };

    return $between(2);
    PHP . "\n";
    [$code, $probes] = instrumentCode($source, $strict);
    Hits::$current['t'] = [];
    $result = runInstrumented($code);
    $hitLines = array_merge(...array_map(static fn (int $id): array => $probes[$id]->lines(), array_keys(Hits::$current['t'])));

    expect($result)->toBeFalse()
        ->and($probes)->toContainEqual(new Probe(4, false, '{closure}', 4, 4))
        ->toContainEqual(new Probe(9, false, '{closure}', 9, 9))
        ->and($hitLines)->toContain(4, 9)
        ->and($hitLines)->not->toContain(5);
})->with([
    'plain' => false,
    'strict' => true,
]);

it('counts a statement whose code all takes a heredoc or a nowdoc on the line its text starts, where PHP gives the literal', function (string $statement, int $line): void {
    // php -p: `RETURN string("ret")`, `ECHO`, `ASSIGN_OP`, `YIELD` on the line after the label.
    [, $probes] = instrumentCode("<?php\nfunction f(\$x, \$k) {\n    {$statement}\n}\n");

    expect($probes[0]->line)->toBe($line);
})->with([
    'a return' => ["return <<<EOT\n        ret\n        EOT;", 4],
    'a return of a value on the next line' => ["return\n        <<<EOT\n        ret\n        EOT;", 5],
    'an echo of a nowdoc' => ["echo <<<'EOT'\n        e\n        EOT;", 4],
    'an echo of heredocs only' => ["echo <<<EOT\n        d\n        EOT, <<<EOT\n        e\n        EOT;", 4],
    'a print' => ["print <<<EOT\n        p\n        EOT;", 4],
    'a yield' => ["yield <<<EOT\n        y\n        EOT;", 4],
    'a yield by a variable' => ["yield \$k => <<<EOT\n        y\n        EOT;", 4],
    'a yield by an operation PHP folds' => ["yield 1 + 1 => <<<EOT\n        y\n        EOT;", 4],
    'a yield by a negative number' => ["yield -1 => <<<EOT\n        y\n        EOT;", 4],
    'a yield by a concatenation of strings' => ["yield 'p' . 'q' => <<<EOT\n        y\n        EOT;", 4],
    'a yield by a constant of PHP' => ["yield PHP_INT_MAX => <<<EOT\n        y\n        EOT;", 4],
    'a yield by an array, whose elements PHP evaluates ahead' => ["yield [[1][0]] => <<<EOT\n        y\n        EOT;", 4],
    'a return of a cast, on the line of its operand' => ["return (string) <<<EOT\n        5\n        EOT;", 4],
    'a return of a negation PHP folds' => ["return -<<<EOT\n        7\n        EOT;", 4],
    'a return of a plus PHP folds' => ["return +<<<EOT\n        7\n        EOT;", 4],
    'a return of a bitwise not PHP folds' => ["return ~<<<EOT\n        7\n        EOT;", 4],
    'an echo of a not' => ["echo !<<<EOT\n        n\n        EOT;", 4],
    'an echo of a print' => ["echo print <<<EOT\n        p\n        EOT;", 4],
    'a return of a print' => ["return print <<<EOT\n        p\n        EOT;", 4],
    'a return of operators over operators' => ["return -(int) <<<EOT\n        7\n        EOT;", 4],
    'a return of a silenced heredoc: `BEGIN_SILENCE` on the line of the text' => ["return @<<<EOT\n        s\n        EOT;", 4],
    'an echo of a silenced heredoc' => ["echo @<<<EOT\n        s\n        EOT;", 4],
    'a return of an array PHP folds, on the line of its first value' => ["return [<<<EOT\n        a\n        EOT, 2];", 4],
    'a return of an array PHP folds in an array PHP folds' => ["return [[-<<<EOT\n        7\n        EOT]];", 4],
    'a compound assignment of text on two lines' => ["\$x .= <<<EOT\n        one\n        two\n        EOT;", 4],
    'an empty heredoc' => ["\$x .= <<<EOT\n        EOT;", 4],
    'a compound assignment to a variable named by a literal, which PHP compiles as the variable' => ["\${'x'} .= <<<EOT\n        v\n        EOT;", 4],
    'a compound assignment to a variable named by literals the parser concatenates' => ["\${'x' . 1 . 2.5} .= <<<EOT\n        v\n        EOT;", 4],
]);

it('leaves alone the operands of an array PHP folds while compiling it as code, which give no code, and probes those of one it builds', function (): void {
    // php -p: `RETURN array(...)` and `YIELD string("b") array(...)`, no JMPZ: the ternary is folded with the array.
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    function f($x) {
        yield [1 ? 2 : 3] => <<<X
            b
            X;
        yield [true ?: 3, null ?? 4, [1 && 2]];
        yield [$x ? 2 : 3];
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    function f($x) {
        {p0}yield [1 ? 2 : 3] => <<<X
            b
            X;
        {p1}yield [true ?: 3, null ?? 4, [1 && 2]];
        {p2}yield [$x ? {o3}2{c} : {o4}3{c}];
    }
    PHP . "\n"))
        ->and($probes)->toHaveCount(5);
});

it('counts a statement PHP compiles to no code on no line, and one that gives code on its own', function (string $statement, ?int $line): void {
    // php -p: no opcode for a variable of the function, nor for a value PHP folds; `CAST`, `FETCH_CONSTANT`, `INIT_ARRAY`, `FETCH_THIS` and the like for the rest.
    [, $probes] = instrumentCode("<?php\nfunction f(\$c) {\n    {$statement}\n    return \$c;\n}\n");

    expect($probes[0]->line)->toBe($line);
})->with([
    'a variable of the function' => ['$c;', null],
    'an array PHP folds' => ['[1, 2];', null],
    'a negative number' => ['-1;', null],
    'a constant of PHP' => ['PHP_INT_MAX;', null],
    'an operation PHP folds' => ['1 + 1;', null],
    'a literal' => ["'y';", null],
    'a cast, which PHP compiles as code' => ['(int) $c;', 3],
    'a constant of the user' => ['LIMIT;', 3],
    'an array PHP builds' => ['[$c];', 3],
    '`$this`, which PHP fetches' => ['$this;', 3],
    'a superglobal' => ['$GLOBALS;', 3],
    'a variable variable' => ['$$c;', 3],
]);

it('counts a `(void)` cast over what PHP compiles to no code on no line', function (string $statement, ?int $line): void {
    [, $probes] = instrumentCode("<?php\nfunction f(\$c) {\n    {$statement}\n    return \$c;\n}\n");

    expect($probes[0]->line)->toBe($line);
})->with([
    'a literal' => ['(void) 1;', null],
    'a variable of the function' => ['(void) $c;', null],
    'a heredoc' => ["(void) <<<X\n        text\n        X;", null],
    'a call' => ['(void) f($c);', 3],
])->skip(PHP_VERSION_ID < 80500, 'PHP parses `(void)` from 8.5 on');

it('counts on the line of the keyword a statement whose code does not all take a heredoc or a nowdoc', function (string $statement): void {
    [, $probes] = instrumentCode("<?php\nfunction f(\$x, \$k) {\n    {$statement}\n}\n");

    expect($probes[0]->line)->toBe(3);
})->with([
    'an assignment, on the line of its variable' => ["\$x = <<<EOT\n        v\n        EOT;"],
    'a ??=, which reads the variable first' => ["\$x ??= <<<EOT\n        v\n        EOT;"],
    'a compound assignment to a variable variable, which PHP fetches first' => ["\$\$x .= <<<EOT\n        v\n        EOT;"],
    'a compound assignment to a variable named by an operation' => ["\${\$x . 'w'} .= <<<EOT\n        v\n        EOT;"],
    'a compound assignment to a superglobal, which PHP fetches first' => ["\$_SERVER .= <<<EOT\n        v\n        EOT;"],
    'a compound assignment to a superglobal named by a literal' => ["\${'_SER' . 'VER'} .= <<<EOT\n        v\n        EOT;"],
    'a compound assignment to `$this` named by a literal, which PHP fetches' => ["\${'this'} .= <<<EOT\n        v\n        EOT;"],
    'a compound assignment to a variable named by a literal and a constant' => ["\${'x' . PHP_EOL} .= <<<EOT\n        v\n        EOT;"],
    'a compound assignment to a variable named by a constant and a literal' => ["\${PHP_EOL . 'x'} .= <<<EOT\n        v\n        EOT;"],
    'an interpolation' => ["return <<<EOT\n        {\$x}\n        EOT;"],
    'an echo of more than heredocs' => ["echo <<<EOT\n        c\n        EOT, \$x;"],
    'a yield by a call' => ["yield f() => <<<EOT\n        y\n        EOT;"],
    'a yield by a constant of the user' => ["yield LIMIT => <<<EOT\n        y\n        EOT;"],
    'a yield by an element of an array, which PHP reads as code' => ["yield [1, 2][0] => <<<EOT\n        y\n        EOT;"],
    'a yield by a cast, which PHP casts as code' => ["yield (int) '3' => <<<EOT\n        y\n        EOT;"],
    'a yield by a ternary, which PHP compiles as code' => ["yield true ? 'a' : 'b' => <<<EOT\n        y\n        EOT;"],
    'a yield by a `??`, which PHP compiles as code' => ["yield null ?? 'n' => <<<EOT\n        y\n        EOT;"],
    'a yield by an operation that throws' => ["yield 1 % 0 => <<<EOT\n        y\n        EOT;"],
    'a cast of a heredoc in an operation' => ["return (int) <<<EOT\n        r\n        EOT . \$x;"],
    'a heredoc in an operation' => ["return <<<EOT\n        r\n        EOT . \$x;"],
    'an array PHP folds whose first value is no heredoc' => ["return [1, <<<EOT\n        a\n        EOT];"],
    'an array PHP does not fold' => ["return [<<<EOT\n        a\n        EOT, \$x];"],
    'an empty array' => ['return [];'],
]);

it('counts a statement on the line PHP compiles its first code, none where that code has a line of its own', function (string $statement, ?int $line): void {
    // PCOV: no data for the line of the keyword alone, which php-code-coverage would show with inline HTML that ends on it.
    [, $probes] = instrumentCode("<?php\nfunction f(\$x, \$k) {\n    {$statement}\n}\n");

    expect($probes[0]->line)->toBe($line);
})->with([
    'a return of a literal on the next line' => ["return\n        'r';", 4],
    'a return of an operation on the next line' => ["return\n        \$x\n        . \$k;", 4],
    'an echo of a value on the next line' => ["echo\n        \$x;", 4],
    'a print of a value on the next line' => ["print\n        \$x;", 4],
    'an operator before its operand on the next line' => ["return !\n        f(\$x, \$k);", 4],
    'an unset of a variable on the next line' => ["unset(\n        \$x\n    );", 4],
    'a global on the next line' => ["global\n        \$g;", 4],
    'a static variable on the next line' => ["static\n        \$s;", 4],
    'a while whose condition is on a later line' => ["while (\n        \$x--\n    ) {\n        echo 1;\n    }", null],
    'a while' => ["while (\$x--) {\n        echo 1;\n    }", 3],
    'a foreach whose array is on a later line' => ["foreach (\n        \$x as \$k\n    ) {\n        echo 1;\n    }", null],
    'a for whose condition is on a later line' => ["for (;\n        \$x--;\n    ) {\n        echo 1;\n    }", null],
    'a for without conditions' => ["for (;;) {\n        break;\n    }", 3],
    'a throw of a value on a later line' => ["throw\n        new Exception();", null],
    'a throw' => ["throw new Exception(\n        'a');", 3],
    'a switch on a variable, compared by its cases' => ["switch (\$x) {\n        case 1:\n            echo 1;\n    }", null],
    'a switch on a value, compared by its case past the default' => ["switch (true) {\n        default:\n            echo 1;\n        case \$x:\n            echo 2;\n    }", null],
    'a switch on code of its own' => ["switch (\$x + 1) {\n        case 1:\n            echo 1;\n    }", 3],
    'a switch on code on a later line' => ["switch (\n        \$x + 1) {\n        case 1:\n            echo 1;\n    }", null],
    'a switch on a variable with a default alone' => ["switch (\$x) {\n        default:\n            echo 1;\n    }", 3],
    'a switch without cases' => ["switch (\$x) {\n    }", 3],
    'a do whose first statement is on a later line' => ["do {\n        echo 1;\n    } while (\$x--);", null],
    'a do whose first statement is on its line' => ["do { echo 1;\n    } while (\$x--);", 3],
    'a do whose first statement gives no code' => ["do { \$x;\n        echo 1;\n    } while (\$x--);", null],
    'a do whose body holds no code' => ["do {\n    } while (\$x--);", null],
    'a do whose first statement has no line of its own there' => ["do { while (\n        \$x--) {\n            echo 1;\n        }\n    } while (\$k--);", null],
    'a try whose first statement is on a later line' => ["try {\n        echo 1;\n    } catch (Exception) {\n    }", null],
    'a try whose first statement is on its line' => ["try { echo 1;\n    } catch (Exception) {\n    }", 3],
    'a try whose first statement gives no code' => ["try { \$x;\n        echo 1;\n    } catch (Exception) {\n    }", null],
    'a try whose body holds no code, which jumps past its catches' => ["try {\n    } catch (Exception) {\n    }", 3],
    'a try whose first statement has no line of its own there' => ["try { while (\n        \$x--) {\n            echo 1;\n        }\n    } catch (Exception) {\n    }", null],
]);

it('gives an arrow function that returns a heredoc or a nowdoc no line past its text, where PHP ends the function with a `RETURN null` that never runs', function (string $body): void {
    // php -p: `RETURN string("select 1")` on line 3, `RETURN null` on line 4.
    [, $probes] = instrumentCode("<?php\n\$query = fn () => {$body}\n    select 1\n    SQL;\n");

    expect($probes[1])->toEqual(new Probe(3, true, '{closure}', 2, 4, [2, 3]));
})->with([
    'a nowdoc' => ["<<<'SQL'"],
    'a cast of a heredoc' => ['(string) <<<SQL'],
]);

it('gives an arrow function whose expression ends with a heredoc or a nowdoc no line past its text, which PHP compiles what takes it over before', function (string $body, string $closing): void {
    // PCOV: the line of the closing label not executed, where only the `RETURN null` the function ends with is.
    [, $probes] = instrumentCode("<?php\n\$query = fn (\$v) => {$body}<<<SQL\n    select 1\n    SQL{$closing};\n");
    [, $byReference] = instrumentCode("<?php\n\$query = fn &(array &\$v) => {$body}<<<SQL\n    select 1\n    SQL{$closing};\n");
    $lines = static fn (Probe $probe): array => array_values(array_unique($probe->lines()));

    expect($lines($probes[1]))->not->toContain(4)
        ->and($lines($byReference[1]))->not->toContain(4);
})->with([
    'a concatenation' => ['$v . ', ''],
    'a `??`' => ['$v ?? ', ''],
    'a `&&`' => ['$v && ', ''],
    'an assignment' => ['$v = ', ''],
    'a compound assignment' => ['$v .= ', ''],
    'a key' => ['$v[', ']'],
    'the name of a property' => ['$v->{', '}'],
    'the name of a property by `?->`' => ['$v?->{', '}'],
    'the last item of an array' => ['[1, ', ']'],
    'an array in the last item of an array' => ['[$v, [', ']]'],
    'a spread array' => ['[...$v, ...[', ']]'],
    'a negation of an operation' => ['-($v . ', ')'],
    'a plus over an operation' => ['+($v . ', ')'],
    'a not over an operation' => ['!($v . ', ')'],
    'a bitwise not over an operation' => ['~($v . ', ')'],
    'a print' => ['print $v . ', ''],
    'a silenced heredoc' => ['@', ''],
]);

it('gives a short hook the lines its expression runs on whenever it does, without those of the operands evaluated on some paths, as a list', function (): void {
    [, $probes] = instrumentCode("<?php\nclass A {\n    public int \$x {\n        get => g(\$this->c\n            ? 1\n            : 2,\n            \$this->d);\n    }\n}\n");

    expect($probes[0])->toEqual(new Probe(4, true, '{hook}', 4, 7, [4, 7]));
});

it('keeps every line of an arrow function that ends with an empty array, which ends with no heredoc', function (): void {
    [, $probes] = instrumentCode("<?php\n\$empty = fn () => [\n];\n");

    expect($probes[1]->lines())->toContain(3);
});

it('keeps the line of the closing label of a heredoc or a nowdoc an arrow function ends with where PHP compiles code on it: a call, a ternary, what comes after', function (string $body, string $closing): void {
    [, $probes] = instrumentCode("<?php\n\$query = fn (\$v) => {$body}<<<SQL\n    select 1\n    SQL{$closing};\n");

    expect($probes[1]->lines())->toContain(4);
})->with([
    'a call' => ['strtoupper(', ')'],
    'a short ternary' => ['$v ?: ', ''],
    'a ternary' => ["\$v ? 'a' : ", ''],
    'a key with a value after it' => ['[', ' => $v]'],
    'a read after the key' => ['$v[', '][0]'],
    'a concatenation of literals, which the parser of PHP folds to a value on the line it ends' => ["'p' . ", ''],
    'a value concatenated with such a concatenation' => ["\$v . ('p' . ", ')'],
]);

it('marks the line the text of a heredoc or a nowdoc starts where it ends a match, a ternary or a `??`: PHP gives the value there, and what uses it', function (string $value, int $line): void {
    // php -p: `QM_ASSIGN string("other")`, then the `RETURN` of the value, on the line of the text.
    [, $probes] = instrumentCode("<?php\nfunction f(\$v) {\n    return {$value};\n}\n");

    // The line before the text holds the label, the one after the closing one: no code.
    expect($probes)->toContainEqual(new Probe($line, false, 'f', $line, $line))
        ->not->toContainEqual(new Probe($line - 1, false, 'f', $line - 1, $line - 1))
        ->not->toContainEqual(new Probe($line + 1, false, 'f', $line + 1, $line + 1));
})->with([
    'the last arm of a match' => ["match (\$v) {\n        1 => 'one',\n        default => <<<TXT\n            other\n            TXT,\n    }", 6],
    'a ternary' => ["\$v ? 'a' : <<<TXT\n        other\n        TXT", 4],
    'a `??`' => ["\$v ?? <<<TXT\n        other\n        TXT", 4],
    'a `??` of a negation' => ["\$v ?? -<<<TXT\n        7\n        TXT", 4],
]);

it('counts a condition that takes a heredoc on the line its text starts, and the line past a match where a compound assignment takes one', function (): void {
    // php -p: `ASSIGN_OP (CONCAT) CV0($x) string("a")` and the JMPZ on the line of `a`, the ASSIGN_OP after the match on the line of `c`.
    [, $probes] = instrumentCode("<?php\nif (\$x .= <<<EOT\n    a\n    EOT) {\n    echo 1;\n}\n\${match (\$a) {\n    1 => 'v',\n    default => 'w',\n}} .=\n    <<<EOT\n    c\n    EOT;\n");
    $lines = array_merge(...array_map(static fn (Probe $probe): array => $probe->lines(), array_values($probes)));

    expect($probes[0]->line)->toBe(3)
        ->and($lines)->toContain(12)
        ->and($lines)->not->toContain(11);
});

it('replaces __FILE__ and __DIR__ with the original paths', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $file = __FILE__;
    $dir = __DIR__;
    $path = $base ?? __DIR__;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$file = '/project/src/File.php';
    {p1}$dir = '/project/src';
    {p2}$path = $base ?? {o3}'/project/src'{c};
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
            2 => new Probe(4, false, '{main}', 0, 0),
            3 => new Probe(4, true, '{main}', 4, 4),
        ]);
});

it('replaces __FILE__ and __DIR__ in constant expressions too, without probing them', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    const ROOT = __DIR__ . '/root';
    #[Attribute(__FILE__)]
    class Settings
    {
        private const string CONFIG = __DIR__ . '/config';

        public string $file = __FILE__;

        public function __construct(public string $base = __DIR__)
        {
        }
    }
    enum Source: string
    {
        case Here = __FILE__;
    }
    function load(string $path = __DIR__ . '/load')
    {
        static $base = __DIR__;
        static $computed = strtolower(__FILE__);
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    const ROOT = '/project/src' . '/root';
    #[Attribute('/project/src/File.php')]
    class Settings
    {
        private const string CONFIG = '/project/src' . '/config';

        public string $file = '/project/src/File.php';

        public function __construct(public string $base = '/project/src')
        {
        {p0}}
    }
    enum Source: string
    {
        case Here = '/project/src/File.php';
    }
    function load(string $path = '/project/src' . '/load')
    {
        {p1}static $base = '/project/src';
        {p2}static $computed = strtolower('/project/src/File.php');
    }
    PHP . "\n"))
        ->and($probes)->toHaveCount(3);
});

it('gives __FILE__ and __DIR__ the original paths in a constant expression when the copy runs elsewhere', function (): void {
    $source = <<<'PHP'
    <?php
    return new class {
        private const string CONFIG = __DIR__ . '/config';

        public string $file = __FILE__;

        public function paths(string $directory = __DIR__): array
        {
            static $base = __DIR__;

            return [self::CONFIG, $this->file, $directory, $base];
        }
    };
    PHP . "\n";
    [$code] = instrumentCode($source, path: '/original/src/Paths.php');
    $copy = TemporaryDirectory::create() . '/Paths.php';
    file_put_contents($copy, withRunnableProbes($code));

    expect((require $copy)->paths())->toBe(['/original/src/config', '/original/src/Paths.php', '/original/src', '/original/src']);
});

it('binds a local reference in fast mode, except in arrow functions and declaration-only bodies', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    function total(array $items): int
    {
        $sum = 0;
        foreach ($items as $item) {
            $sum += $item ?: 0;
        }
        $double = fn (int $value): int => $value * 2;

        return $double($sum);
    }
    function onlyDeclarations(): void
    {
        function inner(): void
        {
            echo 1;
        }
    }
    $top = 1;
    PHP . "\n", fast: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    function total(array $items): int
    {{ref}
        {l1}$sum = 0;
        {l2}foreach ($items as $item) {
            {l5}$sum += $item ?: {L6}0{c};
        }
        {l3}$double = fn (int $value): int => {o7}$value * 2{c};

        {l4}return $double($sum);
    }
    function onlyDeclarations(): void
    {
        function inner(): void
        {{ref}
            {l9}echo 1;
        }
    {p8}}
    {p0}$top = 1;
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(19, false, '{main}', 0, 0),
            1 => new Probe(4, true, 'total', 4, 10),
            2 => new Probe(5, false, 'total', 0, 0),
            3 => new Probe(8, false, 'total', 0, 0),
            4 => new Probe(10, false, 'total', 0, 0),
            5 => new Probe(6, true, 'total', 6, 6),
            6 => new Probe(6, true, 'total', 6, 6),
            7 => new Probe(8, true, '{closure}', 8, 8, [8]),
            8 => new Probe(18, true, 'onlyDeclarations', 18, 18),
            9 => new Probe(16, true, 'inner', 16, 16),
        ]);
});
it('probes executable statements of a namespace', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    namespace App;

    $ready = true;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    namespace App;

    {p0}$ready = true;
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(4, false, '{main}', 0, 0),
        ]);
});

it('returns to the enclosing class and function after nested ones', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    class Report
    {
        public function build(): int
        {
            $helper = new class {
                public function run(): int
                {
                    return 1;
                }
            };
            $format = function (): string {
                return 'x';
            };

            return $helper->run() ?: 0;
        }

        public function name(): string
        {
            return 'report';
        }
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    class Report
    {
        public function build(): int
        {
            {p0}$helper = new class {
                public function run(): int
                {
                    {p3}return 1;
                }
            };
            {p1}$format = function (): string {
                {p4}return 'x';
            };

            {p2}return $helper->run() ?: {o5}0{c};
        }

        public function name(): string
        {
            {p6}return 'report';
        }
    }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(6, true, 'Report->build', 6, 16),
            1 => new Probe(12, false, 'Report->build', 0, 0),
            2 => new Probe(16, false, 'Report->build', 0, 0),
            3 => new Probe(9, true, 'class@anonymous->run', 9, 9),
            4 => new Probe(13, true, '{closure}', 13, 13),
            5 => new Probe(16, true, 'Report->build', 16, 16),
            6 => new Probe(21, true, 'Report->name', 21, 21),
        ]);
});

it('keeps using the local reference after a nested arrow function', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    function pick(array $items): int
    {
        $first = fn (array $list): int => $list[0];

        return $first($items) ?: 0;
    }
    PHP . "\n", fast: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    function pick(array $items): int
    {{ref}
        {l0}$first = fn (array $list): int => {o2}$list[0]{c};

        {l1}return $first($items) ?: {L3}0{c};
    }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(4, true, 'pick', 4, 6),
            1 => new Probe(6, false, 'pick', 0, 0),
            2 => new Probe(4, true, '{closure}', 4, 4, [4]),
            3 => new Probe(6, true, 'pick', 6, 6),
        ]);
});

it('leaves enum case values untouched', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    enum Size: int
    {
        case Large = 1 ?: 2;
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    enum Size: int
    {
        case Large = 1 ?: 2;
    }
    PHP . "\n"))
        ->and($probes)->toEqual([
        ]);
});

it('leaves the lines of a nested closure out of an arrow function', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $build = fn (array $row): array => [
        'format' => function ($value) {
            return $value;
        },
        'total' => 1,
    ];
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$build = fn (array $row): array => {o1}[
        'format' => function ($value) {
            {p2}return $value;
        },
        'total' => 1,
    ]{c};
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(2, true, '{closure}', 2, 7, [2, 3, 6, 7]),
            2 => new Probe(4, true, '{closure}', 4, 4),
        ]);
});

it('closes inner wrappers before outer ones at the same offset', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $value = $a ?? $b ?? $c;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$value = $a ?? {o1}$b ?? {o2}$c{c}{c};
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(2, true, '{main}', 2, 2),
            2 => new Probe(2, true, '{main}', 2, 2),
        ]);
});

it('closes the braces and the else of an unbraced body that a closing tag ends before that tag', function (string $source, string $output): void {
    foreach ([false, true] as $strict) {
        [$code] = instrumentCode($source, $strict);

        expect(outputOfInstrumented($code))->toBe($output);
    }
})->with([
    'if' => ['<?php $a = true; if ($a) echo 1 ?>' . "\n<p>x</p>", '1<p>x</p>'],
    'if not taken' => ['<?php $a = false; if ($a) echo 1 ?>' . "\n<p>x</p>", '<p>x</p>'],
    'elseif' => ['<?php $a = false; if ($a) echo 1; elseif (! $a) echo 2 ?>' . "\n<p>x</p>", '2<p>x</p>'],
    'else' => ['<?php $a = false; if ($a) echo 1; else echo 2 ?>' . "\n<p>x</p>", '2<p>x</p>'],
    'nested if' => ['<?php $a = true; if ($a) if (! $a) echo 1 ?>' . "\n<p>x</p>", '<p>x</p>'],
    'empty if' => ['<?php $a = true; if ($a) ?>' . "\n<p>x</p>", '<p>x</p>'],
    'while' => ['<?php $index = 0; while ($index < 2) echo $index++ ?>' . "\n<p>x</p>", '01<p>x</p>'],
    'for' => ['<?php for ($index = 0; $index < 2; $index++) echo $index ?>' . "\n<p>x</p>", '01<p>x</p>'],
    'foreach' => ['<?php foreach ([1, 2] as $item) echo $item ?>' . "\n<p>x</p>", '12<p>x</p>'],
]);

it('gives a braced if that ends after the endif of its last statement an else of its own, not one before that endif', function (string $source, string $instrumented, string $output): void {
    [$code] = instrumentCode($source, strict: true);

    $printed = outputOfInstrumented($code);

    expect($code)->toBe(expected($instrumented))
        ->and($printed)->toBe($output);
})->with([
    'a template' => [
        "<?php \$a = true; \$b = false; ?>\n<?php if (\$a) { ?>\n  <?php if (\$b): ?>\n    x\n  <?php endif ?>\n<?php } ?>\ndone\n",
        "<?php {p0}\$a = true; {p1}\$b = false; ?>\n<?php {p2}if (\$a) { ?>\n<?php {p4} ?>  <?php {p5}if (\$b): ?>\n<?php {p7} ?>    x\n  <?php else: {p8} endif ?>\n<?php } else { {p6} } ?>\n<?php {p3} ?>done\n",
        "  done\n",
    ],
    'a closing tag before the brace' => [
        "<?php\n\$a = true; \$b = true;\nif (\$a) {\n    if (\$b): echo 1; endif ?>\n<?php }\necho 2;\n",
        "<?php\n{p0}\$a = true; {p1}\$b = true;\n{p2}if (\$a) {\n    {p4}if (\$b): {p6}echo 1; else: {p7} endif ?>\n<?php } else { {p5} }\n{p3}echo 2;\n",
        '12',
    ],
]);

it('writes the ; that a closing tag stood for before the braces and the else it closes, or the braces after the <?php that follows it', function (): void {
    [$code, $probes] = instrumentCode("<?php if (\$a) echo 1 ?>\n<?php if (\$b) ?>\n", strict: true);

    expect($code)->toBe(expected("<?php {p0}if (\$a) { {p2}echo 1 ?>\n<?php  } else { {p3} }{p1}if (\$b) ; else { {p4} }?>\n"))
        ->and(branchLinesOf($probes))->toBe([1, 2]);
});

it('closes an unbraced body a closing tag ends after the <?php that follows it, before the else, elseif or while it is closed for', function (string $source, string $output): void {
    foreach ([[false, false], [true, false], [false, true], [true, true]] as [$strict, $fast]) {
        [$code] = instrumentCode($source, $strict, $fast);

        expect(outputOfInstrumented($code))->toBe($output, $code);
    }
})->with([
    'an else' => ["<?php \$a = 0; if (\$a) echo 1 ?><?php else echo 2 ?><?php\necho 'e';", '2e'],
    'an elseif' => ["<?php \$a = 0; if (\$a) echo 1 ?>\n<?php elseif (! \$a) echo 2 ?>\n<?php else echo 3 ?>\n<?php echo 'e';", '2e'],
    'a nested if' => ["<?php \$a = 0; if (\$a) if (\$a) echo 1 ?><?php else echo 2 ?><?php else echo 3 ?><?php echo 'e';", '3e'],
    'a loop' => ["<?php \$a = 1; if (\$a) foreach ([1, 2] as \$item) echo \$item ?><?php else echo 3 ?><?php echo 'e';", '12e'],
    'a declare' => ["<?php \$a = 1; if (\$a) declare(ticks=1) echo 1 ?><?php else echo 2 ?><?php echo 'e';", '1e'],
    'a do' => ["<?php \$a = 2; do echo \$a ?><?php while (--\$a); echo 'e';", '21e'],
    'a match condition' => ["<?php \$a = 0; if (match (\$a) {\n    0 => true,\n    default => false,\n}) echo 1 ?><?php else echo 2 ?><?php echo 'e';", '1e'],
    'HTML after it' => ["<?php \$a = 0; if (\$a) echo 1 ?>\n<p>x</p>\n<?php echo 'e';", "<p>x</p>\ne"],
    'the end of the file after it' => ["<?php \$a = 1; if (\$a) echo 1 ?><?php", '1'],
]);

it('closes an unbraced body before the probe of the next statement', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    if($a)echo 1;echo 2;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}if($a){ {p2}echo 1; }{p1}echo 2;
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(2, false, '{main}', 0, 0),
            2 => new Probe(2, true, '{main}', 2, 2),
        ]);
});

it('adds an else before the endif of alternative-syntax ifs, with or without statements', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    if ($a):
        echo 1;
    elseif ($b):
        echo 2;
    endif;
    if ($c): endif;
    PHP . "\n", strict: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}if ($a):
        {p2}echo 1;
    elseif ({o4}$b{c}):
        {p5}echo 2;
    else: {p3} endif;
    {p1}if ($c): {p6}else: {p7} endif;
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(7, false, '{main}', 0, 0),
            2 => new Probe(3, true, '{main}', 3, 3),
            3 => new Probe(null, true, '{main}', 6, 6),
            4 => new Probe(4, false, '{main}', 4, 4),
            5 => new Probe(5, true, '{main}', 5, 5),
            6 => new Probe(null, true, '{main}', 7, 7),
            7 => new Probe(null, true, '{main}', 7, 7),
        ]);
});

it('adds an else to an unbraced if around an alternative-syntax if', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    if ($a) if ($b): echo 1; endif;
    PHP . "\n", strict: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}if ($a) { {p1}if ($b): {p3}echo 1; else: {p4} endif; } else { {p2} }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(2, true, '{main}', 2, 2),
            2 => new Probe(null, true, '{main}', 2, 2),
            3 => new Probe(2, true, '{main}', 2, 2),
            4 => new Probe(null, true, '{main}', 2, 2),
        ]);
});
it('adds an else to an unbraced if whose last elseif holds an alternative-syntax if', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    if ($a) echo 1;
    elseif ($b) if ($c): echo 2; endif;
    PHP . "\n", strict: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}if ($a) { {p1}echo 1; }
    elseif ({o3}$b{c}) { {p4}if ($c): {p5}echo 2; else: {p6} endif; } else { {p2} }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(2, true, '{main}', 2, 2),
            2 => new Probe(null, true, '{main}', 3, 3),
            3 => new Probe(3, false, '{main}', 3, 3),
            4 => new Probe(3, true, '{main}', 3, 3),
            5 => new Probe(3, true, '{main}', 3, 3),
            6 => new Probe(null, true, '{main}', 3, 3),
        ]);
});
it('gives braces to an unbraced declare body, to hold the probe of its outcome', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    if ($a) declare(ticks=1);
    echo 2;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}if ($a) { {p2}declare(ticks=1); }
    {p1}echo 2;
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
            2 => new Probe(null, true, '{main}', 2, 2),
        ]);
});

it('keeps probes inside PHP mode in templates', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <ul>
    <?php if ($items !== []) { ?>
        <?php foreach ($items as $item): ?>
            <li><?= $item, ' ', $item ?></li>
        <?php endforeach ?>
    <?php } ?>
    <?php if ($footer): ?>
        <p>end</p>
    <?php endif ?>
    </ul>
    PHP . "\n", strict: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php {p0} ?><ul>
    <?php {p1}if ($items !== []) { ?>
    <?php {p4} ?>    <?php {p5}foreach ($items as $item): ?>
    <?php {p7} ?>        <li><?= {o8}$item{c}, ' ', $item ?><?php {p9} ?></li>
        <?php endforeach ?>
    <?php } else { {p6} } ?>
    <?php {p2}if ($footer): ?>
    <?php {p10} ?>    <p>end</p>
    <?php else: {p11} endif ?>
    <?php {p3} ?></ul>
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(1, false, '{main}', 0, 0),
            1 => new Probe(2, false, '{main}', 0, 0),
            2 => new Probe(7, false, '{main}', 0, 0),
            3 => new Probe(10, false, '{main}', 0, 0),
            4 => new Probe(3, true, '{main}', 3, 6),
            5 => new Probe(3, false, '{main}', 0, 0),
            6 => new Probe(null, true, '{main}', 6, 6),
            7 => new Probe(4, true, '{main}', 4, 5),
            8 => new Probe(4, false, '{main}', 0, 0),
            9 => new Probe(4, false, '{main}', 0, 0),
            10 => new Probe(8, true, '{main}', 8, 8),
            11 => new Probe(null, true, '{main}', 9, 9),
        ]);
});

it('binds the local reference before a declare block that opens a function, whose probes use it', function (): void {
    [$code] = instrumentCode("<?php\nfunction f(): void\n{\n    declare(ticks=1) {\n        echo 1;\n    }\n    echo 2;\n}\n", fast: true);

    expect($code)->toBe(expected("<?php\nfunction f(): void\n{{ref}\n    declare(ticks=1) {\n        {l1}echo 1;\n    }\n    {l0}echo 2;\n}\n"));
});

it('binds the local reference in a function that opens with a short echo', function (): void {
    [$code] = instrumentCode("<?php function cell(string \$name): void { ?><?= \$name ?><?php }\n", fast: true);

    expect($code)->toBe(expected("<?php function cell(string \$name): void {{ref} ?><?= {L0}\$name{c} ?><?php }\n"));
});

it('binds the local reference after the brace of a function that opens with inline HTML', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php function row(string $name): void { ?>
        <td><?= $name ?></td>
        <?php echo 1; ?>
    <?php }
    PHP . "\n", fast: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php function row(string $name): void {{ref} ?>
    <?php {l0} ?>    <td><?= {L1}$name{c} ?><?php {l2} ?></td>
        <?php {l3}echo 1; ?>
    <?php }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, true, 'row', 2, 3),
            1 => new Probe(2, false, 'row', 0, 0),
            2 => new Probe(2, false, 'row', 0, 0),
            3 => new Probe(3, false, 'row', 0, 0),
        ]);
});
it('probes the value before each ?->, keeping the chain', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $name = $order?->customer()?->name;
    $total = $order?->items->count();
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$name = \Sonda\Hits::nullsafe('f', 2, null, \Sonda\Hits::nullsafe('f', 3, null, $order)?->customer())?->name;
    {p1}$total = \Sonda\Hits::nullsafe('f', 4, null, $order)?->items->count();
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
            2 => new Probe(null, true, '{main}', 2, 2),
            3 => new Probe(null, true, '{main}', 2, 2),
            4 => new Probe(null, true, '{main}', 3, 3),
        ]);
});

it('leaves a ?-> that opens an expression interpolated in a string, where a call would be read as text', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $a = "total: {$order?->total} of {$order?->customer?->name}";
    $b = "simple: $order?->total";
    $c = <<<TEXT
        heredoc {$order?->total()}
        TEXT;
    $d = `echo {$order?->total}`;
    $e = "inside: {$totals[$order?->id]} {$order->lines[$line?->key]?->total}";
    $f = $order?->total;
    PHP . "\n", strict: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$a = "total: {$order?->total} of {$order?->customer?->name}";
    {p1}$b = "simple: $order?->total";
    {p2}$c = <<<TEXT
        heredoc {$order?->total()}
        TEXT;
    {p3}$d = `echo {$order?->total}`;
    {p4}$e = "inside: {$totals[\Sonda\Hits::nullsafe('f', 6, 7, $order)?->id]} {$order->lines[\Sonda\Hits::nullsafe('f', 8, 9, $line)?->key]?->total}";
    {p5}$f = \Sonda\Hits::nullsafe('f', 10, 11, $order)?->total;
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
            2 => new Probe(4, false, '{main}', 0, 0),
            3 => new Probe(7, false, '{main}', 0, 0),
            4 => new Probe(8, false, '{main}', 0, 0),
            5 => new Probe(9, false, '{main}', 0, 0),
            6 => new Probe(null, true, '{main}', 8, 8),
            7 => new Probe(null, true, '{main}', 8, 8),
            8 => new Probe(null, true, '{main}', 8, 8),
            9 => new Probe(null, true, '{main}', 8, 8),
            10 => new Probe(null, true, '{main}', 9, 9),
            11 => new Probe(null, true, '{main}', 9, 9),
        ]);
});

it('probes both outcomes of ?-> in strict mode', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $name = $order?->customer;
    PHP . "\n", strict: true);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$name = \Sonda\Hits::nullsafe('f', 1, 2, $order)?->customer;
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(null, true, '{main}', 2, 2),
            2 => new Probe(null, true, '{main}', 2, 2),
        ]);
});

it('keeps an undefined left side of ?-> silent inside isset, empty and ??', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $a = isset($data['user']?->name);
    $b = empty($users['a']?->email);
    $c = $payload['customer']?->name ?? 'none';
    $d = $fallback ?? $user?->name;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$a = isset(\Sonda\Hits::nullsafe('f', 4, null, $data['user'] ?? null)?->name);
    {p1}$b = empty(\Sonda\Hits::nullsafe('f', 5, null, $users['a'] ?? null)?->email);
    {p2}$c = \Sonda\Hits::nullsafe('f', 7, null, $payload['customer'] ?? null)?->name ?? {o6}'none'{c};
    {p3}$d = $fallback ?? {o8}\Sonda\Hits::nullsafe('f', 9, null, $user)?->name{c};
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
            2 => new Probe(4, false, '{main}', 0, 0),
            3 => new Probe(5, false, '{main}', 0, 0),
            4 => new Probe(null, true, '{main}', 2, 2),
            5 => new Probe(null, true, '{main}', 3, 3),
            6 => new Probe(4, true, '{main}', 4, 4),
            7 => new Probe(null, true, '{main}', 4, 4),
            8 => new Probe(5, true, '{main}', 5, 5),
            9 => new Probe(null, true, '{main}', 5, 5),
        ]);
});
it('warns of an undefined value around ?-> where PHP does, and only there, inside isset, empty and ??', function (string $expression): void {
    $warnings = static function (string $code): array {
        $messages = [];
        set_error_handler(static function (int $level, string $message) use (&$messages): bool {
            $messages[] = $message;

            return true;
        });

        try {
            (static function (string $__code): void {
                eval('?>' . $__code);
            })($code);
        } finally {
            restore_error_handler();
        }

        return $messages;
    };
    $source = "<?php\n\$result = {$expression};\n";

    foreach ([false, true] as $strict) {
        [$code] = instrumentCode($source, $strict);

        expect($warnings(withRunnableProbes($code)))->toBe($warnings($source));
    }
})->with([
    'a key before ?-> in isset' => ["isset(\$data['user']?->name)"],
    'a key before ?-> of a call in isset' => ["isset(\$data['user']?->profile()->name)"],
    'a variable before ?-> of a call in isset' => ['isset($user?->profile()->name)'],
    'a variable before ?-> of a call before a call in isset' => ['isset($user?->profile()->address()->street)'],
    'a variable before ?-> before a call in isset' => ['isset($user?->profile->address()->street)'],
    'a variable before ?-> inside a key in isset' => ['isset($list[$user?->id])'],
    'a variable before ?-> inside the key of a call in isset' => ['isset($list[$user?->id()])'],
    'a variable before ?-> in an argument in isset' => ['isset(\array_filter([$user?->id])[0])'],
    'a variable before ?-> in a closure in isset' => ['isset($list[(fn () => $user?->id)()])'],
    'a property before ?-> in isset' => ['isset($user->profile?->name)'],
    'a variable before ?-> of a call before ?-> in isset' => ['isset($user?->profile()?->address()->street)'],
    'a variable before ?-> in empty' => ['empty($user?->name)'],
    'a key before ?-> in empty' => ["empty(\$data['user']?->name)"],
    'a variable before ?-> before ?-> in isset' => ['isset($user?->profile?->name)'],
    'a variable before ?-> before a key in isset' => ['isset($user?->names[0])'],
    'a variable before ?-> of a call that empty takes as an expression' => ['empty($user?->profile())'],
    'a variable before ?-> before a call that empty takes as an expression' => ['empty($user?->profile->name())'],
    'a variable before ?-> of a call in empty' => ['empty($user?->profile()->name)'],
    'a variable before ?-> before a call in empty' => ['empty($user?->profile->name()->first)'],
    'a key before ?-> on the left of ??' => ["\$data['user']?->name ?? 'none'"],
    'a variable before ?-> of a call on the left of ??' => ["\$user?->profile() ?? 'none'"],
    'a key before ?-> of a call on the left of ??' => ["\$data['user']?->profile() ?? 'none'"],
    'a variable before ?-> before a call on the left of ??' => ["\$user?->profile->address() ?? 'none'"],
    'a variable before ?-> of a call before ?-> of a call on the left of ??' => ["\$user?->profile()?->address() ?? 'none'"],
    'a variable before ?-> on the right of ??' => ["\$fallback ?? \$user?->name"],
    'a variable before ?-> in the class of a static property in isset' => ['isset($user?->type::$default)'],
    'a variable before ?-> of a call in the class of a static property in isset' => ['isset($user?->type()::$default)'],
    'a variable before ?-> in the class of a static property before a key in isset' => ["isset(\$user?->type::\$defaults['k'])"],
    'a variable before ?-> in the class of a static property in empty' => ['empty($user?->type::$default)'],
    'a property before ?-> in the class of a static property in isset' => ['isset($user->profile?->type::$default)'],
    'a variable before ?-> in the class of a static property on the left of ??' => ["\$user?->type::\$default ?? 'none'"],
    'a static property of a named class in isset' => ['isset(' . stdClass::class . '::$missing)'],
]);

it('leaves loud the key PHP fetches as the object of a ?-> method call in isset, and the operands of &&', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $a = isset($data['user']?->profile()->name);
    $b = $user?->name && $active;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$a = isset(\Sonda\Hits::nullsafe('f', 2, null, $data['user'])?->profile()->name);
    {p1}$b = \Sonda\Hits::nullsafe('f', 4, null, $user)?->name && {o3}$active{c};
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
            2 => new Probe(null, true, '{main}', 2, 2),
            3 => new Probe(3, true, '{main}', 3, 3),
            4 => new Probe(null, true, '{main}', 3, 3),
        ]);
});
it('leaves a ?? on the left of && to probe its own line', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $enabled =
        ($settings['enabled'] ?? false)
        && $ready;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$enabled =
        ({o3}$settings['enabled'] ?? {o2}false{c}{c})
        && {o1}$ready{c};
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(4, true, '{main}', 4, 4),
            2 => new Probe(3, true, '{main}', 3, 3),
            3 => new Probe(3, false, '{main}', 3, 3),
        ]);
});

it('gives no line in a view to inline HTML of blanks alone a statement follows in its list, which its analysis copy leaves out', function (string $mainScope, ?int $bodyStart): void {
    $source = "<?php switch (\$type):\n    case A::class: ?>\n        a\n        <?php echo 2; ?>\n    <?php case B::class: ?>\n        b\n<?php endswitch; ?>\n<?php if (\$c): ?>    <?php echo 1; ?>\n<?php endif; ?>\n";
    [, $probes] = instrumentCode($source, mainScope: $mainScope);

    // The blanks that start the body of the if, its outcome.
    expect($probes[6])->toEqual(new Probe($bodyStart, true, $mainScope, 8, 8))
        ->and($probes[7]->line)->toBe(8);
})->with([
    'in a view' => ['view', null],
    'in a file' => ['{main}', 8],
]);

it('counts in a view inline HTML of blanks alone that ends its list on its line, the indent of the directive after it, which PHP prints there on its way past that directive', function (string $source, int $line, int $probes): void {
    [, $all] = instrumentCode($source, mainScope: 'view');
    $onTheLine = array_filter($all, static fn (Probe $probe): bool => $probe->line === $line);

    // The blanks, and the comparison of the case or the elseif, which runs on another path.
    expect($onTheLine)->toHaveCount($probes);
})->with([
    'the next case' => ["<?php switch (\$type):\n    case 'a': ?>\n        a\n        <?php echo 2; ?>\n    <?php case 'b': ?>\n        b\n<?php endswitch; ?>\n", 5, 2],
    'a case stacked on another' => ["<?php switch (\$type):\n    case 'a': ?>\n    <?php case 'b': ?>\n        b\n<?php endswitch; ?>\n", 3, 2],
    'an elseif after an endif' => ["<?php if (\$a): ?>\n    <?php if (\$b): ?>\n        b\n    <?php endif; ?>\n    <?php elseif (\$c): ?>\n        c\n<?php endif; ?>\n", 5, 2],
    'the end of a loop' => ["<?php for (\$i = 0; \$i < \$n; \$i++): ?>\n    <?php endfor; ?>\nz\n", 2, 1],
]);

it('counts in a view inline HTML of blanks alone on its line where the statement after it starts there and gives no code there, which PHP prints on that line', function (string $source, ?int $line): void {
    [, $probes] = instrumentCode($source, mainScope: 'view');
    // The blanks start the body of the first if: its outcome is the first branch probe.
    $blank = array_values(array_filter($probes, static fn (Probe $probe): bool => $probe->isBranch))[0];

    expect($blank->lineStart)->toBeLessThan(3)
        ->and($blank->line)->toBe($line);
})->with([
    'an if whose comparison is on the next line' => ["<?php if (\$user): ?>\n    <?php if (\$status\n        === 'active'): ?>\n        on\n    <?php endif; ?>\n<?php endif; ?>\n", 2],
    'an if whose leading match gives no code' => ["<?php if (\$user): ?>\n    <?php if (match (\$n) {\n        0 => true,\n        default => false,\n    }): ?>\n        on\n    <?php endif; ?>\n<?php endif; ?>\n", 2],
    'an if whose condition gives code on its line' => ["<?php if (\$user): ?>\n    <?php if (\$status === 'active'): ?>\n        on\n    <?php endif; ?>\n<?php endif; ?>\n", null],
    'an if that starts on the next line' => ["<?php if (\$user): ?>  \n<?php if (\$status\n        === 'active'): ?>\n        on\n    <?php endif; ?>\n<?php endif; ?>\n", null],
]);

it('counts in a view inline HTML of blanks alone that indent a line where nothing else gives code, which PHP prints on that line', function (string $source, array $lines): void {
    // PCOV: `ECHO` of the indent on line 2, past which the code of `@php` starts on line 3, and none past `@php /* c */ @endphp`.
    [, $probes] = instrumentCode($source, mainScope: 'view');

    expect(array_values(array_map(static fn (Probe $probe): ?int => $probe->line, $probes)))->toBe($lines);
})->with([
    'a statement past the opening tag on its line' => ["<?php if (\$flag): ?>\n    <?php\n        \$q = 1;\n    ?>\n    <?php endif; ?>\nz\n", [1, 6, 2, 3, 5]],
    'a PHP block of a comment alone' => ["<?php if (\$flag): ?>\n    <?php /* c */ ?>\n    x\n<?php endif; ?>\nz\n", [1, 5, 2, 3]],
    'the first line of the view' => ["    <?php\n\$q = 1;\n?>\n<?php if (\$flag): ?>\n    <?php\n        \$q = 1;\n    ?>\n<?php endif; ?>\n", [1, 2, 4, 5, 6]],
    'blanks after code on their line' => ["<?php if (\$flag): ?>\n<?php echo 1; ?>  \n<?php\n\$q = 1;\n?>\n<?php endif; ?>\n", [1, 2, null, 4]],
]);

it('prints the CRLF that the probe tag eats before inline HTML that starts with one and ends without', function (): void {
    [$code] = instrumentCode("\r\n<p>x</p><?php echo 1;\r\n");

    expect($code)->toBe(expected("<?php {p0} echo \"\\r\\n\"; ?>\r\n<p>x</p><?php {p1}echo 1;\r\n"));
});

it('leaves a hook declared without a body alone, by reference or not', function (): void {
    [$code, $probes] = instrumentCode("<?php\nabstract class Shape\n{\n    abstract public string \$name { get; }\n    abstract public array \$items { &get; }\n}\n");

    expect($code)->toBe("<?php\nabstract class Shape\n{\n    abstract public string \$name { get; }\n    abstract public array \$items { &get; }\n}\n")
        ->and($probes)->toBe([]);
});

it('turns an arrow function returning by reference into the closure it stands for, with a probe', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $f = fn&(int $x, $y = A::B): int => $a[$x];
    $g = static fn&() => $b;
    $h = fn&($x) => $x + array_map(fn ($y) => $y + $z + $x, $list)[0] + (function () use ($w) { $q = $w; return $q; })() + $_GET['k'] + $GLOBALS['g'] + $this->v + $z;
    $i = #[Pure] fn&(): array => $items;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$f = @function&(int $x, $y = A::B) use ($a): int { {p4} return  $a[$x]; };
    {p1}$g = @static function&() use ($b) { {p5} return  $b; };
    {p2}$h = @function&($x) use ($z, $list, $w) { {p6} return  $x + array_map(fn ($y) => {o7}$y + $z + $x{c}, $list)[0] + (function () use ($w) { {p8}$q = $w; {p9}return $q; })() + $_GET['k'] + $GLOBALS['g'] + $this->v + $z; };
    {p3}$i = @#[Pure] function&() use ($items): array { {p10} return  $items; };
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
            2 => new Probe(4, false, '{main}', 0, 0),
            3 => new Probe(5, false, '{main}', 0, 0),
            4 => new Probe(2, true, '{closure}', 2, 2, [2]),
            5 => new Probe(3, true, '{closure}', 3, 3, [3]),
            6 => new Probe(4, true, '{closure}', 4, 4, [4]),
            7 => new Probe(4, true, '{closure}', 4, 4, [4]),
            8 => new Probe(4, true, '{closure}', 4, 4),
            9 => new Probe(4, false, '{closure}', 0, 0),
            10 => new Probe(5, true, '{closure}', 5, 5, [5]),
        ]);
});

it('captures for a by-reference arrow function no variable of the anonymous classes its expression creates', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    $first = fn&(array &$items) => $items[new class($offset) { public function key(): int { $index = 0; return $index; } }->key()];
    $own = fn&(array &$items) => $items[new class { public function key(): int { return $this->index; } }->key()];
    PHP . "\n");

    // Only a closure that captures needs the `@`: `use` warns when a captured variable is missing.
    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$first = @function&(array &$items) use ($offset) { {p2} return  $items[new class($offset) { public function key(): int { {p3}$index = 0; {p4}return $index; } }->key()]; };
    {p1}$own = function&(array &$items) { {p5} return  $items[new class { public function key(): int { {p6}return $this->index; } }->key()]; };
    PHP . "\n"));
});

it('rewrites a by-reference body by its own arrow, keeping parentheses, line breaks and the arrows before it', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    $wrapped = fn&() => ($x);
    $split = fn&(
        array $options = [1 => (2)],
    )
        => $options[$key];
    class Box
    {
        public array $items {
            #[Marker([1 => 2])] &get =>
                ($this->items);
        }
    }
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$wrapped = @function&() use ($x) { {p2} return  ($x); };
    {p1}$split = @function&(
        array $options = [1 => (2)],
    ) use ($key)
        { {p3} return  $options[$key]; };
    class Box
    {
        public array $items {
            #[Marker([1 => 2])] &get { {p4} return 
                ($this->items); }
        }
    }
    PHP . "\n"))
        ->and($probes)->toEqual([
            0 => new Probe(2, false, '{main}', 0, 0),
            1 => new Probe(3, false, '{main}', 0, 0),
            2 => new Probe(2, true, '{closure}', 2, 2, [2]),
            3 => new Probe(6, true, '{closure}', 6, 6, [6]),
            4 => new Probe(11, true, '{hook}', 11, 11, [11]),
        ]);
});

it('puts the use clause of a by-reference arrow function after a last default that ends with a parenthesis', function (): void {
    [$code] = instrumentCode(<<<'PHP'
    <?php
    $array = fn&($a = array()) => $b;
    $object = fn&($a = new ArrayObject()) => $b;
    $grouped = fn&($a = (1 + 2)) => $b;
    PHP . "\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}$array = @function&($a = array()) use ($b) { {p3} return  $b; };
    {p1}$object = @function&($a = new ArrayObject()) use ($b) { {p4} return  $b; };
    {p2}$grouped = @function&($a = (1 + 2)) use ($b) { {p5} return  $b; };
    PHP . "\n"));
});

it('keeps the reference an arrow function returns, probe included', function (): void {
    $source = <<<'PHP'
    <?php
    $holder = new class {
        public array $items = [1, 2];

        public function first(): Closure
        {
            return fn&() => $this->items[0];
        }
    };
    $first = &$holder->first()();
    $first = 9;

    return $holder->items;
    PHP . "\n";
    [$code] = instrumentCode($source);

    expect(runInstrumented($code))->toBe([9, 2])
        ->and(eval('?>' . $source))->toBe([9, 2]);
});

it('leaves a shebang alone, which PHP drops only at the very start of the file', function (): void {
    [$code, $probes] = instrumentCode("#!/usr/bin/env php\n<?php\ndeclare(strict_types=1);\n\necho 1;\n");

    expect($code)->toBe(expected("#!/usr/bin/env php\n<?php\ndeclare(strict_types=1);\n\n{p0}echo 1;\n"))
        ->and($probes)->toEqual([0 => new Probe(5, false, '{main}', 0, 0)]);
});

it("leaves alone the guards Livewire wraps around each directive of a compiled view, whose outcome no test controls", function (): void {
    $guard = '<?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?>';
    $compiled = $guard . "<!--[if BLOCK]><![endif]--><?php endif; ?><?php if(\$a): ?>\n  <p>x</p>\n<?php endif; ?>"
        . $guard . "<?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>\n"
        . "<?php if(\Other\ExtendBlade::isRenderingLivewireComponent()): ?>y<?php endif; ?>\n";

    [$code, $probes] = instrumentCode($compiled, strict: true);

    expect($code)->toBe(expected(
        '<?php {p0}if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?>'
        . "<!--[if BLOCK]><![endif]--><?php endif; ?><?php {p1}if(\$a): ?>\n<?php {p4} ?>  <p>x</p>\n<?php else: {p5} endif; ?>"
        . '<?php {p2}if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?>'
        . "<?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>\n"
        . "<?php {p3}if(\Other\ExtendBlade::isRenderingLivewireComponent()): ?><?php {p6} ?>y<?php else: {p7} endif; ?>\n",
    ))
        ->and(array_filter($probes, static fn (Probe $probe): bool => $probe->isBranch))->toHaveCount(4);
});

it('probes an if that only looks like a Livewire guard: another method, an else, an elseif or a dynamic class', function (): void {
    $source = "<?php\n"
        . "if (\Livewire\Mechanisms\ExtendBlade\ExtendBlade::other()) { a(); }\n"
        . "if (\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()) { a(); } else { b(); }\n"
        . "if (\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()) { a(); } elseif (\$c) { b(); }\n"
        . "if (\$class::isRenderingLivewireComponent()) { a(); }\n"
        . "if (\Livewire\Mechanisms\ExtendBlade\ExtendBlade::{\$method}()) { a(); }\n";

    [, $probes] = instrumentCode($source, strict: true);

    $branchLines = branchLinesOf($probes);

    expect($branchLines)->toBe([2, 3, 4, 5, 6]);
});

/** What Blade 13 and Livewire 3 compile a component tag, @props, @aware, @livewire, @error and @forelse to. */
function bladeBookkeeping(): string
{
    return <<<'PHP'
    <?php if (isset($component)) { $__componentOriginalf0 = $component; } ?>
    <?php if (isset($attributes)) { $__attributesOriginalf0 = $attributes; } ?>
    <?php $component = Illuminate\View\AnonymousComponent::resolve(['view' => 'x'] + (isset($attributes) && $attributes instanceof Illuminate\View\ComponentAttributeBag ? $attributes->all() : [])); ?>
    <?php if ($component->shouldRender()): ?>
    <?php if (isset($attributes) && $attributes instanceof Illuminate\View\ComponentAttributeBag): ?>
    <?php $attributes = $attributes->except([]); ?>
    <?php endif; ?>
    <?php echo $__env->renderComponent(); ?>
    <?php endif; ?>
    <?php if (isset($__attributesOriginalf0)): ?>
    <?php $attributes = $__attributesOriginalf0; ?>
    <?php endif; ?>
    <?php $attributes ??= new \Illuminate\View\ComponentAttributeBag;
    foreach ($attributes->all() as $__key => $__value) {
        if (in_array($__key, $__propNames)) {
            $$__key = $$__key ?? $__value;
        } else {
            $__newAttributes[$__key] = $__value;
        }
    }
    foreach ($attributes->all() as $__key => $__value) {
        if (array_key_exists($__key, $__defined_vars)) unset($$__key);
    }
    foreach ((['c']) as $__key => $__value) {
        $__consumeVariable = is_string($__key) ? $__key : $__value;
    }
    $__keyOuter = $__key ?? null;
    $__key ??= generateKey('lw', $__key); ?>
    <?php $__errorArgs = ['f'];
    $__bag = $errors->getBag($__errorArgs[1] ?? 'default');
    if ($__bag->has($__errorArgs[0])) :
    if (isset($message)) { $__messageOriginal = $message; }
    $message = $__bag->first($__errorArgs[0]); ?> m <?php unset($message);
    if (isset($__messageOriginal)) { $message = $__messageOriginal; }
    endif; ?>
    <?php $__empty_1 = true; foreach($items as $item): $__empty_1 = false; ?> x <?php endforeach; if ($__empty_1): ?> y <?php endif; ?>
    PHP . "\n";
}

it('leaves alone the decisions Blade writes around the template of a view, and keeps those of the template', function (): void {
    [$code, $probes] = instrumentCode(bladeBookkeeping(), strict: true, mainScope: 'view');

    $branchLines = branchLinesOf($probes);

    // Only the template's decisions remain: @error's "has the field an error?", its body (line 32) and
    // synthetic else (line 35), and @forelse's loop and emptiness (line 36).
    expect($branchLines)->toBe([32, 35, 36])
        ->and(array_filter($probes, static fn (Probe $probe): bool => $probe->isBranch))->toHaveCount(5)
        ->and($code)->toMatch('/=1;\\$__componentOriginalf0 = \\$component;/')
        ->toMatch('/=1;\\$__newAttributes\\[\\$__key\\] = \\$__value;/')
        ->and(substr_count($code, '$attributes->all() : []'))->toBe(1)
        ->and(str_contains($code, '$$__key ?? $__value'))->toBeTrue()
        ->and(str_contains($code, "\$__keyOuter = \$__key ?? null"))->toBeTrue();
});

it('probes the same code as decisions outside a view', function (): void {
    [, $probes] = instrumentCode(bladeBookkeeping(), strict: true);

    expect(count(array_filter($probes, static fn (Probe $probe): bool => $probe->isBranch)))->toBeGreaterThan(20);
});

it('keeps as decisions the view conditions that only resemble what Blade writes', function (): void {
    $source = "<?php\n"
        . "if (in_array('x', \$__propNames)) { a(); }\n"
        . "if (isset(\$component, \$order)) { a(); }\n"
        . "if (\$attributes->has('x')) { a(); }\n"
        . "if (\$component->other()) { a(); }\n"
        . "if (\$order instanceof Order) { a(); }\n"
        . "if (in_array()) { a(); }\n"
        . "if (\$order->shouldRender()) { a(); }\n"
        . "\$x = \$order ?? 1;\n"
        . "\$y ??= 2;\n"
        . "\$attributes ??= \$other;\n"
        . "foreach (\$items as \$__key => \$value) { a(); }\n"
        . "foreach (\$items as \$key => \$__value) { a(); }\n"
        . "if (\$order) { a(); }\n"
        . "if (isset(\$attributes) && \$order) { a(); }\n"
        . "\$z ??= new Order();\n"
        . "if (\$component->{\$method}()) { a(); }\n"
        . "if (isset(\$items['component'])) { a(); }\n"
        . "if (in_array(\$__key, \$order)) { a(); }\n"
        . "\$order->attributes ??= new Order();\n"
        . "if (\$order && isset(\$attributes)) { a(); }\n"
        . "if (\$this->attributes instanceof Bag) { a(); }\n"
        . "if (\$this->component->shouldRender()) { a(); }\n"
        . "if (\$component->{\$method}->shouldRender()) { a(); }\n"
        // Expressions with no name of their own where Blade writes a variable.
        . "if (\$items['attributes'] instanceof Bag) { a(); }\n"
        . "if (\$items['component']->shouldRender()) { a(); }\n"
        . "\$items['attributes'] ??= new Order();\n"
        . "foreach (\$items as \$__key => [\$first, \$second]) { a(); }\n";

    [, $probes] = instrumentCode($source, strict: true, mainScope: 'view');

    $branchLines = branchLinesOf($probes);

    expect($branchLines)->toBe([2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28]);
});

it('probes as decisions outside a view the defaults Blade fills in', function (): void {
    [, $probes] = instrumentCode("<?php\n\$x = \$__data ?? 'default';\n\$__key ??= 1;\n\$attributes ??= new Bag();\n", strict: true);

    $branchLines = branchLinesOf($probes);

    expect($branchLines)->toBe([2, 3, 4]);
});

it('closes an if left without an else before the synthetic else: of the alternative-syntax if around it', function (): void {
    $source = "<?php\nif (\$a) :\nif (isset(\$__messageOriginal)) { \$message = \$__messageOriginal; }\nendif;\n"
        . "if (\$b) :\nx();\nelseif (\$c) :\nif (isset(\$message)) y();\nendif;\n"
        . "if (\$d) :\nif (\$e) { z(); } else { w(); }\nendif;\n"
        // The if that takes the else: is the last statement of the last elseif, after others.
        . "if (\$f) :\nx();\nelseif (\$g) :\ny();\nelseif (\$h) :\nz();\nif (isset(\$message)) w();\nendif;\n";

    [$code] = instrumentCode($source, strict: true, mainScope: 'view');
    $path = TemporaryDirectory::create() . '/view.php';
    file_put_contents($path, $code);
    exec(sprintf('%s -l %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($path)), $lint, $status);

    expect($status)->toBe(0, implode("\n", $lint))
        ->and(substr_count($code, '; else: '))->toBe(3)
        ->and(substr_count($code, 'else: '))->toBe(4);
});

it('does not count generated Livewire slot cleanup as a template decision', function (): void {
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    if (isset($__slots)) unset($__slots);
    if ($accepted) { echo 'received'; }
    PHP, strict: true, mainScope: 'view');

    $branches = array_filter($probes, static fn (Probe $probe): bool => $probe->isBranch);

    expect($branches)->toHaveCount(2)
        ->and(branchLinesOf($branches))->toBe([3])
        ->and($code)->toContain('unset($__slots)')
        ->and(array_filter($probes, static fn (Probe $probe): bool => ! $probe->isBranch && $probe->line === 2))->not->toBeEmpty();
});

it('keeps decisions that only resemble generated Livewire slot cleanup', function (string $source, string $scope, int $branches): void {
    [, $probes] = instrumentCode('<?php ' . $source, strict: true, mainScope: $scope);

    expect(array_filter($probes, static fn (Probe $probe): bool => $probe->isBranch))->toHaveCount($branches);
})->with([
    ['if (isset($__slots)) unset($__slots);', '{main}', 2],
    ['if (isset($__slots)) unset($__slots); elseif ($other) echo "other";', 'view', 3],
    ['if (isset($__slots)) unset($__slots); else echo "empty";', 'view', 2],
    ['if ($__slots) unset($__slots);', 'view', 2],
    ['if (isset($__slots, $other)) unset($__slots);', 'view', 2],
    ['if (isset($__slots[0])) unset($__slots);', 'view', 2],
    ['if (isset($slots)) unset($__slots);', 'view', 2],
    ['if (isset($__slots)) {}', 'view', 2],
    ['if (isset($__slots)) { unset($__slots); echo "side effect"; }', 'view', 2],
    ['if (isset($__slots)) echo "side effect";', 'view', 2],
    ['if (isset($__slots)) unset($__slots, $other);', 'view', 2],
    ['if (isset($__slots)) unset($__slots[0]);', 'view', 2],
    ['if (isset($__slots)) unset($slots);', 'view', 2],
]);

it('preserves the behavior of compiled Livewire slot cleanup', function (bool $hasSlots): void {
    $source = '<?php ' . ($hasSlots ? '$__slots = ["content"]; ' : '')
        . 'if (isset($__slots)) unset($__slots); return get_defined_vars();';
    [$code] = instrumentCode($source, strict: true, mainScope: 'view');
    $variables = (static fn (): array => eval('?>' . $code))();

    expect(array_key_exists('__slots', $variables))->toBeFalse();
})->with([true, false]);

/**
 * The lines of the probes the instrumented code hit on the file `t`, each once, in order.
 *
 * @param array<int, Probe> $probes
 *
 * @return list<int>
 */
function hitLinesOf(array $probes): array
{
    $lines = [];

    foreach (array_keys(Hits::$current['t'] ?? []) as $id) {
        foreach ($probes[$id]->lines() as $line) {
            $lines[$line] = $line;
        }
    }

    ksort($lines);

    return array_values($lines);
}

/** Three closures that read a value by `?->` with the member on a line of its own, called with the value given. */
function nullsafeOnLinesOfTheirOwn(string $value): string
{
    return <<<PHP
    <?php
    \$read = static function (\$chain) {
        return \$chain
            ?->name;
    };
    \$assign = static function (\$chain) {
        \$value = \$chain
            ?->name;
        return \$value;
    };
    \$chain = static function (\$chain) {
        return \$chain
            ?->next
            ?->name;
    };
    {$value}
    return [\$read(\$item), \$assign(\$item), \$chain(\$item)];
    PHP . "\n";
}

it('counts the line of a member a `?->` reads on a line of its own as not run when the value is null, but the line where PHP uses the value of the chain', function (bool $strict): void {
    // PCOV, php-code-coverage 14.6: the `RETURN` of lines 4 and 14 executed, the `FETCH_OBJ_R` of lines 8 and 13 not; each line is a branch of its own.
    [$code, $probes] = instrumentCode(nullsafeOnLinesOfTheirOwn('$item = null;'), $strict);
    Hits::$current['t'] = [];
    $result = runInstrumented($code);

    expect($result)->toBe([null, null, null])
        ->and(hitLinesOf($probes))->toContain(4, 14)
        ->not->toContain(8)
        ->not->toContain(13);
})->with([
    'plain' => false,
    'strict' => true,
]);

it('counts the line of a member a `?->` reads on a line of its own as run when the value is not null', function (bool $strict): void {
    [$code, $probes] = instrumentCode(nullsafeOnLinesOfTheirOwn("\$item = new stdClass();\n\$item->name = 'n';\n\$item->next = \$item;"), $strict);
    Hits::$current['t'] = [];
    $result = runInstrumented($code);

    expect($result)->toBe(['n', 'n', 'n'])
        ->and(hitLinesOf($probes))->toContain(4, 8, 13, 14);
})->with([
    'plain' => false,
    'strict' => true,
]);

it('gives the outcomes of a `?->` the line of its member past its value, and the null one the line the chain ends on where PHP uses its value, as a probe of its own outside strict mode', function (bool $strict): void {
    [$code, $probes] = instrumentCode("<?php\nreturn \$chain\n    ?->name;\n", $strict);

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}return \Sonda\Hits::nullsafe('f', 1, 2, $chain)
        ?->name;
    PHP . "\n"))
        ->and($probes[1])->toEqual(new Probe(null, true, '{main}', 2, 3, [3]))
        ->and($probes[2])->toEqual(new Probe(null, $strict, '{main}', 2, 3, [3]));
})->with([
    'plain' => false,
    'strict' => true,
]);

it('gives the outcomes of a `?->` no line where its member is on the line of its value, which counts with the code before it', function (): void {
    [$code, $probes] = instrumentCode("<?php\nreturn \$chain?->name;\n");

    expect($code)->toBe(expected(<<<'PHP'
    <?php
    {p0}return \Sonda\Hits::nullsafe('f', 1, null, $chain)?->name;
    PHP . "\n"))
        ->and($probes[1])->toEqual(new Probe(null, true, '{main}', 2, 2));
});

it('gives the null outcome of a `?->` no line where the chain goes on past the line it ends, or where nothing uses the value there', function (string $expression): void {
    [$code, $probes] = instrumentCode("<?php\nreturn {$expression};\n");
    preg_match('/nullsafe\(\'f\', (\d+), null, \$chain\)/', $code, $nullsafe);

    expect($nullsafe)->toHaveCount(2)
        ->and($probes[(int) $nullsafe[1]]->lines())->toBe([3]);
})->with([
    'a property after it' => ["\$chain\n    ?->next()\n    ->name"],
    'a call after it' => ["\$chain\n    ?->next\n    ->name()"],
    'a `?->` after it' => ["\$chain\n    ?->next\n    ?->name"],
    'a `?->` call after it' => ["\$chain\n    ?->next\n    ?->name()"],
    'a key after it' => ["\$chain\n    ?->list\n    ['k']"],
    'an assignment of it' => ["\$value = \$chain\n    ?->name"],
    'a property after it on its line, used on the next' => ["\$chain\n    ?->next->name\n    + 1"],
    'a call after it on its line, used on the next' => ["\$chain\n    ?->next->name()\n    + 1"],
    'a key after it on its line, used on the next' => ["\$chain\n    ?->list['k']\n    + 1"],
]);

it('gives the null outcome of a `?->` the line it ends on where it is the key of a read that goes on past it, which reads by the value there', function (): void {
    [, $probes] = instrumentCode("<?php\nreturn \$list[\$chain\n    ?->key\n];\n");

    expect($probes[2])->toEqual(new Probe(null, false, '{main}', 2, 3, [3]));
});

it('counts a return or an expression on the line of a parameter on its other lines, where PHP compiles the rest of it: php-code-coverage leaves that line out', function (string $declaration, string $statement, string $closing, string $function): void {
    // PCOV: `FETCH_OBJ_R` and `RETURN` on line 4; php-code-coverage takes the lines of the parameters out of the function.
    [, $probes] = instrumentCode("<?php\nclass A {\n    {$declaration} {$statement}\n        ->name; }{$closing}\n}\n");
    $first = array_values(array_filter($probes, static fn (Probe $probe): bool => $probe->functionName === $function))[0];

    expect($first)->toEqual(new Probe(3, true, $function, 3, 4, [4]));
})->with([
    'a method' => ['public function name(A $user): string {', 'return $user', '', 'A->name'],
    'a method, an expression' => ['public function name(A $user): void {', '$this->name = $user', '', 'A->name'],
    'a hook' => ['public string $name { set(string $value) {', '$this->name = $value', ' }', '{hook}'],
]);

it('counts a statement of a function on the line of a parameter on its other lines', function (): void {
    [, $probes] = instrumentCode("<?php\nfunction name(\$user) { return \$user\n    ->name; }\n");

    expect($probes[0])->toEqual(new Probe(2, true, 'name', 2, 3, [3]));
});

it('counts a statement on a line without a parameter, or in a closure, on its own line alone: php-code-coverage leaves only the lines of a parameter of a function or a method out', function (string $source, int $line): void {
    [, $probes] = instrumentCode($source);
    $statements = array_filter($probes, static fn (Probe $probe): bool => $probe->isBranch && $probe->line === $line);

    expect(array_values($statements)[0]->extraLines)->toBe([]);
})->with([
    'a closure' => ["<?php\n\$f = function (\$user) { return \$user\n        ->name; };\n", 2],
    'a body on its own line' => ["<?php\nfunction name(\$user) {\n    return \$user\n        ->name; }\n", 3],
    'a parameter on another line' => ["<?php\nfunction name(\n    \$user\n) { return \$user\n        ->name; }\n", 4],
    'a return without a value' => ["<?php\nfunction name(\$user) { return; }\n", 2],
]);

it('marks the line where the last operand of a short-circuit or a ternary ends compiling as run whenever it gives a value: the last arm of a match, through those nested in it', function (string $expression, int $line): void {
    // PCOV: `return $a\n && match ($x) {...}` with $a false runs line 6, the last arm, where PHP compiles the `BOOL` and the `RETURN`.
    [, $probes] = instrumentCode("<?php\nfunction f(\$a, \$b, \$x, \$y) {\n    return {$expression};\n}\n");

    expect($probes)->toContainEqual(new Probe($line, false, 'f', $line, $line));
})->with([
    'a match after `&&`' => ["\$a\n        && match (\$x) {\n            1 => true,\n            default => false,\n        }", 6],
    'a match after `??`' => ["\$a\n        ?? match (\$x) {\n            1 => 'one',\n            default => 'other',\n        }", 6],
    'a match in the else of a ternary' => ["\$a\n        ? 'yes'\n        : match (\$x) {\n            1 => 'one',\n            default => 'other',\n        }", 7],
    'a match in the last arm of a match' => ["\$a\n        && match (\$x) {\n            1 => true,\n            default => match (\$y) {\n                1 => true,\n                default => false,\n            },\n        }", 8],
    'a match in a ternary in the else of a ternary' => ["\$a\n        ? 'yes'\n        : (\$b ? 'b' : match (\$x) {\n            1 => 'one',\n            default => 'other',\n        })", 7],
    'a match after `??` in the else of a ternary' => ["\$a\n        ? 'yes'\n        : (\$b\n            ?? match (\$x) {\n            1 => 'one',\n            default => 'other',\n        })", 8],
    'a match without arms, which ends where it ends' => ["\$a\n        && match (\$x) {\n        }", 5],
]);

it('gives a match a short-circuit or a ternary ends with no line where it closes, past its last arm: PHP compiles nothing there', function (string $expression, int $closingLine): void {
    // php -p: the `BOOL` and the `RETURN` of `return $a\n && match ($x) {...}` on line 6, the last arm, nothing on line 7.
    [, $probes] = instrumentCode("<?php\nfunction f(\$a, \$b, \$x, \$y) {\n    return {$expression};\n}\n");
    $lines = array_merge(...array_map(static fn (Probe $probe): array => $probe->lines(), array_values($probes)));

    expect($lines)->not->toContain($closingLine);
})->with([
    'a match after `&&`' => ["\$a\n        && match (\$x) {\n            1 => true,\n            default => false,\n        }", 7],
    'a match after `??` in the else of a ternary' => ["\$a\n        ? 'yes'\n        : (\$b\n            ?? match (\$x) {\n            1 => 'one',\n            default => 'other',\n        })", 9],
]);

it('marks the end of a match on the line where its last arm ends compiling, through a ternary or a match that arm is', function (string $body, int $line, int $count): void {
    // PCOV: with the first arm taken, the line of the else of the ternary in the last arm runs, the line of the arm does not.
    [, $probes] = instrumentCode("<?php\nfunction f(\$x, \$y) {\n    return match (\$x + 1) {\n        1 => 'one',\n        default => {$body},\n    };\n}\n");
    $lineProbes = array_filter($probes, static fn (Probe $probe): bool => ! $probe->isBranch && $probe->line === $line);

    expect($lineProbes)->toHaveCount($count);
})->with([
    'a ternary, whose own value is on that line too' => ["\$y\n            ? 'a'\n            : 'b'", 7, 2],
    'a match, whose own last arm is on that line too' => ["match (\$y + 1) {\n            1 => 'a',\n            default => 'b',\n        }", 7, 2],
]);

it('marks the last arm of a match without a default arm as run only when the match gives a value: it throws on no arm, without running that line', function (int $code, bool $runsLastArm): void {
    // PCOV: `label(3)` runs `MATCH` on line 3 and `MATCH_ERROR`, not line 5.
    $source = "<?php\n\$label = static function (\$code) {\n    return match (\$code) {\n        1 => 'one',\n        2 => 'two',\n    };\n};\ntry { \$label({$code}); } catch (\\UnhandledMatchError) {}\n";
    [$code, $probes] = instrumentCode($source);
    Hits::$current['t'] = [];
    runInstrumented($code);

    expect(in_array(5, hitLinesOf($probes), true))->toBe($runsLastArm);
})->with([
    'no arm' => [3, false],
    'the first arm' => [1, true],
]);

it('probes the last arm of a match without a default arm right after the match, whatever its subject', function (string $subject): void {
    [$code] = instrumentCode("<?php\nreturn match ({$subject}) {\n    1 => 'one',\n    2 => 'two',\n};\n");

    expect($code)->toBe(expected("<?php\n{p0}return {a}match ({$subject}) {\n    1 => {o2}'one'{c},\n    2 => {o3}'two'{c},\n}{z1};\n"));
})->with([
    'a variable' => ['$x'],
    'an expression' => ['$x + 1'],
]);

it('counts the line where a function an arrow function returns ends as a line of the arrow function, where PHP returns it', function (string $expression, int $line): void {
    // PCOV: the `RETURN` of the arrow function on the line of the `}` of the closure it returns.
    [, $probes] = instrumentCode("<?php\n\$f = fn (\$v) => {$expression};\n");
    [, $byReference] = instrumentCode("<?php\n\$f = fn &(array &\$v) => {$expression};\n");

    expect($probes[1]->lines())->toContain($line)
        ->and($byReference[1]->lines())->toContain($line);
})->with([
    'a closure' => ["function () use (\$v) {\n    return \$v;\n}", 4],
    'a static closure' => ["static function () use (\$v) {\n    return \$v;\n}", 4],
    'an array of a closure' => ["[function () {\n    return 1;\n}]", 4],
    'an arrow function that ends with a heredoc, on the line of the token after it' => ["fn () => <<<X\n    inner\n    X", 4],
]);

it('takes no line of a function an arrow function holds where the arrow function goes on past it, and each line once', function (string $expression, array $lines): void {
    [, $probes] = instrumentCode("<?php\n\$f = fn (\$v) => {$expression};\n");

    expect($probes[1]->lines())->toBe($lines);
})->with([
    'a closure before the last item' => ["[function () {\n    return 1;\n},\n    \$v]", [2, 5, 2]],
    'a closure on the line of the arrow function' => ['function () { return 1; }', [2, 2]],
]);

it('counts the line where a function a return gives back ends as a line of the return, past its own', function (string $statement, array $lines): void {
    // PCOV: the `RETURN` of `return fn () => <<<X` on the line of the closing label, where the arrow function ends.
    [, $probes] = instrumentCode("<?php\nfunction f(\$v) {\n    {$statement};\n}\n");

    expect($probes[0]->extraLines)->toBe($lines);
})->with([
    'an arrow function that ends with a heredoc' => ["return fn () => <<<X\n        inner\n        X", [5]],
    'a closure' => ["return function () use (\$v) {\n        return \$v;\n    }", [5]],
    'a closure on the line of the return' => ['return function () { return 1; }', []],
    'a closure an assignment takes' => ["\$f = function () {\n        return 1;\n    }", []],
]);

it('counts a block on no line of its own, its braces holding no code, and what it holds on the lines of its statements', function (): void {
    // PCOV: no data for the lines of `{}` and of the braces of `{ ... }`.
    [, $probes] = instrumentCode("<?php\n\$a = 1;\n{}\n{\n    \$b = 2;\n}\n");

    expect($probes)->toEqual([
        0 => new Probe(2, false, '{main}', 0, 0),
        1 => new Probe(null, false, '{main}', 0, 0),
        2 => new Probe(null, false, '{main}', 0, 0),
        3 => new Probe(5, false, '{main}', 0, 0),
    ]);
});

it('counts a value PHP folds in the initializer of a static variable it evaluates at run time on the line of the variable, where PHP folds it', function (string $operand, int $line, bool $hasLine): void {
    // php -p: `QM_ASSIGN null` on line 3, the line of `static $x`, for `?: null` on line 4.
    [, $probes] = instrumentCode("<?php\nfunction f(\$a) {\n    static \$x = g(\$a)\n        {$operand};\n}\n");
    $lines = array_merge(...array_map(static fn (Probe $probe): array => $probe->lines(), array_values($probes)));

    expect(in_array($line, $lines, true))->toBe($hasLine);
})->with([
    'a constant' => ['?: null', 4, false],
    'an operation' => ['?: 1 + 2', 4, false],
    'the else of a ternary' => ["? 'yes'\n        : false", 5, false],
    'after `??`' => ['?? PHP_INT_MAX', 4, false],
    'a literal, which keeps its line' => ["?: 'a'", 4, true],
]);

it('counts a ternary or a `??` PHP folds in the initializer of a static variable on the line of the literal it comes down to, which keeps its own', function (string $operand, array $lines, array $otherLines): void {
    // php -p: for `g($a) ?? (true\n ? 'a'\n : 'b')`, `QM_ASSIGN string("a")` and `BIND_STATIC` on line 4, the line of `? 'a'`, nothing on line
    // 5; for a constant it picks, `QM_ASSIGN int(8)` on line 3, the line of the variable.
    [, $probes] = instrumentCode("<?php\nfunction f(\$a) {\n    static \$x = g(\$a) ?? {$operand};\n}\n");
    $probed = array_merge(...array_map(static fn (Probe $probe): array => $probe->lines(), array_values($probes)));

    expect(array_values(array_intersect([4, 5], $probed)))->toBe($lines)
        ->and(array_values(array_diff([4, 5], $probed)))->toBe($otherLines);
})->with([
    'a ternary that picks a literal' => ["(true\n        ? 'a'\n        : 'b')", [4], [5]],
    'a ternary that picks the other literal' => ["(false\n        ? 'a'\n        : 'b')", [5], [4]],
    'a `??` that picks a literal' => ["(null\n        ?? 'a')", [4], [5]],
    'a ternary that picks a constant, a new value' => ["(true\n        ? PHP_INT_SIZE\n        : 2)", [], [4, 5]],
]);

it('leaves alone a ternary PHP folds in an item of an array the initializer of a static variable builds as code, key or value', function (string $initializer): void {
    // php -p, for `static $x = [(true\n ? 'a'\n : 'b'), g($a)];`: `INIT_ARRAY` with `g($a)` on line 3, `ADD_ARRAY_ELEMENT string("a")` on line 4.
    [, $probes] = instrumentCode("<?php\nfunction f(\$a) {\n    static \$x = {$initializer};\n}\n");
    $branches = array_values(array_map(static fn (Probe $probe): ?int => $probe->line, array_filter($probes, static fn (Probe $probe): bool => $probe->isBranch)));

    expect($branches)->toBe([3]);
})->with([
    'a value' => ["[(true\n        ? 'a'\n        : 'b'), g(\$a)]"],
    'a key' => ["[(true\n        ? 'k'\n        : 'j') => g(\$a), g(\$a)]"],
]);

it('probes a ternary of a constant condition in the initializer of a static variable under what PHP does not fold through, which compiles it as code', function (): void {
    // php -p, for `static $x = @(true\n ? 1\n : 2);`: `JMPZ bool(true)` on line 3, `QM_ASSIGN int(1)` on line 4, `QM_ASSIGN int(2)` on line 5.
    [, $probes] = instrumentCode("<?php\nfunction f() {\n    static \$x = @(true\n        ? 1\n        : 2);\n}\n");
    $branches = array_values(array_map(static fn (Probe $probe): ?int => $probe->line, array_filter($probes, static fn (Probe $probe): bool => $probe->isBranch)));

    expect($branches)->toBe([3, 4, 5]);
});

it('counts the line where the code of the initializer of a static variable starts past the line of the variable, the first time it runs', function (string $initializer, int $line): void {
    // php -p, for `static $x =\n g($a) ?: [1,\n 2];`: `INIT_FCALL`, `DO_FCALL` and `JMP_SET` on line 4, `QM_ASSIGN array(...)` and
    // `BIND_STATIC` on line 3.
    [$code, $probes] = instrumentCode("<?php\n\$f = static function (\$a) {\n    static \$x = {$initializer};\n    return \$x;\n};\n\$f(1);\n\$f(1);\n");
    $lineProbes = array_filter($probes, static fn (Probe $probe): bool => ! $probe->isBranch && $probe->line === $line);
    Hits::$current['t'] = [];
    runInstrumented($code);

    expect($lineProbes)->toHaveCount(1)
        ->and(Hits::$current['t'][array_key_first($lineProbes)] ?? 0)->toBe(1);
})->with([
    'a short ternary' => ["\n        intval(\$a) ?: [1,\n            2]", 4],
    'an array whose first item starts past the variable' => ["[\n        intval(\$a) ?: [1,\n            2],\n    ]", 4],
    'an array whose first item is a key and a value' => ["[\n        'k' => intval(\$a),\n    ]", 4],
    'an array whose first key is a literal on a line of its own, which gives no code' => ["[\n        'k'\n            => intval(\$a),\n    ]", 5],
    'an array whose first key is code' => ["[\n        intval(\$a)\n            => 1,\n    ]", 4],
    'an array that starts with a literal' => ["[\n        1,\n        intval(\$a),\n    ]", 4],
]);

it('adds no probe of the initializer of a static variable whose code starts on the line of the variable, nor of one PHP folds', function (string $initializer): void {
    [, $probes] = instrumentCode("<?php\nfunction f(\$a) {\n    static \$x = {$initializer};\n}\n");

    expect(array_values(array_map(static fn (Probe $probe): ?int => $probe->line, $probes)))->toBe([3]);
})->with([
    'a call' => ['g($a)'],
    'an empty array' => ['[]'],
    'an array PHP folds' => ["[\n        1,\n    ]"],
]);

it('counts a value PHP folds on its own line outside the initializer of a static variable, and in a function the initializer holds', function (string $source): void {
    // php -p: `QM_ASSIGN null` on line 4 in the arrow function `static $x = g(static fn ($v) => $v\n ?: null)` holds.
    [, $probes] = instrumentCode($source);
    $lines = array_map(static fn (Probe $probe): ?int => $probe->line, array_values($probes));

    expect($lines)->toContain(4);
})->with([
    'code' => ["<?php\nfunction f(\$a) {\n    \$x = g(\$a)\n        ?: null;\n}\n"],
    'a closure in the initializer' => ["<?php\nfunction f(\$a) {\n    static \$x = g(static function (\$v) { return \$v\n        ?: null; });\n}\n"],
    'an arrow function in the initializer' => ["<?php\nfunction f(\$a) {\n    static \$x = g(static fn (\$v) => \$v\n        ?: null);\n}\n"],
]);

it('gives an operand that is a match on a variable of the function no line where PHP compiles nothing on the line it starts, and the line where it compares there', function (string $match, ?int $line): void {
    // php -p: for `$x => 'elvis'`, `IS_IDENTICAL` and `MATCH_ERROR` on line 4, nothing on line 3; a jump table, `MATCH` on line 3.
    [, $probes] = instrumentCode("<?php\n\$r = \$y\n    ?: {$match};\n");
    $operand = array_values(array_filter($probes, static fn (Probe $probe): bool => $probe->isBranch && $probe->lineStart === 3 && $probe->lineEnd > 3))[0];

    expect($operand->line)->toBe($line);
})->with([
    'compared on the line of its arm' => ["match (\$x) {\n        \$x => 'elvis',\n    }", null],
    'with a default arm' => ["match (\$x) {\n        1 => 'one',\n        default => 'other',\n    }", null],
    'a jump table' => ["match (\$x) {\n        1 => 'one',\n        2 => 'two',\n    }", 3],
    'a condition PHP folds to a value of its own' => ["match (\$x) {\n        PHP_INT_MAX => 'max',\n    }", 3],
    'a subject with code of its own' => ["match (\$x + 1) {\n        \$x => 'elvis',\n    }", 3],
]);

it('counts a statement that starts with a match PHP compares on the lines of its arms on no line, where PHP compiles the rest of it past the match', function (string $statement, ?int $line): void {
    // PCOV: no data for the line of `$s .= match (true) {`, `ASSIGN_OP` on the line of the last arm, nor for that of `return ['k' => match ($x) {`, `INIT_ARRAY` there.
    $match = "match (\$x) {\n        1 => 'one',\n        default => 'other',\n    }";
    [, $probes] = instrumentCode("<?php\nfunction f(\$x, \$s) {\n    " . str_replace('MATCH', $match, $statement) . "\n}\n");

    expect($probes[0]->line)->toBe($line);
})->with([
    'a compound assignment to a variable' => ['$s .= MATCH;', null],
    'a compound assignment of a cast' => ['$s .= (string) MATCH;', null],
    'a return of a compound assignment' => ['return $s .= MATCH;', null],
    'an assignment, on the line of its variable' => ['$s = MATCH;', 3],
    'a ??=, which reads the variable first' => ['$s ??= MATCH;', 3],
    'a compound assignment to an element, on the line of its variable' => ["\$s['k'] .= MATCH;", 3],
    'a compound assignment to a variable variable, which PHP fetches first' => ['$$s .= MATCH;', 3],
    'an array' => ['return [MATCH];', null],
    'an array by a literal key' => ["return ['k' => MATCH];", null],
    'an array by a key that is code' => ['return [f(1, 2) => MATCH];', 3],
    'an array in an array' => ["return ['k' => ['j' => MATCH]];", null],
    'an array whose first item is another' => ['return [$s, MATCH];', 3],
    'an array of no items' => ['return [];', 3],
    'an array assigned' => ["\$s = ['k' => MATCH];", 3],
]);

it('gives an item past a match in an array no line where PHP compiles nothing on the line it starts', function (string $item, bool $runs): void {
    // PCOV: no data for line 8 of `'l' => match ($a) {`, compared on the lines of its arms.
    $match = "match (\$a) {\n        1 => 'one',\n        default => 'other',\n    }";
    $run = linesRunByClosure('', "return [{$match},\n    " . str_replace('MATCH', $match, $item) . ",\n    ];", '1, 2');

    expect(in_array(8, $run, true))->toBe($runs);
})->with([
    'a match' => ['MATCH', false],
    'a match by a literal key' => ["'l' => MATCH", false],
    'a match by a literal key on a line of its own' => ["'l'\n    => MATCH", false],
    'a match on a constant' => ["'l' => match (true) {\n        \$a === 1 => 'one',\n    }", false],
    'a match after a literal in an operation' => ["'l' => 'x' . MATCH", false],
    'a match after a variable in an operation' => ["'l' => \$v . MATCH", false],
    'a match after code in an operation' => ["'l' => -\$v . MATCH", true],
    'a match in an array' => ["'l' => [MATCH]", false],
    'a match by a key that is code' => ['-$v => MATCH', true],
    'a match on code' => ["'l' => match (-\$v) {\n        -2 => 'two',\n    }", true],
    'a jump table' => ["'l' => match (\$a) {\n        1 => 'one',\n        2 => 'two',\n    }", true],
    'a literal' => ["'l' => 1", true],
    'a value PHP folds' => ["'l' => 1 + 1", true],
    'a variable' => ["'l' => \$v", true],
]);

/** The lines instrumented code runs on, from a closure `$f` it calls with the arguments given: `$a`, then `$v`. */
function linesRunByClosure(string $prefix, string $body, string $arguments): array
{
    [$code, $probes] = instrumentCode("<?php\n{$prefix}\n\$f = static function (\$a, \$v) {\n    {$body}\n};\n\$f({$arguments});\n");
    Hits::$current['t'] = [];
    runInstrumented($code);

    return hitLinesOf($probes);
}

/** A function of the user the process has before the code that calls it is instrumented. */
function sondaDeclaredBefore(mixed $first, mixed $second): mixed
{
    return $first;
}

it('marks the line where a short-circuit or a ternary gives its value as run when its left side decides only where PCOV counts code there: not a value PHP sends to a function of its own (`SEND_VAL`)', function (string $prefix, string $call, bool $runs): void {
    // PCOV: `return var_export($a ?? match ($v) {...}, true)` with $a set jumps to `SEND_VAL` on line 6, which it skips; to a method, `SEND_VAL_EX` there, which it counts.
    $value = "\$a ?? match (\$v) {\n        1 => 'one',\n        default => 'x',\n    }";

    $body = 'try { return ' . str_replace('VALUE', $value, $call) . '; } catch (\\Throwable) { return null; }';

    expect(in_array(6, linesRunByClosure($prefix, $body, "'set', 1"), true))->toBe($runs);
})->with([
    'a function of PHP' => ['', 'var_export(VALUE, true)', false],
    'a function of PHP by its full name in a namespace' => ['namespace N;', '\var_export(VALUE, true)', false],
    'a function of PHP imported into a namespace' => ['namespace N; use function var_export;', 'var_export(VALUE, true)', false],
    'a function of PHP after a ternary' => ['', "var_export(\$a ? 'a' : match (\$v) {\n        1 => 'one',\n        default => 'x',\n    }, true)", false],
    'a function of PHP after `||`' => ['', "var_export(\$a || match (\$v) {\n        1 => true,\n        default => false,\n    }, true)", false],
    'a function in a namespace PHP resolves as it runs' => ['namespace N;', 'var_export(VALUE, true)', true],
    'a function of PHP by a literal, which PHP takes for its full name' => ['', "('var_export')(VALUE, true)", false],
    'a function of PHP by a literal of its full name' => ['namespace N;', "'\\\\var_export'(VALUE, true)", false],
    'a function PHP calls by a value' => ['', '(fn ($first, $second) => $first)(VALUE, true)', true],
    'a literal that names no function, which PHP looks for before the arguments' => ['', "''(VALUE, true)", false],
    'a method' => ['', '(new \ArrayObject())->offsetSet(VALUE, 1)', true],
    'a function of PHP by a named argument' => ['', 'var_export(value: VALUE, return: true)', true],
    'a function PHP compiles to code of its own' => ['', "in_array(VALUE, ['one', 'x'])", true],
    'a function of PHP after the parameters it takes' => ['', "array_push(\$a, 1, VALUE, 2)", false],
    'a function of PHP by reference' => ['', "settype(VALUE, 'int')", true],
    'a function declared after the file is instrumented' => ['if (true) { function sondaDeclaredLater($first, $second) { return $first; } }', 'sondaDeclaredLater(VALUE, 1)', true],
    'a function of the user declared before the file is instrumented, which PHP knows while compiling only in some runs' => ['', 'sondaDeclaredBefore(VALUE, 1)', true],
    'the last argument, whose call the return uses on that line' => ['', 'strtoupper(VALUE)', true],
]);

it('marks the line where a value unpacked into a call ends as run only where the call uses its value on that line: PCOV skips `SEND_UNPACK`', function (string $call, string $arguments, bool $runs): void {
    // PCOV: `array_merge(...($a ?? match ($v) {...}), ...)` with $a set jumps to `SEND_UNPACK` on line 6.
    $value = "\$a ?? match (\$v) {\n        1 => [[1]],\n        default => [[2]],\n    }";

    expect(in_array(6, linesRunByClosure('', 'return ' . str_replace('VALUE', $value, $call) . ';', $arguments), true))->toBe($runs);
})->with([
    'before another argument' => ['(new \ArrayObject())->offsetSet(...(VALUE), ...[1])', '[0], 1', false],
    'the last argument of a call the return uses' => ['array_merge(...(VALUE))', '[[0]], 1', true],
]);

it('marks the last arm of a match as run only when that arm runs where the match is an argument PHP sends without code PCOV counts, before another argument', function (): void {
    // PCOV: `var_export(match ($v) {...}, true)` with the first arm taken: `SEND_VAL` alone on the line of the last arm.
    $match = "match (\$v) {\n        1 => 'one',\n        default => 'x',\n    }";

    expect(linesRunByClosure('', "return var_export({$match}, true);", '0, 1'))->not->toContain(6)
        ->and(linesRunByClosure('', "return strtoupper({$match});", '0, 1'))->toContain(6);
});

it('marks the lines where the code around a short-circuit or a ternary that ends with a match goes on past it as run whenever it gives a value', function (string $body, string $arguments): void {
    // PCOV: `($a ?? match ($v) {...}) + 10` with $a set runs line 7, the `ADD`; `var_export($a ?? match ($v) {...}, true)`, the `RETURN` there.
    $value = "\$a ?? match (\$v) {\n        1 => 1,\n        default => 2,\n    }";

    expect(linesRunByClosure('', str_replace('VALUE', $value, $body), $arguments))->toContain(7);
})->with([
    'an operation' => ['return (VALUE) + 10;', '5, 1'],
    'a call' => ['return var_export(VALUE, true);', '5, 1'],
    'a ternary' => ["return var_export(\$a ? 'a' : match (\$v) {\n        1 => 1,\n        default => 2,\n    }, true);", '5, 1'],
]);

it('probes no line past a short-circuit whose last operand ends on the line PHP compiles its end on', function (): void {
    [, $probes] = instrumentCode("<?php\nfunction f(\$a, \$b) {\n    return (\$a ?? \$b)\n        + 10;\n}\n");
    $lines = array_merge(...array_map(static fn (Probe $probe): array => $probe->lines(), array_values($probes)));

    expect($lines)->not->toContain(4);
});

it('counts a statement on the line of a parameter on its other lines only where PHP compiles code of it: not a line of closing brackets alone', function (string $statement, array $lines): void {
    // PCOV: `function k($a) { return strlen($a\n    ); }` runs `STRLEN` and `RETURN` on line 2, nothing on line 3.
    [, $probes] = instrumentCode("<?php\nfunction k(\$a) { {$statement}\n}\n");

    expect($probes[0]->extraLines)->toBe($lines);
})->with([
    'a call' => ["return strlen(\$a\n    );", []],
    'an array' => ["return [\$a\n    ];", []],
    'an array of a match' => ["return [match (\$a) { 1 => 'one', default => 'other' }\n    ];", []],
    'a yield' => ["yield [\$a\n    ];", []],
    'an operand on the next line' => ["return \$a\n    + 1;", [3]],
    'a heredoc on the next line, on the line of its text' => ["return \$a . <<<X\n    text\n    X;", [3]],
    'each line once' => ["return \$a\n    + 1 + 2;", [3]],
    'a literal an assignment writes, on the line of its variable' => ["\$a =\n    'literal';", []],
]);

it('counts the closing brace of a function on the line where its last statement, on the line of a parameter, ends: PHP returns there once that statement is done', function (string $statement, array $lines): void {
    // PCOV: `GENERATOR_RETURN` on line 3 for `function g($a) { yield [$a\n    ]; }`.
    [, $probes] = instrumentCode("<?php\nfunction g(\$a) { {$statement} }\n");

    expect($probes[0]->extraLines)->toBe($lines);
})->with([
    'an expression' => ["yield [\$a\n    ];", [3]],
    'a return, which leaves before' => ["return [\$a\n    ];", []],
    'a throw, which leaves before' => ["throw new Exception(\$a\n    );", []],
    'a statement before another' => ["g(\$a\n    ); \$b = 1;", []],
    'an if, which is no return, echo or expression' => ["if (\$a) {\n    echo 1; }", []],
]);

it('counts a statement on its other lines where a closure or a class it makes holds a statement on its first: php-code-coverage counts that line with the function', function (string $statement, array $lines): void {
    // PCOV: `SEND_VAR` of `$items` on line 3 for `$a = array_map(function ($v) { return $v; },\n    $items);`.
    [, $probes] = instrumentCode("<?php\n{$statement}\n");

    expect($probes[0]->extraLines)->toBe($lines);
})->with([
    'a closure' => ["\$a = array_map(function (\$v) { return \$v * 2; },\n    \$items);", [3]],
    'a class with a property' => ["\$a = array_merge([new class { public \$p = 1; }],\n    \$items);", [3]],
    'a class with a method' => ["\$a = count([new class { public function m() { return 1; } }],\n    count(\$items));", [3]],
    'a closure whose statements start on its next line' => ["\$a = array_map(function (\$v) {\n    return \$v; },\n    \$items);", []],
    'a closure whose first statement only is on its first line' => ["\$a = array_map(function (\$v) { \$w = \$v;\n    return \$w; },\n    \$items);", [4]],
    'a closure without statements' => ["\$a = array_map(function (\$v) {},\n    \$items);", []],
    'an arrow function' => ["\$a = array_map(fn (\$v) => \$v,\n    \$items);", []],
]);

it('counts the line past the first where a statement makes a closure or a class that holds a statement there, which PHP makes whenever the statement gets to it', function (string $statement, array $lines): void {
    // PCOV: `DECLARE_LAMBDA_FUNCTION` on line 3 for `array_map(\n    function ($v) { return $v; },\n    $items\n)`, which runs if the closure never does.
    [, $probes] = instrumentCode("<?php\n{$statement}\n");

    expect($probes[0]->extraLines)->toBe($lines);
})->with([
    'a closure' => ["\$a = array_map(\n    function (\$v) { return \$v * 2; },\n    \$items\n);", [3]],
    'a closure, in a return' => ["return array_map(\n    function (\$v) { return \$v * 2; },\n    \$items\n);", [3]],
    'a class with a method' => ["\$a = array_merge(\n    [new class { public function m() { return 1; } }],\n    \$items\n);", [3]],
    'a closure whose statements start on its next line' => ["\$a = array_map(\n    function (\$v) {\n        return \$v;\n    },\n    \$items\n);", []],
    'a closure an operand evaluated on some paths makes' => ["\$a = \$b\n    ?: array_map(function (\$v) { return \$v; }, \$items);", []],
]);

it('counts an operand evaluated on some paths on its other lines where a closure it makes holds a statement on its first', function (string $namespace, array $lines): void {
    // PCOV: `SEND_VAR` of `$items` on line 4 to `array_map`, but `SEND_VAR_EX`, which it skips, where PHP falls back from the name in a namespace.
    [, $probes] = instrumentCode("<?php\n{$namespace}\n\$c = \$a ?: array_map(function (\$v) { return \$v; },\n    \$items);\n");
    $operand = array_values(array_filter($probes, static fn (Probe $probe): bool => $probe->isBranch && $probe->lineEnd === 4))[0];

    expect($operand->extraLines)->toBe($lines);
})->with([
    'a function of PHP' => ['', [4]],
    'a function of PHP by a name PHP falls back from' => ['namespace N;', []],
]);

it('counts a later line of a statement a closure or a class on its first line takes out only where PHP sends an argument there by an opcode PCOV counts', function (string $before, string $call, array $lines, string $after = ''): void {
    // PCOV: `SEND_VAR` of `$items` on line 4 to a function PHP knows while compiling, but `SEND_VAR_EX` to one it
    // resolves only as it runs and `SEND_VAL` of a literal to one it knows, which it skips; `SEND_VAL_EX` of a literal to the others.
    // After an argument unpacked or named out of order, `CHECK_UNDEF_ARGS` on the line PHP stays on after the last one, which it counts.
    [, $probes] = instrumentCode("<?php\n{$before}\n\$a = {$call};{$after}\n");
    $statement = array_values(array_filter($probes, static fn (Probe $probe): bool => $probe->line === 3))[0];

    expect($statement->extraLines)->toBe($lines);
})->with([
    'a variable to a function of PHP' => ['', "array_map(function (\$v) { return \$v; },\n    \$items)", [4]],
    'a variable to a function the file declares before' => ['function g($f, $x) {}', "g(function (\$v) { return \$v; },\n    \$items)", [4]],
    'a variable by the name of its parameter' => ['', "array_map(callback: function (\$v) { return \$v; },\n    array: \$items)", [4]],
    'a variable past the parameters' => ['', "strrev(function (\$v) { return \$v; },\n    \$items)", [4]],
    'a variable past the parameters, into a variadic that takes a value' => ['function g($f, ...$rest) {}', "g(function (\$v) { return \$v; }, \$a,\n    \$items)", [4]],
    'a variable to a static method PHP resolves' => ['final class K { public static function s($f, $x) {} } function t($items) {', "K::s(function (\$v) { return \$v; },\n    \$items)", [4], "\n}"],
    'a variable to a function PHP compiles to code of its own' => ['', "call_user_func(function (\$v) { return \$v; },\n    \$items)", [4]],
    'a literal to a function PHP compiles to code of its own' => ['', "call_user_func(function (\$v) { return \$v; },\n    5)", [4]],
    'a literal to a method' => ['', "\$o->m(function (\$v) { return \$v; },\n    5)", [4]],
    'a value with code of its own' => ['namespace N;', "array_map(function (\$v) { return \$v; },\n    g(\$items))", [4]],
    'a value with code of its own, to a function of PHP' => ['', "\\array_map(function (\$v) { return \$v; },\n    \\strrev(\$items))", [4]],
    'an array of literals to a method, on the line of its first item' => ['', "\$o->m(function (\$v) { return \$v; },\n    [\n        1])", [5]],
    'an array of literals to a method, on the line of the first operand of its first item' => ['', "\$o->m(function (\$v) { return \$v; },\n    [\n        -\n        1])", [6]],
    'an array of literals by a name, on the line of its first item' => ['', "\$o->m(function (\$v) { return \$v; }, a: \$x, c: [\n    1])", [4]],
    'an empty array to a method, on the line of its `]`' => ['', "\$o->m(function (\$v) { return \$v; }, [\n    ], 1)", [4]],
    'a variable to a function of PHP by a name PHP falls back from' => ['namespace N;', "array_map(function (\$v) { return \$v; },\n    \$items)", []],
    'a variable to a method' => ['', "\$o->m(function (\$v) { return \$v; },\n    \$items)", []],
    'a variable to a static method PHP resolves only as it runs' => ['', "K::m(function (\$v) { return \$v; },\n    \$items)", []],
    'a variable to a constructor' => ['', "new K(function (\$v) { return \$v; },\n    \$items)", []],
    'a variable to a function the file declares later' => ['', "g(function (\$v) { return \$v; },\n    \$items); function g(\$f, \$x) {}", []],
    'a variable to a function declared in a function' => ['function h() { function g($f, $x) {} }', "g(function (\$v) { return \$v; },\n    \$items)", []],
    'a variable to a private method of `$this`' => ['class K { private function p($f, $x) {} function t($items) {', "\$this->p(function (\$v) { return \$v; },\n    \$items)", [4], "\n} }"],
    'a variable to a final method of `$this`' => ['class K { final function p($f, $x) {} function t($items) {', "\$this->p(function (\$v) { return \$v; },\n    \$items)", [4], "\n} }"],
    'a variable to a private method of `$this`, in braces, in another case' => ['class K { private function p($f, $x) {} function t($items) {', "\$this->{'P'}(function (\$v) { return \$v; },\n    \$items)", [4], "\n} }"],
    'a variable a private method of `$this` takes by reference' => ['class K { private function p($f, &$x) {} function t($items) {', "\$this->p(function (\$v) { return \$v; },\n    \$items)", [], "\n} }"],
    'a literal to a private method of `$this`' => ['class K { private function p($f, $x) {} function t() {', "\$this->p(function (\$v) { return \$v; },\n    5)", [], "\n} }"],
    'a variable to a public method of `$this`, which another class may replace' => ['final class K { public function p($f, $x) {} function t($items) {', "\$this->p(function (\$v) { return \$v; },\n    \$items)", [], "\n} }"],
    'a variable to a private method of `$this` declared later' => ['class K { function t($items) {', "\$this->p(function (\$v) { return \$v; },\n    \$items)", [], "\n} private function p(\$f, \$x) {} }"],
    'a variable to a private method of `$this` in a trait' => ['trait K { private function p($f, $x) {} function t($items) {', "\$this->p(function (\$v) { return \$v; },\n    \$items)", [], "\n} }"],
    'a variable to a method of `$this` the class does not declare' => ['class K { function t($items) {', "\$this->p(function (\$v) { return \$v; },\n    \$items)", [], "\n} }"],
    'a variable to a private method of `$this` in a closure' => ['class K { private function p($f, $x) {} function t($items) { return function () use ($items) {', "\$this->p(function (\$v) { return \$v; },\n    \$items)", [], "\n}; } }"],
    'a variable to a method of `$this` out of a class' => ['', "\$this->p(function (\$v) { return \$v; },\n    \$items)", []],
    'a variable to a private method of another object' => ['class K { private function p($f, $x) {} function t($items) {', "\$o->p(function (\$v) { return \$v; },\n    \$items)", [], "\n} }"],
    'a variable to a method of `$this` by a name the run computes' => ['class K { private function p($f, $x) {} function t($items, $name) {', "\$this->\$name(function (\$v) { return \$v; },\n    \$items)", [], "\n} }"],
    'a literal by its name to a function PHP compiles to code of its own, but for the name' => ['', "call_user_func_array(function (\$v) { return \$v; },\n    args: ['lit'])", []],
    'a literal to a function PHP compiles to code of its own, but for an argument unpacked' => ['', "call_user_func(function (\$v) { return \$v; },\n    'lit',\n    ...\$l)", [5]],
    'a variable to the function the call is in' => ['function g($f, $x) {', "g(function (\$v) { return \$v; },\n    \$items)", [], "\n}"],
    'a variable to the function a closure the call is in is in' => ['function g($f, $x) { $h = function ($items) {', "g(function (\$v) { return \$v; },\n    \$items)", [], "\n}; }"],
    'a literal to the function the call is in' => ['function g($f, $x) {', "g(function (\$v) { return \$v; },\n    5)", [4], "\n}"],
    'a variable PHP passes by reference' => ['', "preg_match('/a/', function (\$v) { return \$v; },\n    \$matches)", []],
    'a variable a function the file declares takes by reference' => ['function g($f, &$x) {}', "g(function (\$v) { return \$v; },\n    \$items)", []],
    'a variable into a variadic that takes a reference' => ['function g($f, &...$rest) {}', "g(function (\$v) { return \$v; },\n    \$items)", []],
    'a variable a static method PHP resolves takes by reference' => ['final class K { public static function s($f, &$x) {} } function t($items) {', "K::s(function (\$v) { return \$v; },\n    \$items)", [], "\n}"],
    'a variable by its name, to a static method PHP resolves that takes it by reference' => ['final class K { public static function s($f, &$x) {} } function t($items) {', "K::s(function (\$v) { return \$v; },\n    x: \$items)", [], "\n}"],
    'a variable into a variadic of a static method PHP resolves that takes a reference' => ['final class K { public static function s($f, &...$rest) {} } function t($items) {', "K::s(function (\$v) { return \$v; }, \$a,\n    \$items)", [], "\n}"],
    'a variable a method of the class takes by reference, by `self::`' => ['final class K { public static function s($f, &$x) {} public function t($items) {', "self::s(function (\$v) { return \$v; },\n    \$items)", [], "\n} }"],
    'a variable a method of a class the class extends takes by reference' => ['class P { public static function s($f, &$x) {} } final class K extends P {} function t($items) {', "K::s(function (\$v) { return \$v; },\n    \$items)", [], "\n}"],
    'a variable a method of the class takes by value, overriding one by reference' => ['class P { public static function s($f, &$x) {} } final class K extends P { public static function s($f, $x) {} } function t($items) {', "K::s(function (\$v) { return \$v; },\n    \$items)", [4], "\n}"],
    'a literal by a name out of order, to a static method PHP resolves' => ['final class K { public static function s($f, $a, $b = 0) {} } function t() {', "K::s(function (\$v) { return \$v; }, b: 1,\n    a: 2)", [4], "\n}"],
    'a variable past the parameters, into a variadic that takes a reference' => ['function g($f, &...$rest) {}', "g(function (\$v) { return \$v; }, \$a,\n    \$items)", []],
    'a variable past the parameters, into a variadic of a function of PHP that takes a reference' => ['', "sscanf(function (\$v) { return \$v; }, \$f, \$a,\n    \$items)", []],
    'a variable by the name of a variadic' => ['function g($f, ...$rest) {}', "g(function (\$v) { return \$v; },\n    rest: \$items)", []],
    'a variable by the name of a variadic of a function of PHP' => ['', "array_merge(function (\$v) { return \$v; },\n    arrays: \$items)", []],
    'a variable by a name no parameter has' => ['', "array_map(function (\$v) { return \$v; },\n    nothing: \$items)", []],
    'a variable unpacked, which PHP checks after it' => ['', "array_map(function (\$v) { return \$v; },\n    ...\$items)", [4]],
    'a variable unpacked into a method, which PHP checks after it' => ['', "\$o->m(function (\$v) { return \$v; },\n    ...\$items)", [4]],
    'a literal by a name out of order, which PHP checks after it' => ['', "array_filter(callback: function (\$v) { return \$v; },\n    array: [1])", [4]],
    'a variable PHP passes by reference, after a name out of order' => ['', "preg_replace_callback('/a/', function (\$m) { return 'b'; }, 'a',\n    flags: 0, count: \$c)", [4]],
    'a literal by a name out of order, to a function the file declares before' => ['function g($f, $a, $b = 0) {}', "g(function (\$v) { return \$v; }, b: 1,\n    a: 2)", [4]],
    'a literal by its name in order, to a function the file declares before' => ['function g($f, $a) {}', "g(function (\$v) { return \$v; },\n    a: 2)", []],
    'a variable by a name, to a method of a value a closure gives' => ['', "(function () { return new K(); })()->m(\n    a: \$items)", [4]],
    'a literal by its name, to a static method PHP resolves' => ['final class K { public static function s($f, $x) {} } function t() {', "K::s(function (\$v) { return \$v; },\n    x: 5)", [], "\n}"],
    'a variable before one unpacked' => ['', "array_map(function (\$v) { return \$v; },\n    \$items,\n    ...\$l)", [4, 5]],
    'a variable by a name after one unpacked, which PHP sends as to a call it does not know' => ['', "str_pad(function (\$v) { return \$v; }, ...\$l,\n    pad_string: \$items)", []],
    'a variable to a function PHP calls without a frame' => ['', "in_array(function (\$v) { return \$v; },\n    \$items)", []],
    'a literal to a function of PHP' => ['', "array_map(function (\$v) { return \$v; },\n    [1])", []],
    'a value PHP folds, to a function the file declares before' => ['function g($f, $x) {}', "g(function (\$v) { return \$v; },\n    PHP_EOL)", []],
    'a literal to a static method PHP resolves' => ['final class K { public static function s($f, $x) {} } function t() {', "K::s(function (\$v) { return \$v; },\n    5)", [], "\n}"],
    'a class, a variable to a method' => ['', "\$o->m(new class { public \$p = 1; },\n    \$items)", []],
    '`$this` to a function of PHP' => ['', "array_map(function (\$v) { return \$v; },\n    \$this)", [4]],
    '`$this` to a method' => ['', "\$o->m(function (\$v) { return \$v; },\n    \$this)", []],
]);

it('counts the later lines of what a statement evaluates whenever it runs where a closure on its first line holds a statement there, which php-code-coverage takes out of it', function (string $statement, array $lines): void {
    // PCOV: `IS_SMALLER` and `JMPZ` on line 4 for `if (m(function ($v) { return $v; },\n        $x > 0)) {`, whose line 3 php-code-coverage counts with `return $v;`.
    [, $probes] = instrumentCode("<?php\nfunction t(\$x, \$a) {\n    {$statement}\n}\n");
    $statementProbes = array_values(array_filter($probes, static fn (Probe $probe): bool => $probe->line === 3 && $probe->functionName === 't'));

    expect($statementProbes)->toHaveCount(1)
        ->and($statementProbes[0]->extraLines)->toBe($lines);
})->with([
    'the condition of an if' => ["if (m(function (\$v) { return \$v; },\n        \$x > 0)) {\n        \$a = 1;\n    }", [4]],
    'the condition of a while' => ["while (m(function (\$v) { return \$v; },\n        \$x-- > 0)) {\n        \$a = 1;\n    }", [4]],
    'the subject of a switch' => ["switch (m(function (\$v) { return \$v; },\n        \$x + 1)) {\n        case 2: \$a = 1;\n    }", [4]],
    'the array of a foreach' => ["foreach (m(function (\$v) { return \$v; },\n        [\$x]) as \$value) {\n        \$a = \$value;\n    }", [4]],
    'the initializers of a for' => ["for (\$i = m(function (\$v) { return \$v; },\n        0); \$i < 1; \$i++) {\n        \$a = \$i;\n    }", [4]],
    'the conditions of a for, past its initializers' => ["for (\$i = 0; m(function (\$v) { return \$v; },\n        \$i < 1); \$i++) {\n        \$a = \$i;\n    }", [4]],
    'the conditions of a for without initializers' => ["for (; m(function (\$v) { return \$v; },\n        \$x-- > 0);) {\n        \$a = 1;\n    }", [4]],
    'what an unset unsets' => ["unset(\$a[m(function (\$v) { return \$v; },\n        'k')]);", [4]],
    'the initializers of a static statement' => ["static \$s, \$t = m(function (\$v) { return \$v; },\n        'static');", [4]],
    'a for that evaluates nothing' => ["for (;;) {\n        break;\n    }", []],
    'a condition with no closure' => ["if (m(\$x,\n        \$x > 0)) {\n        \$a = 1;\n    }", []],
]);

it('counts the later lines of the condition of an elseif, a do and a case where a closure on its first line holds a statement there, with the probe of the condition', function (string $statement, int $start, array $lines): void {
    // PCOV: `IS_SMALLER` and `JMPNZ` on line 6 for `} while (m(function ($v) { return $v; },\n        $x > 0));`.
    [, $probes] = instrumentCode("<?php\nfunction t(\$x, \$a) {\n    {$statement}\n}\n");
    $conditions = array_values(array_filter($probes, static fn (Probe $probe): bool => ! $probe->isBranch && $probe->lineStart === $start));

    expect($conditions)->toHaveCount(1)
        ->and($conditions[0]->extraLines)->toBe($lines);
})->with([
    'an elseif' => ["if (\$x > 5) {\n        \$a = 0;\n    } elseif (m(function (\$v) { return \$v; },\n        \$x + 1)) {\n        \$a = 2;\n    }", 5, [6]],
    'a do' => ["do {\n        \$x--;\n    } while (m(function (\$v) { return \$v; },\n        \$x > 0));", 5, [6]],
    'a case' => ["switch (\$x) {\n        case 0: \$a = 0;\n        case m(function (\$v) { return \$v; },\n            1):\n            \$a = 1;\n    }", 5, [6]],
]);

it('counts the last line of a closure that takes the first line out of the statement around it as PHP gets to its end', function (string $statement, array $endLines): void {
    // PCOV: `RETURN null` on line 4 for `$f = function () { echo 'a';\n    };`, the only code there, which php-code-coverage shows with the statement:
    // as the closure gets to its end, and not where PHP can reach no path to it (past a `return`).
    [$code, $probes] = instrumentCode("<?php\nfunction a(\$x) {\n    {$statement}\n}\n");
    $ends = array_filter($probes, static fn (Probe $probe): bool => $probe->functionName === '{closure}' && ! $probe->isBranch && $probe->lineStart === $probe->line);

    expect(array_values(array_map(static fn (Probe $probe): ?int => $probe->line, $ends)))->toBe($endLines);

    foreach (array_keys($ends) as $id) {
        expect($code)->toContain("['f'][{$id}]=1;}");
    }
})->with([
    'a closure assigned' => ["\$f = function () { echo 'a';\n    };", [4]],
    'a closure passed' => ["\$i = array_map(function (\$v) { echo \$v;\n    }, [1]);", [4]],
    'a closure that may return before its end' => ["\$f = function (\$v) { if (\$v) { return 1; }\n        echo 'b';\n    };", [5]],
    'a closure past one on the first line' => ["\$j = [function () { return 1; },\n        function () { echo 'c';\n        }];", [5]],
    'a closure on one line' => ["\$f = function () { echo 'a'; };", []],
    'a closure on one line whose last statement gives no code, on the line the statement counts on' => ["\$f = function () { echo 'a'; \$f; };", []],
    'a closure that returns at its end' => ["\$f = function (\$v) { return \$v;\n    };", []],
    'a closure whose first line holds none of its statements' => ["\$f = function () {\n        echo 'a';\n    };", []],
]);

it('counts the line where PHP calls the value of an expression past a closure on the first line of the statement, that of the `(` of the arguments', function (string $statement, array $lines): void {
    // PCOV: `DO_FCALL` on line 5 for `$a = mk(function ($v) { return $v; },\n        $items)\n    ();`: the parser gives the call the line of the `(`
    // it reads once it has the expression it calls, past the `SEND_VAR_EX` of `$items` and the `INIT_DYNAMIC_CALL` on line 3.
    [, $probes] = instrumentCode("<?php\nfunction k(\$items, \$f) {\n    {$statement}\n}\n");

    expect($probes[0]->extraLines)->toBe($lines);
})->with([
    'the value of a call' => ["\$a = mk(function (\$v) { return \$v; },\n        \$items)();", [4]],
    'the `(` on a line of its own' => ["\$a = mk(function (\$v) { return \$v; },\n        \$items)\n    ();", [5]],
    'the `)` of the arguments on a later line' => ["\$a = mk(function (\$v) { return \$v; },\n        \$items)(\n    );", [4]],
    'the value of a variable' => ["\$a = \$f(function (\$v) { return \$v; },\n        \$items)();", [4]],
    'the value in parentheses' => ["\$a = ((mk(function (\$v) { return \$v; },\n        \$items)))\n    ();", [5]],
    'the value of a value called' => ["\$a = mk(function (\$v) { return \$v; },\n        \$items)()\n    ();", [5, 4]],
    'no closure on the first line' => ["\$a = mk(1,\n        \$items)();", []],
    'a variable on a line of its own, which PHP calls the value of there' => ["\$a = [function (\$v) { return \$v; }, (\n        \$f)\n    ()];", [4, 5]],
    'a callable made of the value, where PHP stays on the line of the arguments of the value' => ["\$a = mk(function (\$v) { return \$v; },\n        \$items)\n    (...);", []],
    'a callable made of the value, on the line PHP is on once it has the value' => ["\$a = mk(function (\$v) { return \$v; },\n        \$items + 1)\n    (...);", [4]],
    'a callable made of a method, on the line of its `...`' => ["\$a = [function (\$v) { return \$v; }, \$f->m(\n    ...)];", [4]],
]);

it('counts the lines of the parts a `?->` skips on a null value with the probe of the value that is not null, not with the statement', function (string $statement, array $statementLines, array $nonNullLines): void {
    // PCOV: `DECLARE_LAMBDA_FUNCTION` on line 4 for `$r = $o?->m(\n        function ($v) { return $v; },\n        $x);` only when `$o` is not null:
    // `JMP_NULL` jumps to the `ASSIGN`, on line 3; but the `RETURN` of `return $o?->m(...)` on line 4, where PHP stays after `SEND_VAR_EX`, either way.
    [, $probes] = instrumentCode("<?php\nfunction a(\$o, \$x) {\n    {$statement}\n}\n");
    $nonNull = array_values(array_filter($probes, static fn (Probe $probe): bool => $probe->line === null && $probe->isBranch));

    expect($probes[0]->extraLines)->toBe($statementLines)
        ->and($nonNull[0]->extraLines)->toBe($nonNullLines);
})->with([
    'a closure in the arguments' => ["\$r = \$o?->m(\n        function (\$v) { return \$v; },\n        \$x);", [], [4]],
    'an operation past a closure on the first line' => ["\$r = \$o?->m(function (\$v) { return \$v; },\n        \$x + 1);", [], [4]],
    'an arrow function PHP goes on with the call past' => ["\$r = \$o?->m(fn (\$y) =>\n        \$y);", [], [4]],
    'a member past the `?->` in its chain' => ["\$r = \$o?->a()->m(\n        function (\$v) { return \$v; },\n        \$x);", [], [4]],
    'a member past a property past the `?->`' => ["\$r = \$o?->a()->p->m(\n        function (\$v) { return \$v; },\n        \$x);", [], [4]],
    'the key of an element past the `?->`' => ["\$r = \$o?->a()[g(\n        function (\$v) { return \$v; },\n        \$x)];", [], [4]],
    'a return, which takes the value on the line of the arguments either way' => ["return \$o?->m(\n        function (\$v) { return \$v; },\n        \$x);", [4], [4]],
    'the value the `?->` reads from' => ["\$r = \$o->m(\n        function (\$v) { return \$v; },\n        \$x)?->n();", [4], []],
    'a member past a property read through the `?->`' => ["\$r = \$o?->p->m(\n        function (\$v) { return \$v; },\n        \$x);", [], [4]],
    'two lines the `?->` skips' => ["\$r = \$o?->m(function (\$v) { return \$v; },\n        \$x + 1,\n        \$x + 2);", [], [4, 5]],
    'a line the statement runs before one the `?->` skips, the element of the value on it' => ["\$r = [function (\$v) { return \$v; },\n        \$x + 1, \$o?->m(\n        \$x + 2)];", [4, 5], [4, 5]],
]);

it('counts no line of a function made past a `?->` with the probe of the value that is not null, the function running only when called', function (): void {
    // PCOV: `ADD` on line 4 for `$r = $o?->m(fn ($y) => g(function ($v) { return $v; },\n        $y + 1));` whenever the arrow function runs.
    [, $probes] = instrumentCode("<?php\nfunction a(\$o) {\n    \$r = \$o?->m(fn (\$y) => g(function (\$v) { return \$v; },\n        \$y + 1));\n}\n");
    $arrow = array_values(array_filter($probes, static fn (Probe $probe): bool => $probe->functionName === '{closure}' && $probe->lineEnd === 4))[0];

    expect($arrow->lines())->toBe([3, 4, 3]);
});

it('counts the later lines of the loop of a for where a closure on its first line holds a statement there with a probe before it, which runs only past the body', function (string $loop, array $probes): void {
    // PCOV: `ADD` on line 4 for `$i = m(function ($v) { return $v; },\n        $i + 1)` only where the loop gets past the body.
    [, $all] = instrumentCode("<?php\nfunction t(\$a) {\n    for (\$i = 0; \$i < 1; {$loop}) {\n        \$a = \$i;\n    }\n}\n");
    $loopProbes = array_values(array_map(static fn (Probe $probe): array => $probe->extraLines, array_filter($all, static fn (Probe $probe): bool => $probe->line === null && ! $probe->isBranch)));

    expect($loopProbes)->toBe($probes)
        ->and(array_filter($all, static fn (Probe $probe): bool => $probe->line === null && $probe->isBranch))->toBe([]);
})->with([
    'a closure' => ["\$i = m(function (\$v) { return \$v; },\n        \$i + 1)", [[4]]],
    'no closure' => ["\$i = m(\$a,\n        \$i + 1)", []],
]);

it('counts the lines of the expression of an arrow function where a closure on its first line holds a statement there only where PHP compiles code PCOV counts', function (string $call, array $lines): void {
    // PCOV: `SEND_VAR_EX` of `$y`, which it skips, on line 3 for `fn ($y) => $o->m(function ($v) { return $v; },\n    $y)`, where PHP sends it.
    [, $probes] = instrumentCode("<?php\n\$d = fn (\$y) => {$call};\n");
    $arrow = array_values(array_filter($probes, static fn (Probe $probe): bool => $probe->isBranch))[0];

    expect($arrow->lines())->toBe($lines);
})->with([
    'a variable sent on the line of the arguments' => ["\$o->m(function (\$v) { return \$v; },\n    \$y)", [2, 2]],
    'an operation on the later line' => ["\$o->m(function (\$v) { return \$v; },\n    \$y + 1)", [2, 3, 2]],
    'a closure without statements on that line' => ["\$o->m(function (\$v) {\n    return \$v; },\n    \$y)", [2, 4, 2]],
]);

it('counts a later line of a statement a closure on its first line takes out where PHP takes the value of a call there, past an argument it sends by an opcode PCOV skips', function (string $before, string $statement, array $lines): void {
    // PCOV: `RETURN` on line 4 after `SEND_VAL` of `[1]` to `\array_map`, but on line 3 after `SEND_VAR_EX` of `$items` to `array_map`
    // in a namespace, which PHP compiles on the line of the arguments.
    [, $probes] = instrumentCode("<?php\n{$before} function k(\$o, \$items) {\n    {$statement}\n}\n");

    expect($probes[0]->extraLines)->toBe($lines);
})->with([
    'a literal to a function of PHP' => ['', "return \\array_map(function (\$v) { return \$v; },\n        [1]);", [4]],
    'a variable PHP passes by reference' => ['', "return preg_match('/a/', function (\$v) { return \$v; },\n        \$matches);", [4]],
    'a variable to a function PHP calls without a frame' => ['namespace N;', "return in_array(function (\$v) { return \$v; },\n        \$items);", [4]],
    'a variable unpacked' => ['namespace N;', "return array_map(function (\$v) { return \$v; },\n        ...\$items);", [4]],
    'a variable to a function of PHP by a name PHP falls back from' => ['namespace N;', "return array_map(function (\$v) { return \$v; },\n        \$items);", []],
    'a variable to a method' => ['', "return \$o->m(function (\$v) { return \$v; },\n        \$items);", []],
    'a literal to a function of PHP, assigned' => ['', "\$a = \\array_map(function (\$v) { return \$v; },\n        [1]);", []],
    'a callable made of a function' => ['', "return array_map(function (\$v) { return \$v; }, strrev(...)\n        );", []],
    'a call past a value it sends to a method' => ['', "return \$o->m(function (\$v) { return \$v; },\n        \\strrev(\n            'x'));", [4, 5]],
    '`$this` to a method' => ['', "return \$o->m(function (\$v) { return \$v; },\n        \$this);", []],
]);

it('counts the line where PHP takes the value of a call through the code around it as it stays on after its last argument, the line of the arguments after a variable it sends there', function (string $statement, bool $counted): void {
    // PCOV: `SEND_VAR_EX` of `$items` to `array_map` in a namespace, compiled on the line of the arguments, where PHP stays: the `QM_ASSIGN`,
    // `JMP_NULL`, `YIELD`, `STRLEN` and `RETURN` that take the value of the call go there, not on line 4; after `SEND_VAR` to `\array_map`, on line 4.
    [, $probes] = instrumentCode("<?php\nnamespace N; function k(\$cached, \$items) {\n    {$statement}\n}\n");
    $lines = array_merge(...array_map(static fn (Probe $probe): array => $probe->lines(), array_values($probes)));

    expect(in_array(4, $lines, true))->toBe($counted);
})->with([
    'a short ternary' => ["return \$cached ?: array_map(function (\$v) { return \$v; },\n        \$items);", false],
    'a short ternary, to a function PHP knows' => ["return \$cached ?: \\array_map(function (\$v) { return \$v; },\n        \$items);", true],
    'a coalesce' => ["return \$cached ?? array_map(function (\$v) { return \$v; },\n        \$items);", false],
    'a yield' => ["yield \$cached ?: array_map(function (\$v) { return \$v; },\n        \$items);", false],
    'a call PHP compiles to code of its own' => ["return \\strlen(array_map(function (\$v) { return \$v; },\n        \$items));", false],
    'an arm of a match' => ["return match (true) { default => array_map(function (\$v) { return \$v; },\n        \$items) };", false],
]);

it('counts no later line of a statement on the line of a parameter where PHP sends an argument there by an opcode PCOV skips', function (): void {
    // PCOV: `SEND_VAR_EX` of `$items` on line 3 to `later`, a function the file declares after the call.
    [, $probes] = instrumentCode("<?php\nfunction d(\$items) { return later(1,\n    \$items); }\nfunction later(\$a, \$b) { return \$b; }\n");

    expect($probes[0]->extraLines)->toBe([]);
});

it('counts the closing brace of a function where its last statement starts on a line a closure it makes holds a statement on, and ends on it', function (): void {
    // PCOV: `RETURN null` on line 4.
    [, $probes] = instrumentCode("<?php\nfunction g(\$items) {\n    array_map(function (\$v) { return \$v; }, \$items\n    ); }\n");

    expect($probes[0]->extraLines)->toBe([4]);
});

it('counts no closing brace for a statement on the line of a parameter that ends before it', function (): void {
    [, $probes] = instrumentCode("<?php\nfunction g(\$a) { g(\$a\n    );\n}\n");

    expect($probes[0]->extraLines)->toBe([]);
});

it('counts a value PHP folds in an arm of a match in the initializer of a static variable on the line of the arm, where PHP compiles the arm', function (string $arm): void {
    // php -p: `QM_ASSIGN int(8)` on line 4 for `1 => PHP_INT_SIZE` in `static $x = match (g($p)) {...}`.
    [, $probes] = instrumentCode("<?php\nfunction f(\$p) {\n    static \$x = match (g(\$p)) {\n        {$arm},\n        default => null,\n    };\n}\n");
    $arms = array_values(array_filter($probes, static fn (Probe $probe): bool => $probe->isBranch && $probe->lineStart === 4));

    expect($arms)->toHaveCount(1)
        ->and($arms[0]->line)->toBe(4);
})->with([
    'a constant' => ['1 => PHP_INT_SIZE'],
    'an operation' => ['1 => 1 + 2'],
]);

it('counts the variables of a static statement after its first on their own lines, where PHP binds them whenever the statement runs', function (string $statement, array $lines): void {
    // php -p: `BIND_STATIC (ref) CV2($y)` on line 4 for `static $x = g($p)\n    ?: null, $y = 2;`, where `BIND_INIT_STATIC_OR_JMP` jumps once `$x` holds a value.
    [, $probes] = instrumentCode("<?php\nfunction f(\$p) {\n    {$statement}\n}\n");

    expect($probes[0]->extraLines)->toBe($lines);
})->with([
    'after a value PHP folds' => ["static \$x = g(\$p)\n        ?: null, \$y = 2;", [4]],
    'on lines of their own' => ["static \$x = 1,\n        \$y = 2,\n        \$z = 3;", [4, 5]],
    'two on a line, which counts once' => ["static \$x = 1,\n        \$y = 2, \$z = 3;", [4]],
    'on the line of the statement' => ['static $x = 1, $y = 2;', []],
    'the first on a line of its own' => ["static\n        \$x = 1;", [4]],
]);

it('gives the null outcome of a `?->` no line where `(void)` throws the value away: PHP only frees it there (`FREE`), which PCOV skips', function (string $member): void {
    // PCOV, PHP 8.5: `(void) $c\n    ?->m();` with $c null runs no code on line 4.
    [, $probes] = instrumentCode("<?php\nfunction f(\$c) {\n    (void) \$c\n        {$member};\n}\n");
    $probesOfTheLine = array_filter($probes, static fn (Probe $probe): bool => in_array(4, $probe->lines(), true));

    expect($probesOfTheLine)->toHaveCount(1)
        ->and(array_values($probesOfTheLine)[0]->isBranch)->toBeTrue();
})->with([
    'a call' => ['?->m()'],
    'a property' => ['?->p'],
])->skip(PHP_VERSION_ID < 80500, 'PHP parses `(void)` from 8.5 on');

it('probes the closing brace of a function whose body holds no code PHP compiles, where it returns', function (string $body): void {
    // PCOV: `function only() { {} }` runs line 2, the `RETURN null` of the closing brace.
    [, $probes] = instrumentCode("<?php\nfunction only(\$c) {$body}\n");

    expect($probes)->toContainEqual(new Probe(2, true, 'only', 2, 2));
})->with([
    'an empty block' => ['{ {} }'],
    'a block of a comment' => ['{ { /* nothing */ } }'],
    'a block of a variable' => ['{ { $c; } }'],
    'blocks in a block' => ['{ { {} {} } }'],
    'a variable' => ['{ $c; }'],
]);

it('probes no closing brace of a function whose body holds code in a block, which takes it into its first statement', function (string $mode): void {
    [$code, $probes] = instrumentCode("<?php\nfunction only(\$c) { { \$c++; } }\n", fast: $mode === 'fast');

    expect($probes)->not->toContainEqual(new Probe(2, true, 'only', 2, 2))
        ->and($code)->toContain($mode === 'fast' ? '$__sonda' : "Hits::\$current['f']");
})->with(['plain', 'fast']);

it('runs the probe of the closing brace of a body that holds no code in the fast mode, which binds no reference there', function (): void {
    [$code, $probes] = instrumentCode("<?php\n\$f = function (\$c) { { \$c; } };\n\$f(1);\n", fast: true);
    Hits::$current['t'] = [];
    runInstrumented($code);

    expect($code)->not->toContain('$__sonda')
        ->and(hitLinesOf($probes))->toBe([2, 3]);
});

it('counts a statement whose code starts with a match on a variable of the function that compares on the lines of its arms on no line: PHP compiles nothing on its first line', function (string $statement, ?int $line): void {
    // php -p: for `return match ($mode) {...}`, `IS_IDENTICAL` on the lines of the arms, `RETURN` on the line of the last one, nothing on line 3.
    $match = "match (\$mode) {\n        'a' => true,\n        default => false,\n    }";
    [, $probes] = instrumentCode("<?php\nfunction f(\$mode, \$x) {\n    " . str_replace('MATCH', $match, $statement) . "\n    return \$x;\n}\n");

    expect($probes[0]->line)->toBe($line);
})->with([
    'a return' => ['return MATCH;', null],
    'an echo' => ["echo MATCH, 'x';", null],
    'an expression' => ['MATCH;', null],
    'a negation' => ['return ! MATCH;', null],
    'a bitwise negation' => ['return ~MATCH;', null],
    'a minus' => ['return -MATCH;', null],
    'a plus' => ['return +MATCH;', null],
    'a cast' => ['return (int) MATCH;', null],
    'a print' => ['print MATCH;', null],
    'a throw' => ['throw MATCH;', null],
    'a yield' => ['yield MATCH;', null],
    'a yield by a key that gives no code' => ["yield 'k' => MATCH;", null],
    'a yield from' => ['yield from MATCH;', null],
    'a yield by a key that gives code, which PHP compiles first' => ['yield f($x, $x) => MATCH;', 3],
    'a yield without a value' => ['yield;', 3],
    'the condition of a ternary' => ["return MATCH ? 'yes' : 'no';", null],
    'the left operand of an operation' => ['return MATCH === true;', null],
    'the right operand of an operation on a variable' => ['return $x . MATCH;', null],
    'the right operand of an operation on a literal' => ['return 1 + MATCH;', null],
    'an if' => ['if (MATCH) { $x = 1; }', null],
    'a short-circuit on a variable, which decides on it first' => ['return $x && MATCH;', 3],
    'an operation on a call, which PHP makes first' => ['return f($x, $x) . MATCH;', 3],
    'an assignment, which PHP writes on the line of its variable' => ['$x = MATCH;', 3],
    'a silenced match, which PHP starts to silence there' => ['return @MATCH;', 3],
    'a method call, which PHP starts there' => ['return $x->m(MATCH);', 3],
    'a statement of something else' => ['unset($x);', 3],
]);

it('probes the line where PHP compares the condition that ends the folding of a match with a part it folded there with that condition, not with the statement', function (string $condition, array $lines): void {
    // php -p, for `$max ?? PHP_INT_MAX`: `COALESCE` on line 5, then `QM_ASSIGN int(...)`, `IS_IDENTICAL`, `JMPNZ` and the `JMP` to the
    // default arm on line 3, where PHP evaluated the condition ahead, which an arm before it that takes the subject skips; for
    // `$max ?? 5`, all of them on line 5, `QM_ASSIGN int(5)` included.
    $statement = "match (\$mode) {\n        'a' => 1,\n        {$condition} => 2,\n        default => 0,\n    }";

    foreach (["return {$statement};", "if ({$statement}) { \$x = 1; }", "return ! {$statement};"] as $code) {
        [, $probes] = instrumentCode("<?php\nfunction f(\$mode, \$max, \$x) {\n    {$code}\n    return \$x;\n}\n");
        $compared = array_find($probes, static fn (Probe $probe): bool => $probe->lineStart === 5);

        expect($probes[0]->line)->toBeNull()
            ->and($compared?->extraLines)->toBe($lines);
    }
})->with([
    'a constant of PHP' => ['$max ?? PHP_INT_MAX', [3]],
    'a negative number' => ['$max ?? -1', [3]],
    'a read of a string' => ["\$max ?? 'abc'[0]", [3]],
    'a literal, which keeps its own line' => ['$max ?? 5', []],
    'a variable' => ['$max ?? $x', []],
]);

it('probes the line where PHP compares the condition that ends the folding of a match, which takes an int and a string, with that condition', function (): void {
    // php -p: a match folds `1` and `'a'` both, unlike a switch; `QM_ASSIGN int(...)`, `IS_IDENTICAL` and `JMPNZ` on line 3.
    [, $probes] = instrumentCode("<?php\nfunction f(\$mode, \$max) {\n    return match (\$mode) {\n        1 => 1,\n        'a' => 2,\n        \$max ?? PHP_INT_MAX => 3,\n        default => 0,\n    };\n}\n");

    expect($probes[0]->line)->toBeNull()
        ->and(array_find($probes, static fn (Probe $probe): bool => $probe->lineStart === 6)?->extraLines)->toBe([3]);
});

it('probes the line where PHP compares the condition that ends the folding of a match in a method with that condition, where it ends with a constant of its class', function (): void {
    // php -p: `QM_ASSIGN int(9)`, `IS_IDENTICAL` and `JMPNZ` on line 5, where PHP folded `self::LIMIT`.
    [, $probes] = instrumentCode("<?php\nfinal class K {\n    private const LIMIT = 9;\n    public function f(\$mode, \$max) {\n        return match (\$mode) {\n            'a' => 1,\n            \$max ?? self::LIMIT => 2,\n            default => 0,\n        };\n    }\n}\n");

    expect($probes[0]->line)->toBeNull()
        ->and(array_find($probes, static fn (Probe $probe): bool => $probe->lineStart === 7)?->extraLines)->toBe([5]);
});

it('counts the line where PHP compares the condition that ends the folding of a match with a part it folded there only when the match evaluates that condition', function (): void {
    // PCOV, own(0, null): 4:-1 5:1 6:-1 7:1; own(5, null): 4:1 5:1 6:1 7:1. The end of the match runs on the line of its last arm.
    [$code, $probes] = instrumentCode("<?php\nfunction sondaFoldedLastCondition(int \$count, ?int \$max): string\n{\n    return match (\$count) {\n        0 => 'none',\n        \$max ?? -1 => 'all',\n        default => 'some',\n    };\n}\n");
    runInstrumented($code);
    $executedLines = static function (int $count) use ($probes): array {
        Hits::$current['t'] = [];
        sondaFoldedLastCondition($count, null);
        $lines = [];

        foreach (array_keys(Hits::$current['t']) as $id) {
            $lines = [...$lines, ...$probes[$id]->lines()];
        }

        $lines = array_values(array_unique($lines));
        sort($lines);

        return $lines;
    };

    expect($executedLines(0))->toBe([5, 7])
        ->and($executedLines(5))->toBe([4, 5, 6, 7]);
});

it('counts a statement that starts with a match on a subject PHP compiles to a constant on no line where it compares on the lines of its arms', function (string $subject, ?int $line): void {
    // php -p, for `match (true)`: `IS_SMALLER`, `IS_IDENTICAL T2 bool(true)` and `JMPNZ` on line 4, nothing on line 3; for a constant of
    // the user, `FETCH_CONSTANT` on line 3.
    $match = "match ({$subject}) {\n        \$x > 1 => 'a',\n        default => 'b',\n    }";

    foreach (["return {$match};", "if ({$match}) { \$x = 1; }", "{$match};"] as $code) {
        [, $probes] = instrumentCode("<?php\nfunction f(\$x) {\n    {$code}\n    return \$x;\n}\n");

        expect($probes[0]->line)->toBe($line);
    }
})->with([
    'true' => ['true', null],
    'a number' => ['1', null],
    'null' => ['null', null],
    'a constant of PHP' => ['PHP_INT_SIZE', null],
    'an operation on literals' => ['1 + 1', null],
    'a constant of the user, which PHP fetches' => ['DEBUG', 3],
    'a cast, which PHP compiles as code' => ["(int) '1'", 3],
]);

it('counts a statement that starts with a match on a constant of its own class on no line where it compares on the lines of its arms', function (string $subject, ?int $line): void {
    // php -p: `IS_IDENTICAL string("a") string("a")` on line 6, nothing on line 5; `FETCH_CLASS_CONSTANT` there for `static::`.
    [, $probes] = instrumentCode("<?php\nfinal class K {\n    private const MODE = 'a';\n    public function f(\$v) {\n        return match ({$subject}) {\n            'a' => \$v,\n            default => 0,\n        };\n    }\n}\n");

    expect($probes[0]->line)->toBe($line);
})->with([
    'by self::' => ['self::MODE', null],
    'by static::, which PHP looks up at run time' => ['static::MODE', 5],
]);

it('counts a statement whose code starts with a match after an operand PHP folds on no line where the match compares on the lines of its arms', function (string $statement, ?int $line): void {
    // php -p, for `PHP_EOL . match ($mode) {...}`: `IS_IDENTICAL` on the lines of the arms, `CONCAT string("\n")` and `RETURN` on the line of
    // the last one, nothing on line 3; `FETCH_CONSTANT` there for a constant of the user.
    $match = "match (\$mode) {\n        'a' => 'b',\n        default => 'c',\n    }";
    [, $probes] = instrumentCode("<?php\nfunction f(\$mode) {\n    " . str_replace('MATCH', $match, $statement) . "\n}\n");

    expect($probes[0]->line)->toBe($line);
})->with([
    'a constant of PHP' => ['return PHP_EOL . MATCH;', null],
    'an operation on literals' => ['return 1 + 1 . MATCH;', null],
    'a constant of the user, which PHP fetches' => ['return DEBUG . MATCH;', 3],
]);

it('counts a statement that starts with a match on a variable on its first line where PHP compares there: a jump table, or a match without conditions, which jumps there', function (string $match): void {
    // php -p: `MATCH` on line 3 for five strings; `JMP` on line 3 for a match without conditions.
    [, $probes] = instrumentCode("<?php\nfunction f(\$mode) {\n    return {$match};\n}\n");

    expect($probes[0]->line)->toBe(3);
})->with([
    'a jump table' => ["match (\$mode) {\n        'a' => 1,\n        'b' => 2,\n        default => 0,\n    }"],
    'a default arm alone' => ["match (\$mode) {\n        default => 0,\n    }"],
    'no arm' => ["match (\$mode) {\n    }"],
    'a subject PHP computes' => ["match (\$mode . 'x') {\n        'a' => 1,\n        default => 0,\n    }"],
]);

it('marks the end of a match on the line PHP is on once it has compiled the body of the last arm, past its conditions and its arrow', function (string $lastArm, int $line): void {
    // php -p: `QM_ASSIGN string("b")` and `RETURN` on line 6 for the last arm `2,\n        3 => 'b'`.
    [, $probes] = instrumentCode("<?php\nfunction f(\$v) {\n    return match (\$v) {\n        1 => 'a',\n        {$lastArm},\n    };\n}\n");
    $lineProbes = array_values(array_filter($probes, static fn (Probe $probe): bool => ! $probe->isBranch && $probe->lineStart === $probe->lineEnd && $probe->lineStart > 0));
    $lines = array_map(static fn (Probe $probe): ?int => $probe->line, $lineProbes);

    expect($lines)->toContain($line)
        ->and($lines)->not->toContain(5);
})->with([
    'conditions on lines of their own' => ["2,\n        3 => 'b'", 6],
    'a body on a line of its own' => ["3 =>\n            'b'", 6],
    'an arrow on a line of its own' => ["3\n        => 'b'", 6],
    'a default arm' => ["default =>\n            'b'", 6],
    'a call, on the line of its last argument' => ["3 => strtoupper(\n            'b',\n            'c'\n        )", 7],
    'a method call' => ["3 => \$v->m(\n            'b'\n        )", 6],
    'an operation, on the line of its right operand' => ["3 => 'b'\n            . 'c'", 6],
    'a call whose last argument is an arrow function, on the line of the token after it' => ["3 => array_filter(\$v, fn (\$x) =>\n            \$x > 1)", 6],
    'a call whose last argument is a closure, on the line of its closing brace' => ["3 => array_filter(\$v, function (\$x) {\n            return \$x;\n        })", 7],
    'an arrow function, on the line of the token after it' => ["3 => fn () =>\n            1", 6],
]);

it('marks the end of a match on the line of the last arm where its body is a call without arguments', function (string $body): void {
    [, $probes] = instrumentCode("<?php\nfunction f(\$v) {\n    return match (\$v) {\n        1 => 'a',\n        3 => {$body},\n    };\n}\n");
    $lines = array_map(static fn (Probe $probe): ?int => $probe->line, array_filter($probes, static fn (Probe $probe): bool => ! $probe->isBranch));

    expect($lines)->toContain(5);
})->with([
    'no argument' => ['f()'],
    'a callable' => ['f(...)'],
]);

it('takes no line of an anonymous class an arrow function makes but the first, whose methods run only when called', function (string $expression, array $lines): void {
    // PCOV: the lines of a method of the class never called stay not executed when the arrow function runs.
    [, $probes] = instrumentCode("<?php\n\$make = fn (\$value) => {$expression};\n");
    $arrow = array_values(array_filter($probes, static fn (Probe $probe): bool => $probe->functionName === '{closure}'))[0];

    expect(array_values(array_unique($arrow->lines())))->toBe($lines);
})->with([
    'the class' => ["new class (\$value) {\n    public function never(): string\n    {\n        return 'never';\n    }\n}", [2]],
    'the class before a part after it' => ["[new class {\n    public function never(): string\n    {\n        return 'never';\n    }\n},\n    \$value]", [2, 8]],
]);

it('counts the line where a `?->` interpolated in a string reads its member with the statement, where PHP compiles the rest of the string whether the value is null or not', function (string $statement, array $lines): void {
    // PCOV, php-code-coverage 14.6: `return "v:{$c\n    ?->name}";` with $c null runs line 4, `FAST_CONCAT` and `RETURN`.
    [, $probes] = instrumentCode("<?php\nfunction f(\$c, \$d) {\n    {$statement}\n}\n");

    expect($probes[0]->extraLines)->toBe($lines);
})->with([
    'a return' => ["return \"v:{\$c\n        ?->name}\";", [4]],
    'an echo, past its first expression' => ["echo 'a', \"v:{\$c\n        ?->name}\";", [4]],
    'an expression' => ["\$x = \"v:{\$c\n        ?->name} and more\";", [4]],
    'a shell command' => ["return `echo {\$c\n        ?->name}`;", [4]],
    'a chain before it' => ["return \"v:{\$d->e\n        ?->name}\";", [4]],
    'a member on the line of its value' => ["return \"v:{\$c?->name}\";", []],
    'a call' => ["return \"v:{\$c\n        ?->m()}\";", [4]],
    'two of them' => ["return \"a:{\$c\n        ?->x} b:{\$c\n        ?->m()}\";", [4, 5]],
    'an echo of a string before another' => ["echo \"a{\$c\n        ?->x}\", \"b{\$d}\";", [4]],
    'a `?->` out of a string, which probes its member' => ["return \$c\n        ?->name;", []],
    'a `?->` in a string past the start of its expression' => ["return \"v:{\$d[\$c\n        ?->k]}\";", []],
    'a return without a value' => ['return;', []],
    'another statement' => ["if (\"{\$c\n        ?->name}\") {}", []],
]);

it('counts an echo on the line of a parameter on its other lines, where PHP compiles the rest of it', function (string $statement, array $lines): void {
    // PCOV: `function f3(U $u) { echo $u\n    ->name, "\n"; }` runs `FETCH_OBJ_R`, the `ECHO`s and the closing brace on line 3.
    [, $probes] = instrumentCode("<?php\nfunction f(\$u) { {$statement} }\n");

    expect($probes[0]->extraLines)->toBe($lines);
})->with([
    'a member on the next line' => ["echo \$u\n    ->name, \"\\n\";", [3]],
    'an expression on the next line' => ["echo 'a',\n    \$u->name, \"\\n\";", [3]],
    'its first expression past the line, before the last' => ["echo \$u\n    ->name,\n    'x';", [3, 4]],
    'a closing bracket alone, before the closing brace' => ["echo json_encode([\$u,\n    ]);\n", []],
    'a closing bracket alone, with the closing brace' => ["echo json_encode([\$u,\n    ]);", [3]],
]);

it('gives the null outcome of a `?->` that ends a call before another argument the line of its member: PHP sends the value of a call by an opcode PCOV counts (`SEND_VAR`)', function (): void {
    // php -p: `JMP_NULL` to `SEND_VAR` on line 3 for `var_export($c\n    ?->m(),\n    true)`.
    [, $probes] = instrumentCode("<?php\nreturn var_export(\$c\n    ?->m(),\n    true);\n");

    expect($probes)->toContainEqual(new Probe(null, false, '{main}', 2, 3, [3]));
});

it('counts the line of the condition of an if or an elseif that gives no code there when its body runs to its end, where PHP jumps over what follows', function (): void {
    // PCOV, php-code-coverage 11, pick(0, null): 4:1 5:1 6:-1 7:1 9:1 11:-1 14:1, the `JMP` over the else on line 4 past
    // `$label = 'yes'`; pick2(0, null): 18:1 20:1 21:1 22:-1 23:1 25:1 27:-1 30:1, the `JMP` on line 20.
    [$code, $probes] = instrumentCode(<<<'PHP'
    <?php
    function sondaJumpOverElsePick(int $n, ?int $max): string
    {
        if (match ($n) {
            0 => true,
            $max ?? -1 => true,
            default => false,
        }) {
            $label = 'yes';
        } else {
            $label = 'no';
        }

        return $label;
    }
    function sondaJumpOverElsePick2(int $n, ?int $max): string
    {
        if ($n > 100) {
            return 'big';
        } elseif (match ($n) {
            0 => true,
            $max ?? -1 => true,
            default => false,
        }) {
            $label = 'yes';
        } else {
            $label = 'no';
        }

        return $label;
    }
    PHP . "\n");
    runInstrumented($code);

    Hits::$current['t'] = [];
    sondaJumpOverElsePick(0, null);
    sondaJumpOverElsePick2(0, null);

    expect(hitLinesOf($probes))->toBe([4, 5, 7, 9, 14, 18, 20, 21, 23, 25, 30])
        ->and($probes)->toContainEqual(new Probe(4, false, 'sondaJumpOverElsePick', 4, 4));

    Hits::$current['t'] = [];
    sondaJumpOverElsePick(3, null);

    expect(hitLinesOf($probes))->toBe([4, 5, 6, 7, 11, 14]);
});

it('counts the jump over what follows an if whose condition gives no code on its line on the line PHP gives the condition, in every syntax of the body', function (string $code, array $lines): void {
    // PCOV: `JMP` at the end of the body on the line of the subject of the match, or of the operand of the operator before it, raw.
    $matches = [
        'M0' => "match (\$n) {\n    0 => true,\n    default => false,\n}",
        'M1' => "match (\$n) {\n    1 => true,\n    default => false,\n}",
        'MI' => "match (\$n) {\n    1 => 0,\n    default => 1,\n}",
    ];
    $source = "<?php\n\$n = 0;\n\$l = [];\n" . strtr($code, $matches) . "\nreturn \$l;\n";
    [$instrumented, $probes] = instrumentCode($source);
    Hits::$current['t'] = [];
    ob_start();
    $result = runInstrumented($instrumented);
    $output = ob_get_clean();
    ob_start();

    expect(hitLinesOf($probes))->toBe($lines)
        ->and($result)->toBe(eval('?>' . $source))
        ->and($output)->toBe(ob_get_clean());
})->with([
    'braced' => ["if (M0) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 4, 5, 6, 8, 12]],
    'braced, the body ending with HTML' => ["if (M0) {\n    ?>a<?php\n} else {\n    \$l[] = 2;\n}", [2, 3, 4, 5, 6, 8, 12]],
    'braced, the body leaving before its end' => ["if (M0) {\n    \$l[] = 1;\n    return \$l;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 6, 8, 9]],
    'braced and empty' => ["if (M0) {\n} else {\n    \$l[] = 2;\n}", [2, 3, 4, 5, 6, 11]],
    'alternative' => ["if (M0):\n    \$l[] = 1;\nelse:\n    \$l[] = 2;\nendif;", [2, 3, 4, 5, 6, 8, 12]],
    'alternative and empty' => ["if (M0):\nelse:\n    \$l[] = 2;\nendif;", [2, 3, 4, 5, 6, 11]],
    'alternative, the body ending with HTML' => ["if (M0): ?>\na\n<?php else: ?>\nb\n<?php endif;", [2, 3, 4, 5, 6, 8, 12]],
    'unbraced' => ["if (M0) \$l[] = 1;\nelse \$l[] = 2;", [2, 3, 4, 5, 6, 7, 9]],
    'unbraced, a loop with braces' => ["if (M0) while (\$n < 2) { \$n++; }\nelse \$l[] = 2;", [2, 3, 4, 5, 6, 7, 9]],
    'an elseif' => ["if (\$n > 1) {\n    \$l[] = 0;\n} elseif (M0) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 4, 6, 7, 8, 10, 14]],
    'an elseif after it, without an else' => ["if (M0) {\n    \$l[] = 1;\n} elseif (\$n < 0) {\n    \$l[] = 2;\n}", [2, 3, 4, 5, 6, 8, 12]],
    'an elseif followed by another' => ["if (\$n > 1) {\n    \$l[] = 0;\n} elseif (M0) {\n    \$l[] = 1;\n} elseif (\$n < 0) {\n    \$l[] = 2;\n}", [2, 3, 4, 6, 7, 8, 10, 14]],
    'the subject on a line of its own' => ["if (match (\n    \$n\n) {\n    0 => true,\n    default => false,\n}) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 7, 8, 10, 14]],
    'a negation on a line of its own' => ["if (!\n    M1) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 6, 7, 9, 13]],
    'a bitwise negation on a line of its own' => ["if (~\n    MI) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 6, 7, 9, 13]],
    'a minus on a line of its own' => ["if (-\n    MI) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 6, 7, 9, 13]],
    'a plus on a line of its own' => ["if (+\n    MI) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 6, 7, 9, 13]],
    'a cast on a line of its own' => ["if ((bool)\n    MI) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 6, 7, 9, 13]],
    'an operation' => ["if (match (\n    \$n\n) {\n    0 => true,\n    default => false,\n} && \$l === []) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 7, 8, 9, 10, 14]],
    'a ternary' => ["if (match (\n    \$n\n) {\n    0 => true,\n    default => false,\n} ? 1 : 0) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 7, 8, 9, 10, 14]],
    'the else taken' => ["if (M1) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 6, 10, 12]],
    'no else' => ["if (M0) {\n    \$l[] = 1;\n}", [2, 3, 5, 6, 8, 10]],
    'a condition with code on its line' => ["if (match (\$n + 0) {\n    0 => true,\n    default => false,\n}) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 4, 5, 6, 8, 12]],
    'a concatenation of literals first, which PHP gives the line of the token after it' => ["if ('a'\n    . 'b' === match (\$n) {\n    0 => 'ab',\n    default => '',\n}) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 6, 7, 9, 13]],
    'a heredoc first, which PHP gives the line of its text' => ["if (<<<EOT\n    ab\n    EOT === match (\$n) {\n    0 => 'ab',\n    default => '',\n}) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 7, 8, 10, 14]],
    'a variable compared with a concatenation of literals, whose code PHP compiles past it' => ["if (\$l !== 'a'\n    . 'b') {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 4, 5, 6, 10]],
    'a variable compared on the next line' => ["if (\$n\n    === 0) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 4, 5, 6, 10]],
    'an elseif whose variable is compared on the next line' => ["if (\$n > 1) {\n    \$l[] = 0;\n} elseif (\$n\n    === 0) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 4, 6, 7, 8, 12]],
    'isset() on the next line, which PHP gives the line of its variable' => ["if (isset(\n    \$l)) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 6, 10]],
    '@ on the next line, which PHP gives the line of its operand' => ["if (@\n    \$n === 0) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 6, 10]],
    'a cast on the next line, which PHP gives the line of its operand' => ["if ((bool)\n    \$n === false) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 6, 10]],
    'print on the next line, which PHP gives the line of its operand' => ["if (print\n    \$n) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 6, 10]],
    'clone on the next line, which PHP gives the line of its operand' => ["\$o = new stdClass();\nif (clone\n    \$o) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 4, 6, 7, 11]],
    'include under @ on the next line, which PHP gives the line of its operand' => ["if (@include\n    " . var_export(__DIR__ . '/../Fixtures/Project/chained.php', true) . ") {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 6, 10]],
    'empty() on the next line, which PHP gives the line of its operand' => ["if (empty(\n    \$l)) {\n    \$l[] = 1;\n} else {\n    \$l[] = 2;\n}", [2, 3, 5, 6, 10]],
]);

it('puts no probe on the jump over what follows a body that cannot run to its end, which PHP leaves out of its paths', function (string $body, bool $isProbed): void {
    // PCOV, php-code-coverage 11 and 12: no line 4 where the body cannot run to its end, `JMP` after `RETURN`; `exit` is a call of PHP.
    $source = "<?php\nfunction sondaJumpBody(int \$n) {\n    foreach ([1] as \$once) {\n        if (match (\$n) {\n            0 => true,\n            default => false,\n        }) {\n            {$body}\n        } else {\n            echo 'else';\n        }\n    }\n    out:\n    return 0;\n}\n";
    [, $probes] = instrumentCode($source);

    expect(in_array([4, false, 'sondaJumpBody', 4, 4], array_map(probeFields(...), $probes), true))->toBe($isProbed);
})->with([
    'a return' => ['return 1;', false],
    'a throw' => ['throw new Exception();', false],
    'a break' => ['break;', false],
    'a continue' => ['continue;', false],
    'a goto' => ['goto out;', false],
    'statements after a return' => ["return 1;\necho 2;", false],
    'a label no goto jumps to' => ["return 1;\nunused:\necho 2;", false],
    'a block that returns' => ['{ return 1; }', false],
    'an if whose branches all return' => ['if ($n) { return 1; } elseif ($n > 1) { return 2; } else { return 3; }', false],
    'a switch with a default whose cases return' => ['switch ($n) { case 1: echo 1; default: return 2; }', false],
    'a switch whose break ends a loop inside it' => ['switch ($n) { case 1: foreach ([1] as $x) { break; } return 1; default: return 2; }', false],
    'a switch whose break ends the loop around it' => ['switch ($n) { case 1: break 2; default: return 2; }', false],
    'a switch whose break ends a while inside it' => ['switch ($n) { case 1: while ($n) { break; } return 1; default: return 2; }', false],
    'a switch whose break ends a do inside it' => ['switch ($n) { case 1: do { break; } while ($n); return 1; default: return 2; }', false],
    'a switch whose break ends a for inside it' => ['switch ($n) { case 1: for (;;) { break; } return 1; default: return 2; }', false],
    'a switch whose break ends a switch inside it' => ['switch ($n) { case 1: switch ($n) { default: break; } return 1; default: return 2; }', false],
    'a switch with a function that breaks' => ['switch ($n) { case 1: function sondaJumpInner() { foreach ([1] as $x) { break; } } return 1; default: return 2; }', false],
    'a try whose catch returns' => ['try { return 1; } catch (Exception) { return 2; }', false],
    'a try that returns, with a finally' => ['try { return 1; } finally { echo 2; }', false],
    'a do that returns' => ['do { return 1; } while ($n);', false],
    'a declare whose body returns' => ['declare(ticks=1) { return 1; }', false],
    'a statement that goes on' => ['echo 1;', true],
    'an exit, a call of PHP' => ['exit(1);', true],
    'a label a goto jumps to' => ["goto back;\nreturn 1;\nback:\necho 2;", true],
    'a block that runs to its end' => ['{ echo 1; }', true],
    'an if without else' => ['if ($n) { return 1; }', true],
    'an if whose body runs to its end' => ['if ($n) { echo 1; } else { return 3; }', true],
    'an if whose elseif runs to its end' => ['if ($n) { return 1; } elseif ($n > 1) { echo 2; } else { return 3; }', true],
    'an if whose else runs to its end' => ['if ($n) { return 1; } else { echo 3; }', true],
    'a switch without default' => ['switch ($n) { case 1: return 1; }', true],
    'a switch whose last case runs to its end' => ['switch ($n) { default: return 1; case 2: echo 2; }', true],
    'a switch a break ends' => ['switch ($n) { case 1: if ($n) { break; } return 1; default: return 2; }', true],
    'a switch a break in an else ends' => ['switch ($n) { case 1: if ($n) { return 1; } else { break; } default: return 2; }', true],
    'a switch a break of a loop inside it ends' => ['switch ($n) { case 1: foreach ([1] as $x) { break 2; } return 1; default: return 2; }', true],
    'a try whose catch runs to its end' => ['try { return 1; } catch (Exception) { echo 2; }', true],
    'a try whose finally returns' => ['try { echo 1; } finally { return 2; }', true],
    'a do a continue goes on in' => ['do { if ($n) { continue; } return 1; } while ($n);', true],
    'a do a break ends' => ['do { if ($n) { break; } return 1; } while ($n);', true],
    'a do that runs to its end' => ['do { echo 1; } while ($n);', true],
    'a declare whose body runs to its end' => ['declare(ticks=1) { echo 1; }', true],
    'a declare without a body' => ['declare(ticks=1);', true],
    'a loop that never ends' => ['while (true) { return 1; }', true],
]);

it('gives no line to a statement PHP can reach no path to, past one it cannot go on past and before a label a goto jumps to, nor to the code inside it: PCOV gives it no data', function (string $body, array $probed, array $unprobed): void {
    // PCOV: no line 5 for `return 1;\necho 2;`, which PHP leaves out of its paths.
    [, $probes] = instrumentCode("<?php\nfunction sondaUnreachable(\$a) {\n    foreach ([1] as \$once) {\n{$body}\n    }\n}\n");
    $lines = array_merge(...array_map(static fn (Probe $probe): array => $probe->lines(), array_values($probes)));

    expect(array_values(array_intersect($probed, $lines)))->toBe($probed)
        ->and(array_values(array_intersect($unprobed, $lines)))->toBe([]);
})->with([
    'a statement past a return' => ["return 1;\necho 2;", [4], [5]],
    'a statement past a label no goto jumps to' => ["continue;\nunused:\necho 2;", [4], [6]],
    'the statements from a label a goto jumps to on' => ["goto back;\necho 1;\nback:\necho 2;", [4, 7], [5]],
    'the condition of an if that holds a label a goto jumps to' => ["goto inside;\nif (\$a) {\ninside:\necho 2;\n}", [4, 7], [5]],
    'the condition of an if that holds such a label, which PHP can reach' => ["if (\$a) { goto inside; }\nif (\$a) {\necho 1;\ninside:\necho 2;\n}", [4, 5, 6, 8], []],
    'a condition on several lines, past which a goto jumps' => ["goto inside;\nif (\$a\n&& \$a > 1) {\ninside:\necho 2;\n}", [4, 8], [5, 6]],
    'the conditions of the ifs around a label a goto jumps to' => ["goto inside;\nif (\$a) {\nif (\$a) {\ninside:\necho 2;\n}\n}", [4, 8], [5, 6]],
    'the code before a label a goto jumps to in the same body' => ["goto inside;\nif (\$a) {\necho 1;\ninside:\necho 2;\n}\necho 3;", [4, 8, 10], [5, 6]],
    'the other branches of an if whose else holds a label a goto jumps to' => ["goto inside;\nif (\$a) {\necho 1;\n} elseif (\$a > 1) {\necho 2;\n} else {\ninside:\necho 3;\n}", [4, 11], [5, 6, 7, 8]],
    'the else of an if whose elseif holds a label a goto jumps to' => ["goto inside;\nif (\$a) {\necho 1;\n} elseif (\$a > 1) {\ninside:\necho 2;\n} else {\necho 3;\n}", [4, 7, 9], [5, 6, 11]],
    'the condition of the last elseif, which holds a label a goto jumps to' => ["goto inside;\nif (\$a) {\necho 1;\n} elseif (\$a > 1) {\ninside:\necho 2;\n}", [4, 9], [5, 6, 7]],
    'the condition of an if that makes a closure, but the line it ends on' => ["goto inside;\nif ((function () {\necho 1;\n})()) {\necho 2;\n} elseif ((function () {\necho 3;\n})()) {\necho 4;\n} else {\ninside:\necho 5;\n}", [4, 6, 7, 10, 11, 15], [5, 8, 9, 12]],
    'the code before a label a goto jumps to in the body of a try' => ["goto inside;\ntry { echo 1;\ninside:\necho 2;\n} catch (Exception) {\necho 3;\n}", [4, 7, 8, 9], [5]],
    'the code before a label a goto jumps to in a block' => ["goto inside;\n{\necho 1;\ninside:\necho 2;\n}", [4, 8], [6]],
    'the code before a label a goto jumps to in the body of a declare' => ["goto inside;\ndeclare(ticks=1) {\necho 1;\ninside:\necho 2;\n}", [4, 8], [6]],
    'the statements past a closure that holds a label its own goto jumps to, which no goto of the function reaches' => ["return 1;\n\$i = function () {\nagain:\ngoto again;\n};\n\$j = 2;\necho \$j;", [4, 7], [5, 8, 9, 10]],
    'a statement past a closure whose own goto jumps to a label of the closure, before a label a goto of the function jumps to' => ["goto there;\necho 0;\n\$i = function () {\nagain:\ngoto again;\n};\nthere:\necho 1;", [4, 8, 11], [5, 6, 9]],
    'the statements past a function declared inside one that holds a label its own goto jumps to' => ["return 1;\nif (\$a) {\nfunction sondaInnerLabel() {\nback:\ngoto back;\n}\n}\n\$j = 2;\necho \$j;", [4, 8], [5, 11, 12]],
    'the code inside it' => ["return 1;\nif (\$a) {\necho 2;\n}", [4], [5, 6]],
    'a statement past one that cannot go on, inside it' => ["return 1;\nif (\$a) {\nreturn 2;\necho 3;\n} else {\necho 4;\n}", [4], [5, 6, 7, 9]],
    'a statement that makes a closure PHP runs to its end, whose last line PCOV counts' => ["return 1;\n\$f = function () {\necho 2;\n};", [4, 6, 7], [5]],
    'a statement that makes a closure ending in a return, whose code PHP compiles on its own' => ["return 1;\n\$f = function () {\nreturn 2;\n};", [4, 6], [5]],
    'a statement that makes a closure inside a statement it holds' => ["return 1;\nif (\$a) {\necho 1;\n\$f = function () {\necho 2;\n};\necho 3;\n}", [4, 8, 9], [5, 6, 7, 10]],
    'a statement that makes a closure ending in a return inside a statement it holds' => ["return 1;\nif (\$a) {\n\$f = function () {\nreturn 2;\n};\n}", [4, 7], [5, 6, 8]],
    'a condition that makes a closure ending in a return' => ["return 1;\nif ((function () {\nreturn 2;\n})()) {\necho 1;\n}", [4, 6], [5, 8]],
    'a statement that makes a class with a method' => ["return 1;\n\$o = new class {\npublic function m() {\necho 2;\n}\n};", [4, 7], [5]],
    'a statement that makes a class without one, which holds no code of its own' => ["return 1;\n\$o = new class {\npublic \$p = 1;\n};", [4], [5, 6, 7]],
    'a statement past a declare whose body returns' => ["declare(ticks=1) { return 1; }\necho 2;", [4], [5]],
    'a statement past an if whose every branch returns' => ["if (\$a) { return 1; } else { return 2; }\necho 3;", [4], [5]],
    'a statement past an if one of whose branches goes on' => ["if (\$a) { return 1; }\necho 2;", [4, 5], []],
    'the condition of a do whose body cannot reach it' => ["do {\nreturn 1;\n} while (\$a);", [5], [6]],
    'the code inside the condition' => ["do {\nreturn 1;\n} while (\$a\n    ? \$b\n    : \$c);", [5], [6, 7, 8]],
    'the condition of a do whose body runs to its end' => ["do {\necho 1;\n} while (\$a);", [5, 6], []],
    'the condition of a do a continue of it reaches' => ["do {\nif (\$a) { continue; }\nreturn 1;\n} while (\$a);", [5, 6, 7], []],
    'the condition of a do a continue of a loop inside it leaves out' => ["do {\nforeach (\$a as \$b) { continue; }\nreturn 1;\n} while (\$a);", [5, 6], [7]],
    'the condition of a do a continue out of a loop inside it reaches' => ["do {\nforeach (\$a as \$b) { continue 2; }\nreturn 1;\n} while (\$a);", [5, 6, 7], []],
    'the condition of a do a break leaves out' => ["do {\nif (\$a) { break; }\nreturn 1;\n} while (\$a);", [5, 6], [7]],
]);

it('marks the line of a condition as run by the jump over what follows its body, where a goto gets into the body past the condition', function (string $body, bool $runs): void {
    // PCOV: `JMP` over the else on the line of `if ($a) {`, run past `inside:`.
    expect(in_array(6, linesRunByClosure('', "goto inside;\n    return 9;\n    {$body}\n    return 1;", '0, 0'), true))->toBe($runs);
})->with([
    'an if an else follows' => ["if (\$a) {\n    inside:\n    \$v++;\n    } else {\n    \$v--;\n    }", true],
    'an if nothing follows' => ["if (\$a) {\n    inside:\n    \$v++;\n    }", false],
    'an if whose else holds the label' => ["if (\$a) {\n    \$v++;\n    } else {\n    inside:\n    \$v--;\n    }", false],
    'an if whose body does not run to its end' => ["if (\$a) {\n    inside:\n    return 2;\n    } else {\n    \$v--;\n    }", false],
]);

it('marks the line a closure passed to a call ends on, where PHP sends it, where a closure before it takes the first line of the statement', function (string $call, bool $runs): void {
    // PCOV: `SEND_VAL_EX` on the line of `});`, run whenever the call is; `SEND_VAL`, which it skips, to a function PHP knows while compiling.
    $closures = "function () { return 1; }, function () {\n    return 2;\n    }";
    $function = 'sondaSentTo' . bin2hex(random_bytes(4));
    $statement = '$r = ' . str_replace(['CLOSURES', 'sondaSentTo'], [$closures, $function], $call) . ";\n    return 1;";
    $object = 'new class { public function take(...$values) { return $this; } }';

    expect(in_array(6, linesRunByClosure("function {$function}(...\$values) { return 1; }", $statement, "{$object}, null"), true))->toBe($runs);
})->with([
    'a method' => ['$a->take(CLOSURES)', true],
    'a method past a ?-> of an object' => ['$a?->take(CLOSURES)', true],
    'a method past a ?-> of null, which skips it' => ['$v?->take(CLOSURES)', false],
    'a function the file declares' => ['sondaSentTo(CLOSURES)', false],
    'a function by the literal of its name' => ["'sondaSentTo'(CLOSURES)", false],
    'a function by the literal of its full name' => ["'\\sondaSentTo'(CLOSURES)", false],
    'closures unpacked' => ['$a->take(...[CLOSURES])', true],
]);

it('counts a variable sent to a private method of `$this` past a `?->` with the probe of the `?->`', function (): void {
    // PCOV: `SEND_VAR` of `$items` on line 4, where the `?->` of `$this`, never null, always gets to.
    [, $probes] = instrumentCode("<?php\nclass K { private function p(\$f, \$x) {} function t(\$items) {\n\$a = \$this?->p(function (\$v) { return \$v; },\n    \$items);\n} }\n");

    expect(array_column($probes, 'extraLines'))->toContain([4]);
});

it('counts no line where a function passed to a call ends, where PHP goes back to the line of the arguments for a variable it sends by a name no parameter has', function (string $statement, array $lines): void {
    // PCOV: no data but that of the function on line 4 for `return array_filter($l, fn ($v) =>\n $v, nothing: $x);`: `SEND_VAL`, then `SEND_VAR_EX`, `CHECK_UNDEF_ARGS` and `RETURN` on line 3.
    [, $probes] = instrumentCode("<?php\nfunction sondaGoesBack(\$l, \$x, \$o) {\n    {$statement}\n}\n");

    expect(array_unique($probes[0]->extraLines))->toBe($lines);
})->with([
    'an arrow function, in a return' => ["return array_filter(\$l, fn (\$v) =>\n        \$v, nothing: \$x);", []],
    'an arrow function, in an assignment' => ["\$r = array_filter(\$l, fn (\$v) =>\n        \$v, nothing: \$x);", []],
    'a closure, in a return' => ["return array_filter(\$l, function (\$v) {\n        return \$v; }, nothing: \$x);", []],
    'an arrow function to a method, which PHP sends there' => ["return \$o->m(fn (\$v) =>\n        \$v, nothing: \$x);", [4]],
    'an arrow function before a literal, which PHP stays on the line of' => ["return array_filter(\$l, fn (\$v) =>\n        \$v, nothing: 1);", [4]],
]);

it('marks the line an arrow function passed to a call ends on in what a statement evaluates, where PHP takes the value of the call', function (string $statement, bool $runs = true): void {
    // PCOV: `JMPZ` on line 5 for `if (array_filter($a, fn ($v) =>\n $v)) {`, though the arrow function never runs.
    $statement = str_replace('CALL', "array_filter(\$a, fn (\$v) =>\n        \$v)", $statement);

    expect(in_array(5, linesRunByClosure('', "{$statement}\n    return 1;", '[], 1'), true))->toBe($runs);
})->with([
    'an if' => ["if (CALL) {\n        \$v = 2;\n    }"],
    'an elseif' => ["if (\$v > 1) { \$v = 2; } elseif (CALL) {\n        \$v = 2;\n    }"],
    'an elseif PHP does not get to' => ["if (\$v) { \$v = 2; } elseif (CALL) {\n        \$v = 2;\n    }", false],
    'a while' => ["while (CALL) {\n        \$v = 2;\n    }"],
    'a do-while' => ["do { \$v = 2; } while (CALL);"],
    'the condition of a for' => ["for (\$i = 0; CALL; \$i++) {\n        \$v = 2;\n    }"],
    'the initializer of a for, the condition on its last line' => ["for (\$i = CALL; \$v < 1; \$i++) {\n        \$v = 2;\n    }"],
    'the initializer of a for, the condition past it' => ["for (\$i = count(CALL);\n        \$v < 1; \$i++) {\n        \$v = 2;\n    }"],
    'the loop of a for' => ["for (\$i = 0; \$i < 1; \$i += 1 + count(CALL)) {\n        \$v = 2;\n    }"],
    'the loop of a for PHP does not get to' => ["for (\$i = 0; \$i < 1; \$i += 1 + count(CALL)) {\n        break;\n    }", false],
    'a switch' => ["switch (count(CALL)) {\n        case 1: \$v = 2;\n    }"],
    'a case' => ["switch (true) { case (bool) CALL:\n        \$v = 2;\n    }"],
    'a foreach' => ["foreach (CALL as \$item) {\n        \$v = 2;\n    }"],
    'an unset' => ["unset(\$a[count(CALL)]);"],
]);

it('counts no line where an arrow function ends that is passed to a function the file declares, which PHP knows while compiling: PCOV skips `SEND_VAL`', function (): void {
    [, $probes] = instrumentCode("<?php\nfunction sondaTakesArrow(\$f) {}\n\$r = sondaTakesArrow(fn () =>\n    1\n);\n");

    expect($probes[0]->extraLines)->toBe([]);
});

it('gives a statement PHP can reach no path to no line of its own but those the closures it makes end on, where PHP runs them to their end: PCOV finds those in the code of the closure', function (string $body, array $lines): void {
    // PCOV: no line 5 for `echo 0; $f = function () {`, line 7 for the `};` where the closure returns.
    [, $probes] = instrumentCode("<?php\nfunction sondaUnreachable(\$a) {\n    foreach ([1] as \$once) {\n{$body}\n    }\n}\n");

    expect(array_map(static fn (Probe $probe): array => $probe->lines(), $probes))->toBe($lines);
})->with([
    'a closure that runs to its end' => ["return 1;\n\$f = function () {\necho 2;\n};", [[3], [4], [7], [6]]],
    'a statement before it on its line' => ["return 1;\necho 0; \$f = function () {\necho 2;\n};", [[3], [4], [], [7], [6]]],
    'a closure that ends in a return of one that runs to its end' => ["return 1;\n\$f = function () {\nreturn function () {\necho 1;\n};\n};", [[3], [4], [], [8, 6], [7]]],
    'a class whose method makes a closure that runs to its end' => ["return 1;\n\$o = new class {\npublic function m() {\n\$f = function () {\necho 1;\n};\n}\n};", [[3], [4], [], [7], [8]]],
    'an arrow function that returns a closure that runs to its end' => ["return 1;\n\$f = fn () => function () {\necho 1;\n};", [[3], [4], [], [5, 7, 5], [6]]],
    'a condition that makes a closure that runs to its end, and the body past it' => ["return 1;\nif ((function () {\necho 1;\n})()) {\necho 2;\n}", [[3], [4], [7], [], [6]]],
    'a statement inside it that makes one' => ["return 1;\nif (\$a) {\n\$f = function () {\necho 2;\n};\n}", [[3], [4], [], [8], [7]]],
    'closures that run to their end and end in a return' => ["return 1;\n\$f = [function () {\necho 1;\n}, function () {\nreturn 2;\n}];", [[3], [4], [7], [6], [8]]],
    'the condition of a do whose body cannot reach it' => ["do {\nreturn 1;\n} while ((function () {\necho 1;\n})());", [[3], [], [8], [5], [7]]],
]);

it('gives no line to a namespace past one whose code returns, and leaves the functions it declares their lines', function (string $code): void {
    [, $probes] = instrumentCode($code);

    expect(array_map(static fn (Probe $probe): ?int => $probe->line, $probes))->toBe([0 => 3, 1 => 4, 2 => null, 3 => 8]);
})->with([
    'without braces' => ["<?php\nnamespace A;\necho 1;\nreturn;\nnamespace B;\necho 2;\nfunction late() {\n    echo 3;\n}\n"],
    'with braces' => ["<?php\nnamespace A {\necho 1;\nreturn; }\nnamespace B {\necho 2;\nfunction late() {\n    echo 3;\n} }\n"],
]);

it('gives a namespace past one whose code goes on its lines', function (): void {
    [, $probes] = instrumentCode("<?php\nnamespace A;\nif (\$a) {\n    return;\n}\nnamespace B;\necho 2;\n");

    expect(array_map(static fn (Probe $probe): ?int => $probe->line, $probes))->toContain(7);
});

it('gives no line to a label, which marks a place in the code and gives none of its own: a goto jumps past the probe before it', function (string $code, array $lines): void {
    [, $probes] = instrumentCode($code);

    expect(array_map(static fn (Probe $probe): ?int => $probe->line, $probes))->toBe($lines);
})->with([
    'alone in its own block' => ["<?php goto end; ?>\nskipped\n<?php end: ?>\nafter\n<?php echo 1;\n", [1, null, null, 4, 5]],
    'before a statement' => ["<?php\ngoto end;\nend:\necho 1;\n", [2, null, 4]],
    'past a statement that goes on to it' => ["<?php\necho 1;\nend:\necho 2;\n", [2, null, 4]],
]);

it('gives no line to the file-level code past a return, and leaves the functions it declares their lines', function (): void {
    [, $probes] = instrumentCode("<?php\necho 1;\nreturn;\nfunction sondaLate() {\n    echo 2;\n}\necho 3;\n");

    expect(array_map(static fn (Probe $probe): ?int => $probe->line, $probes))->toBe([0 => 2, 1 => 3, 2 => null, 3 => 5]);
});

it('takes the label of the file-level code a goto of that code jumps to for one PHP goes on from', function (string $jump, bool $isProbed): void {
    $source = "<?php\n\$n = 0;\nforeach ([1] as \$once) {\n    if (match (\$n) {\n        0 => true,\n        default => false,\n    }) {\n        {$jump}\n        return 1;\n        back:\n        echo 2;\n    } else {\n        echo 'else';\n    }\n}\n";
    [, $probes] = instrumentCode($source);

    expect(in_array([4, false, '{main}', 4, 4], array_map(probeFields(...), $probes), true))->toBe($isProbed);
})->with([
    'a goto to it' => ['goto back;', true],
    'a goto to another label' => ["goto forth;\n        forth:", false],
]);

it('takes the label of a function for one PHP goes on from only where a goto of that function names it', function (string $jump, bool $isProbed): void {
    $source = "<?php\nfunction sondaJumpOther() {\n    goto back;\n    back:\n    return 0;\n}\nfunction sondaJumpLabel(int \$n) {\n    foreach ([1] as \$once) {\n        if (match (\$n) {\n            0 => true,\n            default => false,\n        }) {\n            {$jump}return 1;\n            back:\n            echo 2;\n        } else {\n            echo 'else';\n        }\n    }\n}\n";
    [, $probes] = instrumentCode($source);

    expect(in_array([9, false, 'sondaJumpLabel', 9, 9], array_map(probeFields(...), $probes), true))->toBe($isProbed);
})->with([
    'a goto of another function' => ['', false],
    'a goto of the function' => ['goto back; ', true],
]);

it('braces an empty body without braces, a lone ; or a closing tag in its place, to hold the probe of the jump over what follows', function (string $body, string $braced): void {
    // PCOV: the `JMP` over the else on line 3, the line of the subject, when the lone `;` runs.
    $source = "<?php\n\$l = [];\nforeach ([0, 1] as \$n) {\n    if ((match (\$n) {\n        0 => true,\n        default => false,\n    })) {$body} else \$l[] = 2;\n}\nreturn \$l;\n";
    [$code, $probes] = instrumentCode($source);
    Hits::$current['t'] = [];

    expect(runInstrumented($code))->toBe(eval('?>' . $source))
        ->and($code)->toContain(expected($braced))
        ->and($probes)->toContainEqual(new Probe(4, false, '{main}', 4, 4))
        ->and(hitLinesOf($probes))->toContain(4);
})->with([
    'a lone ;' => ['/* nothing */ ;', '})))) /* nothing */ { {p4}; } else {'],
    'a closing tag' => ["?>\n<?php", "})))) { {p4}?>\n<?php  }else {"],
]);
