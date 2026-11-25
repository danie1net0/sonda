<?php

declare(strict_types=1);

require __DIR__ . '/Support/helpers.php';

pest()
    ->beforeEach(function (): void {
        useNativeFileWrapper();
        IsolatedGit::begin();
        resetHits();
    })
    ->afterEach(function (): void {
        IsolatedGit::end();

        foreach (TemporaryDirectory::$created as $directory) {
            TemporaryDirectory::remove($directory);
        }

        TemporaryDirectory::$created = [];
    })
    ->in('Unit', 'Feature');
