<?php

declare(strict_types=1);

use Sonda\IncludeWrapper;

/** Registers the wrapper for the test, giving each path asked for to $copyFor, and puts PHP's back after it. */
function wrapping(Closure $copyFor): void
{
    IncludeWrapper::register($copyFor);
}

/**
 * The warnings PHP gives while an operation runs, kept out of the output of the test.
 *
 * @return list<string>
 */
function warningsDuring(Closure $operation): array
{
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $operation();
    } finally {
        restore_error_handler();
    }

    return $warnings;
}

afterEach(function (): void {
    IncludeWrapper::unregister();
});

it('includes the instrumented copy of a file the closure maps, and the file itself otherwise', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/original.php', '<?php return "original";');
    file_put_contents($directory . '/copy.php', '<?php return "copy";');
    file_put_contents($directory . '/other.php', '<?php return "other";');
    $asked = [];
    wrapping(static function (string $path) use (&$asked, $directory): ?string {
        $asked[] = $path;

        return $path === $directory . '/original.php' ? $directory . '/copy.php' : null;
    });

    $mapped = include $directory . '/original.php';
    $other = require $directory . '/other.php';
    // Read now: whatever the assertions autoload is included and asked about too.
    $askedByTheIncludes = $asked;

    expect($mapped)->toBe('copy')
        ->and($other)->toBe('other')
        ->and($askedByTheIncludes)->toBe([$directory . '/original.php', $directory . '/other.php']);
});

it('lets the closure read the file being included, to instrument it', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/original.php', '<?php return "original";');
    wrapping(static function (string $path) use ($directory): string {
        // What the instrumenter does: the copy comes from the contents of the file asked for.
        file_put_contents($directory . '/copy.php', str_replace('original', 'copy of ' . strlen(file_get_contents($path)), file_get_contents($path)));

        return $directory . '/copy.php';
    });

    expect(include $directory . '/original.php')->toBe('copy of 24');
});

it('opens a file that is read, not included, as it is, without asking for a copy', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/original.php', 'original');
    $asked = 0;
    wrapping(static function () use (&$asked): string {
        $asked++;

        return '/nowhere';
    });

    expect(file_get_contents($directory . '/original.php'))->toBe('original')
        ->and($asked)->toBe(0);
});

it('gives the instrumented copy to every way of including a file', function (Closure $include): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/original.php', '<?php return "original";');
    file_put_contents($directory . '/copy.php', '<?php return "copy";');
    wrapping(static fn (string $path): ?string => $path === $directory . '/original.php' ? $directory . '/copy.php' : null);

    expect($include($directory . '/original.php'))->toBe('copy');
})->with([
    'include' => [static fn (string $path): mixed => include $path],
    'include_once' => [static fn (string $path): mixed => include_once $path],
    'require' => [static fn (string $path): mixed => require $path],
    'require_once' => [static fn (string $path): mixed => require_once $path],
]);

it('gives the file itself to a function that reads its text, though PHP opens it as it opens an include', function (Closure $read, mixed $expected): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/settings.ini.php', ";<?php exit; ?>\nname = original\n");
    file_put_contents($directory . '/copy.php', ";<?php exit; ?>\nname = copy\n");
    wrapping(static fn (string $path): ?string => $path === $directory . '/settings.ini.php' ? $directory . '/copy.php' : null);

    expect($read($directory . '/settings.ini.php'))->toBe($expected);
})->with([
    'parse_ini_file' => [static fn (string $path): array|false => parse_ini_file($path), ['name' => 'original']],
    'php_strip_whitespace' => [static fn (string $path): string => php_strip_whitespace($path), ";<?php exit; ?>\nname = original\n"],
    'highlight_file' => [static fn (string $path): string => highlight_file($path, true), highlight_string(";<?php exit; ?>\nname = original\n", true)],
    'one called by PHP itself' => [static fn (string $path): array => array_map(parse_ini_file(...), [$path]), [['name' => 'original']]],
]);

