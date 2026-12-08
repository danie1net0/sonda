<?php

declare(strict_types=1);

use Sonda\Filesystem;

it('reads a file', function (): void {
    $path = TemporaryDirectory::create() . '/file.txt';
    file_put_contents($path, 'conteúdo');

    expect(Filesystem::read($path))->toBe('conteúdo');
});

it('fails to read a missing file', function (): void {
    expect(fn (): string => Filesystem::read('/missing/file.txt'))
        ->toThrow(RuntimeException::class, 'The file /missing/file.txt could not be read.');
});

it('removes a directory with everything in it', function (): void {
    $directory = TemporaryDirectory::create() . '/tree';
    mkdir($directory . '/nested/deeper', 0777, true);
    file_put_contents($directory . '/nested/deeper/file.txt', 'x');
    file_put_contents($directory . '/top.txt', 'y');

    Filesystem::removeDirectory($directory);
    Filesystem::removeDirectory($directory);

    expect(is_dir($directory))->toBeFalse();
});

it('creates a private directory, parents included, and accepts it again, leaving nothing in it', function (): void {
    $directory = TemporaryDirectory::create() . '/nested/private';

    Filesystem::privateDirectory($directory);
    Filesystem::privateDirectory($directory);

    expect(is_dir($directory))->toBeTrue()
        ->and(fileperms($directory) & 0o777)->toBe(0o700)
        ->and(scandir($directory))->toBe(['.', '..']);
});

it('gives the real path of what exists', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/real');
    symlink($directory . '/real', $directory . '/link');

    expect(Filesystem::realPath($directory . '/link/../real/.'))->toBe($directory . '/real')
        ->and(Filesystem::realPath($directory . '/link'))->toBe($directory . '/real');
});

it('fails to give the real path of what does not exist', function (): void {
    expect(fn (): string => Filesystem::realPath('/missing/path'))
        ->toThrow(RuntimeException::class, 'The path /missing/path does not exist.');
});

it('refuses a directory open to other users', function (): void {
    $directory = TemporaryDirectory::create() . '/shared';
    mkdir($directory, 0o755);

    expect(fn () => Filesystem::privateDirectory($directory))
        ->toThrow(RuntimeException::class, "The directory {$directory} is open to other users: chmod 700 on it fixes that.");
});

it('refuses a directory of another user the process can write in, naming both users, telling to chown it, not to chmod it', function (): void {
    $user = Filesystem::processOwner(TemporaryDirectory::create());

    expect(fn () => Filesystem::privateDirectory('/tmp'))
        ->toThrow(RuntimeException::class, "The directory /tmp belongs to uid 0, and sonda runs as uid {$user}: use a directory of your own, or chown it to uid {$user} if it is meant to be that user's.");
})->skip(Filesystem::processOwner(sys_get_temp_dir()) === 0, 'root owns /tmp');

it("refuses, as root, a private directory of another user, naming both users, telling to chown it only if it is meant to be root's", function (): void {
    $directory = TemporaryDirectory::create() . '/of-another-user';
    mkdir($directory, 0o700);
    chown($directory, 1234);

    expect(fn () => Filesystem::privateDirectory($directory))
        ->toThrow(RuntimeException::class, "The directory {$directory} belongs to uid 1234, and sonda runs as uid 0: use a directory of your own, or chown it to uid 0 if it is meant to be that user's.");
})->skip(Filesystem::processOwner(sys_get_temp_dir()) !== 0, 'only root gives a directory away');

it('says why nothing can be created in a private directory of its own, without blaming its owner or its mode', function (): void {
    $directory = TemporaryDirectory::create() . '/read-only';
    mkdir($directory, 0o500);

    try {
        expect(fn () => Filesystem::privateDirectory($directory))
            ->toThrow(RuntimeException::class, "Nothing can be created in the directory {$directory}, which belongs to uid " . fileowner($directory) . ': Permission denied.');
    } finally {
        chmod($directory, 0o700);
    }
})->skip(Filesystem::processOwner(sys_get_temp_dir()) === 0, 'root writes anywhere');

it('fails when the directory cannot be created', function (): void {
    expect(fn () => Filesystem::privateDirectory('/usr/sonda-cannot-create'))
        ->toThrow(RuntimeException::class, 'The directory /usr/sonda-cannot-create could not be created.');
})->skip(Filesystem::processOwner(sys_get_temp_dir()) === 0, 'root creates anywhere');

