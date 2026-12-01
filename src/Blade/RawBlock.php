<?php

declare(strict_types=1);

namespace Sonda\Blade;

/**
 * A block Blade keeps as it stands: `@verbatim` (text) or `@php` (code), up to its end. Blade stores
 * these blocks before it compiles anything, so no comment, directive, echo or tag inside one is
 * compiled; an escaped one (`@@php`) is no block. Blade's own pattern, without delimiters, for a
 * pattern with the `s` modifier.
 */
final class RawBlock
{
    public const string PATTERN = '(?<!@)@verbatim.*?@endverbatim|(?<!@)@php.*?@endphp';
}