it('reads, writes, seeks, truncates, flushes and stats an open file', function (): void {
    $path = TemporaryDirectory::create() . '/file.txt';
    wrapping(static fn (): ?string => null);

    $handle = fopen($path, 'w+');
    $written = fwrite($handle, 'hello world');
    $flushed = fflush($handle);
    $truncated = ftruncate($handle, 5);
    rewind($handle);
    $read = fread($handle, 100);
    $atEnd = feof($handle);
    $position = ftell($handle);
    $seeked = fseek($handle, 1);
    $rest = stream_get_contents($handle);
    $size = fstat($handle)['size'];
    fclose($handle);

    expect($written)->toBe(11)
        ->and($flushed)->toBeTrue()
        ->and($truncated)->toBeTrue()
        ->and($read)->toBe('hello')
        ->and($atEnd)->toBeTrue()
        ->and($position)->toBe(5)
        ->and($seeked)->toBe(0)
        ->and($rest)->toBe('ello')
        ->and($size)->toBe(5);
});

it('locks an open file, and answers that it can lock when PHP only asks', function (): void {
    $path = TemporaryDirectory::create() . '/file.txt';
    wrapping(static fn (): ?string => null);

    $written = file_put_contents($path, 'locked', LOCK_EX);
    $handle = fopen($path, 'r');
    $locked = flock($handle, LOCK_SH);
    $unlocked = flock($handle, LOCK_UN);
    fclose($handle);

    expect($written)->toBe(6)
        ->and($locked)->toBeTrue()
        ->and($unlocked)->toBeTrue()
        ->and(file_get_contents($path))->toBe('locked');
});

it('passes the stream options it knows on to the file and declines the others', function (): void {
    $path = TemporaryDirectory::create() . '/file.txt';
    file_put_contents($path, 'x');
    wrapping(static fn (): ?string => null);

    $handle = fopen($path, 'r');

    expect(stream_set_blocking($handle, true))->toBeTrue()
        ->and(stream_set_blocking($handle, false))->toBeTrue()
        ->and(stream_set_timeout($handle, 1))->toBeFalse()
        ->and(stream_set_write_buffer($handle, 0))->toBe(-1);

    fclose($handle);
});

it('keeps the read buffer, which PHP keeps for a wrapper of PHP code, and refuses to drop it', function (): void {
    $path = TemporaryDirectory::create() . '/file.txt';
    file_put_contents($path, str_repeat('a', 20));
    wrapping(static fn (): ?string => null);

    $reader = fopen($path, 'r');
    $unbuffered = stream_set_read_buffer($reader, 0);
    $buffered = stream_set_read_buffer($reader, 4096);
    $first = fread($reader, 5);
    // Another writer changes bytes the reader has not consumed yet: they are in its buffer already.
    $writer = fopen($path, 'r+');
    fseek($writer, 5);
    fwrite($writer, 'BBBBB');
    fclose($writer);
    $second = fread($reader, 5);
    fclose($reader);

    expect($unbuffered)->toBe(-1)
        ->and($buffered)->toBe(0)
        ->and($first)->toBe('aaaaa')
        ->and($second)->toBe('aaaaa');
});

it('hands the underlying stream to stream_select', function (): void {
    $path = TemporaryDirectory::create() . '/file.txt';
    file_put_contents($path, 'x');
    wrapping(static fn (): ?string => null);

    $handle = fopen($path, 'r');
    $read = [$handle];
    $write = null;
    $except = null;

    expect(stream_select($read, $write, $except, 0))->toBe(1);

    fclose($handle);
});

it('touches, changes the mode, the owner and the group of a file', function (): void {
    $path = TemporaryDirectory::create() . '/file.txt';
    file_put_contents($path, 'x');
    wrapping(static fn (): ?string => null);

    $touched = touch($path);
    $timed = touch($path, 1_000_000_000, 1_000_000_007);
    clearstatcache();
    $modified = filemtime($path);
    $accessed = fileatime($path);
    $chmod = chmod($path, 0o600);
    clearstatcache();
    $mode = fileperms($path) & 0o777;
    $owner = (int) fileowner($path);
    $group = (int) filegroup($path);

    expect($touched)->toBeTrue()
        ->and($timed)->toBeTrue()
        ->and($modified)->toBe(1_000_000_000)
        ->and($accessed)->toBe(1_000_000_007)
        ->and($chmod)->toBeTrue()
        ->and($mode)->toBe(0o600)
        ->and(chown($path, $owner))->toBeTrue()
        ->and(chgrp($path, $group))->toBeTrue();
});

