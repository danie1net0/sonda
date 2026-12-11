---
title: Known limits
sidebar_position: 13
description: What Sonda does not do, or does differently from Xdebug.
---

The limits found so far; an issue is welcome for any other.

- **Blade views**: only the project's `resources/views` directories are found on their own;
  another directory comes in with `--views`.
- **Blade views with `view.cache` off.** With `'cache' => false` in `config/view.php`, Laravel
  compiles every view again at each render, over the instrumented copy, so the views run without
  probes. Sonda leaves them out of the report and says so on stderr:

  ```
  Sonda: Laravel compiles the views again at every render (view.cache is false): views not measured.
  ```

- **The branches of a view in a `.cov` under PHPUnit 12 and 13.** The `.cov` (`--cov`,
  `report.php`) holds only the data of a view, under the path of its template. A report that
  php-code-coverage 12 or 14 makes again from it (phpcov, for example) analyses the template as
  PHP, finds no function `view` and leaves the branches of the view out; its lines are there. The
  branches of a view show in the reports Sonda writes (`--html`, `--clover`, `--cobertura`,
  `--code-quality` and the summary). Under PHPUnit 11.5 the `.cov` keeps them.
- **A file of Composer's `files` key loaded twice.** A file of Composer's `files` key that another
  file of the target directory also loads by a direct `require` would be declared twice, from the
  instrumented copy and from its own path. The command refuses to run in that case, resolving
  `__DIR__`, `__FILE__` and `dirname()` in the argument of the `require`:

  ```
  app/helpers.php is in Composer's files key and is still loaded by a direct require in app/Boot.php:3: under Sonda it would be declared twice. Drop the require.
  ```

- **A `catch` an exception passed through.** The line of a `catch` that an exception of another
  type passed through shows as uncovered (Xdebug counts it as executed).
- **A line where an expression goes on after a `match`.** Sonda counts a line where a part of
  the expression around a `match` starts, past the `match` or on the line it ends, as run once the
  `match` gives its value: that line shows as covered even when an operand between the `match` and
  that part throws first, and as uncovered when a `?->` before the `match` skips it and the
  expression goes on. A line that holds only closing parentheses or brackets has no code: PHP
  compiles nothing there, so Sonda, like PCOV, never counts it as run (php-code-coverage may still
  list it, as uncovered). The line where a closure nested in the expression ends, or the line of
  the token that follows a nested arrow function, holds the code PHP compiles after that function:
  it counts once the whole expression gives its value, except where the expression must stay a
  variable or a reference (the array of a `foreach` by reference, an `unset()`, what a function
  returns by reference) or gives no value back (`throw`, `exit`, `yield`): there it counts with the
  `match` too.
- **Another stream wrapper for files.** PHP reads the instrumented code under the name of the
  original file, so reflection and stack traces show the file of the project. Where another stream
  wrapper answers for `file://` (the one of `dg/bypass-finals`, for example), the instrumented
  copy is included by its own path instead: `ReflectionClass::getFileName()` and the stack traces
  show the copy in the cache. Sonda leaves that wrapper in its place, so a file of the target that
  the code includes by its path is not measured, nor a class of the target that the process of an
  isolated test with `#[PreserveGlobalState(true)]` requires by its path before the test; where the
  wrapper is there before the bootstrap, Sonda says so.
- **Access checks under the stream wrapper.** While Sonda's wrapper answers for `file://` (in the
  test processes, where the target has files that the code includes by their path), PHP answers
  `is_writable()`, `is_readable()` and `is_executable()` from the mode bits of the file and the
  user and groups of the process, as for any stream wrapper of PHP code, and not from the system:
  where an ACL, or root, may write what the bits forbid, the answer differs from the one without
  Sonda. Opening the file still gets the system's answer. And an open that fails there gives
  the one warning PHP gives without Sonda, naming the same function, but with the failed call of
  the wrapper in place of the reason of the system: `file_get_contents(/missing): Failed to open
  stream: "Sonda\IncludeWrapper::stream_open" call failed` where PHP says `No such file or
  directory`, and `dir_opendir` for a directory (`opendir()`, `scandir()`). `error_get_last()` and
  the exception of `new SplFileObject()` or `new DirectoryIterator()` carry that message too. An
  include of a file that is not there gives the two warnings of PHP, the first one with that call in
  place of the reason. A file opened there keeps its read buffer, which PHP never drops for
  a stream wrapper of PHP code: `stream_set_read_buffer($file, 0)` gives -1, and the file stays
  buffered. `--no-includes` keeps the wrapper out of the tests, as does a target whose files the
  autoloader loads, though the process of an isolated test has it until its test begins. It hands
  instrumented there only the files the parent loaded so: the file of the test, which that process
  requires by its path, and a file that a bootstrap requires are measured in neither.
