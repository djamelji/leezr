<?php

namespace App\Core\Billing;

/** Billing Lot 6a-bis — a paid first period the company cannot pay (no deferral, no covering wallet) : nothing activated. */
final class FirstPeriodRefused extends \RuntimeException
{
    public function __construct(public readonly array $decision)
    {
        parent::__construct('First period refused: '.($decision['reason'] ?? 'unknown'));
    }
}
