<?php

declare(strict_types=1);

namespace Sonda\Project;

use RuntimeException;
use SimpleXMLElement;
use Sonda\Filesystem;

use function dirname, trim;

/** What sonda needs from the project's phpunit.xml: the bootstrap and the `<source>` directories. */
final readonly class TestConfiguration
{
    /**
     * @param list<string> $sourceDirectories
     * @param list<string> $excludedPaths       directories and individual files excluded from the source
     * @param list<string> $testPaths           the directories and files of the test suites
     * @param string|null  $memoryLimit         the memory_limit of `<php><ini>`, what the tests may use
     */
    public function __construct(
        public string $path,
        public ?string $bootstrap,
        public array $sourceDirectories,
        public array $excludedPaths,
        public array $testPaths = [],
        public ?string $memoryLimit = null,
    ) {
    }

    /** `phpunit.xml` wins over `phpunit.dist.xml`, and that one over `phpunit.xml.dist`, as in PHPUnit. */
    public static function find(string $projectRoot): string
    {
        foreach (['phpunit.xml', 'phpunit.dist.xml', 'phpunit.xml.dist'] as $name) {
            if (is_file($projectRoot . '/' . $name)) {
                return $projectRoot . '/' . $name;
            }
        }

        throw new RuntimeException("No phpunit.xml, phpunit.dist.xml or phpunit.xml.dist in {$projectRoot}.");
    }

    public static function load(string $path): self
    {
        $contents = Filesystem::read($path);
        $usedInternalErrors = libxml_use_internal_errors(true);

        try {
            $xml = simplexml_load_string($contents);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($usedInternalErrors);
        }

        if (! $xml instanceof SimpleXMLElement) {
            throw new RuntimeException("The file {$path} is not valid XML.");
        }

        $base = dirname($path);
        $bootstrap = isset($xml['bootstrap']) ? Filesystem::absolute((string) $xml['bootstrap'], $base) : null;
        $sources = self::paths($xml, '/phpunit/source/include/directory', $base);

        if ($sources === []) {
            throw new RuntimeException("The file {$path} has no <source><include><directory>: sonda needs it to know what to measure.");
        }

        return new self(
            $path,
            $bootstrap,
            $sources,
            self::paths($xml, '/phpunit/source/exclude/directory | /phpunit/source/exclude/file', $base),
            self::paths($xml, '/phpunit/testsuites/testsuite/directory | /phpunit/testsuites/testsuite/file', $base),
            self::memoryLimit($xml),
        );
    }

    private static function memoryLimit(SimpleXMLElement $xml): ?string
    {
        $values = $xml->xpath('/phpunit/php/ini[@name="memory_limit"]/@value') ?: [];

        return $values === [] ? null : trim((string) $values[0]);
    }

    /**
     * The directories and files the query finds, as absolute paths.
     *
     * @return list<string>
     */
    private static function paths(SimpleXMLElement $xml, string $query, string $base): array
    {
        $paths = [];

        foreach ($xml->xpath($query) ?: [] as $element) {
            $paths[] = Filesystem::absolute(trim((string) $element), $base);
        }

        return $paths;
    }
}
