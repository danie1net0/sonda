<?php

declare(strict_types=1);

namespace Sonda\Project;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use RuntimeException;
use Sonda\Filesystem;

use function dirname;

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

        self::replaceSuites($document, self::suite($document, $paths, $projectRoot));

        $file = dirname($configurationPath) . '/.sonda-' . bin2hex(random_bytes(4)) . '.phpunit.xml';
        file_put_contents($file, $document->saveXML());

        return $file;
    }

    /**
     * The suite of the paths given, each a directory or a file.
     *
     * @param list<string> $paths
     */
    private static function suite(DOMDocument $document, array $paths, string $projectRoot): DOMElement
    {
        $suite = $document->createElement('testsuite');
        $suite->setAttribute('name', 'sonda');

        foreach ($paths as $path) {
            $suite->appendChild(self::entry($document, $path, $projectRoot));
        }

        return $suite;
    }

    /** A test path as the element of a suite: a directory takes the suffix of the project's test files. */
    private static function entry(DOMDocument $document, string $path, string $projectRoot): DOMElement
    {
        $absolute = realpath(Filesystem::absolute($path, $projectRoot));

        if ($absolute === false) {
            throw new InvalidArgumentException("The test path {$path} does not exist.");
        }

        $element = $document->createElement(is_dir($absolute) ? 'directory' : 'file');
        $element->appendChild($document->createTextNode($absolute));

        if (is_dir($absolute)) {
            $element->setAttribute('suffix', self::suffix($document));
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

    /** The suffix of the project's own suites, which tells its test files apart; PHPUnit's default otherwise. */
    private static function suffix(DOMDocument $document): string
    {
        foreach ($document->getElementsByTagName('testsuite') as $testsuite) {
            foreach ($testsuite->getElementsByTagName('directory') as $directory) {
                if ($directory->hasAttribute('suffix')) {
                    return $directory->getAttribute('suffix');
                }
            }
        }

        return 'Test.php';
    }
}
