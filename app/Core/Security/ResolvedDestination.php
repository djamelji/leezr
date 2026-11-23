<?php

namespace App\Core\Security;

/**
 * ADR-866 — a destination validated by OutboundUrlGuard, with the PINNED address to connect to.
 */
final class ResolvedDestination
{
    public function __construct(
        public readonly string $scheme,
        public readonly string $host,
        public readonly int $port,
        public readonly string $ip,
        public readonly string $url,
    ) {}

    /** cURL CURLOPT_RESOLVE entry: connect to the validated address only (no second lookup, no rebinding). */
    public function curlResolve(): string
    {
        $ip = str_contains($this->ip, ':') ? '['.$this->ip.']' : $this->ip;

        return "{$this->host}:{$this->port}:{$ip}";
    }
}
