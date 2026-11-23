<?php

namespace App\Modules\Workforce\Planning\Swaps;

/** ADR-869 — a business rule refused the swap operation (422, readable message). */
class SwapException extends \DomainException {}
