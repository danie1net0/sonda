<?php

declare(strict_types=1);

namespace Sonda\Report;

use PhpParser\{Error, ParserFactory};
use Sonda\{Filesystem, Run};

/**
 * The files of a report that php-parser cannot read, a file in a syntax newer than the installed
 * php-parser knows, say. php-code-coverage analyses with the same parser: 14 counts nothing in such
 * a file, so a check of it passes with nothing measured, and 11 and 12 stop the whole report on it.
 * A file the run instrumented was read by that parser already, and a Blade view is no PHP to parse:
 * neither is read again.
 */
final class UnparsableFiles
{
    /**
     * @param list<string> $files
     *
     * @return array<string, string> path => what php-parser said of it
     */
    public static function among(Run $run, array $files): array
    {
        $instrumented = array_flip(array_column($run->files, 0));
        $parser = new ParserFactory()->createForHostVersion();
        $unparsable = [];

        foreach ($files as $file) {
            if (isset($instrumented[$file]) || str_ends_with($file, '.blade.php')) {
                continue;
            }

            try {
                $parser->parse(Filesystem::read($file));
            } catch (Error $error) {
                $unparsable[$file] = $error->getMessage();
            }
        }

        return $unparsable;
    }
}
