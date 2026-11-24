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

it('writes a configuration beside the project one with the paths given as its only suite, directories with the project suffix', function (): void {
    ['root' => $root, 'configuration' => $configuration] = configuredProject();

    $written = SuiteConfiguration::write('phpunit.xml', ['tests/Unit', $root . '/tests/Feature/ATest.php'], $root);
    $xml = simplexml_load_file($written);

    expect($written)->toMatch('#^' . preg_quote($root, '#') . '/\\.sonda-[0-9a-f]{8}\\.phpunit\\.xml$#')
        ->and($xml)->toBeInstanceOf(SimpleXMLElement::class)
        ->and((string) $xml['bootstrap'])->toBe('vendor/autoload.php')
        ->and((string) $xml['colors'])->toBe('true')
        ->and($xml->xpath('/phpunit/testsuites'))->toHaveCount(1)
        ->and($xml->xpath('/phpunit/testsuites/testsuite'))->toHaveCount(1)
        ->and((string) $xml->testsuites->testsuite['name'])->toBe('sonda')
        ->and((string) $xml->testsuites->testsuite->directory)->toBe($root . '/tests/Unit')
        ->and((string) $xml->testsuites->testsuite->directory['suffix'])->toBe('.php')
        ->and((string) $xml->testsuites->testsuite->file)->toBe($root . '/tests/Feature/ATest.php')
        ->and((string) $xml->source->include->directory)->toBe('src')
        ->and((string) $xml->php->env['name'])->toBe('APP_ENV')
        ->and(file_get_contents($configuration))->toContain('name="Unit"');
});

it('falls back to the suffix PHPUnit assumes when the project suites name none', function (): void {
    ['root' => $root] = configuredProject('<testsuites><testsuite name="Feature"><directory>tests/Feature</directory></testsuite></testsuites>');

    $xml = simplexml_load_file(SuiteConfiguration::write($root . '/phpunit.xml', ['tests/Unit'], $root));

    expect($xml)->toBeInstanceOf(SimpleXMLElement::class)
        ->and((string) $xml->testsuites->testsuite->directory['suffix'])->toBe('Test.php');
});

it('adds the suite to a configuration without suites', function (): void {
    ['root' => $root] = configuredProject('');

    $xml = simplexml_load_file(SuiteConfiguration::write('phpunit.xml', ['tests/Unit'], $root));

    expect($xml)->toBeInstanceOf(SimpleXMLElement::class)
        ->and($xml->xpath('/phpunit/testsuites/testsuite'))->toHaveCount(1);
});

it('refuses a test path that does not exist', function (): void {
    ['root' => $root] = configuredProject();

    expect(fn (): string => SuiteConfiguration::write('phpunit.xml', ['tests/Unit', 'tests/None'], $root))
        ->toThrow(InvalidArgumentException::class, 'The test path tests/None does not exist.');
});

it('refuses a configuration that is not XML', function (): void {
    ['root' => $root] = configuredProject();
    file_put_contents($root . '/phpunit.xml', 'not xml');

    expect(fn (): string => SuiteConfiguration::write('phpunit.xml', ['tests/Unit'], $root))
        ->toThrow(RuntimeException::class, "The file {$root}/phpunit.xml is not valid XML.")
        ->and(libxml_use_internal_errors())->toBeFalse()
        ->and(libxml_get_errors())->toBe([]);
});

it('leaves no libxml error behind when the caller collects them', function (): void {
    ['root' => $root] = configuredProject();
    file_put_contents($root . '/phpunit.xml', '<phpunit><testsuites>');
    libxml_use_internal_errors(true);

    try {
        expect(fn (): string => SuiteConfiguration::write('phpunit.xml', ['tests/Unit'], $root))->toThrow(RuntimeException::class)
            ->and(libxml_get_errors())->toBe([])
            ->and(libxml_use_internal_errors())->toBeTrue();
    } finally {
        libxml_use_internal_errors(false);
    }
});

