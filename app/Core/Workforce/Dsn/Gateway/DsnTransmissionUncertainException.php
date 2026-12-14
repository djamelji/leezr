<?php

namespace App\Core\Workforce\Dsn\Gateway;

/**
 * M-D.1 — the DSN may have reached the organisation but no conclusive answer came back (timeout after sending, server
 * error, answer without a flow reference). Never retried : a second deposit could be a double filing. The declaration is
 * marked « transmission_uncertain » and its run blocked (ADR-981) until its outcome is established.
 * Leezr does not claim an external idempotency the remote protocol does not provide.
 */
class DsnTransmissionUncertainException extends \RuntimeException {}
