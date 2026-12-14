<?php

namespace App\Modules\Integrations\Webhooks;

use App\Core\Audit\AuditLogger;
use App\Core\Automation\WorkflowWebhookSecrets;
use App\Core\Live\DomainEvent;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Security\BlockedDestinationException;
use App\Core\Security\OutboundUrlGuard;
use App\Modules\Integrations\Api\ApiScopes;
use App\Modules\Integrations\Api\PublicId;
use App\Modules\Integrations\Models\WebhookDelivery;
use App\Modules\Integrations\Models\WebhookSubscription;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * ADR-871 — outgoing webhooks on the event bus. ONE emitter (the same SSRF guard as ADR-866 at save AND at each send,
 * pinned address, no redirect, short timeout; HMAC signature `t=,v1=`), at-least-once with idempotent deliveries
 * (one row per subscription × event), backoff 1, 5, 15, 60 min then 6 h, then dead letter + subscription « failing ».
 * Anti-loop: an event born from `connection:{id}` is never sent to that connection's subscription.
 */
final class WebhookService
{
    public const BACKOFF_MIN = [1, 5, 15, 60, 360];

    public function subscribe(Company $company, User $admin, string $url, array $events, ?int $connectionId = null): array
    {
        $errors = [];
        foreach ($events as $e) {
            $scope = WebhookEvents::CATALOG[$e] ?? null;
            if (! $scope) {
                $errors['events'] = __('integrations.unknown_event', ['event' => $e]);
            } elseif (! $admin->hasCompanyPermission($company, ApiScopes::CATALOG[$scope]['permission'])) {
                $errors['events'] = __('integrations.event_beyond_rights', ['event' => $e]);
            }
        }
        if (! $events) {
            $errors['events'] = __('integrations.events_required');
        }
        try {
            app(OutboundUrlGuard::class)->check($url);
        } catch (BlockedDestinationException $e) {
            $errors['url'] = __('integrations.url_blocked', ['reason' => __('integrations.ssrf.'.$e->reason)]);
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $secret = WorkflowWebhookSecrets::generate();
        $sub = WebhookSubscription::query()->create(['company_id' => $company->id, 'integration_connection_id' => $connectionId, 'url' => $url,
            'events' => array_values(array_unique($events)), 'secret' => WorkflowWebhookSecrets::encrypt($secret), 'status' => 'active', 'created_by' => $admin->id]);
        $this->audit($company->id, 'webhook.subscribed', $sub->id, ['events' => $sub->events]);

        return [$sub, $secret]; // the secret is shown once
    }

    /** Bus consumer: one delivery row per matching subscription (idempotent through the unique key), then a first try. */
    public function enqueue(DomainEvent $event): void
    {
        // drafts never leave Leezr: a shift event is sent only when the shift was published at emission time
        if ($event->resource_type === 'shift' && (($event->payload['status'] ?? null) !== \App\Core\Workforce\Shift::STATUS_PUBLISHED)) {
            return;
        }
        $origin = (string) $event->origin;
        $subs = WebhookSubscription::query()->withoutGlobalScopes()->where('company_id', $event->company_id)->where('status', '!=', 'paused')->get()
            ->filter(fn ($s) => WebhookEvents::matches($s->events ?? [], $event->type))
            ->reject(fn ($s) => $s->integration_connection_id && $origin === 'connection:'.$s->integration_connection_id); // anti-loop
        // P4-a (D-P4-2) — nothing leaves for a company whose contract has ended (checked only when it has subscriptions)
        if ($subs->isNotEmpty() && \App\Core\Billing\Closure\ContractClosureService::pausesOperations((int) $event->company_id)) {
            return;
        }
        foreach ($subs as $s) {
            $d = WebhookDelivery::query()->withoutGlobalScopes()->firstOrCreate(
                ['webhook_subscription_id' => $s->id, 'domain_event_id' => $event->id],
                ['company_id' => $event->company_id, 'status' => 'pending', 'next_retry_at' => now()],
            );
            if ($d->wasRecentlyCreated) {
                $this->attempt($d);
            }
        }
    }

    public function attempt(WebhookDelivery $d): WebhookDelivery
    {
        $sub = WebhookSubscription::query()->withoutGlobalScopes()->where('company_id', $d->company_id)->where('id', $d->webhook_subscription_id)->first();
        $event = \App\Core\Live\DomainEvent::query()->where('company_id', $d->company_id)->where('id', $d->domain_event_id)->first();
        if (! $sub || ! $event || $sub->status === 'paused') {
            return $d;
        }
        $body = json_encode(['id' => $event->uuid, 'type' => $event->type, 'occurred_at' => $event->occurred_at?->toIso8601String(),
            'company' => PublicId::encode('cmp', (int) $event->company_id),
            'data' => ['resource' => $event->resource_type, 'id' => $event->resource_id ? PublicId::encode(self::prefix($event->resource_type), (int) $event->resource_id) : null, 'version' => $event->version]],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $attempt = $d->attempt + 1;
        try {
            $dest = app(OutboundUrlGuard::class)->check($sub->url); // re-checked at each send (DNS may change)
            $secret = WorkflowWebhookSecrets::decrypt($sub->secret);
            $res = Http::withHeaders(['Content-Type' => 'application/json', 'User-Agent' => 'Leezr-Webhooks/1.0', 'Leezr-Event-Id' => $event->uuid, 'Leezr-Delivery-Attempt' => (string) $attempt,
                'Leezr-Signature' => WorkflowWebhookSecrets::sign((string) $secret, $body, now()->getTimestamp())])
                ->withOptions(['allow_redirects' => false, 'connect_timeout' => 3, 'curl' => [CURLOPT_RESOLVE => [$dest->curlResolve()]]])
                ->timeout(10)->withBody($body, 'application/json')->post($sub->url);
            if ($res->successful()) {
                $d->forceFill(['attempt' => $attempt, 'status' => 'delivered', 'status_code' => $res->status(), 'error' => null, 'delivered_at' => now(), 'next_retry_at' => null])->save();
                $sub->forceFill(['failure_count' => 0, 'status' => 'active'])->save();

                return $d;
            }
            $error = 'HTTP '.$res->status();
            $code = $res->status();
        } catch (BlockedDestinationException $e) {
            $d->forceFill(['attempt' => $attempt, 'status' => 'blocked', 'error' => substr($e->getMessage(), 0, 200), 'next_retry_at' => null])->save();
            $sub->forceFill(['status' => 'failing', 'failure_count' => $sub->failure_count + 1])->save();

            return $d;
        } catch (\Throwable $e) {
            $error = substr($e->getMessage(), 0, 200);
            $code = null;
        }
        $dead = $attempt > count(self::BACKOFF_MIN);
        $d->forceFill(['attempt' => $attempt, 'status' => $dead ? 'dead' : 'failed', 'status_code' => $code, 'error' => $error,
            'next_retry_at' => $dead ? null : now()->addMinutes(self::BACKOFF_MIN[$attempt - 1]), 'dead_lettered_at' => $dead ? now() : null])->save();
        $sub->forceFill(['failure_count' => $sub->failure_count + 1, 'status' => $dead ? 'failing' : $sub->status])->save();

        return $d;
    }

    /** Sweeper: retries due deliveries. */
    public function retryDue(int $limit = 200): int
    {
        $due = WebhookDelivery::query()->withoutGlobalScopes()->where('status', 'failed')->where('next_retry_at', '<=', now())->orderBy('next_retry_at')->limit($limit)->get();
        foreach ($due as $d) {
            $this->attempt($d);
        }

        return $due->count();
    }

    public static function prefix(?string $resourceType): string
    {
        return match ($resourceType) { 'leave_request' => 'abs', 'shift' => 'shf', 'employee' => 'emp', 'time_entry' => 'tim', default => 'res' };
    }

    private function audit(int $companyId, string $action, int $id, array $after): void
    {
        try {
            app(AuditLogger::class)->logCompany($companyId, 'integrations.'.$action, 'webhook_subscription', (string) $id, ['diffAfter' => $after]);
        } catch (\Throwable) {
        }
    }
}
