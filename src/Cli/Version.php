<?php

declare(strict_types=1);

namespace Sonda\Cli;

use RuntimeException;
use Sonda\Git\Git;

use function dirname, trim;

/** The version of the sonda that is running: the one Composer installed, or the tag of a checkout. */
final readonly class Version
{
    public static function of(string $sondaRoot): string
    {
        return self::installed($sondaRoot) ?? self::describe($sondaRoot) ?? 'unknown';
    }

    /**
     * The version Composer installed: as a dependency, the root is vendor/ddr/sonda and Composer
     * keeps the versions beside it, in vendor/composer/installed.php.
     */
    private static function installed(string $sondaRoot): ?string
    {
        $installed = dirname($sondaRoot, 2) . '/composer/installed.php';

        if (! is_file($installed)) {
            return null;
        }

        /** @var array{versions?: array<string, array{pretty_version?: string}>} $packages */
        $packages = require $installed;
        $version = $packages['versions']['ddr/sonda']['pretty_version'] ?? null;

        return is_string($version) ? $version : null;
    }

    /** The nearest tag of a checkout, with the commits past it; the commit alone before any tag. */
    private static function describe(string $sondaRoot): ?string
    {
        try {
            $topLevel = trim(Git::run($sondaRoot, ['rev-parse', '--show-toplevel']));
            $described = trim(Git::run($sondaRoot, ['describe', '--tags', '--always']));
        } catch (RuntimeException) {
            // Outside a repository, or in one without a commit yet.
            return null;
        }

        // Below the top level, the repository is another one (a project that keeps the sonda in a
        // directory of its own): its tag would be the project's version.
        if ($topLevel !== realpath($sondaRoot)) {
            return null;
        }

        return ltrim($described, 'v');
    }
}