- **OPcache in the test processes.** OPcache keeps compiled code by the path of the file, and the
  instrumented code is read under the path of the original: it would give one in place of the
  other, in the run and in later processes that share its file cache. Sonda turns OPcache off in
  the processes that run the tests, from the bootstrap on, and the suite does without what OPcache
  would save it there.
- **`get_defined_vars()` called by another name.** In the fast mode (the default) each function
  has a local reference named `$__sonda`. A direct call to `get_defined_vars()` does not see it;
  a call that reaches it another way (`compact('__sonda')`, a variable variable) does.
- **A variable a by-reference arrow function does not find.** `fn&(...) => expr` becomes the
  closure it abbreviates, which takes the variables of the expression with `use` (see the branch
  semantics), and an `@` keeps quiet the warning `use` gives for a variable the scope lacks, which
  the arrow function would leave out. Inside the closure that variable is null: reading it gives no
  `Undefined variable` warning when the closure is called, and `get_defined_vars()` and `compact()`
  in the expression list it. No rewrite keeps the returned reference and leaves the variable out.
- **Ticks.** Under `declare(ticks=1)`, PHP calls the tick functions after each statement it runs,
  and the probes Sonda writes into the code are statements too: in an instrumented file a tick
  function runs more often than without Sonda (7 times instead of 3 in a short script). Code whose
  result depends on how many ticks there are, such as a counter of ticks, gives another result under
  Sonda.
- **A case that PHP folds by what only the run knows.** PHP computes, while compiling, a `case`
  or a match condition made of constants and compares it on the line of the `switch` or the
  `match`: the line of the case has no code then. Sonda reads the file alone and folds the same,
  but it cannot know what is defined before PHP compiles the file: a constant of the user
  (`define()`, `const`), a constant of a class of another file already loaded, or of a class of
  the file that extends a class of PHP or of another file. Nor does it fold a constant that a class
  names by its own name in place of `self::`. Sonda counts such a condition, and every one after
  it, on its own line, covered when the switch reaches it, where Xdebug finds no code. It shows the
  most in views, which compile with the application already up: `@case(MY_CONSTANT)`. The other
  way round, PHP binds a class while running when one of its methods changes a type of the parent
  to a class declared further down the file (`function find(): Order` over `function find(): Model`):
  the conditions that name its constants are compared on their own lines, and Sonda, which takes
  the class as bound, shows them uncovered.
- **An arrow function passed to a static method of a class of another file.** Where an arrow
  function passed to a call ends on a line of its own, PHP sends it on that line, and whether that
  line counts depends on what PHP knows while compiling the call: a method it knows takes the
  function by an opcode PCOV skips, any other by one it counts. Sonda reads the file alone: it
  knows the public static methods of PHP's own classes, of a class declared above at the top of
  the file that PHP binds while compiling it (no interface, no trait, a parent it knows), and the
  methods declared above in the class the call is in. A class of another file that the run has
  already loaded when PHP compiles the file is known to PHP and not to Sonda, which counts that
  line where PCOV finds nothing to count (`Helper::each($items, fn ($item) =>` with `Helper` in
  another file). The same goes for a function of the user from another file. And in a namespace,
  a function of PHP that PHP calls without a frame (`in_array`, `implode`...) by its unqualified
  name runs as the function of the namespace when the namespace declares one of that name: Sonda
  takes the call as the one of PHP.
- **The line of a warning in the condition that ends a run of folded cases.** PHP folds the
  conditions of a `switch` or a `match` from the first one on while it looks for a jump table, and
  of the first one it cannot fold whole, the parts it can (a constant, a read of a literal array).
  Those parts become values on the line where the subject ends, and the code that takes them, a
  read of an element, `%`, a concatenation, gives its warning or its exception on that line. In
  the instrumented copy the probe of a literal case before that condition ends the run: PHP
  compiles the condition as written, and the warning, `Undefined array key` for `$list[PHP_EOL]` or
  the `DivisionByZeroError` of `$value % ZERO` for example, names the line of the condition. The
  error of a `match` no arm takes (`UnhandledMatchError::getLine()`) and the warning of an
  undefined subject move the same way, from the line of the `match` to the line of its last arm.
  The coverage is the same; only the line the message gives differs.
