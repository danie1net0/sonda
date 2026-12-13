#!/usr/bin/env php
<?php

declare(strict_types=1);

// Pest, for the mutation gate (scripts/check-mutations.sh), which the plugin also runs for each mutant. The plugin
// filters the tests that cover the mutated line by name, and past some 250 of them PCRE refuses the expression as too
// large. PHPUnit silences that error and runs no test, Pest exits with 1, and the plugin takes the mutant for killed.
// Such a filter gives way here to one by the classes of those tests: every test it asked for runs, with others.
// A mutant gets 1 GB of memory too: with no memory_limit, as on the runners of the CI, one that loops while it adds to
// an array or a string takes the memory of the machine until the plugin ends it.
//
// php tools/mutation-pest.php --mutate [argument...]

/**
 * The argument as it is, or a filter by test class in place of a filter that PCRE cannot compile.
 */
function filterThatCompiles(string $argument): string
{
    if (! str_starts_with($argument, '--filter="')) {
        return $argument;
    }

    $filter = substr($argument, strlen('--filter='));

    if (@preg_match($filter, '') !== false) {
        return $argument;
    }

    preg_match_all('/(?<=["|])\w+(?=::)/', $filter, $classes);

    return '--filter="\\\\(' . implode('|', array_unique($classes[0])) . ')::"';
}

if (getenv('PEST_MUTATION_TESTING') !== false) {
    ini_set('memory_limit', '1G');

    /** @var list<string> $arguments */
    $arguments = $_SERVER['argv'];
    $_SERVER['argv'] = array_map(filterThatCompiles(...), $arguments);
}

require __DIR__ . '/../vendor/bin/pest';
