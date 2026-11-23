<?php

namespace App\Core\Live;

/**
 * ADR-868 — optimistic versioning of a collaborative aggregate: `lock_version` is incremented on every update (in
 * the same transaction) and `assertVersion()` refuses a write made from a stale read (409, nothing overwritten).
 */
trait HasLockVersion
{
    public static function bootHasLockVersion(): void
    {
        static::updating(function ($model) {
            if (! $model->isDirty('lock_version')) {
                $model->lock_version = (int) $model->getOriginal('lock_version') + 1;
            }
        });
    }

    /** @param  array  $incoming  fields the client wants to change (used to report what differs) */
    public function assertVersion(?int $expected, array $incoming = []): void
    {
        if ($expected === null) {
            return; // transition period: callers that do not send a version are journaled, not blocked
        }
        // tenant-safe re-read under lock: same company as the instance being written
        $fresh = static::withoutGlobalScopes()->where($this->getKeyName(), $this->getKey())->where('company_id', $this->getAttribute('company_id'))->lockForUpdate()->first();
        if ($fresh && (int) $fresh->lock_version !== $expected) {
            throw new StaleVersionException($fresh, $expected, array_intersect_key($fresh->getAttributes(), $incoming));
        }
    }
}
