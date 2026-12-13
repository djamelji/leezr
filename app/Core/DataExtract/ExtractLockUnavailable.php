<?php

namespace App\Core\DataExtract;

/** ADR-974.4 — the machine lock cannot be used (configuration, permissions) : distinct from a lock held by another generation. */
class ExtractLockUnavailable extends \RuntimeException {}