it('changes the owner and the group of a file by their names', function (): void {
    $path = TemporaryDirectory::create() . '/file.txt';
    file_put_contents($path, 'x');
    wrapping(static fn (): ?string => null);
    $owner = posix_getpwuid((int) fileowner($path));
    $group = posix_getgrgid((int) filegroup($path));

    // A process run under an id the system does not list, as a container started with --user may be.
    if ($owner === false || $group === false) {
        $this->markTestSkipped('The owner or the group of the file has no name.');
    }

    expect(chown($path, $owner['name']))->toBeTrue()
        ->and(chgrp($path, $group['name']))->toBeTrue();
})->skip(! function_exists('posix_getpwuid'), 'posix is not installed.');

it('fails to change the mode of a missing file, with the warning PHP gives', function (): void {
    $path = TemporaryDirectory::create() . '/missing.txt';
    wrapping(static fn (): ?string => null);
    $warnings = warningsDuring(static function () use ($path, &$changed): void {
        $changed = chmod($path, 0o600);
    });

    expect($changed)->toBeFalse()
        ->and(implode("\n", $warnings))->toContain('No such file or directory');
});

it('refuses metadata values of the wrong kind', function (): void {
    $path = TemporaryDirectory::create() . '/file.txt';
    file_put_contents($path, 'x');
    wrapping(static fn (): ?string => null);
    $wrapper = new IncludeWrapper();

    expect($wrapper->stream_metadata($path, STREAM_META_OWNER, 1.5))->toBeFalse()
        ->and($wrapper->stream_metadata($path, STREAM_META_GROUP, null))->toBeFalse()
        ->and($wrapper->stream_metadata($path, STREAM_META_ACCESS, '0600'))->toBeFalse()

        ->and($wrapper->stream_metadata($path, STREAM_META_TOUCH, null))->toBeTrue();
});

it('stats files and links, and answers false without a warning for a missing one', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/file.txt', 'x');
    symlink($directory . '/file.txt', $directory . '/link.txt');
    symlink($directory . '/gone.txt', $directory . '/dangling.txt');
    wrapping(static fn (): ?string => null);
    $stats = [];
    $warnings = warningsDuring(static function () use ($directory, &$stats): void {
        $stats['isFile'] = is_file($directory . '/file.txt');
        $stats['isLink'] = is_link($directory . '/link.txt');
        $stats['linkTargetIsFile'] = is_file($directory . '/link.txt');
        $stats['linkSize'] = lstat($directory . '/link.txt')['size'];
        $stats['targetSize'] = stat($directory . '/link.txt')['size'];
        $stats['dangling'] = is_link($directory . '/dangling.txt');
        $stats['missing'] = file_exists($directory . '/missing.txt');
        $stats['missingLink'] = is_link($directory . '/missing.txt');
        $stats['quietMissing'] = new IncludeWrapper()->url_stat($directory . '/missing.txt', 0);
    });

    expect($stats['isFile'])->toBeTrue()
        ->and($stats['isLink'])->toBeTrue()
        ->and($stats['linkTargetIsFile'])->toBeTrue()
        ->and($stats['targetSize'])->toBe(1)
        ->and($stats['linkSize'])->toBe(strlen($directory . '/file.txt'))
        ->and($stats['dangling'])->toBeTrue()
        ->and($stats['missing'])->toBeFalse()
        ->and($stats['missingLink'])->toBeFalse()
        ->and($stats['quietMissing'])->toBeFalse()
        ->and($warnings)->toBe([]);
});

