<?php

declare(strict_types=1);

namespace Sonda\PhpUnit;

use Sonda\Hits;
use PHPUnit\Event\Test\{ConsideredRisky, ConsideredRiskySubscriber};

use function str_starts_with;

/**
 * PHPUnit leaves out the coverage of a test it considers risky before it stops collecting: one that
 * performed no assertion, one without a coverage target where the configuration asks for one, and
 * one it aborted at its time limit. It also counts nothing for a test that ran code outside its
 * coverage targets where the configuration is strict about them (`beStrictAboutCoverageMetadata`):
 * php-code-coverage finds that code as the collection stops, and throws before it adds what the
 * test ran. PHPUnit checks that only while it collects coverage of its own, with a coverage option
 * given to the runner as well (`sonda test -- --coverage-text`). A test it considers risky for what
 * it finds after (output, a changed global state, assertions it was not expected to perform) keeps
 * its coverage.
 */
final class RiskyTestSubscriber implements ConsideredRiskySubscriber
{
    /** How the message PHPUnit 11 to 13 give each of those starts. */
    private const array LEAVING_OUT = [
        'This test did not perform any assertions',
        'This test does not define a code coverage target but is expected to do so',
        'This test was aborted after ',
        'This test executed code that is not listed as code to be covered or used:',
    ];

    public function notify(ConsideredRisky $event): void
    {
        $message = $event->message();

        if (array_any(self::LEAVING_OUT, static fn (string $start): bool => str_starts_with($message, $start))) {
            Hits::leaveOut($event->test()->id());
        }
    }
}
