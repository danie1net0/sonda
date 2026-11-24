<?php

declare(strict_types=1);

namespace Sonda\Project;

use Sonda\Filesystem;

use function in_array;

/**
 * The PHP files of the scope that the autoloader can never load, for they declare no class,
 * interface, trait or enum by name: a Laravel migration (`return new class`), a routes file, a
 * file of helpers. Code loads them by their path, with include or require.
 */
final class IncludedFiles
{
    private const array DECLARATIONS = [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM];

    /** What tells nothing of the `class` that follows: `readonly` may stand between `new` and an anonymous class. */
    private const array IGNORED = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_READONLY];

    /**
     * @param list<string> $files
     *
     * @return list<string>
     */
    public static function in(array $files): array
    {
        $included = [];

        foreach ($files as $file) {
            if (! str_ends_with($file, '.blade.php') && ! self::declaresANamedType($file)) {
                $included[] = $file;
            }
        }

        return $included;
    }

    private static function declaresANamedType(string $file): bool
    {
        $previous = null;
        $bracketDepth = 0;

        foreach (token_get_all(Filesystem::read($file)) as $token) {
            $bracketDepth += self::bracketChange($token);

            // Nothing in square brackets declares a type: an attribute group, as in `new #[Attribute] class`, is one.
            if ($bracketDepth > 0 || ! is_array($token) || in_array($token[0], self::IGNORED, true)) {
                continue;
            }

            // `new class` is anonymous, and `Foo::class` names no declaration.
            if (in_array($token[0], self::DECLARATIONS, true) && $previous !== T_NEW && $previous !== T_DOUBLE_COLON) {
                return true;
            }

            $previous = $token[0];
        }

        return false;
    }

    /**
     * How a token moves the depth of square brackets: `#[` of an attribute group opens one too.
     *
     * @param array{int, string, int}|string $token
     */
    private static function bracketChange(array|string $token): int
    {
        if ($token === '[' || (is_array($token) && $token[0] === T_ATTRIBUTE)) {
            return 1;
        }

        if ($token === ']') {
            return -1;
        }

        return 0;
    }
}
