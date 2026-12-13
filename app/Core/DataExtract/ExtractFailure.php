<?php

namespace App\Core\DataExtract;

/**
 * ADR-974.5 (P1c-5.6) — what a failure of an extraction attempt IS, as a stable code, and whether a new attempt may
 * succeed (temporary) or would fail the same way (definitive). Explicit, never inferred from a translated message :
 * whatever is not PROVEN temporary is definitive.
 */
final class ExtractFailure
{
    /** MySQL client errors of a lost / unreachable server (CR_CONNECTION_ERROR, CR_CONN_HOST_ERROR, CR_SERVER_GONE_ERROR, CR_SERVER_LOST) */
    private const MYSQL_LOST = [2002, 2003, 2006, 2013];

    /** @return array{code: string, temporary: bool} */
    public static function classify(\Throwable $e): array
    {
        return match (true) {
            $e instanceof LeaseDeadline => ['code' => 'deadline', 'temporary' => false], // the same extraction would exceed it again
            $e instanceof ExtractLimitExceeded => ['code' => $e->limit, 'temporary' => $e->limit === 'insufficient_disk'],
            $e instanceof ExtractLockUnavailable => ['code' => 'lock_unavailable', 'temporary' => false], // configuration
            $e instanceof ExtractArchiveFailure => self::archive(),
            self::lostConnection($e) => ['code' => 'db_connection', 'temporary' => true],
            $e instanceof AllDatasetsFailed => ['code' => 'all_datasets_failed', 'temporary' => false],
            default => ['code' => 'generation_failed', 'temporary' => false],
        };
    }

    /**
     * A write / ZIP failure is temporary only when its transient cause is SHOWN : the export disk or the temporary
     * directory is (now) short of space. Otherwise (permissions, a broken file system…) it is definitive.
     */
    private static function archive(): array
    {
        try {
            ExtractCapacity::assert(storage_path('app'), 0);
        } catch (ExtractLimitExceeded) {
            return ['code' => 'insufficient_disk', 'temporary' => true];
        }

        return ['code' => 'archive_failure', 'temporary' => false];
    }

    /** a lost connection, from the driver's own codes (SQLSTATE class 08, MySQL client error numbers) — never from a message */
    public static function lostConnection(\Throwable $e): bool
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof \PDOException) {
                $info = $x->errorInfo ?? null;
                $state = (string) ($info[0] ?? $x->getCode());
                if (str_starts_with($state, '08') || in_array((int) ($info[1] ?? 0), self::MYSQL_LOST, true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
