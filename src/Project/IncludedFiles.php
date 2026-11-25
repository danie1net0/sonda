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

    /** What stands between a keyword and the name it declares without saying anything. */
    private const array IGNORED = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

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

    /**
     * Whether a `class`, `interface`, `trait` or `enum` of the file is followed by a name. None that
     * is not declares a type by name: `new class` is anonymous, `Foo::class` names no declaration,
     * and `class:` is a named argument.
     */
    private static function declaresANamedType(string $file): bool
    {
        $tokens = array_values(array_filter(token_get_all(Filesystem::read($file)), static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], self::IGNORED, true)));

        return array_any($tokens, static fn (array|string $token, int $index): bool => is_array($token) && in_array($token[0], self::DECLARATIONS, true) && self::isName($tokens[$index + 1] ?? null));
    }

    /** @param array{int, string, int}|string|null $token null past the last token */
    private static function isName(array|string|null $token): bool
    {
        return is_array($token) && $token[0] === T_STRING;
    }
}
