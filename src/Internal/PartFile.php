<?php

declare(strict_types=1);

namespace EmailValidation\Internal;

/**
 * `bulk->download()`'s own partial file, `<path>.<job id>.<shape>.part`, opened without ever writing through a link.
 *
 * Anything but a regular file at its name (a symbolic link, a directory, a FIFO) is refused before any request, and
 * nothing it points to is read, written or created. Only a part this user owns with no other name (one hard link) is
 * continued; any other file there is replaced, never appended to. A new part is created by this call alone (`x` mode:
 * `O_CREAT | O_EXCL`, which never follows a link) and readable only by its owner (`0600`); a continued part from an
 * older version is set to `0600`. Every later step checks it is still that same file (device and inode).
 *
 * PHP has no `O_NOFOLLOW` and no `fchmod()`: a part is continued by opening its name without creating anything (`r+`)
 * and checking with `fstat()` that the handle is the very file checked before (a regular file, same device and inode,
 * one name, same length) before any byte is written; a mode is set by name and then checked on the open handle. On
 * Windows (no POSIX owners or permission bits) the exclusive create and the same-file checks stand, as far as PHP
 * reports a file's device and inode there; its link count is not relied on.
 *
 * @internal used by {@see \EmailValidation\BulkJobs::download()}
 */
final class PartFile
{
    private const REPLACED = 'The partial download file was replaced during the download.';

    /** This process's user id, read once (null until then). */
    private static ?int $user = null;

    /**
     * The part's own `lstat()` (a link is never followed), or null when there is none. Anything but a regular file
     * there is a `\RuntimeException`: it is never written through or replaced.
     *
     * @return array{dev: int, ino: int, size: int, nlink: int, uid: int, mode: int}|null
     */
    public static function found(string $name): ?array
    {
        clearstatcache(true, $name);
        $st = @lstat($name);
        if ($st === false) {
            return null;
        }
        if (!self::regular($st['mode'])) {
            throw new \RuntimeException('The partial download file is not a regular file: remove it.');
        }

        return self::shape($st);
    }

    /**
     * Whether a part found by {@see found()} may be continued: one name only, and (POSIX) owned by this user.
     *
     * @param array{dev: int, ino: int, size: int, nlink: int, uid: int, mode: int} $found
     */
    public static function continuable(array $found): bool
    {
        if (self::windows()) {
            return true;
        }

        return $found['nlink'] === 1 && $found['uid'] === self::user();
    }

    /**
     * The part checked by {@see found()}, opened to continue it: by its name without creating anything, then checked to
     * be that very file before it is returned (positioned at its end). A part from an older version is set to `0600`.
     *
     * @param array{dev: int, ino: int, size: int, nlink: int, uid: int, mode: int} $found
     *
     * @return array{0: resource, 1: array{int, int}} the handle and the file's device and inode
     */
    public static function append(string $name, array $found)
    {
        $out = @fopen($name, 'r+b'); // never creates: a name that went away is an error, not a new file
        if ($out === false) {
            throw new \RuntimeException('The download file could not be opened for writing.');
        }
        try {
            $ident = [$found['dev'], $found['ino']];
            $st = self::opened($out, $ident);
            if ($st['size'] !== $found['size']) {
                throw new \RuntimeException(self::REPLACED);
            }
            if (!self::windows() && ($st['mode'] & 0777) !== 0600) {
                self::restrict($name, $out, $ident);
            }
            if (fseek($out, 0, SEEK_END) !== 0) {
                throw new \RuntimeException('The download file could not be opened for writing.');
            }

            return [$out, $ident];
        } catch (\Throwable $e) {
            fclose($out);
            throw $e;
        }
    }

