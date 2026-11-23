<?php

namespace App\Core\Automation;

use App\Core\Models\Company;
use App\Core\Realtime\Contracts\RealtimePublisher;
use App\Core\Realtime\EventEnvelope;
use App\Core\Security\BlockedDestinationException;
use App\Core\Security\OutboundUrlGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * ADR-437: Executes workflow actions.
 *
 * Supported action types:
 * - send_notification: publishes a domain event for SSE notification
 * - webhook: HTTP POST to an external URL — ADR-866: destination checked by OutboundUrlGuard (https, public
 *   addresses only, pinned IP, no redirect), body signed with the action's secret, no internal company id sent.
 * - log: write to workflow log (debug/audit)
 *
 * All actions are fire-and-forget. Failures are logged but don't block.
 */
final class ActionExecutor
{
    /**
     * Execute a list of actions.
     *
     * @param  array  $actions  [{type, config}]
     * @param  array  $context  {company_id, trigger_topic, payload, rule_id}
     * @return array  Execution results [{type, status, error?}]
     */
    public static function execute(array $actions, array $context): array
    {
        $results = [];

        foreach ($actions as $action) {
            $type = $action['type'] ?? 'unknown';
            $config = $action['config'] ?? [];

            try {
                match ($type) {
                    'send_notification' => self::executeSendNotification($config, $context),
                    'webhook' => self::executeWebhook($config, $context),
                    'log' => self::executeLog($config, $context),
                    default => throw new \InvalidArgumentException("Unknown action type: {$type}"),
                };

                $results[] = ['type' => $type, 'status' => 'success'];
            } catch (BlockedDestinationException $e) {
                // ADR-866 — never sent; the rule is left intact, the company is told what to fix.
                Log::warning('[workflow] webhook destination blocked', ['rule_id' => $context['rule_id'] ?? null, 'reason' => $e->reason]);
                self::notifyBlocked($context, $e);
                $results[] = ['type' => $type, 'status' => 'blocked', 'error' => 'blocked_destination', 'reason' => $e->reason];
            } catch (\Throwable $e) {
                Log::warning('[workflow] action failed', [
                    'type' => $type,
                    'rule_id' => $context['rule_id'] ?? null,
                    'error' => $e->getMessage(),
                ]);

                $results[] = ['type' => $type, 'status' => 'failed', 'error' => $e->getMessage()];
            }
        }

        return $results;
    }

    private static function executeSendNotification(array $config, array $context): void
    {
        $companyId = $context['company_id'] ?? null;
        if (! $companyId) {
            return;
        }

        try {
            app(RealtimePublisher::class)->publish(
                EventEnvelope::domain('automation.updated', $companyId, [
                    'title' => $config['title'] ?? 'Workflow notification',
                    'body' => $config['body'] ?? '',
                    'severity' => $config['severity'] ?? 'info',
                    'trigger_topic' => $context['trigger_topic'] ?? '',
                    'rule_id' => $context['rule_id'] ?? null,
                ])
            );
        } catch (\Throwable $e) {
            Log::warning('[workflow] notification publish failed', ['error' => $e->getMessage()]);
        }
    }

    private static function executeWebhook(array $config, array $context): void
    {
        $url = (string) ($config['url'] ?? '');
        $destination = app(OutboundUrlGuard::class)->check($url); // re-checked at each send (DNS may have changed)

        $company = isset($context['company_id']) ? Company::withoutGlobalScopes()->find($context['company_id']) : null;
        $eventId = (string) Str::uuid();
        $body = json_encode([
            'id' => $eventId,
            'trigger_topic' => $context['trigger_topic'] ?? '',
            'payload' => $context['payload'] ?? [],
            'rule_id' => $context['rule_id'] ?? null,
            'company' => $company?->slug, // public reference only — never the internal id (ADR-866)
            'executed_at' => now()->toISOString(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $headers = ['Content-Type' => 'application/json', 'Leezr-Event-Id' => $eventId, 'User-Agent' => 'Leezr-Webhooks/1.0'];
        $secret = WorkflowWebhookSecrets::decrypt($config['secret_enc'] ?? null);
        if ($secret) {
            $headers['Leezr-Signature'] = WorkflowWebhookSecrets::sign($secret, $body, now()->getTimestamp());
        }

        $response = Http::withHeaders($headers)
            ->withOptions([
                'allow_redirects' => false,
                'connect_timeout' => (int) config('security.outbound.connect_timeout', 3),
                'curl' => [CURLOPT_RESOLVE => [$destination->curlResolve()]], // pinned validated address
            ])
            ->timeout((int) config('security.outbound.timeout', 10))
            ->withBody($body, 'application/json')
            ->post($url);

        if ($response->redirect()) {
            throw new BlockedDestinationException('redirect_blocked', 'The destination answered with a redirect, which is not followed.');
        }
        if (! $response->successful()) {
            throw new \RuntimeException('Webhook answered HTTP '.$response->status());
        }
    }

    private static function notifyBlocked(array $context, BlockedDestinationException $e): void
    {
        $companyId = $context['company_id'] ?? null;
        if (! $companyId) {
            return;
        }
        try {
            app(RealtimePublisher::class)->publish(EventEnvelope::domain('automation.updated', $companyId, [
                'title' => 'Webhook blocked',
                'body' => $e->getMessage(),
                'severity' => 'warning',
                'reason' => $e->reason,
                'rule_id' => $context['rule_id'] ?? null,
            ]));
        } catch (\Throwable $err) {
            Log::warning('[workflow] blocked-webhook notification failed', ['error' => $err->getMessage()]);
        }
    }

    private static function executeLog(array $config, array $context): void
    {
        Log::info('[workflow] action log', [
            'message' => $config['message'] ?? 'Workflow executed',
            'rule_id' => $context['rule_id'] ?? null,
            'trigger_topic' => $context['trigger_topic'] ?? '',
        ]);
    }
}
