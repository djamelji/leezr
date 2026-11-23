<?php

namespace App\Core\Security;

/**
 * ADR-866 — a server-side outbound destination was refused. The message is user-facing and never reveals the
 * internal DNS resolution.
 */
final class BlockedDestinationException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
