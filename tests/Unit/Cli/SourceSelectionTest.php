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
    return new TestConfiguration($root . '/phpunit.xml', null, [$root . '/' . $source], [$root . '/app/Providers']);
}

it('checks no file when nothing changed and no file was named', function (): void {
    $root = selectionProject();
    $selection = SourceSelection::of(selectionConfiguration($root), [], [], []);

    expect($selection->checkedFiles())->toBeNull()
        ->and($selection->changes)->toBe([])
        ->and($selection->explicitFiles)->toBe([])
        ->and($selection->viewDirectories)->toBe([])
        ->and($selection->narrowed->narrowsToFiles())->toBeFalse()
        ->and($selection->filesOf($selection->wholeProject))->toBe([$root . '/app/Invoice.php', $root . '/app/Order.php']);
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
    $configuration = new TestConfiguration($root . '/phpunit.xml', null, [$root . '/app'], [$root . '/app/Providers'], sourceFiles: [$root . '/resources/viewsOld/Legacy.php', $root . '/app/Order.php', $root . '/app/Providers/AppProvider.php', $root . '/bootstrap.php']);

    $selection = SourceSelection::of($configuration, [$root . '/bootstrap.php' => [1]], [], []);

    expect($selection->filesOf($selection->wholeProject))->toBe([$root . '/app/Invoice.php', $root . '/app/Order.php', $root . '/bootstrap.php', $root . '/resources/viewsOld/Legacy.php'])
        ->and($selection->checkedFiles())->toBe([$root . '/bootstrap.php']);
});