it('takes the suffix only from a directory of a suite, not from the source', function (): void {
    ['root' => $root] = configuredProject('<testsuites><testsuite name="Feature"><directory>tests/Feature</directory></testsuite></testsuites>');
    file_put_contents($root . '/phpunit.xml', str_replace('<directory>src</directory>', '<directory suffix=".inc">src</directory>', (string) file_get_contents($root . '/phpunit.xml')));

    $xml = simplexml_load_file(SuiteConfiguration::write('phpunit.xml', ['tests/Unit'], $root));

    expect($xml)->toBeInstanceOf(SimpleXMLElement::class)
        ->and((string) $xml->testsuites->testsuite->directory['suffix'])->toBe('Test.php');
});

it('leaves out the default suite of the project, which would filter out the generated one', function (): void {
    ['root' => $root, 'configuration' => $configuration] = configuredProject();
    file_put_contents($configuration, str_replace('<phpunit ', '<phpunit defaultTestSuite="Unit" ', (string) file_get_contents($configuration)));

    $xml = simplexml_load_file(SuiteConfiguration::write('phpunit.xml', ['tests/Unit', 'tests/Feature'], $root));

    expect($xml)->toBeInstanceOf(SimpleXMLElement::class)
        ->and(isset($xml['defaultTestSuite']))->toBeFalse()
        ->and((string) $xml['colors'])->toBe('true')
        ->and((string) $xml->testsuites->testsuite['name'])->toBe('sonda');
});

/** @return array<string, string> the suffix of each directory of the suite written for the paths */
function suffixesWritten(string $root, array $paths): array
{
    $xml = simplexml_load_file(SuiteConfiguration::write('phpunit.xml', $paths, $root));
    $suffixes = [];

    foreach ($xml === false ? [] : $xml->xpath('/phpunit/testsuites/testsuite/directory') as $directory) {
        $suffixes[str_replace($root . '/', '', (string) $directory)] = (string) $directory['suffix'];
    }

    return $suffixes;
}

it('gives each directory the suffix of the suite it comes from', function (): void {
    ['root' => $root] = configuredProject();

    expect(suffixesWritten($root, ['tests/Feature', 'tests/Unit']))->toBe(['tests/Feature' => 'Test.php', 'tests/Unit' => '.php']);
});

it('takes the suffix of the closest suite directory that holds the directory given', function (): void {
    ['root' => $root] = configuredProject('<testsuites><testsuite name="Unit"><directory suffix=".php">    ./tests/Unit    </directory></testsuite><testsuite name="All"><directory suffix="Spec.php">tests</directory></testsuite></testsuites>');
    mkdir($root . '/tests/Unit/Models');
    mkdir($root . '/tests/UnitHelpers');

    expect(suffixesWritten($root, ['tests/Unit/Models', 'tests/Feature', 'tests/UnitHelpers', 'tests']))
        ->toBe(['tests/Unit/Models' => '.php', 'tests/Feature' => 'Spec.php', 'tests/UnitHelpers' => 'Spec.php', 'tests' => 'Spec.php']);
});

it("takes the suffix a directory listed twice has first, PHPUnit's default for an empty one", function (): void {
    ['root' => $root] = configuredProject('<testsuites><testsuite name="Unit"><directory suffix="">tests/Unit</directory><directory suffix=".php">tests/Unit</directory></testsuite><testsuite name="Feature"><directory suffix="Case.php">tests/Feature</directory><directory suffix=".php">tests/Feature</directory></testsuite></testsuites>');

    expect(suffixesWritten($root, ['tests/Unit', 'tests/Feature']))->toBe(['tests/Unit' => 'Test.php', 'tests/Feature' => 'Case.php']);
});

it('passes over suite directories that are patterns or missing', function (): void {
    ['root' => $root] = configuredProject('<testsuites><testsuite name="Modules"><directory suffix=".php">modules/*/tests</directory><directory suffix=".php">tests/Missing</directory></testsuite><testsuite name="Unit"><directory suffix="Spec.php">tests/Unit</directory></testsuite></testsuites>');

    expect(suffixesWritten($root, ['tests/Unit']))->toBe(['tests/Unit' => 'Spec.php']);
});
