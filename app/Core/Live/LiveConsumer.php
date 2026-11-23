<?php

namespace App\Core\Live;

/** ADR-868 — a consumer of the domain event bus. Must be idempotent (the dispatcher records each consumption once). */
interface LiveConsumer
{
    public function key(): string;

    public function handle(DomainEvent $event): void;
}
