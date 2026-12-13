<?php

namespace App\Core\DataExtract;

/** ADR-974.5 — no dataset could be produced : nothing to deliver (definitive : a common transient cause is not proven). */
class AllDatasetsFailed extends \RuntimeException {}
