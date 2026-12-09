<?php

declare(strict_types=1);

use SebastianBergmann\FileIterator\Facade;
use Sonda\Project\{TestConfiguration, TestFiles};

function writeConfiguration(string $directory, string $xml, string $name = 'phpunit.xml'): string
{
    $path = $directory . '/' . $name;
    file_put_contents($path, $xml);

    return $path;
}

it('prefers phpunit.xml over phpunit.dist.xml, and that one over phpunit.xml.dist', function (): void {
    $directory = TemporaryDirectory::create();
    writeConfiguration($directory, '<phpunit/>', 'phpunit.xml.dist');

    expect(TestConfiguration::find($directory))->toBe($directory . '/phpunit.xml.dist');

    writeConfiguration($directory, '<phpunit/>', 'phpunit.dist.xml');

    expect(TestConfiguration::find($directory))->toBe($directory . '/phpunit.dist.xml');

    writeConfiguration($directory, '<phpunit/>');

    expect(TestConfiguration::find($directory))->toBe($directory . '/phpunit.xml');
});

it('fails when the project has no configuration file', function (): void {
    $directory = TemporaryDirectory::create();

    expect(fn (): string => TestConfiguration::find($directory))
        ->toThrow(RuntimeException::class, "No phpunit.xml, phpunit.dist.xml or phpunit.xml.dist in {$directory}.");
});

/** A project with the files given, each a PHP file, under a temporary directory. */
function configurationProject(string ...$files): string
{
    $directory = TemporaryDirectory::create();

    foreach ($files as $file) {
        if (! is_dir(dirname($directory . '/' . $file))) {
            mkdir(dirname($directory . '/' . $file), 0o777, true);
        }

        file_put_contents($directory . '/' . $file, '<?php');
    }

    return $directory;
}

it('reads the bootstrap and the source directories, relative to the file', function (): void {
    $directory = configurationProject('app/Order.php', 'app/Providers/AppProvider.php', 'src/Legacy.php', 'src/Money.php');
    $path = writeConfiguration($directory, <<<'XML'
    <?xml version="1.0"?>
    <phpunit bootstrap="tests/bootstrap.php">
        <source>
            <include>
                <directory suffix=".php">./app</directory>
                <directory>src</directory>
                <directory>/absolute/lib</directory>
            </include>
            <exclude>
                <directory>app/Providers</directory>
                <file>src/Legacy.php</file>
            </exclude>
        </source>
    </phpunit>
    XML);

    expect(TestConfiguration::load($path))->toEqual(new TestConfiguration(
        $path,
        $directory . '/tests/bootstrap.php',
        [$directory . '/app', $directory . '/src'],
        [$directory . '/app/Providers', $directory . '/src/Legacy.php'],
        files: [$directory . '/app/Order.php', $directory . '/src/Money.php'],
    ));
});

it('reads a configuration without bootstrap or exclusions', function (): void {
    $directory = configurationProject('src/Money.php');
    $path = writeConfiguration($directory, '<phpunit><source><include><directory>src</directory></include></source></phpunit>');

    expect(TestConfiguration::load($path))
        ->bootstrap->toBeNull()
        ->sourceDirectories->toBe([$directory . '/src'])
        ->excludedPaths->toBe([])
        ->defaultTestPaths->toBe([])
        ->files->toBe([$directory . '/src/Money.php']);
});

