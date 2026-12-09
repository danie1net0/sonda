<?php

declare(strict_types=1);

namespace Sonda\Project;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use RuntimeException;
use Sonda\Filesystem;

use function dirname, preg_match;

/**
 * A PHPUnit configuration like the project's, whose only test suite is the paths given: ParaTest
 * takes a single path on its command line, but any number through a configuration. The file is
 * written beside the project's one, so the relative paths in it keep holding. For a runner that
 * reads no configuration (`--no-configuration`), it holds that suite alone.
 */
final class SuiteConfiguration
{
    /**
     * A file for write(), named anew beside the configuration of the project, for whoever writes it
     * to know its name before it is there.
     */
    public static function beside(string $configurationPath, string $projectRoot): string
    {
        return dirname(Filesystem::absolute($configurationPath, $projectRoot)) . '/.sonda-' . bin2hex(random_bytes(4)) . '.phpunit.xml';
    }

    /**
     * @param string                 $file              where it goes, as beside() names it
     * @param string|null            $configurationPath the configuration it copies, or null for none: the runner reads none
     * @param list<string>           $paths             test files and directories, relative to the project or absolute
     * @param list<non-empty-string> $suffixes          those of the test files in the directories, as the runner takes them for the paths of its command line
     */
    public static function write(string $file, ?string $configurationPath, array $paths, string $projectRoot, array $suffixes): void
    {
        $document = $configurationPath !== null ? self::load(Filesystem::absolute($configurationPath, $projectRoot)) : self::bare();

        self::replaceSuites($document, self::suite($document, $paths, $projectRoot, $suffixes));

        /** @phpstan-ignore argument.type (saving a whole document that was loaded cannot fail) */
        Filesystem::writeAtomically($file, $document->saveXML());
    }

    /** Whether a path is that of a configuration write() generates, by its name: `.sonda-<8 hex digits>.phpunit.xml`. */
    public static function isGenerated(string $path): bool
    {
        return preg_match('/^\.sonda-[0-9a-f]{8}\.phpunit\.xml$/', basename($path)) === 1;
    }

    /**
     * The suite of the paths given, each a directory or a file.
     *
     * @param list<string>           $paths
     * @param list<non-empty-string> $suffixes
     */
    private static function suite(DOMDocument $document, array $paths, string $projectRoot, array $suffixes): DOMElement
    {
        $suite = $document->createElement('testsuite');
        $suite->setAttribute('name', 'sonda');

        foreach ($paths as $path) {
            foreach (self::entries($document, $path, $projectRoot, $suffixes) as $entry) {
                $suite->appendChild($entry);
            }
        }

        return $suite;
    }

    /**
     * A test path as the elements of a suite: a file as itself, a directory once for each suffix,
     * the runner looking in a directory of its command line for the files of any of them.
     *
     * @param list<non-empty-string> $suffixes
     *
     * @return list<DOMElement>
     */
    private static function entries(DOMDocument $document, string $path, string $projectRoot, array $suffixes): array
    {
        $absolute = realpath(Filesystem::absolute($path, $projectRoot));

        if ($absolute === false) {
            throw new InvalidArgumentException("The test path {$path} does not exist.");
        }

        $entries = [];

        if (! is_dir($absolute)) {
            $entries[] = self::element($document, 'file', $absolute);

            return $entries;
        }

        foreach ($suffixes as $suffix) {
            $entry = self::element($document, 'directory', $absolute);
            $entry->setAttribute('suffix', $suffix);
            $entries[] = $entry;
        }

        return $entries;
    }

    private static function element(DOMDocument $document, string $name, string $path): DOMElement
    {
        $element = $document->createElement($name);
        $element->appendChild($document->createTextNode($path));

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

    /** A configuration of nothing, as PHPUnit reads none: its root alone. */
    private static function bare(): DOMDocument
    {
        $document = new DOMDocument();
        $document->appendChild($document->createElement('phpunit'));

        return $document;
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
}
