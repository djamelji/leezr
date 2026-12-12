<?php

namespace App\Modules\Core\Automations\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;

/** P1b-6 (ADR-966) — the company's automation rules : trigger, conditions, actions, limits ; not the execution counters. */
final class WorkflowsExtract implements DataExtractProvider
{
    public function datasets(): array
    {
        $p = self::projection();

        return [new DatasetDefinition(key: 'core.workflows:rules', scope: 'company', order: 300, format: 'csv', paths: ['settings/workflows.csv'], columns: $p->columns(), sensitivity: 'standard',
            permission: 'automations.manage', tables: ['workflow_rules'], sourceColumns: ['workflow_rules' => $p->sources()],
            columnTypes: ['rule_id' => 'integer', 'name' => 'text', 'trigger_topic' => 'code', 'trigger_config,conditions' => 'json?', 'actions' => 'json', 'enabled' => 'boolean',
                'max_executions_per_day' => 'integer', 'cooldown_minutes' => 'minutes', 'last_executed_at' => 'datetime_utc?', 'created_at,updated_at' => 'datetime_utc?'], // P1c-3 (ADR-966.27)
            excludedColumns: ['workflow_rules' => ['company_id' => 'tenant key (implicit : the archive is one company)', 'executions_today' => 'technical execution counter (reset daily)']],
            produce: fn (Company $c, ExtractSink $sink) => $sink->csv('settings/workflows.csv', 'workflows', $p->columns(), $p->rows($c->id))), ...IntegrationsAiExtract::datasets()];
    }

    private static function projection(): TableProjection
    {
        return new TableProjection('workflow_rules', ['rule_id' => 'id', 'name' => 'name', 'trigger_topic' => 'trigger_topic', 'trigger_config' => 'trigger_config',
            'conditions' => 'conditions', 'actions' => 'actions', 'enabled' => ['enabled', fn ($v) => $v ? 'yes' : 'no'], 'max_executions_per_day' => 'max_executions_per_day',
            'cooldown_minutes' => 'cooldown_minutes', 'last_executed_at' => 'last_executed_at', 'created_at' => 'created_at', 'updated_at' => 'updated_at']);
    }
}
