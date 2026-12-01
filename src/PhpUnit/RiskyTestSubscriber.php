<?php

declare(strict_types=1);

namespace Sonda\PhpUnit;

use Sonda\Hits;
use PHPUnit\Event\Test\{ConsideredRisky, ConsideredRiskySubscriber};

use function str_starts_with;

/**
 * PHPUnit leaves out the coverage of a test it considers risky before it stops collecting: one that
 * performed no assertion, one without a coverage target where the configuration asks for one, and
 * one it aborted at its time limit. A test it considers risky for what it finds after (code the test
 * was not meant to cover, output, a changed global state) keeps its coverage.
 */
final class RiskyTestSubscriber implements ConsideredRiskySubscriber
{
    /** How the message PHPUnit 11 to 13 give each of those starts. */
    private const array LEAVING_OUT = [
        'This test did not perform any assertions',
        'This test does not define a code coverage target but is expected to do so',
        'This test was aborted after ',
    ];

    public function notify(ConsideredRisky $event): void
    {
        $message = $event->message();

        if (array_any(self::LEAVING_OUT, static fn (string $start): bool => str_starts_with($message, $start))) {
            Hits::leaveOut($event->test()->id());
        }
    }
}