it('creates, renames, lists and removes files and directories', function (): void {
    $directory = TemporaryDirectory::create();
    wrapping(static fn (): ?string => null);

    // Without recursion, the missing parent fails it, with the warning PHP gives.
    set_error_handler(static fn (): bool => true);

    try {
        $flat = mkdir($directory . '/a/b', 0o700);
    } finally {
        restore_error_handler();
    }

    $made = mkdir($directory . '/a/b', 0o700, true);
    file_put_contents($directory . '/a/b/one.txt', '1');
    $renamed = rename($directory . '/a/b/one.txt', $directory . '/a/b/two.txt');
    $entries = scandir($directory . '/a/b');
    $handle = opendir($directory . '/a/b');
    $first = readdir($handle);
    rewinddir($handle);
    $again = readdir($handle);
    closedir($handle);
    $unlinked = unlink($directory . '/a/b/two.txt');
    $removed = rmdir($directory . '/a/b');

    expect($flat)->toBeFalse()
        ->and($made)->toBeTrue()
        ->and($renamed)->toBeTrue()
        ->and($entries)->toBe(['.', '..', 'two.txt'])
        ->and($again)->toBe($first)
        ->and($unlinked)->toBeTrue()
        ->and($removed)->toBeTrue()
        ->and(is_dir($directory . '/a/b'))->toBeFalse();
});

it('fails to open what does not exist with the one warning PHP gives, naming the function called', function (): void {
    wrapping(static fn (): ?string => null);
    $warnings = warningsDuring(static function () use (&$file, &$content, &$directory): void {
        $file = fopen('/nowhere/file.txt', 'r');
        $content = file_get_contents('/nowhere/file.txt');
        $directory = opendir('/nowhere');
    });

    expect($file)->toBeFalse()
        ->and($content)->toBeFalse()
        ->and($directory)->toBeFalse()
        ->and($warnings)->toBe([
            'fopen(/nowhere/file.txt): Failed to open stream: "' . IncludeWrapper::class . '::stream_open" call failed',
            'file_get_contents(/nowhere/file.txt): Failed to open stream: "' . IncludeWrapper::class . '::stream_open" call failed',
            'opendir(/nowhere): Failed to open directory: "' . IncludeWrapper::class . '::dir_opendir" call failed',
        ]);
});

it('shows the warning of PHP alone for a failed open, and leaves it as the last error', function (): void {
    wrapping(static fn (): ?string => null);
    $displayErrors = ini_set('display_errors', '1');
    $logErrors = ini_set('log_errors', '0');
    $htmlErrors = ini_set('html_errors', '0');
    $reporting = error_reporting(E_ALL);
    // A handler that declines each warning hands it on to PHP's own, which shows it and keeps it as the last error.
    set_error_handler(static fn (): bool => false);
    ob_start();

    try {
        $file = fopen('/nowhere/file.txt', 'r');
        $directory = opendir('/nowhere');
    } finally {
        $shown = (string) ob_get_clean();
        restore_error_handler();
        ini_set('display_errors', (string) $displayErrors);
        ini_set('log_errors', (string) $logErrors);
        ini_set('html_errors', (string) $htmlErrors);
        error_reporting($reporting);
    }

    expect($file)->toBeFalse()
        ->and($directory)->toBeFalse()
        ->and(substr_count($shown, 'Warning: '))->toBe(2)
        ->and($shown)->toContain('Warning: fopen(/nowhere/file.txt): Failed to open stream: "' . IncludeWrapper::class . '::stream_open" call failed')
        ->toContain('Warning: opendir(/nowhere): Failed to open directory: "' . IncludeWrapper::class . '::dir_opendir" call failed')
        ->and(error_get_last()['message'] ?? null)->toBe('opendir(/nowhere): Failed to open directory: "' . IncludeWrapper::class . '::dir_opendir" call failed');
});

