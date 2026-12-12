<?php

namespace App\Modules\Core\Automations\Extract;

use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\JsonProjection;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-6 (ADR-966) — integrations and the AI assistant, as the company configured them : API clients (name, scopes, allowed
 * addresses, status — never a key), connections (provider, label, status — never the credentials ; their settings key by
 * key, none classified yet so declared), external ids, webhook subscriptions (events, status — never the URL,
 * whose path, host or parameters may carry a secret, never the signing secret), assistant settings, standing orders and
 * drafts (whose content may carry HR data : pending the owner's policy).
 */
final class IntegrationsAiExtract
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        $p = self::projections(new JsonProjection, fn () => '');
        $tables = array_map(fn ($x) => $x->table, array_values($p));
        $excluded = [
            'integration_connections' => self::TENANT + ['credentials' => 'secret : provider credentials (never exported)'],
            'integration_external_ids' => self::TENANT + ['last_synced_hash' => 'technical synchronisation fingerprint'],
            'webhook_subscriptions' => self::TENANT + ['secret' => 'secret : webhook signing secret (never exported)', 'url' => 'may carry a secret in its path, host or parameters (Slack-like hook URLs) : withheld (ADR-966.8)', 'failure_count' => 'technical delivery counter'],
            'ai_drafts' => self::TENANT + ['payload' => 'derived : a proposal of the assistant (prompt context and generated content) — once applied, its result is the record of its own domain, exported there under that domain\'s restrictions ; its raw content inherits a classification the draft does not record (payroll : confidential ; discipline : sensitive…), so it is never exported (P1c-4, ADR-966.30)'],
        ];

        return [new DatasetDefinition(key: 'core.workflows:integrations_ai', scope: 'company', order: 270, format: 'csv', paths: array_map(fn ($f) => "settings/integrations/$f.csv", array_keys($p)),
            columns: array_values(array_unique(array_merge(...array_map(fn ($x) => $x->columns(), array_values($p))))), sensitivity: 'standard', permission: 'integrations.manage',
            // P1c-3 (ADR-966.27) — ids join the files (connection_id) ; a record of Leezr is referenced as resource_type + resource_id
            columnTypes: ['client_id,connection_id,webhook_id,order_id,draft_id,settings_id,external_id_row' => 'integer', 'external_ids.csv#connection_id' => 'integer',
                'webhooks.csv#connection_id' => 'integer?', 'resource_id' => 'integer', 'name' => 'text', 'sensitive_reason' => 'text?', 'created_by,enabled_by,author' => 'text?',
                'scopes,events' => 'json', 'allowed_ips,settings' => 'json?', 'status,provider_key,resource_type,tool,kind,schedule' => 'code', 'origin' => 'code?',
                'external_id' => 'identifier', 'external_version' => 'identifier?', 'enabled,provider_acknowledged,orders_suspended' => 'boolean?',
                'monthly_request_cap,max_actions,last_count' => 'integer?', 'last_used_at,revoked_at,last_success_at,enabled_at,last_run_at' => 'datetime_utc?',
                'created_at,updated_at' => 'datetime_utc?'],
            references: ['external_ids.csv#connection_id,webhooks.csv#connection_id' => 'settings/integrations/connections.csv#connection_id'],
            tables: $tables, sourceColumns: array_combine($tables, array_map(fn ($x) => $x->sources(), array_values($p))),
            excludedColumns: array_combine($tables, array_map(fn ($t) => $excluded[$t] ?? self::TENANT, $tables)),
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        $json = new JsonProjection;
        foreach (self::projections($json, fn ($v) => $names[$v] ?? '') as $file => $x) {
            $sink->csv("settings/integrations/$file.csv", "integrations_$file", $x->columns(), $x->rows($id));
        }
        if ($n = DB::table('ai_drafts')->where('company_id', $id)->count()) {
            $sink->exclude(':count assistant draft(s) : content', 'definitive : an assistant proposal ; once applied, its result is exported by its own domain with that domain\'s restrictions — the raw content never', 'assistant_drafts', ['count' => $n]);
        }
        $json->declareDropped($sink);
    }

    /** @return array<string, TableProjection> */
    private static function projections(JsonProjection $json, callable $user): array
    {
        $yes = fn ($v) => $v === null ? '' : ($v ? 'yes' : 'no');
        $t = fn (string $table, array $map) => new TableProjection($table, $map);

        return [
            'api_clients' => $t('api_clients', ['client_id' => 'id', 'name' => 'name', 'scopes' => 'scopes', 'status' => 'status', 'allowed_ips' => 'allowed_ips',
                'sensitive_reason' => 'sensitive_reason', 'created_by' => ['created_by', $user], 'last_used_at' => 'last_used_at', 'revoked_at' => 'revoked_at',
                'created_at' => 'created_at', 'updated_at' => 'updated_at']),
            'connections' => $t('integration_connections', ['connection_id' => 'id', 'provider_key' => 'provider_key', 'name' => 'label', 'status' => 'status',
                'settings' => ['settings', fn ($v) => $json->keep($v, ['template.separator', 'template.decimal', 'template.columns'], 'integration_connections.settings')], 'created_by' => ['created_by', $user],
                'last_success_at' => 'last_success_at', 'created_at' => 'created_at', 'updated_at' => 'updated_at']),
            'external_ids' => $t('integration_external_ids', ['connection_id' => 'integration_connection_id', 'resource_type' => 'resource_type', 'resource_id' => 'resource_id',
                'external_id' => 'external_id', 'external_version' => 'external_version', 'created_at' => 'created_at', 'updated_at' => 'updated_at', 'external_id_row' => 'id']),
            'webhooks' => $t('webhook_subscriptions', ['webhook_id' => 'id', 'connection_id' => 'integration_connection_id', 'events' => 'events',
                'status' => 'status', 'created_by' => ['created_by', $user], 'created_at' => 'created_at', 'updated_at' => 'updated_at']),
            'assistant_settings' => $t('ai_assistant_settings', ['enabled' => ['enabled', $yes], 'monthly_request_cap' => 'monthly_request_cap',
                'provider_acknowledged' => ['provider_acknowledged', $yes], 'orders_suspended' => ['orders_suspended', $yes], 'enabled_by' => ['enabled_by', $user],
                'enabled_at' => 'enabled_at', 'created_at' => 'created_at', 'updated_at' => 'updated_at', 'settings_id' => 'id']),
            'standing_orders' => $t('ai_standing_orders', ['order_id' => 'id', 'tool' => 'tool', 'schedule' => 'schedule', 'max_actions' => 'max_actions', 'status' => 'status',
                'created_by' => ['created_by', $user], 'last_run_at' => 'last_run_at', 'last_count' => 'last_count', 'created_at' => 'created_at', 'updated_at' => 'updated_at']),
            'assistant_drafts' => $t('ai_drafts', ['draft_id' => 'id', 'author' => ['user_id', $user], 'tool' => 'tool', 'kind' => 'kind', 'status' => 'status', 'origin' => 'origin',
                'created_at' => 'created_at', 'updated_at' => 'updated_at']),
        ];
    }
}
