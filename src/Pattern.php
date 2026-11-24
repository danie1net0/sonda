<?php

declare(strict_types=1);

namespace Sonda;

use RuntimeException;

use function preg_replace;

/** The regular expressions of PHP, with their failure as an exception instead of a null. */
final class Pattern
{
    /**
     * preg_replace() on one string. PHP gives null when the expression fails on the subject (the
     * backtracking limit, an invalid subject): that stops here, never as an empty text.
     */
    public static function replace(string $pattern, string $replacement, string $subject): string
    {
        $replaced = preg_replace($pattern, $replacement, $subject);

        if ($replaced === null) {
            throw new RuntimeException("The pattern {$pattern} failed: " . preg_last_error_msg() . '.');
        }

        return $replaced;
    }
}
