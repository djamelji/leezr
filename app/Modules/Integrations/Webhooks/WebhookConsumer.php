<?php

namespace App\Modules\Integrations\Webhooks;

use App\Core\Live\DomainEvent;
use App\Core\Live\LiveConsumer;

/** ADR-871 — the bus consumer of outgoing webhooks (registered in LiveDispatcher next to the broadcaster). */
class WebhookConsumer implements LiveConsumer
{
    public function key(): string
    {
        return 'webhooks';
    }

    public function handle(DomainEvent $event): void
    {
        if (! isset(WebhookEvents::CATALOG[$event->type])) {
            return;
        }
        app(WebhookService::class)->enqueue($event);
    }
}
