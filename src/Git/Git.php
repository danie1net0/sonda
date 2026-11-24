<?php

declare(strict_types=1);

namespace Sonda\Git;

use RuntimeException;
use Sonda\Cli\Process;

use function implode, trim;

final class Git
{
    /**
     * Runs a git command in a repository and returns what it printed.
     *
     * @param list<string> $arguments
     */
    public static function run(string $repository, array $arguments): string
    {
        $pipes = [];
        $process = Process::open(['git', '-C', $repository, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $printed = self::drained($pipes);

        if (proc_close($process) !== 0) {
            throw new RuntimeException('git ' . implode(' ', $arguments) . ' failed: ' . trim($printed[2]));
        }

        return $printed[1];
    }

    /**
     * The merge base of the reference and HEAD or, when there is none to find (a shallow clone,
     * as in CI, has no common history), the reference itself: there it already is the base.
     */
    public static function base(string $repository, string $reference): string
    {
        try {
            return trim(self::run($repository, ['merge-base', $reference, 'HEAD']));
        } catch (RuntimeException) {
            return trim(self::run($repository, ['rev-parse', '--verify', $reference]));
        }
    }

    /**
     * What came through each pipe until it closed, read as it comes. git stops once a pipe it
     * writes to is full: reading one pipe to its end before the other would wait forever on a git
     * that fills its standard error first (a warning per file, say) and only then exits.
     *
     * @param array<int, resource> $pipes
     *
     * @return array<int, string> pipe number => what came through it
     */
    private static function drained(array $pipes): array
    {
        $contents = [];
        $open = $pipes;

        foreach ($pipes as $number => $pipe) {
            stream_set_blocking($pipe, false);
            $contents[$number] = '';
        }

        while ($open !== []) {
            $ready = $open;
            $writable = null;
            $exceptional = null;
            stream_select($ready, $writable, $exceptional, null);

            foreach ($ready as $number => $pipe) {
                $chunk = stream_get_contents($pipe);
                $contents[$number] .= $chunk;

                // Ready, yet with nothing to read: git closed the pipe.
                if ($chunk === '') {
                    unset($open[$number]);
                }
            }
        }

        return $contents;
    }
}
