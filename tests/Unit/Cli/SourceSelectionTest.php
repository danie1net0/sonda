<?php

declare(strict_types=1);

use Sonda\Cli\SourceSelection;
use Sonda\Project\TestConfiguration;

/** A project with app/ (app/Providers excluded) and Blade views under resources/views. */
function selectionProject(): string
{
    $root = TemporaryDirectory::create();

    foreach (['app/Order.php', 'app/Invoice.php', 'app/Providers/AppProvider.php', 'resources/views/home.blade.php', 'resources/views/helpers.php', 'resources/viewsOld/Legacy.php'] as $file) {
        if (! is_dir(dirname($root . '/' . $file))) {
            mkdir(dirname($root . '/' . $file), 0o777, true);
        }

        file_put_contents($root . '/' . $file, '<?php');
    }

    return $root;
}

function selectionConfiguration(string $root, string $source = 'app'): TestConfiguration
{
    file_put_contents($root . '/phpunit.xml', "<phpunit><source><include><directory>{$source}</directory></include><exclude><directory>app/Providers</directory></exclude></source></phpunit>");

    return TestConfiguration::load($root . '/phpunit.xml');
}

it('checks no file without --changed and --files', function (): void {
    $root = selectionProject();
    $selection = SourceSelection::of(selectionConfiguration($root), null, [], []);

    expect($selection->checkedFiles())->toBeNull()
        ->and($selection->changes)->toBe([])
        ->and($selection->explicitFiles)->toBe([])
        ->and($selection->viewDirectories)->toBe([])
        ->and($selection->narrowed->narrowsToFiles())->toBeFalse()
        ->and($selection->filesOf($selection->wholeProject))->toBe([$root . '/app/Invoice.php', $root . '/app/Order.php']);
});

it('checks none of the files when what changed has none of the source', function (): void {
    $root = selectionProject();

    expect(SourceSelection::of(selectionConfiguration($root), [], [], [])->checkedFiles())->toBe([]);
});

it('checks the files that changed and those named, the named ones whole', function (): void {
    $root = selectionProject();
    $changes = [$root . '/app/Order.php' => [3], $root . '/app/Invoice.php' => [1], $root . '/app/Providers/AppProvider.php' => [1]];
    $selection = SourceSelection::of(selectionConfiguration($root), $changes, [$root . '/app/Invoice.php', $root . '/app/Missing.php'], []);

    expect($selection->changes)->toBe([$root . '/app/Order.php' => [3], $root . '/app/Providers/AppProvider.php' => [1]])
        ->and($selection->explicitFiles)->toBe([$root . '/app/Invoice.php', $root . '/app/Missing.php'])
        ->and($selection->checkedFiles())->toBe([$root . '/app/Invoice.php', $root . '/app/Order.php'])
        ->and($selection->wholeProject->narrowsToFiles())->toBeFalse()
        ->and($selection->filesOf($selection->wholeProject))->toBe([$root . '/app/Invoice.php', $root . '/app/Order.php']);
});

it('measures the Blade views along with the source, and no plain PHP file among them', function (): void {
    $root = selectionProject();
    $views = $root . '/resources/views';
    $selection = SourceSelection::of(selectionConfiguration($root, 'resources'), [], [], [$views]);

    expect($selection->viewDirectories)->toBe([$views])
        ->and($selection->filesOf($selection->wholeProject))->toBe([$views . '/home.blade.php', $root . '/resources/viewsOld/Legacy.php']);
});

it('checks a view named explicitly, from a view directory that is not in the source', function (): void {
    $root = selectionProject();
    $views = $root . '/resources/views';
    $selection = SourceSelection::of(selectionConfiguration($root), [], [$views . '/home.blade.php', $views . '/helpers.php'], [$views]);

    expect($selection->checkedFiles())->toBe([$views . '/home.blade.php']);
});

it('lists the files the source includes one by one with those of its directories, sorted, each once', function (): void {
    $root = selectionProject();
    file_put_contents($root . '/bootstrap.php', '<?php');
    file_put_contents($root . '/phpunit.xml', '<phpunit><source><include><directory>app</directory><file>resources/viewsOld/Legacy.php</file><file>app/Order.php</file><file>app/Providers/AppProvider.php</file><file>bootstrap.php</file></include><exclude><directory>app/Providers</directory></exclude></source></phpunit>');
    $configuration = TestConfiguration::load($root . '/phpunit.xml');

    $selection = SourceSelection::of($configuration, [$root . '/bootstrap.php' => [1]], [], []);

    expect($selection->filesOf($selection->wholeProject))->toBe([$root . '/app/Invoice.php', $root . '/app/Order.php', $root . '/bootstrap.php', $root . '/resources/viewsOld/Legacy.php'])
        ->and($selection->checkedFiles())->toBe([$root . '/bootstrap.php']);
});

it('measures only the files PHPUnit measures, not every file of the directories that hold them', function (): void {
    $root = selectionProject();
    file_put_contents($root . '/app/OrderInterface.php', '<?php');
    file_put_contents($root . '/phpunit.xml', '<phpunit><source><include><directory>app</directory></include><exclude><directory suffix="Interface.php">app</directory></exclude></source></phpunit>');
    $selection = SourceSelection::of(TestConfiguration::load($root . '/phpunit.xml'), [$root . '/app/OrderInterface.php' => [1]], [], []);

    expect($selection->filesOf($selection->wholeProject))->toBe([$root . '/app/Invoice.php', $root . '/app/Order.php', $root . '/app/Providers/AppProvider.php'])
        ->and($selection->checkedFiles())->toBe([]);
});

it('sorts the files of the source together with the views', function (): void {
    $root = selectionProject();
    $views = $root . '/resources/views';
    $selection = SourceSelection::of(selectionConfiguration($root), [], [], [$views]);

    expect($selection->filesOf($selection->wholeProject))->toBe([$root . '/app/Invoice.php', $root . '/app/Order.php', $views . '/home.blade.php']);
});

it('leaves the views of the source out of the check when no view is measured, and tells them', function (): void {
    $root = selectionProject();
    file_put_contents($root . '/resources/Alpha.php', '<?php');
    $views = $root . '/resources/views';
    $changes = [$root . '/resources/Alpha.php' => [1], $views . '/home.blade.php' => [1], $root . '/resources/viewsOld/Legacy.php' => [1]];
    $unmeasured = SourceSelection::of(selectionConfiguration($root, 'resources'), $changes, [], []);
    $measured = SourceSelection::of(selectionConfiguration($root, 'resources'), $changes, [], [$views]);

    expect($unmeasured->checkedFiles())->toBe([$root . '/resources/Alpha.php', $root . '/resources/viewsOld/Legacy.php'])
        ->and($unmeasured->unmeasuredViews())->toBe([$views . '/home.blade.php'])
        ->and($measured->checkedFiles())->toBe([$root . '/resources/Alpha.php', $views . '/home.blade.php', $root . '/resources/viewsOld/Legacy.php'])
        ->and($measured->unmeasuredViews())->toBe([])
        ->and(SourceSelection::of(selectionConfiguration($root, 'resources'), null, [], [])->unmeasuredViews())->toBe([]);
});
