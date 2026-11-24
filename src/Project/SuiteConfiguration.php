<?php

declare(strict_types=1);

namespace Sonda\Project;

use DOMDocument;
use DOMElement;
use DOMXPath;
use InvalidArgumentException;
use RuntimeException;
use Sonda\Filesystem;

use function dirname, max, str_starts_with, trim;

/**
 * A PHPUnit configuration like the project's, whose only test suite is the paths given: ParaTest
 * takes a single path on its command line, but any number through a configuration. The file is
 * written beside the project's one, so the relative paths in it keep holding.
 */
final class SuiteConfiguration
{
    /**
     * @param list<string> $paths test files and directories, relative to the project or absolute
     *
     * @return string the configuration written
     */
    public static function write(string $configurationPath, array $paths, string $projectRoot): string
    {
        $configurationPath = Filesystem::absolute($configurationPath, $projectRoot);
        $document = self::load($configurationPath);

        self::replaceSuites($document, self::suite($document, $paths, $projectRoot, dirname($configurationPath)));

        $file = dirname($configurationPath) . '/.sonda-' . bin2hex(random_bytes(4)) . '.phpunit.xml';
        file_put_contents($file, $document->saveXML());

        return $file;
    }

    /**
     * The suite of the paths given, each a directory or a file.
     *
     * @param list<string> $paths
     * @param string       $base  the directory of the configuration, which its relative paths start from
     */
    private static function suite(DOMDocument $document, array $paths, string $projectRoot, string $base): DOMElement
    {
        $suite = $document->createElement('testsuite');
        $suite->setAttribute('name', 'sonda');

        foreach ($paths as $path) {
            $suite->appendChild(self::entry($document, $path, $projectRoot, $base));
        }

        return $suite;
    }

    /** A test path as the element of a suite: a directory takes the suffix of the project's suite it belongs to. */
    private static function entry(DOMDocument $document, string $path, string $projectRoot, string $base): DOMElement
    {
        $absolute = realpath(Filesystem::absolute($path, $projectRoot));

        if ($absolute === false) {
            throw new InvalidArgumentException("The test path {$path} does not exist.");
        }

        $element = $document->createElement(is_dir($absolute) ? 'directory' : 'file');
        $element->appendChild($document->createTextNode($absolute));

        if (is_dir($absolute)) {
            $element->setAttribute('suffix', self::suffix($document, $absolute, $base));
        }

        return $element;
    }

    /**
     * The suite in place of the test suites of the project. The project's default suite goes too:
     * PHPUnit would run only a suite of that name, and the generated one has another.
     */
    private static function replaceSuites(DOMDocument $document, DOMElement $suite): void
    {
        /** @var DOMElement $root a loaded document has one */
        $root = $document->documentElement;
        $root->removeAttribute('defaultTestSuite');

        foreach (iterator_to_array($root->getElementsByTagName('testsuites')) as $testsuites) {
            $root->removeChild($testsuites);
        }

        $testsuites = $document->createElement('testsuites');
        $testsuites->appendChild($suite);

        $root->appendChild($testsuites);
    }

    private static function load(string $path): DOMDocument
    {
        $document = new DOMDocument();
        $usedInternalErrors = libxml_use_internal_errors(true);

        try {
            $loaded = $document->loadXML(Filesystem::read($path));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($usedInternalErrors);
        }

        if (! $loaded) {
            throw new RuntimeException("The file {$path} is not valid XML.");
        }

        return $document;
    }

    /**
     * The suffix that tells the test files of a directory apart: that of the closest directory of
     * the project's suites that is the directory or holds it, the first one listed among equals.
     * PHPUnit's default when none holds it or the closest names no suffix.
     */
    private static function suffix(DOMDocument $document, string $path, string $base): string
    {
        $suffixes = [];

        /** @var iterable<DOMElement> $directories */
        $directories = new DOMXPath($document)->query('/phpunit/testsuites/testsuite/directory');

        foreach ($directories as $directory) {
            // A pattern or a missing directory has no real path, and holds no directory given.
            $realDirectory = realpath(Filesystem::absolute(trim($directory->textContent), $base));

            if ($realDirectory === false || ! self::holds($realDirectory, $path)) {
                continue;
            }

            $suffixes[$realDirectory] ??= $directory->getAttribute('suffix');
        }

        if ($suffixes === []) {
            return 'Test.php';
        }

        // The directories that hold the path all hold one another: the closest is the longest, the greatest.
        $suffix = $suffixes[max(array_keys($suffixes))];

        return $suffix !== '' ? $suffix : 'Test.php';
    }

    private static function holds(string $directory, string $path): bool
    {
        return $path === $directory || str_starts_with($path, $directory . '/');
    }
}
