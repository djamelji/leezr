<?php

namespace App\Core\Storage;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * ADR-963 — a blockable deposit would exceed the plan's storage quota (reservations in progress included). Rendered
 * as a 422 on the `file` field, with the figures the screen needs (no document content).
 */
class StorageQuotaExceeded extends RuntimeException
{
    public function __construct(public readonly array $storage)
    {
        parent::__construct(__('storage.quota_exceeded'));
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'errors' => ['file' => [$this->getMessage()]],
            'code' => 'storage.quota_exceeded',
            'storage' => array_intersect_key($this->storage, array_flip(['used_bytes', 'reserved_bytes', 'limit_bytes', 'remaining_bytes', 'used_display', 'limit_display', 'percentage'])),
        ], 422);
    }
}
