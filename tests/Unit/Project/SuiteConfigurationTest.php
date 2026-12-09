<?php

declare(strict_types=1);

use Sonda\Project\SuiteConfiguration;

/** @return array{root: string, configuration: string} a project with a phpunit.xml of its own */
function configuredProject(string $testsuites = '<testsuites><testsuite name="Unit"><directory suffix=".php">tests/Unit</directory></testsuite><testsuite name="Feature"><directory>tests/Feature</directory></testsuite></testsuites>'): array
{
    $root = TemporaryDirectory::create();
    mkdir($root . '/tests/Unit', 0777, true);
    mkdir($root . '/tests/Feature');
    mkdir($root . '/src');
    file_put_contents($root . '/tests/Feature/ATest.php', '<?php');
    file_put_contents($root . '/phpunit.xml', "<?xml version=\"1.0\"?>\n<phpunit bootstrap=\"vendor/autoload.php\" colors=\"true\">\n    {$testsuites}\n    <source><include><directory>src</directory></include></source>\n    <php><env name=\"APP_ENV\" value=\"testing\"/></php>\n</phpunit>\n");

    $result = [];
    $result['root'] = $root;
    $result['configuration'] = $root . '/phpunit.xml';

    return $result;
}

/**
 * Writes the configuration for the paths given where beside() names it.
 *
 * @param list<string>           $paths
 * @param list<non-empty-string> $suffixes
 *
 * @return string the configuration written
 */
function writtenSuite(string $configuration, array $paths, string $root, array $suffixes): string
{
    $file = SuiteConfiguration::beside($configuration, $root);
    SuiteConfiguration::write($file, $configuration, $paths, $root, $suffixes);

    return $file;
}

it('names a file anew beside the configuration of the project, relative to the project or absolute, without writing it', function (): void {
    ['root' => $root] = configuredProject();
    mkdir($root . '/config');

    $relative = SuiteConfiguration::beside('config/phpunit.xml', $root);
    $absolute = SuiteConfiguration::beside($root . '/phpunit.xml', '/elsewhere');

    expect($relative)->toMatch('#^' . preg_quote($root, '#') . '/config/\\.sonda-[0-9a-f]{8}\\.phpunit\\.xml$#')
        ->and($absolute)->toMatch('#^' . preg_quote($root, '#') . '/\\.sonda-[0-9a-f]{8}\\.phpunit\\.xml$#')
        ->and(SuiteConfiguration::beside('phpunit.xml', $root))->not->toBe(SuiteConfiguration::beside('phpunit.xml', $root))
        ->and(glob($root . '/config/.sonda-*'))->toBe([])
        ->and(glob($root . '/.sonda-*'))->toBe([]);
});

it('writes a configuration beside the project one with the paths given as its only suite, directories with the suffixes given', function (): void {
    ['root' => $root, 'configuration' => $configuration] = configuredProject();

    $written = writtenSuite('phpunit.xml', ['tests/Unit', $root . '/tests/Feature/ATest.php'], $root, ['Spec.php']);
    $xml = simplexml_load_file($written);

    expect($written)->toMatch('#^' . preg_quote($root, '#') . '/\\.sonda-[0-9a-f]{8}\\.phpunit\\.xml$#')
        ->and($xml)->toBeInstanceOf(SimpleXMLElement::class)
        ->and((string) $xml['bootstrap'])->toBe('vendor/autoload.php')
        ->and((string) $xml['colors'])->toBe('true')
        ->and($xml->xpath('/phpunit/testsuites'))->toHaveCount(1)
        ->and($xml->xpath('/phpunit/testsuites/testsuite'))->toHaveCount(1)
        ->and((string) $xml->testsuites->testsuite['name'])->toBe('sonda')
        ->and((string) $xml->testsuites->testsuite->directory)->toBe($root . '/tests/Unit')
        ->and((string) $xml->testsuites->testsuite->directory['suffix'])->toBe('Spec.php')
        ->and($xml->xpath('/phpunit/testsuites/testsuite/directory'))->toHaveCount(1)
        ->and($xml->xpath('/phpunit/testsuites/testsuite/file'))->toHaveCount(1)
        ->and((string) $xml->testsuites->testsuite->file)->toBe($root . '/tests/Feature/ATest.php')
        ->and((string) $xml->source->include->directory)->toBe('src')
        ->and((string) $xml->php->env['name'])->toBe('APP_ENV')
        ->and(file_get_contents($configuration))->toContain('name="Unit"');
});

