<?php

namespace App\Console\Commands;

use App\Modules\Integrations\Webhooks\WebhookService;
use Illuminate\Console\Command;

/** ADR-871 — retries due webhook deliveries (backoff 1, 5, 15, 60 min, 6 h; then dead letter). */
class IntegrationsDeliverWebhooksCommand extends Command
{
    protected $signature = 'integrations:deliver-webhooks';

    protected $description = 'Retry due outgoing webhook deliveries';

    public function handle(WebhookService $webhooks): int
    {
        $this->info('retried '.$webhooks->retryDue());

        return self::SUCCESS;
    }
}
