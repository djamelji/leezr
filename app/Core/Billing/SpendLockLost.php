<?php

namespace App\Core\Billing;

/** Billing Lot 6a — the connection no longer holds the company's spend lock : nothing is written (rolled back). */
class SpendLockLost extends \RuntimeException {}
