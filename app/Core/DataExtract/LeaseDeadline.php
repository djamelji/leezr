<?php

namespace App\Core\DataExtract;

/** ADR-974.2 — the attempt reached its own deadline (before the worker timeout) : it declares its own failure with its token. */
class LeaseDeadline extends \RuntimeException {}
