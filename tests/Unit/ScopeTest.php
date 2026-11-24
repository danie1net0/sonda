<?php

declare(strict_types=1);

use Sonda\Scope;

function scopeTree(): string
{
    $directory = TemporaryDirectory::create();

    foreach (['app/Models/Order.php', 'app/Providers/AppProvider.php', 'lib/Helper.php', 'application/Invoice.php'] as $file) {
        mkdir(dirname($directory . '/' . $file), 0777, true);
        file_put_contents($directory . '/' . $file, '<?php');
    }

    return $directory;
}

it('includes the files under a target directory and no others', function (): void {
    $directory = scopeTree();
    $scope = new Scope([$directory . '/app']);

    expect($scope->includes($directory . '/app/Models/Order.php'))->toBeTrue()
        ->and($scope->includes($directory . '/app/Providers/AppProvider.php'))->toBeTrue()
        ->and($scope->includes($directory . '/lib/Helper.php'))->toBeFalse()
        ->and($scope->includes($directory . '/application/Invoice.php'))->toBeFalse()
        ->and($scope->narrowsToFiles())->toBeFalse();
});

it('leaves out the excluded directories', function (): void {
    $directory = scopeTree();
    $scope = new Scope([$directory . '/app'], [$directory . '/app/Providers', $directory . '/missing']);

    expect($scope->includes($directory . '/app/Models/Order.php'))->toBeTrue()
        ->and($scope->includes($directory . '/app/Providers/AppProvider.php'))->toBeFalse()
        ->and($scope->excludedPaths())->toBe([$directory . '/app/Providers/']);
});

it('excludes an individual file without excluding files that share its prefix', function (): void {
    $directory = scopeTree();
    $file = $directory . '/app/Models/Order.php';
    $scope = new Scope([$directory . '/app'], [$file]);

    expect($scope->includes($file))->toBeFalse()
        ->and($scope->includes($file . '.php'))->toBeTrue()
        ->and($scope->includes($directory . '/app/Providers/AppProvider.php'))->toBeTrue()
        ->and($scope->excludedPaths())->toBe([$file]);
});

it('narrows to the given files when there are any', function (): void {
    $directory = scopeTree();
    $scope = new Scope([$directory . '/app'], [], [$directory . '/app/Models/Order.php', $directory . '/missing.php']);

    expect($scope->narrowsToFiles())->toBeTrue()
        ->and($scope->includes($directory . '/app/Models/Order.php'))->toBeTrue()
        ->and($scope->includes($directory . '/app/Providers/AppProvider.php'))->toBeFalse();
});

it('takes several target directories, resolved to real paths', function (): void {
    $directory = scopeTree();
    $scope = new Scope([$directory . '/app', $directory . '/lib/../lib']);

    expect($scope->targetDirectories())->toBe([$directory . '/app/', $directory . '/lib/'])
        ->and($scope->includes($directory . '/lib/Helper.php'))->toBeTrue();
});

it('rejects a target that does not exist', function (): void {
    expect(fn (): Scope => new Scope(['/missing/app']))
        ->toThrow(InvalidArgumentException::class, 'The directory or file /missing/app does not exist.');
});

it('includes a file targeted one by one, and no file that only shares its prefix', function (): void {
    $directory = scopeTree();
    file_put_contents($directory . '/lib/Helper.php.bak', '<?php');
    $scope = new Scope([$directory . '/lib/../lib/Helper.php']);

    expect($scope->includes($directory . '/lib/Helper.php'))->toBeTrue()
        ->and($scope->includes($directory . '/lib/Helper.php.bak'))->toBeFalse()
        ->and($scope->includes($directory . '/app/Models/Order.php'))->toBeFalse()
        ->and($scope->targetFiles())->toBe([$directory . '/lib/Helper.php'])
        ->and($scope->targetDirectories())->toBe([]);
});

it('tells the target directories from the target files, in the order given', function (): void {
    $directory = scopeTree();
    $scope = new Scope([$directory . '/lib/Helper.php', $directory . '/app', $directory . '/application/Invoice.php', $directory . '/lib']);

    expect($scope->targetDirectories())->toBe([$directory . '/app/', $directory . '/lib/'])
        ->and($scope->targetFiles())->toBe([$directory . '/lib/Helper.php', $directory . '/application/Invoice.php']);
});

it('leaves out a targeted file that is excluded or outside the files it narrows to', function (): void {
    $directory = scopeTree();
    $helper = $directory . '/lib/Helper.php';
    $invoice = $directory . '/application/Invoice.php';

    expect(new Scope([$helper], [$helper])->includes($helper))->toBeFalse()
        ->and(new Scope([$helper, $invoice], [], [$invoice])->includes($helper))->toBeFalse()
        ->and(new Scope([$helper, $invoice], [], [$invoice])->includes($invoice))->toBeTrue();
});

it('is not narrowed when every given file is missing', function (): void {
    $directory = scopeTree();
    $scope = new Scope([$directory . '/app'], [], [$directory . '/missing.php']);

    expect($scope->narrowsToFiles())->toBeFalse()
        ->and($scope->includes($directory . '/app/Models/Order.php'))->toBeTrue();
});
