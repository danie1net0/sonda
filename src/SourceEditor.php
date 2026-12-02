<?php

declare(strict_types=1);

namespace Sonda;

use LogicException;

use function substr;

final class SourceEditor
{
    /** @param list<Edit> $edits */
    public static function apply(string $code, array $edits): string
    {
        usort($edits, Edit::compare(...));

        $output = '';
        $position = 0;

        foreach ($edits as $index => $edit) {
            self::refuseOverlap($edit, $edits[$index - 1] ?? null);
            $output .= substr($code, $position, $edit->position - $position) . $edit->text;
            $position = $edit->position + $edit->deleteLength;
        }

        return $output . substr($code, $position);
    }

    /**
     * An edit after one that replaces a range must start where the range ends, or after it: inside
     * the range, it would cut the code the other one replaces, and the copy would not parse.
     */
    private static function refuseOverlap(Edit $edit, ?Edit $previous): void
    {
        if (! $previous instanceof Edit || $edit->position >= $previous->position + $previous->deleteLength) {
            return;
        }

        throw new LogicException("Sonda edits the code at offset {$edit->position}, inside the {$previous->deleteLength} bytes from offset {$previous->position} that it replaces.");
    }
}