it('gives the user the process runs as, from a probe it leaves nowhere', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/mine.txt', 'x');
    $user = fileowner($directory . '/mine.txt');
    unlink($directory . '/mine.txt');

    expect(Filesystem::processOwner($directory))->toBe($user)
        ->and(scandir($directory))->toBe(['.', '..']);
});

it('gives the user the process runs as without creating anything, where PHP has posix_geteuid(), before any status file', function (): void {
    $directory = TemporaryDirectory::create();
    $status = $directory . '/status';
    $other = posix_geteuid() + 1;
    file_put_contents($status, "Uid:\t{$other}\t{$other}\t{$other}\t{$other}\n");

    expect(Filesystem::processUser($directory . '/missing'))->toBe(posix_geteuid())
        ->and(Filesystem::processUser($directory . '/missing', static fn (string $function): bool => $function === 'posix_geteuid', $status))->toBe(posix_geteuid())
        ->and(scandir($directory))->toBe(['.', '..', 'status']);
})->skip(! function_exists('posix_geteuid'), 'posix is not installed.');

it('gives the user the process runs as from a file it creates in the temporary directory, without posix_geteuid() or a status file', function (): void {
    $directory = TemporaryDirectory::create();
    $asked = [];
    $exists = static function (string $function) use (&$asked): bool {
        $asked[] = $function;

        return false;
    };

    expect(Filesystem::processUser($directory, $exists, $directory . '/no-status'))->toBe(Filesystem::processOwner($directory))
        ->and($asked)->toBe(['posix_geteuid'])
        ->and(scandir($directory))->toBe(['.', '..'])
        ->and(static fn (): int => Filesystem::processUser($directory . '/missing', static fn (): bool => false, $directory . '/no-status'))
        ->toThrow(RuntimeException::class, "Nothing can be created in the directory {$directory}/missing: No such file or directory.");
});

it('gives the effective user of the status file without posix_geteuid(), creating nothing, even where nothing can be created', function (): void {
    $directory = TemporaryDirectory::create();
    $status = $directory . '/status';
    file_put_contents($status, "Name:\tphp\nUmask:\t0022\nUid:\t1000\t4321\t1000\t1000\nGid:\t1000\t1000\t1000\t1000\n");

    expect(Filesystem::processUser($directory . '/missing', static fn (): bool => false, $status))->toBe(4321)
        ->and(scandir($directory))->toBe(['.', '..', 'status']);
});

it('gives the user the process runs as from its status file in /proc without posix_geteuid(), creating nothing', function (): void {
    $directory = TemporaryDirectory::create();

    expect(Filesystem::processUser($directory . '/missing', static fn (): bool => false))->toBe(Filesystem::processOwner($directory))
        ->and(scandir($directory))->toBe(['.', '..']);
})->skip(! is_readable('/proc/self/status'), 'the system has no /proc');

it('falls back to a file in the temporary directory for a status file of another form', function (): void {
    $directory = TemporaryDirectory::create();
    $status = $directory . '/status';
    // NetBSD's: command, pid, ppid, pgid, sid, tty, flags, start, user and system time, wait channel, euid, ruid and groups.
    file_put_contents($status, "php 4321 1 4321 4321 nodev ctty 1700000000,0 0,0 0,0 nochan 4321 4321 4321,4321\n");

    expect(Filesystem::processUser($directory, static fn (): bool => false, $status))->toBe(Filesystem::processOwner($directory))
        ->and(static fn (): int => Filesystem::processUser($directory . '/missing', static fn (): bool => false, $status))
        ->toThrow(RuntimeException::class, "Nothing can be created in the directory {$directory}/missing: No such file or directory.");
});

it('accepts a directory of the user given, and refuses one of another, naming both, without creating anything', function (): void {
    $directory = TemporaryDirectory::create();
    $owner = (int) fileowner($directory);
    $other = $owner + 1;

    Filesystem::requireOwner($directory, $owner);

    expect(static fn () => Filesystem::requireOwner($directory, $other))
        ->toThrow(RuntimeException::class, "The directory {$directory} belongs to uid {$owner}, and sonda runs as uid {$other}: use a directory of your own, or chown it to uid {$other} if it is meant to be that user's.")
        ->and(scandir($directory))->toBe(['.', '..']);
});

