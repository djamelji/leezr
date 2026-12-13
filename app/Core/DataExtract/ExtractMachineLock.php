<?php

namespace App\Core\DataExtract;

/**
 * ADR-974.4 (P1c-5.5) — at most ONE company-data generation at a time on this machine, whatever the environment (DEV and
 * PROD on one VPS share the physical disk, not their databases nor their Redis prefixes) : a non-blocking flock on a
 * lock file shared by every environment of the machine (company_lifecycle.export.machine_lock, outside any release
 * directory, stable across deployments and rollbacks).
 *
 * - the file is NEVER deleted (deleting / recreating it would let two processes lock two different inodes) ;
 * - the descriptor is held from before the claim to the end of the attempt (publication or cleanup) ; the kernel
 *   releases it when the descriptor is closed — including when the process dies ;
 * - a lock HELD by another generation (null) is distinct from a lock that cannot be used (ExtractLockUnavailable : a
 *   configuration error — never continued silently without protection) ;
 * - a LOCAL lock : not a distributed lock (one machine, a local file system ; not over NFS between hosts).
 */
final class ExtractMachineLock
{
    /** @param resource $fd */
    private function __construct(private $fd, public readonly string $path) {}

    public static function path(): string
    {
        return (string) (config('company_lifecycle.export.machine_lock') ?: storage_path('app/locks/company-export-generation.lock'));
    }

    /** the lock, or null when another generation holds it. @throws ExtractLockUnavailable */
    public static function tryAcquire(?string $path = null): ?self
    {
        $path ??= self::path();
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
            throw new ExtractLockUnavailable('lock directory cannot be created');
        }
        $fd = @fopen($path, 'c'); // created if absent, never truncated, never deleted
        if ($fd === false) {
            throw new ExtractLockUnavailable('lock file cannot be opened');
        }
        if (@fileowner($path) === getmyuid()) {
            @chmod($path, 0660); // the processes of the machine's environments (same user / group) only
        }
        $wouldBlock = 0;
        if (! flock($fd, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($fd);
            if ($wouldBlock) {
                return null; // busy : another generation runs
            }
            throw new ExtractLockUnavailable('lock cannot be taken');
        }

        return new self($fd, $path);
    }

    public function release(): void
    {
        if (is_resource($this->fd)) {
            flock($this->fd, LOCK_UN);
            fclose($this->fd);
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
