<?php

declare(strict_types=1);

// The auto_prepend_file of a test process that sonda started again (see Sonda\Restart): it runs
// before the test runner requires Composer's autoloader, so the helpers of Composer's `files` and
// the classes that the runner loads while it starts come instrumented. The bootstrap takes over
// when the runner reaches it.

use Sonda\{ComposerFiles, Settings};

// Every PHP that the measured suite starts through Symfony's PhpExecutableFinder comes here too,
// since PHP_BINARY is then the launcher of Sonda\Restart: one started with an environment of its
// own has no settings of sonda, and runs as it would without it.
if (getenv('SONDA_AUTOLOAD') !== false) {
    require_once __DIR__ . '/autoload.php';

    // Before the first file of the scope, as in the bootstrap: OPcache would mix the instrumented code with the original.
    ini_set('opcache.enable', '0');

    ComposerFiles::intercept(Settings::fromEnvironment(getenv()));
}

// The auto_prepend_file of the user's own PHP configuration, which the restart replaced.
if ((string) getenv('SONDA_PREPEND_CHAIN') !== '') {
    require getenv('SONDA_PREPEND_CHAIN');
}
