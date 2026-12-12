<?php

namespace App\Modules\Core\DataExport;

/** P1b-7 (ADR-966.8) — the export was revoked (or otherwise left « running ») while it was being built : nothing is delivered. */
final class ExportWithdrawn extends \RuntimeException {}
