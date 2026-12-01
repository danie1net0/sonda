<?php

declare(strict_types=1);

namespace Sonda;

use InvalidArgumentException;
use RuntimeException;

use function preg_match, str_starts_with, substr;

/** What the bootstrap reads from the environment. */
final readonly class Settings
{
    /**
     * @param list<string> $targetDirectories directories and individual files to instrument
     * @param list<string> $excludedPaths     directories and individual files
     * @param list<string> $onlyFiles
     * @param list<string> $viewDirectories
     */
    public function __construct(
        public string $autoloadPath,
        public array $targetDirectories,
        public array $excludedPaths,
        public array $onlyFiles,
        public string $cacheDirectory,
        public string $outputDirectory,
        public bool $strict,
        public bool $fast,
        public ?string $chainedBootstrap,
        public array $viewDirectories = [],
        public bool $includes = false,
    ) {
    }

    /**
     * Required: SONDA_AUTOLOAD (autoload.php of the measured project), SONDA_TARGET (directories
     * and files to instrument), SONDA_CACHE (instrumented files) and SONDA_OUT (directory of the run files,
     * one per process). Optional: SONDA_EXCLUDE (directories and files left out), SONDA_ONLY (the only files
     * measured), SONDA_STRICT=1, SONDA_FAST=1, SONDA_CHAIN (the project's own bootstrap),
     * SONDA_VIEWS (directories of Blade views to measure) and SONDA_INCLUDES=1 (instrument the
     * files of the scope included by their path too). A list holds paths separated by
     * PATH_SEPARATOR, or a JSON array of them, which a path with the separator in it needs, or `@`
     * and the path of a file that holds the JSON array, which a list too long for the environment
     * needs (see list()).
     *
     * @param array<string, string> $environment
     */
    public static function fromEnvironment(array $environment): self
    {
        $chainedBootstrap = $environment['SONDA_CHAIN'] ?? '';

        return new self(
            self::required($environment, 'SONDA_AUTOLOAD'),
            self::list('SONDA_TARGET', self::required($environment, 'SONDA_TARGET')),
            self::list('SONDA_EXCLUDE', $environment['SONDA_EXCLUDE'] ?? ''),
            self::list('SONDA_ONLY', $environment['SONDA_ONLY'] ?? ''),
            self::required($environment, 'SONDA_CACHE'),
            self::required($environment, 'SONDA_OUT'),
            ($environment['SONDA_STRICT'] ?? null) === '1',
            ($environment['SONDA_FAST'] ?? null) === '1',
            $chainedBootstrap !== '' ? $chainedBootstrap : null,
            self::list('SONDA_VIEWS', $environment['SONDA_VIEWS'] ?? ''),
            ($environment['SONDA_INCLUDES'] ?? null) === '1',
        );
    }

    /**
     * The value of a list of paths in the environment, as sonda gives it to the runs it starts: a
     * JSON array, which keeps whole a path with PATH_SEPARATOR in it. A path is any bytes but NUL,
     * and JSON holds text in UTF-8 alone: a path that is not UTF-8 goes as an object that holds
     * its bytes in base64.
     *
     * @param list<string> $paths
     */
    public static function listValue(array $paths): string
    {
        $items = [];

        foreach ($paths as $path) {
            $items[] = self::listItem($path);
        }

        return json_encode($items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Writes a list of paths into a file, as the JSON array of listValue(), and gives the value of
     * the environment that names the file. The environment caps the length of a variable (128 KiB
     * on Linux, 1 MiB for all of them on macOS), which the list of every file a large change
     * touches can pass: the file has no cap.
     *
     * @param list<string> $paths
     *
     * @throws RuntimeException when the file cannot be written whole
     */
    public static function listFile(string $file, array $paths): string
    {
        Filesystem::writeAtomically($file, self::listValue($paths));

        return '@' . $file;
    }

    public function scope(): Scope
    {
        return new Scope($this->targetDirectories, $this->excludedPaths, $this->onlyFiles);
    }

    /** @param array<string, string> $environment */
    private static function required(array $environment, string $name): string
    {
        $value = $environment[$name] ?? '';

        if ($value === '') {
            throw new InvalidArgumentException("The environment variable {$name} is required.");
        }

        return $value;
    }

    /** @return string|array{base64: string} a path in the JSON array of listValue() */
    private static function listItem(string $path): string|array
    {
        if (preg_match('//u', $path) === 1) {
            return $path;
        }

        $item = [];
        $item['base64'] = base64_encode($path);

        return $item;
    }

    /**
     * A list of paths, or none for an empty value. A value that starts with `@` names a file that
     * holds a JSON array, the form of listFile(); one that starts with `[` is a JSON array, the
     * form of listValue(); any other holds the paths separated by PATH_SEPARATOR, the form written
     * by hand, where an empty path is none.
     *
     * @return list<string>
     *
     * @throws RuntimeException when the file named cannot be read
     */
    private static function list(string $name, string $value): array
    {
        if (str_starts_with($value, '@')) {
            $file = substr($value, 1);

            return self::jsonList("The file {$file} that {$name} names", Filesystem::read($file));
        }

        if (str_starts_with($value, '[')) {
            return self::jsonList("The environment variable {$name}", $value);
        }

        return array_values(array_filter(explode(PATH_SEPARATOR, $value), static fn (string $path): bool => $path !== ''));
    }

    /**
     * @param string $holder what holds the JSON array, for the message of one that is not a list
     *
     * @return list<string>
     */
    private static function jsonList(string $holder, string $value): array
    {
        $decoded = json_decode($value, true);

        if (! is_array($decoded)) {
            throw self::notAList($holder);
        }

        $paths = [];

        foreach ($decoded as $item) {
            $paths[] = self::path($holder, $item);
        }

        return $paths;
    }

    /** A path of a JSON array: a string, or the bytes of an object of listValue(). */
    private static function path(string $holder, mixed $item): string
    {
        if (is_string($item)) {
            return $item;
        }

        $base64 = is_array($item) ? ($item['base64'] ?? null) : null;
        $bytes = is_string($base64) ? base64_decode($base64, true) : false;

        if ($bytes === false) {
            throw self::notAList($holder);
        }

        return $bytes;
    }

    private static function notAList(string $holder): InvalidArgumentException
    {
        return new InvalidArgumentException("{$holder} must hold a JSON array of paths.");
    }
}
