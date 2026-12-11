<?php

declare(strict_types=1);

require __DIR__ . '/Support/helpers.php';

pest()
    ->beforeEach(function (): void {
        ErrorHandlers::begin();
        useNativeFileWrapper();
        IsolatedGit::begin();
        IsolatedWorkingDirectory::begin();
        resetHits();
    })
    ->afterEach(function (): void {
        // Pest runs this before the afterEach of the file: a wrapper a test left registered (the
        // IncludeWrapper of its tests) would otherwise answer for the files removed below, and the
        // first use of a class there (Filesystem, under self-coverage) would load its instrumented copy.
        useNativeFileWrapper();
        IsolatedGit::end();
        IsolatedWorkingDirectory::end();

        foreach (TemporaryDirectory::$created as $directory) {
            TemporaryDirectory::remove($directory);
        }

        TemporaryDirectory::$created = [];
        ErrorHandlers::end();
    })
    ->in('Unit', 'Feature');