it('reads the directories and files of every test suite, relative to the file', function (): void {
    $directory = configurationProject('src/Money.php', 'tests/Unit/MoneyTest.php', 'tests/Smoke.php', 'tests/Feature/HomeTest.php', 'modules/Blog/tests/PostTest.php');
    $path = writeConfiguration($directory, <<<'XML'
    <phpunit>
        <testsuites>
            <testsuite name="Unit">
                <directory suffix="Test.php">tests/Unit</directory>
                <file>tests/Smoke.php</file>
            </testsuite>
            <testsuite name="Feature">
                <directory suffix=""> tests/Feature/ </directory>
                <directory suffix=".phpt">./tests/../tests/Feature</directory>
                <directory>modules/*/tests</directory>
                <directory>tests/Missing</directory>
                <file>tests/Missing.php</file>
            </testsuite>
        </testsuites>
        <source><include><directory>src</directory></include></source>
    </phpunit>
    XML);

    $testPaths = TestConfiguration::load($path)->defaultTestPaths;

    expect($testPaths)->toBe([
        [$directory . '/tests/Unit', '', 'Test.php', []],
        [$directory . '/tests/Smoke.php', '', '', []],
        [$directory . '/tests/Feature/', '', 'Test.php', []],
        [$directory . '/tests/../tests/Feature', '', '.phpt', []],
        [$directory . '/modules/*/tests', '', 'Test.php', []],
        [$directory . '/tests/Missing', '', 'Test.php', []],
    ])
        ->and(TestFiles::in($testPaths))->toBe([$directory . '/modules/Blog/tests/PostTest.php', $directory . '/tests/Feature/HomeTest.php', $directory . '/tests/Smoke.php', $directory . '/tests/Unit/MoneyTest.php']);
});

it('reads apart the directories and files of the suites PHPUnit runs with no arguments that put their tests in the group arch, as PHPUnit reads their groups', function (): void {
    $directory = configurationProject('src/Money.php', 'tests/Arch/LayersTest.php', 'tests/Unit/MoneyTest.php', 'tests/Rules.php', 'tests/Smoke.php', 'tests/Slow/ReportTest.php', 'tests/Other/OtherTest.php', 'tests/Browser/HomeTest.php');
    $path = writeConfiguration($directory, <<<'XML'
    <phpunit defaultTestSuite="Unit,Arch">
        <testsuites>
            <testsuite name="Unit">
                <directory>tests/Unit</directory>
                <directory groups="slow, arch ,">tests/Slow</directory>
                <directory groups="architecture">tests/Other</directory>
                <file groups="smoke">tests/Smoke.php</file>
                <file groups="arch">tests/Rules.php</file>
            </testsuite>
            <testsuite name="Arch">
                <directory groups="arch" suffix="Test.php">tests/Arch</directory>
            </testsuite>
            <testsuite name="Browser">
                <directory groups="arch">tests/Browser</directory>
            </testsuite>
        </testsuites>
        <source><include><directory>src</directory></include></source>
    </phpunit>
    XML);

    $configuration = TestConfiguration::load($path);

    expect($configuration->archTestPaths)->toBe([
        [$directory . '/tests/Slow', '', 'Test.php', []],
        [$directory . '/tests/Rules.php', '', '', []],
        [$directory . '/tests/Arch', '', 'Test.php', []],
    ])
        ->and(TestFiles::in($configuration->archTestPaths))->toBe([$directory . '/tests/Arch/LayersTest.php', $directory . '/tests/Rules.php', $directory . '/tests/Slow/ReportTest.php'])
        ->and(TestFiles::in($configuration->defaultTestPaths))->toBe([$directory . '/tests/Arch/LayersTest.php', $directory . '/tests/Other/OtherTest.php', $directory . '/tests/Rules.php', $directory . '/tests/Slow/ReportTest.php', $directory . '/tests/Smoke.php', $directory . '/tests/Unit/MoneyTest.php']);
});

it('passes over the directories and files of the suites whose phpVersion the PHP that runs the tests does not meet, as PHPUnit does', function (): void {
    $directory = configurationProject('src/Money.php', 'tests/Unit/MoneyTest.php', 'tests/Next/NextTest.php', 'tests/Legacy/LegacyTest.php', 'tests/Same/SameTest.php', 'tests/Below/BelowTest.php', 'tests/Empty/EmptyTest.php', 'tests/Arch/LayersTest.php', 'tests/New.php', 'tests/Old.php');
    $path = writeConfiguration($directory, <<<'XML'
    <phpunit>
        <testsuites>
            <testsuite name="Unit">
                <directory>tests/Unit</directory>
                <directory phpVersion="99.0">tests/Next</directory>
                <directory phpVersion="8.0" phpVersionOperator="&lt;">tests/Legacy</directory>
                <directory phpVersionOperator="&lt;=">tests/Same</directory>
                <directory phpVersionOperator="lt">tests/Below</directory>
                <directory phpVersion="" phpVersionOperator="gt">tests/Empty</directory>
                <directory groups="arch" phpVersion="99.0">tests/Arch</directory>
                <file phpVersion="99.0">tests/New.php</file>
                <file phpVersion="8.0" phpVersionOperator="ge">tests/Old.php</file>
            </testsuite>
        </testsuites>
        <source><include><directory>src</directory></include></source>
    </phpunit>
    XML);

    $configuration = TestConfiguration::load($path);

    expect($configuration->defaultTestPaths)->toBe([
        [$directory . '/tests/Unit', '', 'Test.php', []],
        [$directory . '/tests/Same', '', 'Test.php', []],
        [$directory . '/tests/Empty', '', 'Test.php', []],
        [$directory . '/tests/Old.php', '', '', []],
    ])
        ->and($configuration->archTestPaths)->toBe([]);
});

