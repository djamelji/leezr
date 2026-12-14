<?php

namespace App\Core\Workforce\Dsn\Gateway;

/**
 * M-D.1 — the DSN certainly did NOT leave Leezr (no connection could be opened, authentication failed before the deposit).
 * The ONLY failure a submission may retry : anything else may have reached the organisation.
 */
class DsnNotTransmittedException extends \RuntimeException {}
