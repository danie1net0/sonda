<?php

declare(strict_types=1);

// Instrument Sonda with a private copy in another namespace: bootstrap classes must not be
// loaded before their instrumented copies, and the suite resets Sonda\Hits between tests.
// Usage: php tools/self-coverage.php --changed=origin/master --affected
// The caches stay in build/self-coverage, or in the directory of SONDA_SELF_COVERAGE_CACHE.

use Sonda\Filesystem;
use Sonda\Cli\{Interrupted, Signals, SystemProcessRunner};
use Sonda\Report\SourceFiles;

require __DIR__ . '/../vendor/autoload.php';

/**
 * Removes the launchers of the copy that its bootstrap wrote in the cache (see
 * Sonda\Restart::launcher()): they run the PHP of the copy, which goes away with the run, and their
 * names come from its path, a random one that no other run has.
 */
function removeLaunchersOf(string $runtime, string $cacheHome): void
{
    // The bootstrap names its prepend file by the real path of the copy (under /private/var on macOS).
    $copy = realpath($runtime);

    if ($copy === false) {
        return;
    }

    $prepend = escapeshellarg('auto_prepend_file=' . $copy . '/prepend.php');
    // glob() reads the whole path as a pattern: escaped, a cache home such as `build [ci]` is a name.
    $pattern = preg_replace('/[\\\\*?[]/', '\\\\$0', $cacheHome) . '/sonda/*/cache/php-with-prepend-*';

    foreach (glob($pattern) ?: [] as $launcher) {
        // A run that ends at the same time may remove its own launcher meanwhile.
        $script = @file_get_contents($launcher);

        if (is_string($script) && str_contains($script, $prepend)) {
            unlink($launcher);
        }
    }
}

$root = dirname(__DIR__);
$runtime = sys_get_temp_dir() . '/sonda-self-coverage-' . bin2hex(random_bytes(8));
$cacheHome = (string) getenv('SONDA_SELF_COVERAGE_CACHE');

if ($cacheHome === '') {
    $cacheHome = $root . '/build/self-coverage';
}

// As bin/sonda does: a signal that ends the command waits for the run, for the copy to go away after it.
$signals = Signals::native(function_exists('pcntl_signal') && function_exists('pcntl_waitpid') && function_exists('pcntl_fork') && function_exists('posix_kill'));
$processes = new SystemProcessRunner(STDIN, STDOUT, STDERR, $signals);

$selfCoverage = static function () use ($root, $runtime, $cacheHome, $processes): int {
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
        $environment['XDG_CACHE_HOME'] = $cacheHome;

        return $processes->run($command, $environment, $root);
    } finally {
        removeLaunchersOf($runtime, $cacheHome);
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
