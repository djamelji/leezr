<?php

namespace App\Core\DataExtract;

/** ADR-974.2 — the attempt no longer holds its build (taken, reconciled, revoked, expired) : it stops, publishes nothing, removes only its own files. */
class LeaseLost extends \RuntimeException {}
