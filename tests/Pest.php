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
        Hits::$failed = [];
        Hits::$problems = [];
        new ReflectionProperty(Hits::class, 'tests')->setValue(null, null);
        new ReflectionProperty(Hits::class, 'startedAt')->setValue(null, null);
    })
    ->afterEach(function (): void {
        // Pest runs this before the afterEach of the file: a wrapper a test left registered (the
        // IncludeWrapper of its tests) would otherwise answer for the files removed below, and the
        // first use of a class there (Filesystem, under self-coverage) would load its instrumented copy.
        useNativeFileWrapper();
        IsolatedGit::end();

        foreach (TemporaryDirectory::$created as $directory) {
            TemporaryDirectory::remove($directory);
        }

        TemporaryDirectory::$created = [];
    })
    ->in('Unit', 'Feature');
