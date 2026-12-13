<?php

namespace App\Core\Devices;

/**
 * LC-2/LC-3 (owner's UX correction) — the change extends what a device may read (another application, an added
 * capability) and no fresh second factor was verified for it. Withdrawals and display arrangements never raise it.
 */
final class FreshFactorRequired extends \DomainException
{
    public function __construct()
    {
        parent::__construct('A fresh second factor is required to extend what this device may read.');
    }
}