it('lets a class of SPL that opens a path throw the exception of PHP, naming the class, from the code that called it', function (Closure $open, string $class, string $message): void {
    wrapping(static fn (): ?string => null);

    try {
        $open();
    } catch (Exception $exception) {
        $thrown = $exception;
    }

    expect($thrown ?? null)->toBeInstanceOf($class)
        ->and($thrown->getMessage())->toBe($message)
        ->and($thrown->getFile())->toBe(__FILE__);
})->with([
    'a file' => [
        static fn (): SplFileObject => new SplFileObject('/nowhere/file.txt'),
        RuntimeException::class,
        'SplFileObject::__construct(/nowhere/file.txt): Failed to open stream: "' . IncludeWrapper::class . '::stream_open" call failed',
    ],
    'a directory' => [
        static fn (): DirectoryIterator => new DirectoryIterator('/nowhere'),
        UnexpectedValueException::class,
        'DirectoryIterator::__construct(/nowhere): Failed to open directory: "' . IncludeWrapper::class . '::dir_opendir" call failed',
    ],
]);

it('fails to include what does not exist, is no file or cannot be read with the warnings of the include alone, as PHP does', function (string $name): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/directory');
    file_put_contents($directory . '/locked.php', '<?php return 1;');
    chmod($directory . '/locked.php', 0o000);
    wrapping(static fn (): ?string => null);
    $warnings = warningsDuring(static function () use (&$included, $directory, $name): void {
        $included = include $directory . '/' . $name;
    });

    expect($included)->toBeFalse()
        ->and($warnings)->toHaveCount(2)
        ->and($warnings[0])->toStartWith("include({$directory}/{$name}): Failed to open stream:")
        ->and($warnings[1])->toStartWith("include(): Failed opening '{$directory}/{$name}' for inclusion");
})->with(['missing.php', 'directory', 'locked.php']);

it("puts PHP's own wrapper back after each operation and when unregistered", function (): void {
    wrapping(static fn (): ?string => null);
    $file = TemporaryDirectory::create() . '/file.txt';
    file_put_contents($file, 'x');
    $whileRegistered = stream_get_meta_data(fopen($file, 'r'))['wrapper_type'];

    IncludeWrapper::unregister();
    IncludeWrapper::unregister();

    expect($whileRegistered)->toBe('user-space')
        ->and(stream_get_meta_data(fopen($file, 'r'))['wrapper_type'])->toBe('plainfile')
        ->and(new ReflectionProperty(IncludeWrapper::class, 'registered')->getValue())->toBeFalse();
});

it('opens a file through the include path when asked to', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/found.txt', 'found');
    $includePath = (string) get_include_path();
    set_include_path($directory);
    wrapping(static fn (): ?string => null);

    try {
        $handle = fopen('found.txt', 'r', true);
        $contents = fread($handle, 10);
        fclose($handle);
    } finally {
        set_include_path($includePath);
    }

    expect($contents)->toBe('found');
});

it('opens a relative path from the working directory, not through the include path, unless asked to', function (): void {
    $directory = TemporaryDirectory::create();
    $name = 'only-in-the-include-path-' . bin2hex(random_bytes(6)) . '.txt';
    file_put_contents($directory . '/' . $name, 'found');
    $includePath = (string) get_include_path();
    set_include_path($directory);
    wrapping(static fn (): ?string => null);

    try {
        $warnings = warningsDuring(static function () use ($name, &$handle): void {
            $handle = fopen($name, 'r');
        });
    } finally {
        set_include_path($includePath);
    }

    expect($handle)->toBeFalse()
        ->and($warnings)->toBe(["fopen({$name}): Failed to open stream: \"Sonda\\IncludeWrapper::stream_open\" call failed"]);
});

it('closes the file it opened, releasing its lock', function (): void {
    $path = TemporaryDirectory::create() . '/file.txt';
    file_put_contents($path, 'x');
    wrapping(static fn (): ?string => null);

    $first = fopen($path, 'r');
    // Kept past the close: the file must close with the stream, not when the wrapper is freed.
    $wrapper = stream_get_meta_data($first)['wrapper_data'];
    flock($first, LOCK_EX);
    fclose($first);
    $second = fopen($path, 'r');
    $locked = flock($second, LOCK_EX | LOCK_NB);
    fclose($second);

    expect($locked)->toBeTrue()
        ->and($wrapper)->toBeInstanceOf(IncludeWrapper::class);
});