- **The line of a warning of the code right after a ternary, a `??` or a match.** PHP gives the
  code it compiles after an expression, the comparison of a `case`, an `echo`, the line of the last
  part of the expression it compiled. Sonda probes a ternary, a `??` or a match right after it gives
  its value, and the code after it takes the line where the expression ends. The two differ when
  that last part ends before: the argument of a call on a line of its own, above the line of the
  closing parenthesis, or the last arm of a match, above its `}`. A warning of that code,
  `Object of class stdClass could not be converted to int` or `Array to string conversion` for
  example, then names the line after. The coverage is the same; only the line the message gives
  differs.
- **A php-parser older than PHP.** Sonda reads the code with php-parser, which learns the syntax
  of each PHP after it (the pipe operator `|>` of PHP 8.5 needs php-parser 5.5). A file of the
  target that PHP runs and php-parser does not parse runs without probes: the command says that it
  is not measured, with the error of the parser. Updating `nikic/php-parser` fixes it.
- **Loaded before the instrumentation, in a process that cannot start again.** A file of the
  target that is already loaded when the bootstrap runs makes the process start again (see how it
  works). A test that PHPUnit runs in a separate process, and a parallel worker started without
  Symfony's `PhpExecutableFinder`, cannot: Sonda says which files are not measured in that process.
  PHPUnit 11 starts the process of an isolated test without the prepend file, so a helper of
  Composer's `files` is not measured there. Anything that process writes to its error output
  PHPUnit takes for an error of the test, so Sonda writes nothing there: the command gives the
  warning after the suite.
- **Extensions of the command line, in a process started again.** The process started again keeps
  the settings its PHP was given (`-d`, the file of `-c`, `-n`), but not an extension loaded with
  `-d extension=` or `-d zend_extension=`, nor a value with `${`, which the ini parser reads as an
  environment variable the second time: such a setting goes in the php.ini.
- **Closing lines under PHPUnit 13.** php-code-coverage 14 counts as executable some closing lines
  that Sonda places no probe on, such as the `})($value);` of a closure called where it is
  written. Such a line shows as uncovered even when it ran; it is rare, a handful of lines in
  hundreds of files. PHPUnit 11 and 12 do not count it.
- **Dead code under PHPUnit 13.** php-code-coverage 14 marks dead code not executable (after a
  `return`, `throw` or `exit`, the body of an `if (false)`), but a branch in it still counts, never
  covered: the file stays below 100% of its branches with no uncovered line to show for it. It does
  the same with Xdebug for the branches PHP compiles, such as the body of an `if (false)`; Sonda
  also counts the branches of a decision after a `return`, which Xdebug does not see. Under PHPUnit
  11 and 12, Sonda gives no line, as PCOV does, to the code past a `return`, `throw`, `break`,
  `continue` or `goto` that no label a `goto` jumps to reaches; the rest of the dead code shows as
  uncovered: the body of an `if (false)`, and code that only a `goto` decides. Sonda takes a label
  for reached when any `goto` of its function jumps to it, even one PHP cannot reach (a `goto` back
  to a label past a `return`), and it does not follow a `goto` that jumps into an `if`: the line of
  that `if`, which PCOV counts as run, and its `else`, which PHP never reaches, show as uncovered.
  Either way, the way out is to remove the dead code.
- **Coverage targets.** PHPUnit counts for a test with coverage targets (`#[CoversClass]`,
  `#[CoversMethod]`, `#[CoversFunction]`, `#[CoversTrait]`, or `@covers` under PHPUnit 11) only the
  lines of its targets; Sonda counts every line the test ran, as PHPUnit does for a test without
  targets. PHPUnit 12 and 13 hand php-code-coverage the targets themselves, which only its own
  analysis of the source files turns into lines, while Sonda records the probes of each test as it
  runs. Under PHPUnit 11, a test whose method has `@covers` in a class with `@coversNothing` counts
  for PHPUnit, and is left out by Sonda, which reads `#[CoversNothing]` and `@coversNothing` on the
  class or on the method alike. Where the configuration is strict about coverage metadata
  (`beStrictAboutCoverageMetadata`), PHPUnit counts nothing for a test that ran code outside its
  targets and the code they use, and considers it risky; under Sonda, PHPUnit collects no coverage
  of its own and checks none of that, so the test is not risky and Sonda counts every line it ran.