it('fails on a phpVersionOperator PHPUnit does not take', function (string $operator): void {
    $directory = configurationProject('src/Money.php', 'tests/Unit/MoneyTest.php');
    $path = writeConfiguration($directory, "<phpunit><testsuites><testsuite name=\"Unit\"><directory phpVersionOperator=\"{$operator}\">tests/Unit</directory></testsuite></testsuites><source><include><directory>src</directory></include></source></phpunit>");

    expect(fn (): TestConfiguration => TestConfiguration::load($path))
        ->toThrow(RuntimeException::class, "The phpVersionOperator \"{$operator}\" of a test suite is not one PHPUnit takes: <, lt, <=, le, >, gt, >=, ge, ==, =, eq, !=, <>, ne.");
})->with(['newer', '']);

it('reads the prefix of the test directories and what their suite excludes, as PHPUnit finds them', function (): void {
    $directory = configurationProject('tests/Unit/MoneyTest.php', 'tests/Unit/Fixtures/FailingTest.php', 'tests/Unit/LegacyTest.php', 'tests/Feature/HomeTest.php', 'modules/Blog/tests/Fixtures/PostTest.php', 'tests/Smoke.php');
    $path = writeConfiguration($directory, <<<'XML'
    <phpunit>
        <testsuites>
            <testsuite name="Unit">
                <directory prefix="Money">tests/Unit</directory>
                <file> tests/Smoke.php </file>
                <exclude></exclude>
                <exclude>tests/Unit/Missing</exclude>
                <exclude>tests/Unit/Fixtures</exclude>
                <exclude> ./tests/Unit/LegacyTest.php </exclude>
                <exclude>modules/*/tests/Fixtures</exclude>
            </testsuite>
            <testsuite name="Feature">
                <directory>tests/Feature</directory>
            </testsuite>
        </testsuites>
        <source><include><directory>tests</directory></include></source>
    </phpunit>
    XML);

    $testPaths = TestConfiguration::load($path)->defaultTestPaths;

    expect($testPaths)->toBe([
        [$directory . '/tests/Unit', 'Money', 'Test.php', [$directory . '/tests/Unit/Missing', $directory . '/tests/Unit/Fixtures', $directory . '/tests/Unit/LegacyTest.php', $directory . '/modules/*/tests/Fixtures']],
        [$directory . '/tests/Smoke.php', '', '', []],
        [$directory . '/tests/Feature', '', 'Test.php', []],
    ])
        ->and(TestFiles::in($testPaths))->toBe([$directory . '/tests/Feature/HomeTest.php', $directory . '/tests/Smoke.php', $directory . '/tests/Unit/MoneyTest.php']);
});

