<?php

namespace App\Core\DataExtract;

/** ADR-974.4 — an absolute limit (volumes, total size, disk capacity) is reached : the build fails explicitly, never truncated. */
class ExtractLimitExceeded extends ExtractArchiveFailure
{
    public function __construct(public readonly string $limit)
    {
        parent::__construct("extract limit reached : $limit");
    }
}
