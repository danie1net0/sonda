---
title: How it works
sidebar_position: 7
description: Probes by byte offset, a cache of instrumented copies, an autoloader ahead of Composer's, one run per worker.
---

Sonda rewrites nothing you see: the instrumented copies live in a cache outside the project, the
original files keep their line numbers, and the report comes from php-code-coverage.

1. **An autoloader ahead of Composer's.** The bootstrap registers an autoloader before Composer's.
   A class of the target directory is loaded with the code of an instrumented copy, cached by
   path, contents and instrumenter version. PHP reads that code under the name of the
   original file, so reflection and stack traces show the file of the project. The files of Composer's `files` key that are inside
   the target (helpers) are loaded from their instrumented copies at the moment Composer reaches
   them, in its own order. A test runner requires Composer's autoloader before it reaches the
   bootstrap, so a helper, or a class that the runner loads while it starts (the one a Pest dataset
   uses, for example), would already be there without probes: when the bootstrap finds one, the
   process starts again with a file that PHP runs before anything else (`auto_prepend_file`), and
   the parallel workers start with that file too.
2. **Probes by byte offset.** The instrumentation reads the file with `nikic/php-parser` and
   inserts the probes by byte offset into the original source, without reprinting the code. No
   line changes its number, and `__FILE__` and `__DIR__` keep pointing at the original file. A probe
   is one assignment into an array (`Hits::$current[<file id>][<probe id>] = 1`); with the default
   fast mode, a local reference is bound once per function, so each probe is a single assignment.
3. **The window of each test.** Only the probes executed during each test count, as in the window
   PHPUnit gives Xdebug or PCOV: code executed in a data provider does not count as covered. As
   PHPUnit does, Sonda also leaves out what a test hit when PHPUnit marks it incomplete, skips it,
   considers it risky before it stops collecting (no assertion, an error before any assertion, no
   coverage target where the configuration asks for one, its time limit), or when the test covers
   nothing (`#[CoversNothing]`, unless PHPUnit 13 is given `--disable-coverage-targeting`); such a
   test keeps its probes for `--affected`, which needs what it runs. What a test ran in a process of
   its own counts for nothing either when PHPUnit discards the result of that process: the process
   wrote to its error output, crashed or left a result PHPUnit cannot read. Each attempt of a test that PHPUnit 13 retries counts for itself, and a test that runs
   another test inside it keeps what both ran. Unlike PHPUnit, Sonda does not narrow what a test
   covers to its coverage targets (`#[CoversClass]` and the like): see the known limits.
4. **Files loaded by their path.** What the autoloader never sees comes instrumented too: a PHP
   file of the target directory that the code loads by its path, with `include` or `require` (a
   Laravel migration, a routes file, a test that `require`s the file), opens the instrumented copy.
   A `file://` stream wrapper, registered only in the processes that run tests, makes that swap;
   every other file operation goes on to PHP's own wrapper. It only steps in when the target
   directory has files the autoloader does not load (those that declare no named class, interface,
   trait or enum, apart from Composer's `files` key). `--includes` and `--no-includes` force the
   choice. The process of an isolated test has it until its test begins in any case: with
   `#[PreserveGlobalState(true)]`, PHPUnit requires there, by their paths, the files the parent had
   included, the classes of the target among them. Where the wrapper is not in the tests, it hands
   instrumented there only the files the parent loaded so, which the parent lists for it: an
   isolated test measures the same files as the others.
5. **What each test hit.** At the end of each test, Sonda records which probes it executed, with
   the file, the size (`#[Small]`, `#[Medium]`, `#[Large]`), the duration, whether it failed and
   whether it counts. Equal sets of probes are stored once, because the tests of a suite nearly all
   go through the same code. This is what `--affected` and `--covered-by` read.
6. **One run per process, one report.** At the end of each process (every ParaTest worker
   included), the run is written. The command merges the runs of all workers and builds the report
   with php-code-coverage. With `--covered-by`, every covered line and branch carries the names of
   the tests that executed it, as with Xdebug: in the HTML, hovering a line shows those tests, and
   a test that failed shows in red.

## Cost

A probe is an array assignment, so the instrumented code runs at nearly the speed of the original:
on the Laravel suite of the [comparison](comparison-with-xdebug.md), 174s with Sonda against 178s
without coverage, and 40s against 42s with 10 ParaTest workers. Peak memory per worker, across the
10 workers of `tests/Feature/Filament` in that suite, with the include wrapper on: 52 MB. Up to
1.14.2, that wrapper held memory on every file operation, and the peak reached 107 MB per worker.

## Where the pieces are

Cache and runs stay outside the project, in a directory private to the user (mode 0700): the
instrumented copies run as code, so nobody else may write there. Sonda refuses a cache directory
owned by another user or open to others. The directory is the first of these:

1. `$XDG_CACHE_HOME/sonda`, when `XDG_CACHE_HOME` is set (used as it is, never skipped: one that
   Sonda cannot use stops it, with the reason);
2. `~/.cache/sonda`, when `HOME` is a directory that is there (Sonda never makes `HOME` itself), the
   nearest of `~/.cache/sonda`, `~/.cache` and `HOME` that is there belongs to the user Sonda runs
   as, and `~/.cache/sonda` is, or can be made, a private directory of that user's. Whose that
   nearest directory is, Sonda reads from its owner before it makes anything there, not even the
   file it tries a directory with: in a directory of another user, it makes nothing. So root with
   another user's `HOME` (`sudo -E`, or a `sudo` that keeps `HOME`) leaves that home as it was, and
   an existing `~/.cache/sonda` that Sonda cannot write in, or that is open to others, is passed
   over rather than an error;
3. `sonda-<uid>` in the system's temporary directory (`$TMPDIR`, usually `/tmp`), in every other
   case: without `HOME`, with a `HOME` that is not there (`/nonexistent`), or with one of another
   user, such as the `/` that `docker run -u` gives.

When it passes over an existing `~/.cache/sonda`, Sonda says why in a line that starts with
`Warning:` and names the directory it works in instead. If nothing can be made in the temporary
directory either, Sonda stops with both reasons, and tells to set `XDG_CACHE_HOME` or `HOME` only
when there was no `~/.cache/sonda` to pass over and it knows the user it runs as (below).

The user Sonda runs as comes from `posix_geteuid()`, or, where PHP has no `posix` extension (a
separate package on Fedora, RHEL and Alpine), from `/proc/self/status` (Linux): neither makes
anything. Only where neither is there does Sonda learn it from a file it makes in the temporary
directory; if nothing can be made there, it cannot tell whether `~/.cache/sonda` is its own, and
stops with that reason alone, telling to set `XDG_CACHE_HOME`, or `TMPDIR` to a directory where it
can make files, `HOME` or no `HOME`: a `HOME` of its own would not help.

The test map of `--affected` lives there too, unless `--map` moves it.
