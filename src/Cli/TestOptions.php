<?php

declare(strict_types=1);

namespace Sonda\Cli;

use InvalidArgumentException;

use function is_numeric, preg_match, str_replace, str_starts_with, strstr, substr;

/**
 * The options of `sonda test`; whatever it does not know goes to the test runner, but its
 * `--bootstrap`, which sonda's own bootstrap takes the place of and runs after itself.
 *
 * @phpstan-type Settings array{changed?: non-empty-string, files?: list<string>, strict?: bool, fast?: bool, parallel?: bool, blade?: bool, views?: list<string>, text?: bool, coveredBy?: bool, affected?: bool, includes?: bool, minLines?: float, minBranches?: float, html?: non-empty-string, clover?: non-empty-string, phpReport?: non-empty-string, cobertura?: non-empty-string, codeQuality?: non-empty-string, map?: non-empty-string, bootstrap?: non-empty-string, runnerArguments: list<string>}
 */
final readonly class TestOptions
{
    /** The options that take no value, each with the setting it changes and the value it gives. */
    private const array FLAGS = [
        '--no-strict' => ['strict', false],
        '--no-fast' => ['fast', false],
        '--no-parallel' => ['parallel', false],
        '--no-blade' => ['blade', false],
        '--text' => ['text', true],
        '--covered-by' => ['coveredBy', true],
        '--affected' => ['affected', true],
        '--includes' => ['includes', true],
        '--no-includes' => ['includes', false],
    ];

    /** The options that take a path or a reference after `=`, each with the setting it fills. */
    private const array TEXT_OPTIONS = [
        '--changed' => 'changed',
        '--html' => 'html',
        '--clover' => 'clover',
        '--cov' => 'phpReport',
        '--cobertura' => 'cobertura',
        '--code-quality' => 'codeQuality',
        '--map' => 'map',
    ];

    /**
     * The options of the runner that Sonda reads before it: PHPUnit's parser expands an
     * abbreviation of any of them, which Sonda would not recognize.
     */
    private const array READ_FROM_THE_RUNNER = ['--bootstrap', '--configuration'];

    /** The options that take a list separated by commas, which add up when they repeat. */
    private const array LIST_OPTIONS = ['--files' => 'files', '--views' => 'views'];

    /** The options that take a percentage. */
    private const array PERCENTAGE_OPTIONS = ['--min-lines' => 'minLines', '--min-branches' => 'minBranches'];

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
     * @param non-empty-string|null $bootstrap       the bootstrap given to the runner, as `--bootstrap <file>` or `--bootstrap=<file>`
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
        public ?string $html = null,
        public ?string $clover = null,
        public ?string $phpReport = null,
        public ?string $cobertura = null,
        public ?string $codeQuality = null,
        public ?string $map = null,
        public ?string $bootstrap = null,
        public array $runnerArguments = [],
    ) {
    }

    /**
     * After `--`, everything is the runner's, but its `--bootstrap`, which must still give way to
     * sonda's own; after a second `--`, which the runner reads as the end of its options, everything
     * goes to it untouched.
     *
     * @param list<string> $arguments
     */
    public static function parse(array $arguments): self
    {
        $settings = [];
        $settings['runnerArguments'] = [];
        $forTheRunner = false;
        $count = count($arguments);

        for ($index = 0; $index < $count; $index++) {
            $argument = $arguments[$index];

            if ($argument === '--' && $forTheRunner) {
                array_push($settings['runnerArguments'], ...array_slice($arguments, $index));

                break;
            }

            if ($argument === '--') {
                $forTheRunner = true;

                continue;
            }

            // The runner keeps the last --bootstrap it is given, which must be sonda's own: the one given
            // runs after it. As for the runner, its value may come as the next argument.
            if ($argument === '--bootstrap') {
                $index++;
                $settings['bootstrap'] = self::valueOf($argument, $arguments[$index] ?? '');

                continue;
            }

            if (str_starts_with($argument, '--bootstrap=')) {
                $settings['bootstrap'] = self::valueOf('--bootstrap', substr($argument, strlen('--bootstrap=')));

                continue;
            }

            self::refuseAbbreviation($argument);

            if ($forTheRunner) {
                $settings['runnerArguments'][] = $argument;

                continue;
            }

            $settings = self::read($argument, $settings);
        }

        if (($settings['affected'] ?? false) && ! isset($settings['changed']) && ($settings['files'] ?? []) === []) {
            throw new InvalidArgumentException('The option --affected needs --changed or --files: they say what changed.');
        }

        return new self(...$settings);
    }

    /** Whether a coverage floor was asked for: a promise about the whole project. */
    public function hasFloor(): bool
    {
        return $this->minLines !== null || $this->minBranches !== null;
    }

    /**
     * What one argument says: a flag of sonda, an option of sonda with its value, or an argument
     * for the runner.
     *
     * @param Settings $settings
     *
     * @return Settings
     */
    private static function read(string $argument, array $settings): array
    {
        if (isset(self::FLAGS[$argument])) {
            [$setting, $value] = self::FLAGS[$argument];
            $settings[$setting] = $value;

            return $settings;
        }

        // Bare, the value of an option of sonda would go to the runner as one of its arguments.
        if (isset(self::TEXT_OPTIONS[$argument]) || isset(self::LIST_OPTIONS[$argument]) || isset(self::PERCENTAGE_OPTIONS[$argument])) {
            throw new InvalidArgumentException("The option {$argument} takes its value after =: {$argument}=<value>.");
        }

        if (preg_match('/^(--[a-z-]+)=(.*)$/s', $argument, $parts) !== 1) {
            $settings['runnerArguments'][] = $argument;

            return $settings;
        }

        [, $option, $value] = $parts;

        if (isset(self::TEXT_OPTIONS[$option])) {
            $settings[self::TEXT_OPTIONS[$option]] = self::valueOf($option, $value);

            return $settings;
        }

        if (isset(self::LIST_OPTIONS[$option])) {
            $setting = self::LIST_OPTIONS[$option];
            $settings[$setting] = [...$settings[$setting] ?? [], ...array_filter(explode(',', self::valueOf($option, $value)))];

            return $settings;
        }

        if (isset(self::PERCENTAGE_OPTIONS[$option])) {
            $settings[self::PERCENTAGE_OPTIONS[$option]] = self::percentage(self::valueOf($option, $value), $option);

            return $settings;
        }

        // An option with a value that sonda does not know is the runner's, its configuration file among them.
        $settings['runnerArguments'][] = $argument;

        return $settings;
    }

    /**
     * An abbreviation of an option of the runner that Sonda reads, as `--boot=x` or `--config x`,
     * stops the command: the runner would expand it, and Sonda would miss it.
     */
    private static function refuseAbbreviation(string $argument): void
    {
        $option = strstr($argument, '=', true) ?: $argument;

        foreach (self::READ_FROM_THE_RUNNER as $full) {
            if (str_starts_with($option, '--') && $option !== $full && str_starts_with($full, $option)) {
                throw new InvalidArgumentException("The option {$option} may stand for {$full}, which Sonda reads before the runner does: write {$full} in full.");
            }
        }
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
     * The value given to an option of sonda, which may not be empty.
     *
     * @return non-empty-string
     */
    private static function valueOf(string $option, string $value): string
    {
        if ($value === '') {
            throw new InvalidArgumentException("The option {$option} needs a value.");
        }

        return $value;
    }
}
