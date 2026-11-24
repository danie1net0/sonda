<?php

declare(strict_types=1);

use Sonda\Hits;

require __DIR__ . '/Support/helpers.php';

pest()
    ->beforeEach(function (): void {
        useNativeFileWrapper();
        IsolatedGit::begin();
        Hits::$current = [];
        Hits::$accumulated = [];
        Hits::$perTest = false;
        Hits::$failed = [];
        Hits::$problems = [];
        new ReflectionProperty(Hits::class, 'tests')->setValue(null, null);
        new ReflectionProperty(Hits::class, 'startedAt')->setValue(null, null);
    })
    ->afterEach(function (): void {
        IsolatedGit::end();

        foreach (TemporaryDirectory::$created as $directory) {
            TemporaryDirectory::remove($directory);
        }

        TemporaryDirectory::$created = [];
    })
    ->in('Unit', 'Feature');