it('lists the test files of a suite whose pattern PHPUnit expands at any depth, the directory it starts from included, outside what an exclusion of the same kind matches', function (): void {
    $directory = configurationProject('src/Money.php', 'tests/OrderTest.php', 'tests/Big/BigOrderTest.php', 'tests/Big/Deeper/DeepOrderTest.php', 'tests/Big/Fixtures/FixtureTest.php', 'tests/Fixtures/OtherFixtureTest.php');
    $path = writeConfiguration($directory, <<<'XML'
    <phpunit>
        <testsuites>
            <testsuite name="All">
                <directory>tests/**</directory>
                <exclude>tests/**/Fixtures</exclude>
            </testsuite>
        </testsuites>
        <source><include><directory>src</directory></include></source>
    </phpunit>
    XML);

    $testFiles = TestFiles::in(TestConfiguration::load($path)->defaultTestPaths);

    expect($testFiles)->toBe([$directory . '/tests/Big/BigOrderTest.php', $directory . '/tests/Big/Deeper/DeepOrderTest.php', $directory . '/tests/OrderTest.php'])
        ->and($testFiles)->toBe(new Facade()->getFilesAsArray($directory . '/tests/**', 'Test.php', '', [$directory . '/tests/**/Fixtures']));
});

it('keeps the parent folders of a relative path, as PHPUnit does', function (): void {
    $root = configurationProject('packages/acme/src/Money.php', 'packages/acme/src/Generated/Proxy.php', 'packages/acme/tests/MoneyTest.php', 'project/Smoke.php', 'project/config/app/Order.php', 'project/config/.hidden/Secret.php');
    $directory = $root . '/project/config';
    $path = writeConfiguration($directory, <<<'XML'
    <phpunit bootstrap="../../vendor/autoload.php">
        <testsuites>
            <testsuite name="Platform">
                <directory>../../packages/acme/tests</directory>
                <file>./../Smoke.php</file>
            </testsuite>
        </testsuites>
        <source>
            <include>
                <directory>app</directory>
                <directory>../../packages/acme/src</directory>
                <directory>.hidden</directory>
            </include>
            <exclude>
                <directory>../../packages/acme/src/Generated</directory>
            </exclude>
        </source>
    </phpunit>
    XML);

    expect(TestConfiguration::load($path))->toEqual(new TestConfiguration(
        $path,
        $directory . '/../../vendor/autoload.php',
        [$directory . '/app', $directory . '/../../packages/acme/src', $directory . '/.hidden'],
        [$directory . '/../../packages/acme/src/Generated'],
        files: [$root . '/packages/acme/src/Money.php', $directory . '/.hidden/Secret.php', $directory . '/app/Order.php'],
        defaultTestPaths: [[$directory . '/../../packages/acme/tests', '', 'Test.php', []], [$root . '/project/Smoke.php', '', '', []]],
    ));
});

/**
 * The test path of a suite of tests/<suite>, as the configuration reads it.
 *
 * @return array{string, string, string, list<string>}
 */
function suiteTestPath(string $directory, string $suite): array
{
    $testPath = [];
    $testPath[] = $directory . '/tests/' . $suite;
    $testPath[] = '';
    $testPath[] = 'Test.php';
    $testPath[] = [];

    return $testPath;
}

it('reads the suites PHPUnit runs with no arguments apart: those defaultTestSuite lists, or all', function (string $attribute, array $suites): void {
    $directory = configurationProject('src/Money.php', 'tests/Unit/MoneyTest.php', 'tests/Feature/HomeTest.php', 'tests/Integration/DatabaseTest.php');
    $path = writeConfiguration($directory, <<<XML
    <phpunit {$attribute}>
        <testsuites>
            <testsuite name="Unit"><directory>tests/Unit</directory></testsuite>
            <testsuite name="Feature"><directory>tests/Feature</directory></testsuite>
            <testsuite name="Integration"><directory>tests/Integration</directory></testsuite>
        </testsuites>
        <source><include><directory>src</directory></include></source>
    </phpunit>
    XML);
    $testPath = static fn (string $suite): array => suiteTestPath($directory, $suite);

    expect(TestConfiguration::load($path)->defaultTestPaths)->toBe(array_map($testPath, $suites));
})->with([
    'one' => ['defaultTestSuite="Unit"', ['Unit']],
    'several, in the order of the file' => ['defaultTestSuite="Integration,,Unit"', ['Unit', 'Integration']],
    'a name no suite has' => ['defaultTestSuite="Browser"', []],
    'none' => ['', ['Unit', 'Feature', 'Integration']],
    'an empty one' => ['defaultTestSuite=""', ['Unit', 'Feature', 'Integration']],
]);

