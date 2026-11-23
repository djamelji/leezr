<?php

namespace App\Core\Live;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-868 — optimistic concurrency: the client wrote from a version that is no longer current. Rendered as 409 with
 * the current version and the fields that differ, so the UI can explain the conflict instead of overwriting.
 */
final class StaleVersionException extends \RuntimeException
{
    public function __construct(public readonly Model $current, public readonly int $expected, public readonly array $diff = [])
    {
        parent::__construct(__('live.stale'));
    }

    public function render()
    {
        return response()->json([
            'message' => $this->getMessage(), 'conflict' => true,
            'resource' => ['type' => class_basename($this->current), 'id' => $this->current->getKey()],
            'expected_version' => $this->expected, 'current_version' => (int) $this->current->getAttribute('lock_version'),
            'changed_fields' => array_keys($this->diff), 'updated_at' => $this->current->getAttribute('updated_at')?->toIso8601String(),
        ], 409);
    }
}
