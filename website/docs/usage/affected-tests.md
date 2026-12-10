---
title: Only the affected tests
sidebar_position: 4
description: Run only the tests that execute what changed, by the test map Sonda keeps.
---

`--affected` turns the verdict of `--changed` or `--files` into a run of seconds: only the test
files that execute the changed code run.

## `--affected`

```bash
sonda test --changed=origin/master --affected
```

Every run that instruments the whole `<source>` writes, outside the project, a map of which files
of it the tests of each test file executed: a run of the whole project, and every run with
`--affected`, which instruments the whole `<source>` even for the few tests it runs and reports only
on what changed. A run narrowed by `--changed` or `--files` alone instruments only their files, and
teaches the map nothing: a test seen first there would be mapped to those files alone.

The map starts from a run of the whole suite that passes, with no arguments for the runner but the
configuration (`-c`, `--configuration`), which PHPUnit did not stop before its last test and in which a test of every test file of the suites
finished: of the suites PHPUnit runs with no arguments (those `defaultTestSuite` names, or all),
listed by PHPUnit's own file iterator (a pattern such as `tests/**` expanded as PHPUnit expands it,
hidden directories left out), among the files that declare
tests (an abstract class or a trait named like a test has none of its own: PHPUnit runs them under
the classes that use it). A run with `--filter`, `--group`, test paths or a stop at the first
failure, or one that failed, which may have stopped early, would start a map that knows only some
of the tests, and a later `--affected` would leave the others out; so would a run that passes and
still runs only some of them: one a `stopOn` setting of `phpunit.xml` stops at a risky test, a warning, a notice, a
deprecation, a skipped or an incomplete test (`stopOnRisky`, `stopOnWarning`...), one Pest's
`only()` narrows, one a test ends with `exit(0)` under PHPUnit 11. Such a run leaves a missing map
missing, and `--affected` runs the whole suite until a run of the whole suite passes. A run that
passes and still leaves tests out says so after the tests:

```
The test map does not start from this run: no test of tests/Unit/InvoiceTest.php finished, so the next --affected runs the whole suite.
```

A run that passes with arguments for the runner starts no map either, since they may narrow it.
When they are all that kept it from starting one (they narrowed nothing, as `--log-junit` or
`--colors=never`), it says so:

```
The test map does not start from this run: the runner got arguments (--log-junit=junit.xml), and a map starts only from a run of the whole suite with none but a configuration, so the next --affected runs the whole suite.
```

Once there is a map, every run that instruments the whole `<source>` adds to it, whatever it ran.
Only a run of the whole suite that passes and runs all its tests holds it to the configuration as
it is now (see `<configuration> changed since...` below); one that leaves tests out, after the
configuration changed, says so:

```
This run does not hold the test map to phpunit.xml as it is now: no test of tests/Unit/InvoiceTest.php finished, so the next --affected runs the whole suite.
```

Each configuration has a map of its own: the whole suite of `phpunit.unit.xml` is not that of
`phpunit.xml`, and a run of one knows nothing of the test files only the other runs. A run with
`-c phpunit.unit.xml` starts or adds to the map of that configuration and leaves the map of the
project's own as it was, and `sonda test -c phpunit.unit.xml --changed=... --affected` chooses
among the tests by the map of `phpunit.unit.xml`, running its whole suite until a run of that whole
suite passes. The configuration is named by its real path, so `-c ./phpunit.xml` is the project's own.

With `--affected`, together with `--changed` or `--files`, Sonda runs only the
test files that execute what changed, plus the test files that changed and every test file that
depends on one of them: that extends its class or uses it as a trait, since PHPUnit runs the
inherited tests under each class that inherits them, or that takes data from it
(`#[DataProviderExternal]`). The map keeps, for each test file, the other test files of the whole
suite it depends on. The test files it knows, and the only ones handed to the runner, are those the
whole suite runs: of the suites PHPUnit runs with no arguments, as PHPUnit's own file iterator lists
them, through symbolic links and outside hidden directories, by the real paths PHP names their
classes by. A changed test file that declares no test the runner can run (an abstract class, a
trait) is never handed to the runner, which would refuse it: the test files that depend on it run
instead. Nor is one the whole suite does not run (in a hidden directory, in a suite
`defaultTestSuite` leaves out, or in a directory or a file of a suite whose `phpVersion` the PHP
running the tests does not meet, which PHPUnit passes over), whose failure the whole suite never sees.

A test file whose dependencies the map cannot see runs whatever changed: one with an architecture
test, in the group `arch`, where Pest's `arch()` puts each, or where `phpunit.xml` puts the tests of
a directory or a file of a suite PHPUnit runs with no arguments (`<directory groups="arch">`,
`<file groups="arch">`), which reads the code instead of running it, and one with a test that hit no probe at all, which ran no code of the `<source>`: a test that
only reflects on classes, reads files or compares constants and enum cases, or one skipped before it
ran any code. What such a test checks of a class the probes do not see, nor a class another test
loaded before it, and a change of that class would otherwise leave it out. The tests covering the
changed code are all of those, so the verdict stays the same, in seconds instead of the whole
suite. The command says what it is running:

