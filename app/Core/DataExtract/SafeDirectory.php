<?php

namespace App\Core\DataExtract;

/**
 * ADR-974.6 (P1c-5.7) — the ONLY way the cleanup removes files : one directory, ONE level, whose every entry is a regular
 * file with an expected name. Never a recursive deletion, never a path taken as is from a database column :
 *  - the root is canonical (realpath) and every component under it is checked (lstat) : a real directory, never a link ;
 *  - the relative path is validated by the caller (exact pattern) and may not contain « . », « .. » or empty components ;
 *  - each entry is examined without following links (lstat) : a link, a sub-directory, a special file or an unexpected name
 *    makes the directory « unsafe » — it is kept, whole, and reported (when in doubt : keep) ;
 *  - removal re-checks each file (still a regular file, same inode) right before unlinking it, then removes the directory.
 */
final class SafeDirectory
{
    /**
     * @param  list<string>  $allowed  regexes for the expected file names
     * @return array{state: 'absent'|'ok'|'unsafe', reason: ?string, files: array<string, array{ino: int, bytes: int}>, bytes: int, mtime: ?int}
     */
    public static function inspect(string $root, string $relative, array $allowed): array
    {
        $out = ['state' => 'unsafe', 'reason' => null, 'files' => [], 'bytes' => 0, 'mtime' => null];
        $real = realpath($root);
        if ($real === false || ! is_dir($real)) {
            return ['reason' => 'root_missing'] + $out;
        }
        $parts = explode('/', $relative);
        foreach ($parts as $p) {
            if ($p === '' || $p === '.' || $p === '..' || str_contains($p, "\0")) {
                return ['reason' => 'path_invalid'] + $out;
            }
        }
        $dir = $real;
        foreach ($parts as $p) {
            $dir .= '/'.$p;
            $st = @lstat($dir);
            if ($st === false) {
                return ['state' => 'absent'] + $out;
            }
            if (($st['mode'] & 0170000) === 0120000) {
                return ['reason' => 'symlink'] + $out;
            }
            if (($st['mode'] & 0170000) !== 0040000) {
                return ['reason' => 'not_a_directory'] + $out;
            }
        }
        if (realpath($dir) !== $dir) {
            return ['reason' => 'path_not_canonical'] + $out;
        }
        $names = @scandir($dir);
        if ($names === false) {
            return ['reason' => 'unreadable'] + $out;
        }
        $files = [];
        $bytes = 0;
        foreach ($names as $n) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            $st = @lstat($dir.'/'.$n);
            if ($st === false) {
                continue; // gone meanwhile
            }
            $type = $st['mode'] & 0170000;
            if ($type === 0120000) {
                return ['reason' => 'symlink'] + $out;
            }
            if ($type === 0040000) {
                return ['reason' => 'unexpected_directory'] + $out;
            }
            if ($type !== 0100000) {
                return ['reason' => 'special_file'] + $out;
            }
            if (! self::expected($n, $allowed)) {
                return ['reason' => 'unexpected_file'] + $out;
            }
            $files[$n] = ['ino' => (int) $st['ino'], 'bytes' => (int) $st['size']];
            $bytes += (int) $st['size'];
        }

        return ['state' => 'ok', 'reason' => null, 'files' => $files, 'bytes' => $bytes, 'mtime' => (int) (lstat($dir)['mtime'] ?? 0)];
    }

    /**
     * Removes what inspect() found (nothing else), then the directory. A file that changed meanwhile stops everything
     * (kept). @return array{removed: bool, bytes: int, reason: ?string}
     */
    public static function remove(string $root, string $relative, array $inspected): array
    {
        $dir = realpath($root).'/'.$relative;
        $bytes = 0;
        foreach ($inspected['files'] as $name => $f) {
            $path = $dir.'/'.$name;
            $st = @lstat($path);
            if ($st === false) {
                continue; // already gone (a previous pass, interrupted)
            }
            if (($st['mode'] & 0170000) !== 0100000 || (int) $st['ino'] !== $f['ino']) {
                return ['removed' => false, 'bytes' => $bytes, 'reason' => 'changed'];
            }
            if (! @unlink($path) && file_exists($path)) {
                return ['removed' => false, 'bytes' => $bytes, 'reason' => 'unlink_failed'];
            }
            $bytes += (int) $st['size'];
        }
        if (! @rmdir($dir) && is_dir($dir)) {
            return ['removed' => false, 'bytes' => $bytes, 'reason' => 'rmdir_failed']; // a file appeared : the next pass re-inspects
        }

        return ['removed' => true, 'bytes' => $bytes, 'reason' => null];
    }

    private static function expected(string $name, array $allowed): bool
    {
        foreach ($allowed as $re) {
            if (preg_match($re, $name)) {
                return true;
            }
        }

        return false;
    }
}
