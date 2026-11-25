<?php

declare(strict_types=1);

// The compatibility files written for the php-code-coverage versions that are not installed, by the
// installed PHPUnit (tools/files-left-out-by-phpunit-version.php).

use PHPUnit\Runner\Version;

/** @var array<string, list<string>> $leftOut */
$leftOut = require __DIR__ . '/files-left-out-by-phpunit-version.php';

return $leftOut[(string) Version::majorVersionNumber()];
