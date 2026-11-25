<?php

declare(strict_types=1);

namespace Sonda\Report;

/**
 * What a report leaves uncovered within the part of it that a change touches, and the size of
 * that part, with the files of it the report could not measure.
 *
 * @phpstan-import-type Gaps from Uncovered
 */
final readonly class ChangeCoverage
{
    /**
     * @param array<string, Gaps> $uncovered  by file, only the files with gaps
     * @param list<string>        $unmeasured the files checked that the report has nothing of: a view no
     *                                        test rendered, whose lines sonda cannot tell, or a file
     *                                        php-parser cannot read
     */
    public function __construct(
        public array $uncovered,
        public int $executableLines,
        public int $executedLines,
        public int $executableBranches,
        public int $executedBranches,
        public array $unmeasured = [],
    ) {
    }

    /** This part of a change together with another one, of other files. */
    public function plus(self $other): self
    {
        return new self(
            [...$this->uncovered, ...$other->uncovered],
            $this->executableLines + $other->executableLines,
            $this->executedLines + $other->executedLines,
            $this->executableBranches + $other->executableBranches,
            $this->executedBranches + $other->executedBranches,
            [...$this->unmeasured, ...$other->unmeasured],
        );
    }
}
