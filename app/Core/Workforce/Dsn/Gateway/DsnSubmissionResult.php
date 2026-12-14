<?php

namespace App\Core\Workforce\Dsn\Gateway;

/**
 * Result of a DSN gateway submission attempt.
 *
 * Sprint 6.5 — ADR-523
 */
readonly class DsnSubmissionResult
{
    public function __construct(
        public bool $success,
        public ?string $reference,
        public ?string $error = null,
        public array $rawResponse = [],
        public bool $uncertain = false, // M-D.1 : sent perhaps, no conclusive answer — never retried
    ) {}

    public static function success(string $reference, array $rawResponse = []): self
    {
        return new self(
            success: true,
            reference: $reference,
            rawResponse: $rawResponse,
        );
    }

    /** M-D.1 — the organisation may have received it ; no reference is invented */
    public static function uncertain(string $reason, array $rawResponse = []): self
    {
        return new self(success: false, reference: null, error: $reason, rawResponse: $rawResponse, uncertain: true);
    }

    public static function failure(string $error, array $rawResponse = []): self
    {
        return new self(
            success: false,
            reference: null,
            error: $error,
            rawResponse: $rawResponse,
        );
    }
}
