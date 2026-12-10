<?php

declare(strict_types=1);

namespace Sonda\Project;

use RuntimeException;

use function in_array;

/** The command that runs the project's tests: Laravel's artisan, Pest or PHPUnit, in parallel when ParaTest is there. */
final class Runner
{
    /** The option of `php artisan test` that keeps the runner's output off a TTY, read by its place. */
    private const string WITHOUT_TTY = '--without-tty';

    /** @return list<string> */
    public static function command(string $projectRoot, bool $parallel): array
    {
        $parallel = $parallel && is_file($projectRoot . '/vendor/bin/paratest');
        $runner = self::executable($projectRoot, $parallel);
        $command = [];
        $command[] = PHP_BINARY;
        $command[] = $runner;

        if ($runner === 'artisan') {
            $command[] = 'test';
        }

        if ($parallel && $runner !== 'vendor/bin/paratest') {
            $command[] = '--parallel';
        }

        return $command;
    }

    /**
     * The command, as command() gives it, with the arguments after it. Under `php artisan test`,
     * `--without-tty` goes right after `test`, wherever it was among them: Collision hands PHPUnit or
     * ParaTest the arguments after the third when it is given, after the second otherwise, so it takes
     * `--without-tty` to come first. Anywhere else, the argument that comes first would be lost and
     * `--without-tty` itself handed on, which PHPUnit and ParaTest refuse.
     *
     * @param list<string> $command   as command() gives it, Sonda's own arguments for the runner perhaps after it
     * @param list<string> $arguments
     *
     * @return list<string>
     */
    public static function withArguments(array $command, array $arguments): array
    {
        if ($command[1] !== 'artisan' || ! in_array(self::WITHOUT_TTY, $arguments, true)) {
            array_push($command, ...$arguments);

            return $command;
        }

        array_splice($command, 3, 0, self::WITHOUT_TTY);
        array_push($command, ...array_diff($arguments, [self::WITHOUT_TTY]));

        return $command;
    }

    private static function executable(string $projectRoot, bool $parallel): string
    {
        if (is_file($projectRoot . '/artisan')) {
            return 'artisan';
        }

        if (is_file($projectRoot . '/vendor/bin/pest')) {
            return 'vendor/bin/pest';
        }

        if ($parallel) {
            return 'vendor/bin/paratest';
        }

        if (is_file($projectRoot . '/vendor/bin/phpunit')) {
            return 'vendor/bin/phpunit';
        }

        throw new RuntimeException("No test runner in {$projectRoot}: expected artisan, vendor/bin/pest or vendor/bin/phpunit.");
    }
}
