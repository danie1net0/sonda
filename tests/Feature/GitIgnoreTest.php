<?php

declare(strict_types=1);

use Sonda\Git\Git;

it('ignores the local overrides of the dist files at the root only, not the configuration of a fixture', function (): void {
    $paths = ['phpunit.xml', 'phpstan.neon', 'tests/Fixtures/Other/phpunit.xml', 'tests/Fixtures/Other/phpstan.neon'];
    $ignored = [];

    // One line a path, the pattern that ignores it before the tab; "::" for a path no pattern ignores.
    foreach (explode("\n", trim(Git::run(dirname(__DIR__, 2), ['check-ignore', '--no-index', '--verbose', '--non-matching', ...$paths]))) as $line) {
        [$pattern, $path] = explode("\t", $line);
        $ignored[$path] = $pattern !== '::';
    }

    expect($ignored)->toBe(['phpunit.xml' => true, 'phpstan.neon' => true, 'tests/Fixtures/Other/phpunit.xml' => false, 'tests/Fixtures/Other/phpstan.neon' => false]);
});
