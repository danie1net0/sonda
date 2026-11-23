<?php

declare(strict_types=1);

namespace Sonda\Cli;

use InvalidArgumentException;

use function is_numeric, str_replace, str_starts_with, substr;

/** The options of `sonda test`; whatever it does not know goes to the test runner. */
final readonly class TestOptions
{
    /**
     * @param non-empty-string|null $changed
     * @param list<string>          $files
     * @param list<string>          $views
     * @param non-empty-string|null $html
     * @param non-empty-string|null $clover
     * @param non-empty-string|null $phpReport
     * @param non-empty-string|null $cobertura
     * @param non-empty-string|null $codeQuality
     * @param non-empty-string|null $map
     * @param list<string>          $runnerArguments
     */
    public function __construct(
        public ?string $changed = null,
        public array $files = [],
        public bool $strict = true,
        public bool $fast = true,
        public bool $parallel = true,
        public bool $blade = true,
        public array $views = [],
        public bool $text = false,
        public bool $coveredBy = false,
        public bool $affected = false,
        public ?bool $includes = null,
        public ?float $minLines = null,
        public ?float $minBranches = null,
        public ?string $configuration = null,
        public ?string $html = null,
        public ?string $clover = null,
        public ?string $phpReport = null,
        public ?string $cobertura = null,
        public ?string $codeQuality = null,
        public ?string $map = null,
        public array $runnerArguments = [],
    ) {
    }

    /** @param list<string> $arguments */
    public static function parse(array $arguments): self
    {
        $changed = null;
        $files = [];
        $strict = true;
        $fast = true;
        $parallel = true;
        $blade = true;
        $views = [];
        $text = false;
        $coveredBy = false;
        $affected = false;
        $includes = null;
        $minLines = null;
        $minBranches = null;
        $configuration = null;
        $html = null;
        $clover = null;
        $phpReport = null;
        $cobertura = null;
        $codeQuality = null;
        $map = null;
        $runnerArguments = [];
        $count = count($arguments);

        for ($index = 0; $index < $count; $index++) {
            $argument = $arguments[$index];

            if ($argument === '--') {
                $runnerArguments = [...$runnerArguments, ...array_slice($arguments, $index + 1)];

                break;
            }

            if ($argument === '--no-strict') {
                $strict = false;

                continue;
            }

            if ($argument === '--no-fast') {
                $fast = false;

                continue;
            }

            if ($argument === '--no-parallel') {
                $parallel = false;

                continue;
            }

            if ($argument === '--no-blade') {
                $blade = false;

                continue;
            }

            if ($argument === '--text') {
                $text = true;

                continue;
            }

            if ($argument === '--covered-by') {
                $coveredBy = true;

                continue;
            }

            if ($argument === '--affected') {
                $affected = true;

                continue;
            }

            if ($argument === '--includes' || $argument === '--no-includes') {
                $includes = $argument === '--includes';

                continue;
            }

            if (self::valueOf($argument, '--min-lines') !== null) {
                $minLines = self::percentage(self::valueOf($argument, '--min-lines'), '--min-lines');

                continue;
            }

            if (self::valueOf($argument, '--min-branches') !== null) {
                $minBranches = self::percentage(self::valueOf($argument, '--min-branches'), '--min-branches');

                continue;
            }

            if (self::valueOf($argument, '--changed') !== null) {
                $changed = self::valueOf($argument, '--changed');

                continue;
            }

            if (self::valueOf($argument, '--files') !== null) {
                $files = [...$files, ...array_filter(explode(',', self::valueOf($argument, '--files')))];

                continue;
            }

            if (self::valueOf($argument, '--views') !== null) {
                $views = [...$views, ...array_filter(explode(',', self::valueOf($argument, '--views')))];

                continue;
            }

            if (self::valueOf($argument, '--html') !== null) {
                $html = self::valueOf($argument, '--html');

                continue;
            }

            if (self::valueOf($argument, '--clover') !== null) {
                $clover = self::valueOf($argument, '--clover');

                continue;
            }

            if (self::valueOf($argument, '--cov') !== null) {
                $phpReport = self::valueOf($argument, '--cov');

                continue;
            }

            if (self::valueOf($argument, '--cobertura') !== null) {
                $cobertura = self::valueOf($argument, '--cobertura');

                continue;
            }

            if (self::valueOf($argument, '--code-quality') !== null) {
                $codeQuality = self::valueOf($argument, '--code-quality');

                continue;
            }

            if (self::valueOf($argument, '--map') !== null) {
                $map = self::valueOf($argument, '--map');

                continue;
            }

            if ($argument === '-c' || $argument === '--configuration') {
                $configuration = $arguments[$index + 1] ?? throw new InvalidArgumentException("The option {$argument} needs a file.");
                $runnerArguments[] = $argument;
                $runnerArguments[] = $configuration;
                $index++;

                continue;
            }

            if (self::valueOf($argument, '--configuration') !== null) {
                $configuration = self::valueOf($argument, '--configuration');
                $runnerArguments[] = $argument;

                continue;
            }

            $runnerArguments[] = $argument;
        }

        if ($affected && $changed === null && $files === []) {
            throw new InvalidArgumentException('The option --affected needs --changed or --files: they say what changed.');
        }

        return new self($changed, $files, $strict, $fast, $parallel, $blade, $views, $text, $coveredBy, $affected, $includes, $minLines, $minBranches, $configuration, $html, $clover, $phpReport, $cobertura, $codeQuality, $map, $runnerArguments);
    }

    /** A percentage from 0 to 100, with comma or point. */
    private static function percentage(string $value, string $option): float
    {
        $number = str_replace(',', '.', $value);
        // One cast for the check and the result: a value that is not numeric fails the check before its cast counts.
        $percentage = (float) $number;

        if (! is_numeric($number) || $percentage < 0 || $percentage > 100) {
            throw new InvalidArgumentException("The option {$option} needs a number from 0 to 100.");
        }

        return $percentage;
    }

    /**
     * The value of `--name=value`, or null when the argument is another option.
     *
     * @return non-empty-string|null
     */
    private static function valueOf(string $argument, string $name): ?string
    {
        if (! str_starts_with($argument, $name . '=')) {
            return null;
        }

        $value = substr($argument, strlen($name) + 1);

        if ($value === '') {
            throw new InvalidArgumentException("The option {$name} needs a value.");
        }

        return $value;
    }
}