it('lists a directory once for each suffix, whatever suffix the suites of the project give it', function (): void {
    ['root' => $root] = configuredProject();

    $xml = simplexml_load_file(writtenSuite($root . '/phpunit.xml', ['tests/Unit', 'tests/Feature'], $root, ['Test.php', '.phpt']));
    $directories = [];

    foreach ($xml === false ? [] : $xml->xpath('/phpunit/testsuites/testsuite/directory') as $directory) {
        $directories[] = str_replace($root . '/', '', (string) $directory) . ' ' . $directory['suffix'];
    }

    expect($directories)->toBe(['tests/Unit Test.php', 'tests/Unit .phpt', 'tests/Feature Test.php', 'tests/Feature .phpt']);
});

it('adds the suite to a configuration without suites', function (): void {
    ['root' => $root] = configuredProject('');

    $xml = simplexml_load_file(writtenSuite('phpunit.xml', ['tests/Unit'], $root, ['Test.php']));

    expect($xml)->toBeInstanceOf(SimpleXMLElement::class)
        ->and($xml->xpath('/phpunit/testsuites/testsuite'))->toHaveCount(1);
});

it('writes a configuration with the suite of the paths given alone when there is no configuration to copy, for a runner that reads none', function (): void {
    ['root' => $root] = configuredProject();
    $file = SuiteConfiguration::beside('phpunit.xml', $root);

    SuiteConfiguration::write($file, null, ['tests/Unit', 'tests/Feature/ATest.php'], $root, ['Test.php']);

    expect(file_get_contents($file))->toBe("<?xml version=\"1.0\"?>\n<phpunit><testsuites><testsuite name=\"sonda\"><directory suffix=\"Test.php\">{$root}/tests/Unit</directory><file>{$root}/tests/Feature/ATest.php</file></testsuite></testsuites></phpunit>\n");
});

it('refuses a test path that does not exist', function (): void {
    ['root' => $root] = configuredProject();

    expect(fn (): string => writtenSuite('phpunit.xml', ['tests/Unit', 'tests/None'], $root, ['Test.php']))
        ->toThrow(InvalidArgumentException::class, 'The test path tests/None does not exist.');
});

it('refuses a configuration that is not XML', function (): void {
    ['root' => $root] = configuredProject();
    file_put_contents($root . '/phpunit.xml', 'not xml');

    expect(fn (): string => writtenSuite('phpunit.xml', ['tests/Unit'], $root, ['Test.php']))
        ->toThrow(RuntimeException::class, "The file {$root}/phpunit.xml is not valid XML.")
        ->and(libxml_use_internal_errors())->toBeFalse()
        ->and(libxml_get_errors())->toBe([]);
});

it('leaves no libxml error behind when the caller collects them', function (): void {
    ['root' => $root] = configuredProject();
    file_put_contents($root . '/phpunit.xml', '<phpunit><testsuites>');
    libxml_use_internal_errors(true);

    try {
        expect(fn (): string => writtenSuite('phpunit.xml', ['tests/Unit'], $root, ['Test.php']))->toThrow(RuntimeException::class)
            ->and(libxml_get_errors())->toBe([])
            ->and(libxml_use_internal_errors())->toBeTrue();
    } finally {
        libxml_use_internal_errors(false);
    }
});

it('leaves out the default suite of the project, which would filter out the generated one', function (): void {
    ['root' => $root, 'configuration' => $configuration] = configuredProject();
    file_put_contents($configuration, str_replace('<phpunit ', '<phpunit defaultTestSuite="Unit" ', (string) file_get_contents($configuration)));

    $xml = simplexml_load_file(writtenSuite('phpunit.xml', ['tests/Unit', 'tests/Feature'], $root, ['Test.php']));

    expect($xml)->toBeInstanceOf(SimpleXMLElement::class)
        ->and(isset($xml['defaultTestSuite']))->toBeFalse()
        ->and((string) $xml['colors'])->toBe('true')
        ->and((string) $xml->testsuites->testsuite['name'])->toBe('sonda');
});

it('tells a configuration it generates by its name, wherever it lies', function (): void {
    ['root' => $root] = configuredProject();

    expect(SuiteConfiguration::isGenerated(writtenSuite('phpunit.xml', ['tests/Unit'], $root, ['Test.php'])))->toBeTrue()
        ->and(SuiteConfiguration::isGenerated('.sonda-0123abcd.phpunit.xml'))->toBeTrue()
        ->and(SuiteConfiguration::isGenerated('/project/tests/.sonda-89abcdef.phpunit.xml'))->toBeTrue();
});

it('tells no other file for a configuration it generates', function (string $path): void {
    expect(SuiteConfiguration::isGenerated($path))->toBeFalse();
})->with(['phpunit.xml', 'a.sonda-0123abcd.phpunit.xml', '.sonda-0123abcd.phpunit.xml.dist', '.sonda-0123abc.phpunit.xml', '.sonda-0123abcde.phpunit.xml', '.sonda-0123abcg.phpunit.xml', '.sonda-0123abcdXphpunit.xml', '/project/.sonda-0123abcd.phpunit.xml/inner']);