- **An error after `expectNotToPerformAssertions()`.** A test that errors before any assertion
  counts for neither PHPUnit nor Sonda, unless it is not expected to perform assertions. Sonda
  knows that from `#[DoesNotPerformAssertions]` only: a test that calls
  `$this->expectNotToPerformAssertions()` and then errors keeps its coverage in PHPUnit, and Sonda
  leaves it out.
- **A test whose `setUp()` errors.** PHPUnit does not finish a test whose `setUp()`, or what runs
  before it, errored, but counts what the test ran, as for any test that errored. Sonda ends the
  test as it errors, with the assertions it performed by then: what its `tearDown()` runs after
  that counts for PHPUnit and not for Sonda, and so does what `tearDownAfterClass()` runs in a test
  run in a separate process whose `setUpBeforeClass()` errored there. A throwable of a type the
  test registered as a failure (`registerFailureType()`) thrown in `setUp()` ends the test with no
  event that tells Sonda so: PHPUnit counts what the test ran, Sonda does not.
- **Retried tests under PHPUnit 13 before 13.4.2.** Before 13.4.2, PHPUnit holds back the events of
  each attempt of a retried test (`#[Retry]`, `--retry`) and sends only those of the last attempt,
  once all ran. Sonda then counts what every attempt hit under the last one, and does not measure
  the Blade views that a retried test renders when it is the first test of its process to boot the
  application. Since 13.4.2 each attempt counts for itself, as in PHPUnit's own coverage, and the
  views are measured.
- **A test that runs another test.** A test that runs another test inside it (`$test->run()`, as
  the tests of PHPUnit itself do) keeps everything both ran, before and after the inner test, and
  passes or fails by its own outcome. PHPUnit's own coverage credits the outer test only with what
  ran up to the end of the inner one, and marks it failed.
- **A test that uses only the constants of a class already loaded, under `--affected`.** A class
  file loads once a process, and a test that only reads its constants or its enum cases runs none
  of its code: Sonda sees such a use only in the test that loads the file. The map keeps that test
  apart, and a change of the file runs it once a test, of that run or of a later one, also runs the
  file's code; while no test runs it, a change of it runs the whole suite. A later test of the same
  process that also uses only its constants, after another test loaded the file, stays unseen when
  it runs other code of the `<source>` too, and `--affected` leaves it out when the file changes (one
  that runs none at all always runs, as the next item says). So does a test that uses only the constants of a
  class loaded outside any test (in `setUpBeforeClass()`, a data provider, the bootstrap): a file
  whose code runs there makes the whole suite run when it changes, but one only loaded there does
  not, since Pest's `covers()` loads every class it names as the test file loads, and a change of
  each would run the whole suite.
- **State a test leaves in a static property, under `--affected`.** Tests of one process share the
  static properties of the classes they use: a value an earlier test computed and kept there (a
  memoized result, a singleton, a registry) a later test reads without running the code that
  computed it, and Sonda sees that code only in the earlier test. When only that code changes,
  `--affected` runs the earlier test and leaves the later one out, and passes where the whole suite,
  or the later test alone, fails. No run can show such a dependency. PHPUnit's
  `backupStaticProperties` (`#[BackupStaticProperties(true)]` on the test class, or
  `backupStaticProperties="true"` in `phpunit.xml`) puts the static properties back after each test,
  so each test computes what it uses and the map sees it. It leaves some alone, though: one that,
  as the test starts, is not initialized (a typed `private static int $rate;` with no default) or
  holds a value PHPUnit cannot serialize (a closure, an anonymous class, a resource, or an array or
  object holding one, as a container with closure bindings does), and, of a class first loaded
  during the test, one whose default is `null` or that has none (a `private static ?int $rate =
  null` keeps its value). Resetting the state in `tearDown()` works for any.