it('fails, with the reason, for a directory the process can write but not enter, without looking elsewhere and without a warning', function (): void {
    $directory = TemporaryDirectory::create() . '/write-only';
    mkdir($directory, 0o200);
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    $displayed = (string) ini_get('display_errors');
    ini_set('display_errors', '0');
    error_clear_last();

    try {
        expect(static fn (): int => Filesystem::processOwner($directory))
            ->toThrow(RuntimeException::class, "Nothing can be created in the directory {$directory}, which belongs to uid " . fileowner($directory) . ': Permission denied.');
    } finally {
        restore_error_handler();
        ini_set('display_errors', $displayed);
        chmod($directory, 0o700);
    }

    expect($warnings)->toBe([])
        ->and(error_get_last())->toBeNull()
        ->and(scandir($directory))->toBe(['.', '..']);
})->skip(Filesystem::processOwner(sys_get_temp_dir()) === 0, 'root enters anything');

it('names the owner of a directory of another user where nothing can be created', function (): void {
    expect(static fn (): int => Filesystem::processOwner('/usr'))
        ->toThrow(RuntimeException::class, 'Nothing can be created in the directory /usr, which belongs to uid 0: ');
})->skip(Filesystem::processOwner(sys_get_temp_dir()) === 0, 'root writes anywhere');

it('names no owner of a directory that is not there', function (): void {
    $directory = TemporaryDirectory::create() . '/missing';

    expect(static fn (): int => Filesystem::processOwner($directory))
        ->toThrow(RuntimeException::class, "Nothing can be created in the directory {$directory}: No such file or directory.");
});

it('refuses a directory other users can enter', function (): void {
    $directory = TemporaryDirectory::create() . '/enterable';
    mkdir($directory, 0o701);

    expect(fn () => Filesystem::privateDirectory($directory))
        ->toThrow(RuntimeException::class, "The directory {$directory} is open to other users: chmod 700 on it fixes that.");
});

it('creates a directory with its parents, and leaves an existing one as it is', function (): void {
    $root = TemporaryDirectory::create();
    mkdir($root . '/shared', 0o755);

    Filesystem::ensureDirectory($root . '/nested/deeper');
    Filesystem::ensureDirectory($root . '/shared');

    expect(is_dir($root . '/nested/deeper'))->toBeTrue()
        ->and(fileperms($root . '/nested/deeper') & 0o777)->toBe(0o700)
        ->and(fileperms($root . '/shared') & 0o777)->toBe(0o755);
});

it('tells whether a directory is there, made with its parents when it was missing', function (): void {
    $root = TemporaryDirectory::create();
    file_put_contents($root . '/a-file', 'x');
    error_clear_last();

    expect(Filesystem::madeDirectory($root . '/nested/deeper'))->toBeTrue()
        ->and(is_dir($root . '/nested/deeper'))->toBeTrue()
        ->and(Filesystem::madeDirectory($root . '/nested/deeper'))->toBeTrue()
        ->and(Filesystem::madeDirectory($root . '/a-file/below'))->toBeFalse()
        ->and(error_get_last())->toBeNull();
});

it('fails when a directory cannot be ensured, without letting the warning through', function (): void {
    error_clear_last();

    expect(fn () => Filesystem::ensureDirectory('/usr/sonda-cannot-ensure'))
        ->toThrow(RuntimeException::class, 'The directory /usr/sonda-cannot-ensure could not be created.')
        ->and(error_get_last())->toBeNull();
})->skip(Filesystem::processOwner(sys_get_temp_dir()) === 0, 'root creates anywhere');

it('makes a path absolute under a base, leaving an absolute one as it is', function (string $path, string $absolute): void {
    expect(Filesystem::absolute($path, '/project'))->toBe($absolute);
})->with([
    'absolute' => ['/elsewhere/file.php', '/elsewhere/file.php'],
    'relative' => ['tests/Unit', '/project/tests/Unit'],
    'from the base' => ['./tests/Unit', '/project/tests/Unit'],
    'hidden' => ['.cache/tests.map', '/project/.cache/tests.map'],
    'up from the base' => ['../shared', '/project/../shared'],
]);

it('gives a path relative to the root, and keeps one outside the root as it is', function (): void {
    expect(Filesystem::relative('/project/app/A.php', '/project'))->toBe('app/A.php')
        ->and(Filesystem::relative('/project/app/A.php', '/project/'))->toBe('app/A.php')
        ->and(Filesystem::relative('/projects/A.php', '/project'))->toBe('/projects/A.php')
        ->and(Filesystem::relative('/elsewhere/A.php', '/project'))->toBe('/elsewhere/A.php');
});

it('writes a file whole, replacing the one in place, and leaves nothing else behind', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/map.ser', 'old');

    Filesystem::writeAtomically($directory . '/map.ser', 'new');

    expect(file_get_contents($directory . '/map.ser'))->toBe('new')
        ->and(fileperms($directory . '/map.ser') & 0o777)->toBe(0o600)
        ->and(scandir($directory))->toBe(['.', '..', 'map.ser']);
});

