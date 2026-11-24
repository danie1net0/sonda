<?php

declare(strict_types=1);

use Sonda\{BootstrapWarning, Hits};

it('writes the warning to the error output of a process that is not the child of an isolated test', function (): void {
    $errorOutput = memoryStream();

    BootstrapWarning::give('the file is not measured.', false, $errorOutput);

    expect(streamContents($errorOutput))->toBe("Sonda: the file is not measured.\n")
        ->and(Hits::$problems)->toBe([]);
});

it('keeps the warning with the run in the child of an isolated test, whose error output PHPUnit takes for an error of the test', function (): void {
    $errorOutput = memoryStream();

    BootstrapWarning::give('the file is not measured.', true, $errorOutput);
    BootstrapWarning::give('the file is not measured.', true, $errorOutput);

    expect(streamContents($errorOutput))->toBe('')
        ->and(Hits::$problems)->toBe(['Sonda, in the process of an isolated test: the file is not measured.' => true]);
});
