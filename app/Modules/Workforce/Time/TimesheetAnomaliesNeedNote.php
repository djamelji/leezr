<?php

namespace App\Modules\Workforce\Time;

/**
 * CORR #8 → ADR-912 (U4) — a sheet with error-level anomalies is approved only with a note (an explicit
 * acknowledgement) : the batch approval never writes one, so such a sheet stays to be decided one by one.
 */
class TimesheetAnomaliesNeedNote extends \DomainException {}