it('reads the memory_limit the tests get, and none without it', function (): void {
    $directory = configurationProject('src/Money.php');
    $limited = writeConfiguration($directory, '<phpunit><php><ini name="error_reporting" value="-1"/><ini name="memory_limit" value=" 1G "/></php><source><include><directory>src</directory></include></source></phpunit>');
    $unlimited = writeConfiguration($directory, '<phpunit><php><ini name="error_reporting" value="-1"/></php><source><include><directory>src</directory></include></source></phpunit>', 'other.xml');

    expect(TestConfiguration::load($limited)->memoryLimit)->toBe('1G')
        ->and(TestConfiguration::load($unlimited)->memoryLimit)->toBeNull();
});

it('tells whether the configuration chooses the groups PHPUnit runs with no arguments', function (string $groups, bool $choosesGroups): void {
    $directory = configurationProject('src/Money.php');
    $path = writeConfiguration($directory, "<phpunit>{$groups}<source><include><directory>src</directory></include></source></phpunit>");

    expect(TestConfiguration::load($path)->choosesGroups)->toBe($choosesGroups);
})->with([
    'groups included' => ['<groups><include><group>fast</group></include></groups>', true],
    'groups left out' => ['<groups><exclude><group>slow</group></exclude></groups>', true],
    'both' => ['<groups><include><group>fast</group></include><exclude><group>slow</group></exclude></groups>', true],
    'no groups' => ['', false],
    'empty lists of groups' => ['<groups><include/><exclude/></groups>', false],
    'groups of a suite directory' => ['<testsuites><testsuite name="Unit"><directory groups="slow">tests</directory></testsuite></testsuites>', false],
]);

it('tells whether a directory or a file of the suites PHPUnit runs with no arguments puts its tests in groups, which a test file given by its path does not get', function (string $suites, bool $groupsTests): void {
    $directory = configurationProject('src/Money.php', 'tests/Unit/MoneyTest.php', 'tests/Smoke.php');
    $path = writeConfiguration($directory, "<phpunit {$suites}<source><include><directory>src</directory></include></source></phpunit>");

    expect(TestConfiguration::load($path)->groupsTests)->toBe($groupsTests);
})->with([
    'a directory' => ['><testsuites><testsuite name="Unit"><directory>tests</directory><directory groups="slow">tests/Unit</directory></testsuite></testsuites>', true],
    'a file' => ['><testsuites><testsuite name="Unit"><directory>tests/Unit</directory><file groups="smoke">tests/Smoke.php</file></testsuite></testsuites>', true],
    'a suite defaultTestSuite names' => ['defaultTestSuite="Unit"><testsuites><testsuite name="Unit"><directory groups="slow">tests/Unit</directory></testsuite></testsuites>', true],
    'no groups' => ['><testsuites><testsuite name="Unit"><directory>tests/Unit</directory><file>tests/Smoke.php</file></testsuite></testsuites>', false],
    'a name after an empty one' => ['><testsuites><testsuite name="Unit"><directory groups=" , slow">tests/Unit</directory></testsuite></testsuites>', true],
    'the first of the suites defaultTestSuite names' => ['defaultTestSuite="Unit,Smoke"><testsuites><testsuite name="Unit"><directory groups="slow">tests/Unit</directory></testsuite><testsuite name="Smoke"><file>tests/Smoke.php</file></testsuite></testsuites>', true],
    'a suite after one defaultTestSuite leaves out' => ['defaultTestSuite="Unit"><testsuites><testsuite name="Smoke"><file>tests/Smoke.php</file></testsuite><testsuite name="Unit"><directory groups="slow">tests/Unit</directory></testsuite></testsuites>', true],
    'only empty names' => ['><testsuites><testsuite name="Unit"><directory groups=" , ">tests/Unit</directory><file groups="">tests/Smoke.php</file></testsuite></testsuites>', false],
    'a suite defaultTestSuite leaves out' => ['defaultTestSuite="Unit"><testsuites><testsuite name="Unit"><directory>tests/Unit</directory></testsuite><testsuite name="Smoke"><file groups="smoke">tests/Smoke.php</file></testsuite></testsuites>', false],
    'a directory PHPUnit passes over on this version of PHP' => ['><testsuites><testsuite name="Unit"><directory groups="slow" phpVersion="99.0">tests/Unit</directory></testsuite></testsuites>', false],
    'no suites' => ['>', false],
]);

