<?php

namespace App\Core\Workforce\Dsn;

/** ADR-981 — the declaration was already replaced (a replay, or a concurrent request that won the lock) */
final class DsnAlreadySupersededException extends \DomainException
{
    public function __construct(public readonly int $declarationId, public readonly int $successorId)
    {
        parent::__construct(__('workforce_errors.dsn_already_superseded', ['p1' => $declarationId, 'p2' => $successorId]));
    }
}
