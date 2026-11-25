<?php

declare(strict_types=1);

// Instrument Sonda with a private copy in another namespace: bootstrap classes must not be
// loaded before their instrumented copies, and the suite resets Sonda\Hits between tests.
// Usage: php tools/self-coverage.php --changed=origin/master --affected

use Sonda\Filesystem;
use Sonda\Cli\{Interrupted, Signals, SystemProcessRunner};
use Sonda\Report\SourceFiles;

require __DIR__ . '/../vendor/autoload.php';

$root = dirname(__DIR__);
$runtime = sys_get_temp_dir() . '/sonda-self-coverage-' . bin2hex(random_bytes(8));
// As bin/sonda does: a signal that ends the command waits for the run, for the copy to go away after it.
$signals = Signals::native(function_exists('pcntl_signal') && function_exists('pcntl_waitpid') && function_exists('pcntl_fork') && function_exists('posix_kill'));
$processes = new SystemProcessRunner(STDIN, STDOUT, STDERR, $signals);

$selfCoverage = static function () use ($root, $runtime, $processes): int {
    try {
        Filesystem::privateDirectory($runtime);
        $files = SourceFiles::findAll([$root . '/src'], []);

        foreach (['autoload.php', 'bootstrap.php', 'prepend.php', 'report.php', 'bin/sonda'] as $entry) {
            $files[] = $root . '/' . $entry;
        }

        foreach ($files as $file) {
            $target = $runtime . '/' . substr($file, strlen($root) + 1);
            Filesystem::privateDirectory(dirname($target));
            file_put_contents($target, str_replace('Sonda', 'SondaSelfCoverage', Filesystem::read($file)));
        }

        $command = [];
        $command[] = PHP_BINARY;
        $command[] = $runtime . '/bin/sonda';
        $command[] = 'test';
        $command[] = '--no-includes';

        $arguments = $_SERVER['argv'] ?? null;
        $strings = is_array($arguments) ? array_values(array_filter($arguments, is_string(...))) : [];

        foreach (array_slice($strings, 1) as $argument) {
            $command[] = $argument;
        }

        $environment = [];
        $environment['XDEBUG_MODE'] = 'off';
        // Out of the copy, which goes at the end: the map that --affected reads and the instrumented
        // files (their keys hold the code of the instrumenter) outlive the run.
        $environment['XDG_CACHE_HOME'] = $root . '/build/self-coverage';

        return $processes->run($command, $environment, $root);
    } finally {
        Filesystem::removeDirectory($runtime);
    }
};

try {
    $status = $signals?->held($selfCoverage) ?? $selfCoverage();
} catch (Interrupted $interrupted) {
    fwrite(STDERR, $interrupted->getMessage() . "\n");

    exit($interrupted->exitCode());
}

exit($status);