- **A test that inspects code instead of running it, under `--affected`.** An architecture test
  reads the classes with a parser or by reflection, and a class another test loaded before it does
  not load again: the probes see nothing of what it checks. `--affected` runs, whatever changed, every
  test file with a test in the group `arch`, where Pest's `arch()` puts each (Pest 3, 4 and 5), and
  every test file `phpunit.xml` puts in it (`<directory groups="arch">`, `<file groups="arch">`), and
  every test file with a test that hit no probe of the `<source>` at all: a test that only reflects
  on classes, reads files or compares constants, and also one skipped or marked incomplete before it
  ran any code, Pest's `todo()` among them. What it misses is a test outside the group `arch` that
  inspects a class and also runs code of the `<source>`: a reflection test in a Laravel feature test,
  whose `setUp()` boots the application, or such an architecture test of another tool (PHPat,
  PHPArkitect). `--affected` runs it only when what it ran changes; put it in the group `arch`
  (`#[Group('arch')]`, `->group('arch')`, `groups="arch"` on its directory or file in `phpunit.xml`)
  for `--affected` to run it every time.
- **A test file none of whose tests finishes, under `--affected`.** The test map starts only from a
  run in which a test of every test file of the suites PHPUnit runs with no arguments finished,
  among the files that declare tests. A test file none of whose tests finishes in a run of the whole
  suite (all in a group the configuration excludes, all skipped by a requirement before they start)
  keeps the map from starting, and `--affected` runs the whole suite every time; the run names the
  file. One added once there is a map is a test file the map never saw run, which runs the whole
  suite every time too, naming it. Once there is a map, such a run of the whole suite still adds
  what it ran, but does not hold the map to the configuration as it is now: after a change of the
  configuration (a `phpunit.xml` git ignores among them), `--affected` runs the whole suite every
  time, blaming the configuration, until a run of the whole suite finishes a test of every test
  file; the run says so, naming the file. Under PHPUnit
  11, a test that ends the run with `exit(0)` in the last test file to run, after another test of
  that file finished, lets the map start without the tests that never ran.
- **A test file that uses another test file in other ways, under `--affected`.** The map knows that
  a test file depends on another when its test class extends a class of that file, uses a trait of
  it, or takes data from a data provider of a class of it (`#[DataProviderExternal]`), and a change
  of that file runs it. A test that only calls a helper of the class of another test file, or
  depends on a test of another class (`#[DependsExternal]`), does not run when only that file
  changes.
- **Memory of the report.** After the suite, the `sonda` process merges the runs of every worker
  and builds the report, and a large suite needs memory there too. It takes the `memory_limit` of
  `<php><ini>` in `phpunit.xml` when that is higher than its own. Without one, a suite of
  thousands of tests may need `php -d memory_limit=-1 vendor/bin/sonda test`.
- **SIGCHLD ignored, without pcntl.** Started with SIGCHLD ignored (a parent may leave it so, and
  the programs it starts keep it), the `sonda` process has the system reap the runner as it ends,
  exit code and all. With PHP's `pcntl` and `posix` extensions Sonda sets SIGCHLD back to its
  default; without them it cannot tell how the runner ended, and says so, exiting with 1:

  ```
  The system reaped the process before Sonda could read its exit code: Sonda runs with SIGCHLD ignored, as a parent left it, and without pcntl cannot set it back to its default. Start sonda with SIGCHLD at its default, or with the pcntl and posix extensions of PHP.
  ```

- **ACLs of the cache directory, on macOS.** Sonda takes its cache directory as private by its
  owner and its mode bits alone (the user it runs as, nothing for the group and others): PHP reads
  no ACL, and there is no portable way to without running `ls -le` at each check. On Linux an ACL
  that lets anyone else in shows in the group bits (its mask), and Sonda refuses the directory. On
  macOS an ACL stands apart from the mode: a directory of mode 0700 with an entry that lets another
  user or group (such as `staff`) add or delete files in it, set with `chmod +a` or inherited from
  a parent, is accepted. Keep such entries off the cache directory and its parents: `ls -led` shows
  them, and `chmod -N` takes them off.
- **Requirements.** PHP 8.4 or newer; PHPUnit 11.5 (Pest 3), 12 (Pest 4) or 13 (Pest 5) in the
  measured project. Sonda uses PHPUnit's event facade, which is internal, and CI runs the suite on
  the three versions, on the lowest and on the latest of each.