it('closes the directory it opened', function (): void {
    $directory = TemporaryDirectory::create();
    wrapping(static fn (): ?string => null);
    $before = count(get_resources('stream'));

    $handle = opendir($directory);
    // Kept past the close: the directory must close with the stream, not when the wrapper is freed.
    $wrapper = stream_get_meta_data($handle)['wrapper_data'];
    $open = count(get_resources('stream'));
    closedir($handle);

    expect($open)->toBe($before + 2)
        ->and(count(get_resources('stream')))->toBe($before)
        ->and($wrapper)->toBeInstanceOf(IncludeWrapper::class);
});

it('tells a missing owner from a missing group by the name each one is given', function (): void {
    $path = TemporaryDirectory::create() . '/file.txt';
    file_put_contents($path, 'x');
    wrapping(static fn (): ?string => null);
    $warnings = warningsDuring(static function () use ($path, &$owned, &$grouped): void {
        $owned = chown($path, 'sonda-missing-user');
        $grouped = chgrp($path, 'sonda-missing-group');
    });

    expect($owned)->toBeFalse()
        ->and($grouped)->toBeFalse()
        ->and(implode("\n", $warnings))->toContain('chown(): Unable to find uid for sonda-missing-user')
        ->toContain('chgrp(): Unable to find gid for sonda-missing-group');
});

it("opens files with its own stream while registered and with PHP's after it is unregistered", function (): void {
    $path = TemporaryDirectory::create() . '/file.txt';
    file_put_contents($path, 'x');
    wrapping(static fn (): ?string => null);
    $wrapped = fopen($path, 'r');
    $wrappedType = stream_get_meta_data($wrapped)['wrapper_type'];
    fclose($wrapped);

    IncludeWrapper::unregister();
    $plain = fopen($path, 'r');
    $plainType = stream_get_meta_data($plain)['wrapper_type'];
    fclose($plain);

    expect($wrappedType)->toBe('user-space')
        ->and($plainType)->toBe('plainfile');
});

it('stays unregistered when it is unregistered while it hands an operation to PHP', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/included.php', '<?php return "included";');
    // What the child of an isolated test does as the test begins, at a class loaded while the copy is made.
    wrapping(static function (): ?string {
        IncludeWrapper::unregister();

        return null;
    });

    $included = include $directory . '/included.php';
    $handle = fopen($directory . '/included.php', 'r');
    $type = stream_get_meta_data($handle)['wrapper_type'];
    fclose($handle);

    expect($included)->toBe('included')
        ->and($type)->toBe('plainfile');
});

it('frees each wrapper PHP drops when it hands an operation to PHP, and when it is registered again', function (): void {
    $path = TemporaryDirectory::create() . '/file.txt';
    file_put_contents($path, 'x');
    wrapping(static fn (): ?string => null);
    // PHP keeps a "stream factory" resource per registered user wrapper, until the process ends
    // if dropped without being freed: a wrapper that leaks shows up here, operation by operation.
    $before = count(get_resources('stream factory'));
    // Restoring PHP's wrapper without taking this one out first only gets a notice, which PHPUnit 11
    // does not fail a test for.
    $notices = [];
    set_error_handler(static function (int $level, string $message) use (&$notices): bool {
        $notices[] = $message;

        return true;
    });

    try {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            file_exists($path);
            fclose(fopen($path, 'r'));
            IncludeWrapper::unregister();
            wrapping(static fn (): ?string => null);
        }
    } finally {
        restore_error_handler();
    }

    expect(count(get_resources('stream factory')))->toBe($before)
        ->and($notices)->toBe([]);
});

