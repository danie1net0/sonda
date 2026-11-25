<?php

declare(strict_types=1);

namespace Sonda\Report;

use PhpParser\{Error, ParserFactory};
use Sonda\{Filesystem, Run};

/**
 * The files of a report that php-parser cannot read, a file in a syntax newer than the installed
 * php-parser knows, say, and the others, which the report keeps. php-code-coverage analyses with
 * the same parser: 14 counts nothing in such a file, so a check of it passes with nothing measured,
 * and 11 and 12 stop the whole report on it. Both commands that build a report leave them out and
 * say so. A file the run instrumented was read by that parser already, and a Blade view is no PHP
 * to parse: neither is read again.
 */
final readonly class UnparsableFiles
{
    /**
     * @param list<string>          $readable the files the report keeps, in the order given
     * @param array<string, string> $errors   path => what php-parser said of it
     */
    private function __construct(public array $readable, public array $errors)
    {
    }

    /** @param list<string> $files */
    public static function among(Run $run, array $files): self
    {
        $instrumented = array_flip(array_column($run->files, 0));
        $parser = new ParserFactory()->createForHostVersion();
        $readable = [];
        $errors = [];

        foreach ($files as $file) {
            if (isset($instrumented[$file]) || str_ends_with($file, '.blade.php')) {
                $readable[] = $file;

                continue;
            }

            try {
                $parser->parse(Filesystem::read($file));
                $readable[] = $file;
            } catch (Error $error) {
                $errors[$file] = $error->getMessage();
            }
        }

        return new self($readable, $errors);
    }

    /**
     * What to tell of each file left out, its path relative to the project root.
     *
     * @return list<string>
     */
    public function warnings(string $projectRoot): array
    {
        $warnings = [];

        foreach ($this->errors as $file => $error) {
            $warnings[] = 'php-parser cannot read ' . Filesystem::relative($file, $projectRoot) . ", so the report leaves it out: {$error}";
        }

        return $warnings;
    }
}