it('writes a file with the permissions asked for', function (): void {
    $path = TemporaryDirectory::create() . '/launcher';

    Filesystem::writeAtomically($path, "#!/bin/sh\n", 0o700);

    expect(fileperms($path) & 0o777)->toBe(0o700)
        ->and(file_get_contents($path))->toBe("#!/bin/sh\n");
});

/**
 * PHP's own `file://` wrapper behind one that takes only the first bytes of a write and none after,
 * as a full disk does.
 */
final class FullDiskFileWrapper extends PassThroughFileWrapper
{
    private const int ROOM = 16;

    private bool $full = false;

    public static function install(): void
    {
        self::register();
    }

    public function stream_open(string $path, string $mode): bool
    {
        $this->handle = self::natively(static fn (): mixed => fopen($path, $mode));

        return true;
    }

    public function stream_write(string $data): int
    {
        if ($this->full) {
            return 0;
        }

        $this->full = true;

        return (int) fwrite($this->handle, substr($data, 0, self::ROOM));
    }

    public function unlink(string $path): bool
    {
        return self::natively(static fn (): bool => unlink($path));
    }
}

it('leaves no cut file in place when the disk takes only part of it', function (): void {
    $directory = TemporaryDirectory::create();
    file_put_contents($directory . '/map.ser', 'old');
    // The warnings of the short write would reach PHP's own log: the exception alone tells.
    $log = TemporaryDirectory::create() . '/errors.log';
    $logging = ini_set('log_errors', '1');
    $logFile = ini_set('error_log', $log);
    $reporting = error_reporting(E_ALL);
    $failure = null;
    // Under the wrapper nothing can be autoloaded: it only writes.
    class_exists(Filesystem::class);
    FullDiskFileWrapper::install();

    try {
        Filesystem::writeAtomically($directory . '/map.ser', str_repeat('new', 100));
    } catch (RuntimeException $runtimeException) {
        $failure = $runtimeException->getMessage();
    } finally {
        FullDiskFileWrapper::remove();
        error_reporting($reporting);
        ini_set('error_log', (string) $logFile);
        ini_set('log_errors', (string) $logging);
    }

    expect($failure)->toBe("The file {$directory}/map.ser could not be written whole: the disk may be full.")
        ->and(file_get_contents($directory . '/map.ser'))->toBe('old')
        ->and(scandir($directory))->toBe(['.', '..', 'map.ser'])
        ->and(file_exists($log))->toBeFalse();
});

it('refuses to write over a directory, leaving no temporary file behind and no warning', function (): void {
    $directory = TemporaryDirectory::create();
    mkdir($directory . '/report.json');
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    $displayed = (string) ini_get('display_errors');
    ini_set('display_errors', '0');
    error_clear_last();

    try {
        expect(static fn () => Filesystem::writeAtomically($directory . '/report.json', '{}'))
            ->toThrow(RuntimeException::class, "The file {$directory}/report.json could not be put in place: is it a directory?");
    } finally {
        restore_error_handler();
        ini_set('display_errors', $displayed);
    }

    expect($warnings)->toBe([])
        ->and(error_get_last())->toBeNull()
        ->and(scandir($directory))->toBe(['.', '..', 'report.json'])
        ->and(is_dir($directory . '/report.json'))->toBeTrue();
});

it('refuses to write where the directory cannot be written, instead of falling back to the temporary one', function (): void {
    $directory = TemporaryDirectory::create();
    chmod($directory, 0o500);

    try {
        expect(static fn () => Filesystem::writeAtomically($directory . '/map.ser', 'new'))
            ->toThrow(RuntimeException::class, "The directory {$directory} is not writable.");
    } finally {
        chmod($directory, 0o700);
    }

    expect(scandir($directory))->toBe(['.', '..']);
})->skip(Filesystem::processOwner(sys_get_temp_dir()) === 0, 'root writes anywhere');

it('removes a link to a directory as a link, leaving the directory it points to', function (): void {
    $outside = TemporaryDirectory::create();
    file_put_contents($outside . '/kept.txt', 'kept');
    $directory = TemporaryDirectory::create() . '/removed';
    mkdir($directory);
    symlink($outside, $directory . '/link');

    Filesystem::removeDirectory($directory);

    expect(file_exists($directory))->toBeFalse()
        ->and(file_get_contents($outside . '/kept.txt'))->toBe('kept');
});