```
Running only the affected tests: tests/Unit/Actions/PlaceOrderTest.php
```

With many test files, it counts them instead: `Running only the affected tests: 11 of 12 test files`.

`--affected` needs `--changed` or `--files`: they say what changed. Alone, it is refused with
`The option --affected needs --changed or --files: they say what changed.`

## When the whole suite runs anyway

The map does not answer for everything, and then the whole suite runs, measuring the whole project
so the map learns. The command states the reason before running:

```
Running the whole suite and measuring the whole project: this project has no test map yet; a run of the whole suite that passes with no arguments for the runner creates it.
```

With arguments for the runner (a `--filter`, a `--group`, a `--log-junit`), the tests run with them,
and the line begins `Running the tests with the arguments for the runner and measuring the whole
project:` instead; such a run starts no map.

The reasons:

| Reason printed | When |
|---|---|
| `this project has no test map yet; a run of the whole suite that passes with no arguments for the runner creates it` | no run of the whole suite of the configuration has passed yet with no arguments for the runner but the configuration and every test file run (the first run, or only runs with arguments for the runner, test paths among them, that failed, that PHPUnit stopped before its last test, or in which no test of some test file finished), the map file is missing or cannot be read, or it was saved by an older version of Sonda whose map this one does not read (one before the map of each configuration among them) |
| `<configuration> changed since a run of its whole suite that passed last taught the test map` | the configuration is no longer as it was in the last run of its whole suite that passed with no arguments for the runner but the configuration: one git ignores (a `phpunit.xml` beside the `phpunit.xml.dist` the project commits) is no change `--changed` lists, and it may run other tests, or run them otherwise (a `<php>` variable, a suite, a group). Only such a run, in which PHPUnit ran to the last test and a test of every test file finished, holds the map to the configuration as it is now: a run of the whole suite that passes but leaves out a test file (all its tests skipped by a requirement, Pest's `only()`, a stop of the configuration) adds what it ran, holds the map to nothing and says so (`This run does not hold the test map to <configuration> as it is now: ...`), and the reason stays until such a run |
| `<path> ran outside the tests, in a setUpBeforeClass(), a data provider or the bootstrap` | code of a changed file of the `<source>` ran outside any test: in `setUpBeforeClass()` or a `#[BeforeClass]` method, in a data provider, in the bootstrap, after the last test or in a test that never finished. It counts for no test, as in PHPUnit's coverage, and any test may depend on it |
| `no known test runs <path>` | a file of the `<source>` that no known test executes changed: a new file, or one never executed |
| `<test>, which ran <path>, is gone` | a test file the map knows executes a changed file of the `<source>` was renamed or deleted since: under its new name, the map does not know what it runs |
| `<test>, which ran <path>, is no longer a test file the whole suite runs` | a test file the map knows executes a changed file of the `<source>` is still there, but the whole suite no longer runs it (`phpunit.xml` changed since the map learned it): the runner must not get it |
| `<path> changed and is neither a <source> file nor a test file the whole suite runs` | any file outside the `<source>` and the tests changed (configuration, routes, migrations, `composer.lock`, a test helper), because any test may read it, or a test file the whole suite does not run (in a hidden directory, in a suite `defaultTestSuite` leaves out, or under a `phpVersion` the PHP running the tests does not meet): its own tests do not count, but a test of the whole suite may extend it, which the map does not keep |
| `no run that taught the test map ran <test>, a test file the whole suite runs` | a test file the whole suite runs, which declares tests and did not change, is one the map has never seen run: committed since with no run that taught the map (a later `--affected` that leaves it out teaches the map nothing of it), or in a directory or a file of a suite whose `phpVersion` the PHP of the runs that taught the map did not meet, as in a CI matrix of PHP versions that shares one map. Any change may affect its tests |
| `<path> was deleted` | a file that is not a test was deleted, one of the `<source>` among them, because a test may have read it, or a test file the map does not know, run or depended on |
| `<path> changed, declares no test the runner can run, and no known test file depends on it` | a test file that holds only an abstract class, a trait, an interface or an enum changed, and the map knows no test file that extends it, uses it or takes data from it: a new base class, say, which the map has not seen yet |

Eight other cases set `--affected` aside without a map lookup:

- With a coverage floor (`--min-lines`, `--min-branches`), the whole suite runs anyway:
  `--affected ignored: with a coverage floor, the whole suite runs.`
- With the tests to run already given to the runner (`sonda test --changed=... --affected tests/Unit`):
  `--affected ignored: the tests to run were given.`
- With the suites to run given to the runner (`--testsuite`, `--exclude-testsuite`), which PHPUnit
  would pass over beside the test files `--affected` hands it, running tests of the whole suite in
  place of theirs: `--affected ignored: the test suites to run were given.`
- With a file listing the test files to run given to PHPUnit 13 (`--test-files-file`), which would
  run them beside those `--affected` hands it:
  `--affected ignored: the tests to run were given in a file (--test-files-file).`
- With `--no-configuration` given to the runner, which sets aside `phpunit.xml`, whose suites,
  `<groups>` and groups of directories and files chose the tests the map knows, and would run among
  the test files `--affected` hands it tests the run without `--affected` leaves out:
  `--affected ignored: --no-configuration sets aside the configuration, by whose suites and groups the map learned the tests to run.`
- With `--all` given to PHPUnit 12.5 or later, which sets aside the `<groups>` and the
  `defaultTestSuite` of the configuration and so runs tests the map has never seen:
  `--affected ignored: --all sets aside the groups and the default suite of the configuration, whose tests alone the map knows.`
- With groups given to the runner (`--group`, `--exclude-group`) when the configuration chooses its
  own (`<groups>`): PHPUnit puts them in place of those of the configuration, so among the test files
  `--affected` hands it, it would run tests the map has never seen, and leave out those of the
  change, passing a run that fails without `--affected`:
  `--affected ignored: the groups to run were given, in place of those of the configuration, whose tests alone the map knows.`
  Without `<groups>`, the run that taught the map ran every group, and a group given only narrows
  the affected tests, as `--filter` does, unless the configuration puts tests in groups (next case).
- With groups that choose the tests (`--group` or `--exclude-group` given to the runner, or the
  `<groups>` of the configuration) when the configuration puts the tests of a directory or a file of
  a suite PHPUnit runs with no arguments in groups (`<directory groups="feature">`,
  `<file groups="smoke">`): PHPUnit gives those groups only to the tests it finds in its suites, not
  to those of a test file given by its path, nor of the configuration Sonda generates for ParaTest,
  so among the test files `--affected` hands it, it would run tests the run without `--affected`
  leaves out, and leave out tests it runs:
  `--affected ignored: groups choose the tests to run, and the configuration puts the tests of a directory or a file of its suites in groups (groups="..."), which the runner gives them only from its suites, not from the test files --affected would hand it.`

A stale map never leaves out a test that runs what changed: it starts from a run of the whole suite, which ran
a test of every test file there was to its end, and every run that instruments the whole
`<source>` adds what the test files that ran execute and the test files they depend on, and takes
away only the test files the whole suite of its configuration no longer runs, never what a test file executes, since a run with
`--filter`, `--group` or a stop at the first failure runs only some tests of a file. A file of the `<source>` the map does not know makes the whole suite run, and so
do one whose code ran outside the tests, one any of whose known tests was renamed or deleted
since, and a test file of the whole suite that no run that taught the map ran. What it can do is run extra tests.
What no run shows is a test that depends on code it does not run: one that also runs code of the
`<source>` and, besides, uses only the constants of a class another test already loaded, inspects a
class outside the group `arch`, or uses a value an earlier test of its process left in a static
property, computed by code it never runs itself. `--affected` leaves such a test out when only that
code changes, and passes where the whole suite fails (see the [known limits](../known-limits.md)).

## `--map=<file>`

The map lives outside the project, in Sonda's work directory. It is never rebuilt: a run of the
whole suite that passes starts it, each run that instruments the whole `<source>` adds to it, and a
run narrowed by `--changed` or `--files` alone leaves it as it was. Only a map that cannot be read,
or one saved by an older version of Sonda, in a format this one does not read, counts as none, and
the next run of the whole suite that passes builds it again.
`--map=<file>` keeps it elsewhere, for example inside the project, so the CI cache carries it from
one job to the next. The file holds the map of each configuration and stores paths relative to the
project, so it serves a checkout in another directory, and it does not count as a change itself:

```yaml
coverage:
  cache:
    key: sonda-test-map
    paths: [.sonda/tests.map]
  script:
    - vendor/bin/sonda test --changed="$CI_MERGE_REQUEST_DIFF_BASE_SHA" --affected --map=.sonda/tests.map
```

In a matrix of PHP versions, give each version a cache of its own (`key: sonda-test-map-$PHP_VERSION`):
a suite whose directories or files carry a `phpVersion` runs other test files on each version, and a
job that finds in the map the test files of another version only, or misses some of its own, runs
the whole suite.

## `--covered-by`

```bash
sonda test --html=coverage/html --covered-by
```

Every covered line and branch carries the names of the tests that executed it, as with Xdebug; in
the HTML, they show on hovering the line, and a test that failed shows in red. It weighs on a big
suite: with 5,615 tests, the HTML went from 123 MB to 1.3 GB and the report's memory from 300 MB
to 870 MB.

Both `--affected` and `--covered-by` depend on Sonda reading the file and the size of each test.
When it cannot for some test, the coverage is the same, but the command warns that those two may
come out incomplete:

```
Warning: Sonda could not read the file or the size of some test; the coverage is the same, but --affected and --covered-by may come out incomplete: <problem>
```
