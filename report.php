<?php

declare(strict_types=1);

// Usage, from the root of the measured project:
// php report.php <directory of the run files> <source directory> <output .cov> [excluded directory]...

use Sonda\Report\ReportCommand;

$projectRoot = getcwd();
$projectAutoload = $projectRoot . '/vendor/autoload.php';

if ($projectRoot === false || ! is_file($projectAutoload)) {
    fwrite(STDERR, "Run report.php from the root of a project with vendor/autoload.php.\n");

    exit(1);
}

require $projectAutoload;
require __DIR__ . '/autoload.php';

$arguments = $_SERVER['argv'] ?? null;
$strings = is_array($arguments) ? array_values(array_filter($arguments, is_string(...))) : [];

exit(ReportCommand::main(array_slice($strings, 1), STDERR, $projectRoot));