it('includes a path with the code of another file, under the name of the path, and leaves no wrapper behind', function (): void {
    $directory = TemporaryDirectory::create();
    $class = 'Included' . bin2hex(random_bytes(6));
    file_put_contents($directory . '/Original.php', "<?php\n\nfinal class {$class}\n{\n}\n");
    file_put_contents($directory . '/copy.php', "<?php\n\nfinal class {$class}\n{\n    public const COPY = true;\n}\n");
    $included = [];

    $done = IncludeWrapper::includeWithCodeOf($directory . '/copy.php', $directory . '/Original.php', static function (string $path) use (&$included): void {
        $handle = fopen(__FILE__, 'r');
        $included[] = [$path, stream_get_meta_data($handle)['wrapper_type']];
        fclose($handle);

        include $path;
    });
    $handle = fopen(__FILE__, 'r');
    $after = stream_get_meta_data($handle)['wrapper_type'];
    fclose($handle);

    expect($done)->toBeTrue()
        ->and($included)->toBe([[$directory . '/Original.php', 'user-space']])
        ->and(constant($class . '::COPY'))->toBeTrue()
        ->and(new ReflectionClass($class)->getFileName())->toBe($directory . '/Original.php')
        ->and($after)->toBe('plainfile')
        ->and(new ReflectionProperty(IncludeWrapper::class, 'registered')->getValue())->toBeFalse()
        ->and(new ReflectionProperty(IncludeWrapper::class, 'substitutes')->getValue())->toBe([]);
});

it('gives the code of another file only to the path of that include, and the file itself to any other', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/original.php', '<?php return "original";');
    file_put_contents($directory . '/copy.php', '<?php return "copy";');
    file_put_contents($directory . '/other.php', '<?php return "other";');
    $asked = 0;
    wrapping(static function () use (&$asked): ?string {
        $asked++;

        return null;
    });
    IncludeWrapper::unregister();
    $returned = [];

    IncludeWrapper::includeWithCodeOf($directory . '/copy.php', $directory . '/original.php', static function (string $path) use (&$returned, $directory): void {
        $returned[] = include $path;
        $returned[] = include $directory . '/other.php';
    });
    $returned[] = include $directory . '/original.php';

    expect($returned)->toBe(['copy', 'other', 'original'])
        ->and($asked)->toBe(0);
});

it('stays registered after an include with the code of another file when it already was', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/original.php', '<?php return "original";');
    file_put_contents($directory . '/copy.php', '<?php return "copy";');
    file_put_contents($directory . '/mapped.php', '<?php return "mapped";');
    wrapping(static fn (string $path): ?string => $path === $directory . '/mapped.php' ? $directory . '/copy.php' : null);
    $returned = [];

    $done = IncludeWrapper::includeWithCodeOf($directory . '/copy.php', $directory . '/original.php', static function (string $path) use (&$returned): void {
        $returned[] = include $path;
    });
    $returned[] = include $directory . '/mapped.php';
    $handle = fopen(__FILE__, 'r');
    $after = stream_get_meta_data($handle)['wrapper_type'];
    fclose($handle);

    expect($done)->toBeTrue()
        ->and($returned)->toBe(['copy', 'copy'])
        ->and($after)->toBe('user-space')
        ->and(new ReflectionProperty(IncludeWrapper::class, 'registered')->getValue())->toBeTrue();
});

it('forgets the path of the include even when the included code fails', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/original.php', '<?php return "original";');
    file_put_contents($directory . '/copy.php', '<?php throw new RuntimeException("broken");');

    expect(fn (): bool => IncludeWrapper::includeWithCodeOf($directory . '/copy.php', $directory . '/original.php', static function (string $path): void {
        include $path;
    }))->toThrow(RuntimeException::class, 'broken')
        ->and(new ReflectionProperty(IncludeWrapper::class, 'substitutes')->getValue())->toBe([])
        ->and(new ReflectionProperty(IncludeWrapper::class, 'registered')->getValue())->toBeFalse();
});