it('fails without source directories or existing source files', function (string $include): void {
    $directory = TemporaryDirectory::create();
    $path = writeConfiguration($directory, "<phpunit><source>{$include}</source></phpunit>");

    expect(fn (): TestConfiguration => TestConfiguration::load($path))
        ->toThrow(RuntimeException::class, "The file {$path} has no existing <source><include><directory> nor <source><include><file>: sonda needs one to know what to measure.");
})->with([
    'empty include' => ['<include/>'],
    'missing file' => ['<include><file>src/Missing.php</file></include>'],
    'missing directory' => ['<include><directory>src</directory></include>'],
    'only what does not count for the coverage' => ['<include><directory includeInCodeCoverage="false">.</directory></include>'],
]);

it('reads the files of <source><include>, relative to the file, passing over those that do not exist as PHPUnit does', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/src');
    file_put_contents($directory . '/src/helpers.php', '<?php');
    file_put_contents($directory . '/bootstrap.php', '<?php');
    $path = writeConfiguration($directory, <<<'XML'
    <phpunit>
        <source>
            <include>
                <directory>src</directory>
                <file>src/Missing.php</file>
                <file>
                    src/helpers.php
                </file>
                <file>./bootstrap.php</file>
            </include>
            <exclude><file>src/Legacy.php</file></exclude>
        </source>
    </phpunit>
    XML);

    expect(TestConfiguration::load($path))
        ->sourceDirectories->toBe([$directory . '/src'])
        ->sourceFiles->toBe([$directory . '/src/helpers.php', $directory . '/bootstrap.php'])
        ->excludedPaths->toBe([$directory . '/src/Legacy.php'])
        ->files->toBe([$directory . '/bootstrap.php', $directory . '/src/helpers.php']);
});

it('measures a configuration whose source is only files', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/helpers.php', '<?php');
    $path = writeConfiguration($directory, '<phpunit><source><include><file>helpers.php</file></include></source></phpunit>');

    expect(TestConfiguration::load($path))
        ->sourceDirectories->toBe([])
        ->sourceFiles->toBe([$directory . '/helpers.php'])
        ->files->toBe([$directory . '/helpers.php']);
});

it('fails on invalid XML', function (): void {
    $directory = TemporaryDirectory::create();
    $path = writeConfiguration($directory, '<phpunit><source>');

    expect(fn (): TestConfiguration => TestConfiguration::load($path))
        ->toThrow(RuntimeException::class, "The file {$path} is not valid XML.")
        ->and(libxml_use_internal_errors())->toBeFalse()
        ->and(libxml_get_errors())->toBe([]);
});

it('trims the text of the directories', function (): void {
    $directory = configurationProject('app/Order.php');
    $path = writeConfiguration($directory, "<phpunit><source><include><directory>\n    app\n  </directory></include></source></phpunit>");

    expect(TestConfiguration::load($path))->sourceDirectories->toBe([$directory . '/app']);
});

it('leaves no libxml error behind when the caller collects them', function (): void {
    $directory = TemporaryDirectory::create();
    $path = writeConfiguration($directory, '<phpunit><source>');
    libxml_use_internal_errors(true);

    try {
        expect(fn (): TestConfiguration => TestConfiguration::load($path))->toThrow(RuntimeException::class)
            ->and(libxml_get_errors())->toBe([])
            ->and(libxml_use_internal_errors())->toBeTrue();
    } finally {
        libxml_use_internal_errors(false);
    }
});

