# Contributing

[Português](CONTRIBUTING.pt-BR.md)

## Running the checks

```bash
composer install
vendor/bin/pest                      # the suite
vendor/bin/pint --test               # code style
vendor/bin/phpstan analyse           # static analysis
composer check                       # pint, phpstan, rector (dry-run), the suite and the mutation gate
```

The CI runs the same checks on pull requests and on master, and fails on the code style as the
rest: run `composer format` (Rector and Pint) before you push. Some rules of `pint.json` are risky,
strict comparisons among them, and change what the code does: their fix goes through the tests and
the gates as any other change.

Measure changed code with Sonda in strict mode. The helper creates a temporary copy of the
instrumenter in a separate namespace, so even Sonda's bootstrap classes can be instrumented
and the tests can reset their own probe state without erasing the measurement. Its caches, the
map of the tests that `--affected` reads among them, stay in `build/self-coverage` from one run
to the next:

```bash
composer test:coverage
# Or choose the base and reports explicitly:
php tools/self-coverage.php --changed=origin/master --affected --html=build/coverage
```

Mutation testing uses Pest's mutation plugin, with PCOV and `opcache.enable_cli=0`. Without PCOV,
the gate warns and falls back to Xdebug, which must have `coverage` in `xdebug.mode`.
`composer test:mutation` runs `scripts/check-mutations.sh`, the gate of `composer check` and of the
CI: it mutates the covered lines of the files of `src/` changed since the merge base with
`origin/master`, and of every file of `src/` that a changed test covers (the changed tests run once
with PCOV to find them), and fails when a mutant survives. A deleted test, or a change to the rest
of `tests/` (`tests/Support`, `tests/Pest.php`, `tests/Fixtures`), may weaken any test, and mutates
the whole of `src/`. `MUTATION_BASE` picks another base; `MUTATION_SCOPE=all` mutates the whole of
`src/`. The compatibility classes of the php-code-coverage versions that the installed PHPUnit does
not install (`tools/files-left-out-by-phpunit-version.php`) are outside its `<source>` and get no
mutant: the gate refuses a changed one and names the PHPUnit that measures it. Install that version
to mutate it, as the CI does, with one mutation job per PHPUnit version that leaves the other
versions' classes to their own jobs (`MUTATION_OTHER_VERSIONS=skip`), split into four shards of the
files (`MUTATION_SHARD=1/4` to `4/4`, `tools/mutation-shard.php`). The gate runs Pest through
`tools/mutation-pest.php`: the plugin filters the tests of a mutant by name, and for a line that some
250 tests cover, PCRE refuses the filter, no test runs and the mutant counts as killed. To mutate
one version's classes:

```bash
composer require --no-update "phpunit/phpunit:^11.5" && composer update -W
php tools/phpunit-for-installed-coverage.php
composer test:mutation
git checkout composer.json && composer update -W && php tools/phpunit-for-installed-coverage.php
```

For one class while you work on it:

```bash
XDEBUG_MODE=off tools/mutation-pest.php tests/Unit/ProbeTest.php --mutate --parallel --class='Sonda\Probe'
```

## What a change needs

- Tests for the change, in the test file of the class (one test file per class, mirroring `src/`),
  with their descriptions in English.
- 100% of lines and 100% of branches on the code you added or changed, measured with the command
  above. Code that looks unreachable is removed, not excluded from coverage.
- No surviving mutant in what you changed (`composer test:mutation`). An equivalent mutant is
  removed by rewriting the code, not excluded.
- The entry points (`autoload.php`, `bootstrap.php`, `prepend.php`, `report.php` and `bin/sonda`)
  are outside both gates: the `<source>` of `phpunit.xml.dist` and the mutation gate hold only
  `src/`. The tests run them in processes of their own (`tests/Feature/EntryPointsTest.php`,
  `tests/Feature/SondaCommandTest.php`), as the main script or the `auto_prepend_file`, which Sonda
  cannot instrument and the mutation plugin does not see. Keep them thin: logic goes into a class of
  `src/`, and a change to an entry point needs a test in those files that fails without it.
- Pint, PHPStan and Rector clean. They check `src/`, the entry points and `tools/`; Rector the tests
  too. PHPStan leaves out `tools/compare.php` and `tools/inspect.php`, the diagnostics of a comparison
  with Xdebug: they read the reports of any php-code-coverage version as untyped data, and no gate
  runs them.
- Braces on every control body; no `else`, `elseif` or nested `if`. Use guard clauses and
  separate logical steps with blank lines. Compose returned arrays by assignment. The
  `CodingStandardsTest` checks the executable source, tests and PHP tools; fixture strings
  deliberately exercise every PHP syntax the instrumenter supports.
- Commit messages in the [Conventional Commits](https://www.conventionalcommits.org/) format
  (`fix:`, `feat:`, `perf:`, `docs:`...). semantic-release decides the next version from them: a
  `fix` is a patch, a `feat` is a minor, a `BREAKING CHANGE` footer is a major.
- The documentation of the project is in English and in Portuguese (the READMEs, this guide and
  `website/`): update both versions in the same change.

## Reporting a bug

Open an issue with:

- the output of `sonda --version`;
- the PHP version, the test runner (PHPUnit, Pest, ParaTest, `artisan test`) and its version;
- the exact command you ran and what it printed;
- when the instrumentation itself is wrong (a file that fails to load, a line counted wrongly), a
  minimal PHP file that reproduces it. `php tools/lint-corpus.php <directory> 1` instruments a whole
  directory and checks that the PHP is still valid, which is the fastest way to find such a file.