it('includes nothing where the stream wrapper of somebody else answers for files, and leaves it there', function (bool $refuses): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/original.php', '<?php return "original";');
    file_put_contents($directory . '/copy.php', '<?php return "copy";');
    $included = false;
    // Loaded beforehand: the wrapper that refuses every file would refuse the file of the class too.
    class_exists(IncludeWrapper::class);
    ForeignFileWrapper::install($refuses);
    set_error_handler(static fn (): bool => true);

    try {
        $done = IncludeWrapper::includeWithCodeOf($directory . '/copy.php', $directory . '/original.php', static function () use (&$included): void {
            $included = true;
        });
        ForeignFileWrapper::$refuses = false;
        $handle = fopen(__FILE__, 'r');
        $after = stream_get_meta_data($handle)['wrapper_type'];
        fclose($handle);
    } finally {
        restore_error_handler();
        ForeignFileWrapper::remove();
    }

    expect($done)->toBeFalse()
        ->and($included)->toBeFalse()
        ->and($after)->toBe('user-space')
        ->and(new ReflectionProperty(IncludeWrapper::class, 'registered')->getValue())->toBeFalse();
})->with([false, true]);

it('gives way to the stream wrapper of somebody else that took its place after it was registered', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/original.php', '<?php return "original";');
    file_put_contents($directory . '/copy.php', '<?php return "copy";');
    $included = false;
    wrapping(static fn (): ?string => null);
    ForeignFileWrapper::install();

    try {
        $done = IncludeWrapper::includeWithCodeOf($directory . '/copy.php', $directory . '/original.php', static function () use (&$included): void {
            $included = true;
        });
        $registered = new ReflectionProperty(IncludeWrapper::class, 'registered')->getValue();
        $copyFor = new ReflectionProperty(IncludeWrapper::class, 'copyFor')->getValue();
        IncludeWrapper::unregister();
        $handle = fopen(__FILE__, 'r');
        $after = stream_get_meta_data($handle)['wrapper_data'];
        fclose($handle);
    } finally {
        ForeignFileWrapper::remove();
    }

    expect($done)->toBeFalse()
        ->and($included)->toBeFalse()
        ->and($registered)->toBeFalse()
        ->and($copyFor)->toBeNull()
        ->and($after)->toBeInstanceOf(ForeignFileWrapper::class);
});

it('stays out where the stream wrapper of somebody else answers for files, and leaves it there when unregistered', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/original.php', '<?php return "original";');
    file_put_contents($directory . '/copy.php', '<?php return "copy";');
    class_exists(IncludeWrapper::class);
    ForeignFileWrapper::install();

    try {
        $done = IncludeWrapper::register(static fn (): string => $directory . '/copy.php');
        $included = include $directory . '/original.php';
        $registered = new ReflectionProperty(IncludeWrapper::class, 'registered')->getValue();
        IncludeWrapper::unregister();
        $handle = fopen(__FILE__, 'r');
        $after = stream_get_meta_data($handle)['wrapper_data'];
        fclose($handle);
    } finally {
        ForeignFileWrapper::remove();
    }

    expect($done)->toBeFalse()
        ->and($included)->toBe('original')
        ->and($registered)->toBeFalse()
        ->and($after)->toBeInstanceOf(ForeignFileWrapper::class);
});

it('registers itself where PHP answers for files, and says so', function (): void {
    expect(IncludeWrapper::register(static fn (): ?string => null))->toBeTrue()
        ->and(new ReflectionProperty(IncludeWrapper::class, 'registered')->getValue())->toBeTrue();
});

it('leaves the stream wrapper of somebody else that took its place where it is when unregistered', function (): void {
    wrapping(static fn (): ?string => null);
    ForeignFileWrapper::install();

    try {
        IncludeWrapper::unregister();
        $registered = new ReflectionProperty(IncludeWrapper::class, 'registered')->getValue();
        $copyFor = new ReflectionProperty(IncludeWrapper::class, 'copyFor')->getValue();
        $handle = fopen(__FILE__, 'r');
        $after = stream_get_meta_data($handle)['wrapper_data'];
        fclose($handle);
    } finally {
        ForeignFileWrapper::remove();
    }

    expect($registered)->toBeFalse()
        ->and($copyFor)->toBeNull()
        ->and($after)->toBeInstanceOf(ForeignFileWrapper::class);
});