it('measures the files of each directory by its prefix and suffix, as PHPUnit does', function (string $source, array $files): void {
    $directory = configurationProject('src/FooInterface.php', 'src/FooService.php', 'src/Helper.php', 'src/Readme.txt', 'src/Sub/BarService.php');
    $path = writeConfiguration($directory, "<phpunit><source>{$source}</source></phpunit>");

    expect(TestConfiguration::load($path)->files)->toBe(array_map(static fn (string $file): string => $directory . '/src/' . $file, $files));
})->with([
    'a suffix' => ['<include><directory suffix="Service.php">src</directory></include>', ['FooService.php', 'Sub/BarService.php']],
    'a prefix' => ['<include><directory prefix="Foo">src</directory></include>', ['FooInterface.php', 'FooService.php']],
    'an empty suffix, which is .php' => ['<include><directory suffix="">src</directory></include>', ['FooInterface.php', 'FooService.php', 'Helper.php', 'Sub/BarService.php']],
    'the suffixes of the same directory, any of them' => ['<include><directory suffix="Interface.php">src</directory><directory suffix="Helper.php">src</directory></include>', ['FooInterface.php', 'Helper.php']],
    'the prefixes of the same directory, any of them' => ['<include><directory prefix="Bar">src</directory><directory prefix="Help">src</directory></include>', ['Helper.php', 'Sub/BarService.php']],
    'the same directory with a prefix and without, only the prefix' => ['<include><directory prefix="Foo">src</directory><directory>src</directory></include>', ['FooInterface.php', 'FooService.php']],
    'files named by paths that are not real' => ['<include><directory>src/Sub</directory><file>./src/../src/Helper.php</file><file>src/../src/FooService.php</file></include><exclude><file>src/Sub/../Sub/BarService.php</file></exclude>', ['FooService.php', 'Helper.php']],
    'a file left out of the coverage by a path that is not real' => ['<include><file>src/Helper.php</file><file>src/FooService.php</file><file includeInCodeCoverage="false">src/Sub/../Helper.php</file></include>', ['FooService.php']],
    'an exclusion by suffix' => ['<include><directory>src</directory></include><exclude><directory suffix="Interface.php">src</directory></exclude>', ['FooService.php', 'Helper.php', 'Sub/BarService.php']],
    'an exclusion by prefix' => ['<include><directory>src</directory></include><exclude><directory prefix="Foo">src</directory></exclude>', ['Helper.php', 'Sub/BarService.php']],
    'an excluded file' => ['<include><directory>src</directory></include><exclude><file>src/Helper.php</file><file>src/Missing.php</file></exclude>', ['FooInterface.php', 'FooService.php', 'Sub/BarService.php']],
    'an included file that is excluded' => ['<include><file>src/Helper.php</file><file>src/FooService.php</file></include><exclude><directory>src/Sub</directory><file>src/Helper.php</file></exclude>', ['FooService.php']],
]);

it('leaves the excluded directories that narrow by name out of those the instrumentation skips whole', function (): void {
    $directory = configurationProject('src/FooInterface.php', 'src/Legacy/Old.php');
    $path = writeConfiguration($directory, '<phpunit><source><include><directory>src</directory></include><exclude><directory suffix="Interface.php">src</directory><directory prefix="Foo">src</directory><directory suffix=".php">src/Legacy</directory></exclude></source></phpunit>');

    expect(TestConfiguration::load($path))
        ->excludedPaths->toBe([$directory . '/src/Legacy'])
        ->files->toBe([]);
});

it('skips an excluded directory whole only when it leaves out every file the source includes, whatever their names', function (string $include, array $excludedPaths, array $files): void {
    $directory = configurationProject('src/Legacy/Old.php', 'src/Legacy/helpers.inc', 'src/Legacy/Kept.php');
    $path = writeConfiguration($directory, "<phpunit><source><include>{$include}</include><exclude><directory>src/Legacy</directory><directory suffix=\"Old.php\">src</directory></exclude></source></phpunit>");

    expect(TestConfiguration::load($path))
        ->excludedPaths->toBe(array_map(static fn (string $excluded): string => $directory . '/' . $excluded, $excludedPaths))
        ->files->toBe(array_map(static fn (string $file): string => $directory . '/' . $file, $files));
})->with([
    'PHP files only' => ['<directory>src</directory><directory suffix="Service.php">src</directory>', ['src/Legacy'], []],
    'another suffix too' => ['<directory>src</directory><directory suffix=".inc">src</directory>', [], ['src/Legacy/helpers.inc']],
    'a file of another suffix' => ['<directory>src</directory><file>src/Legacy/helpers.inc</file>', [], ['src/Legacy/helpers.inc']],
    'a PHP file' => ['<directory>src</directory><file>src/Legacy/Kept.php</file>', ['src/Legacy'], []],
]);