    /**
     * A new part of this call's own, readable by its owner only: whatever sits at the name is removed first (a link
     * itself, never what it points to), and the exclusive create fails rather than open a name that came back.
     *
     * @return array{0: resource, 1: array{int, int}} the handle and the file's device and inode
     */
    public static function create(string $name)
    {
        clearstatcache(true, $name);
        if (@lstat($name) !== false && !@unlink($name)) {
            throw new \RuntimeException('The download file could not be opened for writing.');
        }
        $windows = self::windows();
        $mask = $windows ? null : umask(0077);
        try {
            $out = @fopen($name, 'xb');
        } finally {
            if ($mask !== null) {
                umask($mask);
            }
        }
        if ($out === false) {
            throw new \RuntimeException('The download file could not be opened for writing.');
        }
        try {
            $st = fstat($out);
            if ($st === false || !self::regular($st['mode'])) {
                throw new \RuntimeException(self::REPLACED);
            }
            $ident = [(int) $st['dev'], (int) $st['ino']];
            if (!$windows && ($st['mode'] & 0077) !== 0) { // a umask that did not apply (a threaded server)
                self::restrict($name, $out, $ident);
            }

            return [$out, $ident];
        } catch (\Throwable $e) {
            fclose($out);
            throw $e;
        }
    }

    /**
     * The part, still the file this call wrote or checked (never a link): its length, else a `\RuntimeException`.
     *
     * @param array{int, int} $ident
     */
    public static function check(string $name, array $ident): int
    {
        $size = self::sizeOf($name, $ident);
        if ($size === null) {
            throw new \RuntimeException(self::REPLACED);
        }

        return $size;
    }

    /**
     * The part's length while it is still the file this call wrote or checked, else null (nothing there, or anything
     * else).
     *
     * @param array{int, int} $ident
     */
    public static function sizeOf(string $name, array $ident): ?int
    {
        clearstatcache(true, $name);
        $st = @lstat($name);
        if ($st === false || !self::same(self::shape($st), $ident)) {
            return null;
        }

        return (int) $st['size'];
    }

    /**
     * The open handle's `fstat()`, when it is the file `ident` names (a regular file with one name); else a
     * `\RuntimeException`.
     *
     * @param resource        $out
     * @param array{int, int} $ident
     *
     * @return array{dev: int, ino: int, size: int, nlink: int, uid: int, mode: int}
     */
    private static function opened($out, array $ident): array
    {
        $st = fstat($out);
        if ($st === false || !self::same(self::shape($st), $ident)) {
            throw new \RuntimeException(self::REPLACED);
        }

        return self::shape($st);
    }

    /**
     * Sets the open part's mode to `0600`. PHP has no `fchmod()`: the name is changed, and the open handle must show
     * the new mode (else the name no longer leads to this file).
     *
     * @param resource        $out
     * @param array{int, int} $ident
     */
    private static function restrict(string $name, $out, array $ident): void
    {
        self::check($name, $ident);
        if (!@chmod($name, 0600) || (self::opened($out, $ident)['mode'] & 0777) !== 0600) {
            throw new \RuntimeException('The download file\'s permissions could not be set.');
        }
    }

    /**
     * @param array{dev: int, ino: int, size: int, nlink: int, uid: int, mode: int} $st
     * @param array{int, int}                                                     $ident
     */
    private static function same(array $st, array $ident): bool
    {
        return self::regular($st['mode']) && $st['dev'] === $ident[0] && $st['ino'] === $ident[1]
            && (self::windows() || $st['nlink'] === 1);
    }

    /**
     * @param array<int|string, int> $st
     *
     * @return array{dev: int, ino: int, size: int, nlink: int, uid: int, mode: int}
     */
    private static function shape(array $st): array
    {
        return [
            'dev' => (int) $st['dev'],
            'ino' => (int) $st['ino'],
            'size' => (int) $st['size'],
            'nlink' => (int) $st['nlink'],
            'uid' => (int) $st['uid'],
            'mode' => (int) $st['mode'],
        ];
    }

    private static function regular(int $mode): bool
    {
        return ($mode & 0170000) === 0100000;
    }

    private static function windows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    /** This process's effective user id: posix_geteuid(), else the user id of a new temporary file; -1 when neither. */
    private static function user(): int
    {
        if (self::$user === null) {
            $user = -1;
            if (function_exists('posix_geteuid')) {
                $user = posix_geteuid();
            } else {
                $probe = tmpfile();
                if ($probe !== false) {
                    $st = fstat($probe);
                    fclose($probe);
                    $user = $st === false ? -1 : (int) $st['uid'];
                }
            }
            self::$user = $user;
        }

        return self::$user;
    }
}