it('measures no file in a hidden directory below a directory included, as PHPUnit does', function (): void {
    $directory = configurationProject('src/Helper.php', 'src/.cache/Cached.php', 'src/Deep/.git/hooks/Hook.php');
    $path = writeConfiguration($directory, '<phpunit><source><include><directory>src</directory></include></source></phpunit>');

    expect(TestConfiguration::load($path))
        ->sourceDirectories->toBe([$directory . '/src'])
        ->files->toBe([$directory . '/src/Helper.php']);
});

it('keeps a file of a hidden directory that another entry includes', function (): void {
    $directory = configurationProject('src/.cache/Cached.php');
    $path = writeConfiguration($directory, '<phpunit><source><include><directory>src</directory><directory>src/.cache</directory><file>src/.cache/Cached.php</file></include></source></phpunit>');

    expect(TestConfiguration::load($path)->files)->toBe([$directory . '/src/.cache/Cached.php']);
});

it('leaves out of the coverage what includeInCodeCoverage="false" marks', function (): void {
    $directory = configurationProject('src/Helper.php', 'src/helpers.php', 'modules/Blog/src/Post.php', 'modules/Blog/src/PostTest.php', 'bootstrap.php');
    $path = writeConfiguration($directory, <<<'XML'
    <phpunit>
        <source>
            <include>
                <directory>src</directory>
                <directory>modules</directory>
                <directory includeInCodeCoverage="false" suffix="Test.php">modules</directory>
                <directory includeInCodeCoverage="true">src</directory>
                <file includeInCodeCoverage="false">src/helpers.php</file>
                <file includeInCodeCoverage="false">src/Missing.php</file>
                <file>bootstrap.php</file>
            </include>
        </source>
    </phpunit>
    XML);

    expect(TestConfiguration::load($path))
        ->sourceDirectories->toBe([$directory . '/src', $directory . '/modules', $directory . '/src'])
        ->sourceFiles->toBe([$directory . '/bootstrap.php'])
        ->files->toBe([$directory . '/bootstrap.php', $directory . '/modules/Blog/src/Post.php', $directory . '/src/Helper.php']);
});

it('expands the patterns of the directories and passes over those that do not exist, as PHPUnit does', function (): void {
    $directory = configurationProject('src/Helper.php', 'modules/Blog/src/Post.php', 'modules/Shop/src/Cart.php', 'modules/Shop/src/Generated/Proxy.php', 'modules/Shop/tests/CartTest.php');
    $path = writeConfiguration($directory, <<<'XML'
    <phpunit>
        <source>
            <include>
                <directory>src</directory>
                <directory>packages</directory>
                <directory>modules/*/src</directory>
            </include>
            <exclude>
                <directory>modules/*/src/Generated</directory>
                <directory>missing/*</directory>
            </exclude>
        </source>
    </phpunit>
    XML);

    expect(TestConfiguration::load($path))
        ->sourceDirectories->toBe([$directory . '/src', $directory . '/modules/Blog/src', $directory . '/modules/Shop/src'])
        ->excludedPaths->toBe([$directory . '/modules/Shop/src/Generated'])
        ->files->toBe([$directory . '/modules/Blog/src/Post.php', $directory . '/modules/Shop/src/Cart.php', $directory . '/src/Helper.php']);
});

it('looks for the matches of a pattern with ** in the directory it starts from', function (): void {
    $directory = configurationProject('modules/Blog/src/Post.php', 'modules/Shop/Deep/src/Cart.php', 'modules/Shop/tests/CartTest.php');
    $path = writeConfiguration($directory, '<phpunit><source><include><directory>modules/**/src</directory></include></source></phpunit>');

    expect(TestConfiguration::load($path))
        ->sourceDirectories->toBe([$directory . '/modules/'])
        ->files->toBe([$directory . '/modules/Blog/src/Post.php', $directory . '/modules/Shop/Deep/src/Cart.php']);
});
