<?php

namespace App\Modules\Core\Settings\Extract;

use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-3 (ADR-966) — custom fields (definitions the company uses, values, change history, disclosure records), the company's
 * policies, and the membership detail (invitations, suspensions) without any secret.
 *
 * Field values reuse the EXISTING field classification (no parallel one) : a value is exported only when its CURRENT
 * definition is ordinary — not encrypted, not `validation_rules.sensitive` (the masked fields of FieldResolverService),
 * no `visibility_roles` restriction — and its subject belongs to this company (company, membership, employee). Values held
 * on the person (`user`, shared by all the person's companies) are ambiguous : pending_policy. The history follows the
 * same CURRENT rule and never exports a masked change : it can never bypass today's restrictions.
 */
final class FieldsAndPoliciesExtract
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    private const FILES = [
        'fields/definitions' => ['code', 'owner', 'scope', 'label', 'translations', 'type', 'validation_rules', 'options', 'is_system', 'default_order', 'encrypted', 'visibility_roles',
            'recommended', 'enabled', 'required_override', 'order', 'created_at', 'updated_at'],
        'fields/values' => ['code', 'subject_type', 'subject', 'value', 'created_at', 'updated_at'],
        'fields/changes' => ['code', 'subject_type', 'subject', 'old_value', 'new_value', 'source', 'changed_by', 'created_at'],
        'fields/disclosures' => ['person', 'code', 'source', 'purpose', 'legal_basis', 'notice_version', 'withdrawal_requested_at', 'withdrawal_reason', 'created_at', 'updated_at'],
        'settings/policies' => ['domain', 'policy_key', 'value', 'effective_from', 'effective_until', 'source', 'metadata', 'created_at', 'updated_at'],
        'members/memberships' => ['email', 'last_name', 'first_name', 'role', 'company_role', 'suspended_at', 'suspended_by', 'suspension_reason', 'acceptance_pending_at', 'invited_by',
            'invitation_delivery_status', 'invitation_sent_at', 'invitation_expires_at', 'invitation_expired_at', 'created_at', 'updated_at'],
    ];

    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        return [
            new DatasetDefinition(key: 'core.settings:fields_policies', scope: 'company', order: 190, format: 'csv', paths: array_map(fn ($f) => "$f.csv", array_keys(self::FILES)),
            columns: array_values(array_unique(array_merge(...array_values(self::FILES)))), sensitivity: 'personal', permission: 'settings.manage',
            tables: ['field_definitions', 'field_activations', 'field_values', 'field_value_changes', 'person_field_disclosures', 'company_policies', 'memberships'],
            // P1c-3 (ADR-966.27) — a field value is stored as JSON (string, number, boolean, list) : exported as such ; the subject of a
            // value is the member's e-mail or the employee number (empty for the company itself)
            columnTypes: ['code,scope,type,domain,policy_key,role' => 'code', 'definitions.csv#code' => 'code', 'disclosures.csv#code' => 'code?',
                'owner' => 'enum:company|platform', 'subject_type' => 'enum:company|membership|employee', 'subject' => 'identifier?',
                'label' => 'text', 'person,changed_by,suspended_by,invited_by,suspension_reason,withdrawal_reason,last_name,first_name' => 'text?',
                'validation_rules,translations,options,visibility_roles,old_value,new_value,metadata' => 'json?', 'value' => 'json?', 'policies.csv#value' => 'json',
                'is_system,encrypted,recommended' => 'boolean', 'enabled,required_override' => 'boolean?', 'default_order' => 'integer', 'order' => 'integer?',
                'source' => 'code', 'legal_basis,notice_version,company_role,invitation_delivery_status' => 'code?', 'purpose' => 'text?', 'email' => 'email',
                'effective_from' => 'date', 'effective_until' => 'date?', 'created_at,updated_at' => 'datetime_utc?',
                'withdrawal_requested_at,suspended_at,acceptance_pending_at,invitation_sent_at,invitation_expires_at,invitation_expired_at' => 'datetime_utc?'],
            references: ['memberships.csv#company_role' => 'organisation/roles.csv#key', 'values.csv#code,changes.csv#code,disclosures.csv#code' => 'fields/definitions.csv#code'],
            sourceColumns: [
                'field_definitions' => ['id', 'company_id', 'code', 'scope', 'label', 'translations', 'type', 'validation_rules', 'options', 'is_system', 'default_order',
                    'encrypted', 'visibility_roles', 'recommended', 'created_at', 'updated_at'],
                'field_activations' => ['field_definition_id', 'enabled', 'required_override', 'order'],
                'field_values' => ['field_definition_id', 'model_type', 'model_id', 'value', 'created_at', 'updated_at'],
                'field_value_changes' => ['field_definition_id', 'model_type', 'model_id', 'old_value', 'new_value', 'masked', 'source', 'changed_by', 'created_at'],
                'person_field_disclosures' => ['user_id', 'field_definition_id', 'source', 'purpose', 'legal_basis', 'notice_version', 'withdrawal_requested_at', 'withdrawal_reason', 'created_at', 'updated_at'],
                'company_policies' => ['domain', 'policy_key', 'value', 'effective_from', 'effective_until', 'source', 'metadata', 'created_at', 'updated_at'],
                'memberships' => ['user_id', 'role', 'company_role_id', 'suspended_at', 'suspended_by', 'suspension_reason', 'acceptance_pending_at', 'invited_by', 'invitation_delivery_status',
                    'invitation_sent_at', 'invitation_expires_at', 'invitation_expired_at', 'created_at', 'updated_at'],
            ],
            excludedColumns: [
                'field_definitions' => ['created_by_platform' => 'redundant : the owner column says company or platform'],
                'field_activations' => self::TENANT + ['id' => 'technical id', 'created_at' => 'technical timestamp', 'updated_at' => 'technical timestamp'],
                'field_values' => ['id' => 'technical id'],
                'field_value_changes' => self::TENANT + ['id' => 'technical id'],
                'person_field_disclosures' => self::TENANT + ['id' => 'technical id', 'onboarding_invitation_id' => 'technical link to the onboarding invitation (exported with the arrivals, P1b-5)'],
                'company_policies' => self::TENANT + ['id' => 'technical id'],
                'memberships' => self::TENANT + ['id' => 'technical id', 'invitation_delivery_error' => 'technical mail delivery error message'],
            ],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink)),
            // P1c-4 (ADR-966.30) — the values (and their history) of the CLASSIFIED fields : sensitive, flagged encrypted or restricted
            // to roles. Same subjects and same « current classification » rule as the ordinary ones, in a SENSITIVE dataset : closed
            // until the owner's exposure policy opens it, then only for a holder of members.sensitive_read — the right the
            // application requires to read them unmasked (FieldResolverService). A sensitive change is stored as a fingerprint
            // (« sha256:… », PersonFieldWriter) : exported as stored, it never reveals the value.
            new DatasetDefinition(key: 'core.settings:classified_field_values', scope: 'company', order: 191, format: 'csv',
                paths: ['fields/classified_values.csv', 'fields/classified_changes.csv'],
                columns: array_values(array_unique(array_merge(self::FILES['fields/values'], self::FILES['fields/changes']))), sensitivity: 'sensitive', permission: 'members.sensitive_read',
                tables: ['field_values', 'field_value_changes'],
                columnTypes: ['code' => 'code', 'subject_type' => 'enum:company|membership|employee', 'subject' => 'identifier?', 'value,old_value,new_value' => 'json?',
                    'source' => 'code', 'changed_by' => 'text?', 'created_at,updated_at' => 'datetime_utc?'],
                references: ['classified_values.csv#code,classified_changes.csv#code' => 'fields/definitions.csv#code'],
                sourceColumns: [
                    'field_values' => ['field_definition_id', 'model_type', 'model_id', 'value', 'created_at', 'updated_at'],
                    'field_value_changes' => ['field_definition_id', 'model_type', 'model_id', 'old_value', 'new_value', 'masked', 'source', 'changed_by', 'created_at'],
                ],
                excludedColumns: ['field_values' => ['id' => 'technical id'], 'field_value_changes' => self::TENANT + ['id' => 'technical id']],
                produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink, classified: true)),
        ];
    }

    /**
     * The ONE rule for a custom field value to be exported (reused by every provider exporting field values, e.g. the
     * onboarding answers) : not encrypted, not `validation_rules.sensitive`, no `visibility_roles` restriction.
     */
    public static function isOrdinary(object $definition): bool
    {
        return ! $definition->encrypted && ! (json_decode($definition->validation_rules ?? '[]', true)['sensitive'] ?? false)
            && (json_decode($definition->visibility_roles ?? '[]', true) ?: []) === [];
    }

    private static function produce(Company $company, ExtractSink $sink, bool $classified = false): void
    {
        $id = $company->id;
        // definitions the company uses : its own + the Platform's ones it activated
        $defs = DB::table('field_definitions as d')->leftJoin('field_activations as a', fn ($j) => $j->on('a.field_definition_id', '=', 'd.id')->where('a.company_id', $id))
            ->where(fn ($q) => $q->where('d.company_id', $id)->orWhereNotNull('a.id'))
            ->select('d.*', 'a.enabled', 'a.required_override', 'a.order as activation_order')->orderBy('d.default_order')->orderBy('d.code')->get()->keyBy('id');
        $ordinary = $defs->filter(fn ($d) => self::isOrdinary($d))->keys()->flip();
        $subjects = [
            'company' => [$id => ''],
            'membership' => DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)->pluck('u.email', 'm.id')->all(),
            'employee' => \App\Modules\Workforce\Employees\Extract\EmployeeKey::map($id)->all(),
        ];
        $withheld = 0;
        $subject = function ($row) use ($subjects, $defs, $ordinary, $classified, &$withheld) {
            if (! isset($defs[$row->field_definition_id]) || ! array_key_exists($row->model_id, $subjects[$row->model_type] ?? [])) {
                return null; // not this company's subject, or a definition it does not use : never exported (and not counted : not its data)
            }
            // P1c-4 : each value belongs to exactly ONE of the two datasets — the ordinary one, or the classified (sensitive) one
            $isClassified = ! isset($ordinary[$row->field_definition_id]) || (property_exists($row, 'masked') && $row->masked);
            if ($isClassified !== $classified) {
                $withheld += $isClassified ? 1 : 0;

                return null;
            }

            return $subjects[$row->model_type][$row->model_id];
        };
        $rows = [
            'fields/definitions' => function () use ($defs, $id) {
                foreach ($defs as $d) {
                    yield ['code' => $d->code, 'owner' => (int) $d->company_id === $id ? 'company' : 'platform', 'scope' => $d->scope, 'label' => $d->label, 'translations' => $d->translations,
                        'type' => $d->type, 'validation_rules' => $d->validation_rules, 'options' => $d->options, 'is_system' => $d->is_system ? 'yes' : 'no', 'default_order' => $d->default_order,
                        'encrypted' => $d->encrypted ? 'yes' : 'no', 'visibility_roles' => $d->visibility_roles, 'recommended' => $d->recommended ? 'yes' : 'no',
                        'enabled' => $d->enabled === null ? '' : ($d->enabled ? 'yes' : 'no'), 'required_override' => $d->required_override === null ? '' : ($d->required_override ? 'yes' : 'no'),
                        'order' => $d->activation_order, 'created_at' => $d->created_at, 'updated_at' => $d->updated_at];
                }
            },
            'fields/values' => function () use ($defs, $subject) {
                $q = DB::table('field_values')->whereIn('field_definition_id', $defs->keys())->whereIn('model_type', ['company', 'membership', 'employee'])->orderBy('field_definition_id')->orderBy('id');
                foreach ($q->cursor() as $v) {
                    if (($who = $subject($v)) !== null) {
                        yield ['code' => $defs[$v->field_definition_id]->code, 'subject_type' => $v->model_type, 'subject' => $who, 'value' => $v->value, 'created_at' => $v->created_at, 'updated_at' => $v->updated_at];
                    }
                }
            },
            'fields/changes' => function () use ($id, $defs, $subject) {
                $q = DB::table('field_value_changes as c')->leftJoin('users as u', 'u.id', '=', 'c.changed_by')->where('c.company_id', $id)->whereIn('c.model_type', ['company', 'membership', 'employee'])
                    ->select('c.*', 'u.first_name', 'u.last_name')->orderBy('c.created_at')->orderBy('c.id');
                foreach ($q->cursor() as $c) {
                    if (($who = $subject($c)) !== null) {
                        yield ['code' => $defs[$c->field_definition_id]->code, 'subject_type' => $c->model_type, 'subject' => $who, 'old_value' => $c->old_value, 'new_value' => $c->new_value,
                            'source' => $c->source, 'changed_by' => trim(($c->first_name ?? '').' '.($c->last_name ?? '')), 'created_at' => $c->created_at];
                    }
                }
            },
            'fields/disclosures' => function () use ($id, $defs) {
                $q = DB::table('person_field_disclosures as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('p.company_id', $id)
                    ->select('p.*', 'u.first_name', 'u.last_name')->orderBy('p.created_at')->orderBy('p.id');
                foreach ($q->cursor() as $p) {
                    yield ['person' => trim($p->first_name.' '.$p->last_name), 'code' => $defs[$p->field_definition_id]->code ?? '', 'source' => $p->source, 'purpose' => $p->purpose,
                        'legal_basis' => $p->legal_basis, 'notice_version' => $p->notice_version, 'withdrawal_requested_at' => $p->withdrawal_requested_at,
                        'withdrawal_reason' => $p->withdrawal_reason, 'created_at' => $p->created_at, 'updated_at' => $p->updated_at];
                }
            },
            'settings/policies' => function () use ($id) {
                foreach (DB::table('company_policies')->where('company_id', $id)->orderBy('domain')->orderBy('policy_key')->orderBy('effective_from')->cursor() as $p) {
                    yield ['domain' => $p->domain, 'policy_key' => $p->policy_key, 'value' => $p->value, 'effective_from' => $p->effective_from, 'effective_until' => $p->effective_until,
                        'source' => $p->source, 'metadata' => $p->metadata, 'created_at' => $p->created_at, 'updated_at' => $p->updated_at];
                }
            },
            'members/memberships' => function () use ($id) {
                $q = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->leftJoin('company_roles as r', 'r.id', '=', 'm.company_role_id')
                    ->leftJoin('users as s', 's.id', '=', 'm.suspended_by')->leftJoin('users as i', 'i.id', '=', 'm.invited_by')->where('m.company_id', $id)
                    ->select('m.*', 'u.email', 'u.first_name', 'u.last_name', 'r.key as role_key', 's.first_name as s_first', 's.last_name as s_last', 'i.first_name as i_first', 'i.last_name as i_last')
                    ->orderBy('u.last_name')->orderBy('m.id');
                foreach ($q->cursor() as $m) {
                    yield ['email' => $m->email, 'last_name' => $m->last_name, 'first_name' => $m->first_name, 'role' => $m->role, 'company_role' => $m->role_key,
                        'suspended_at' => $m->suspended_at, 'suspended_by' => trim(($m->s_first ?? '').' '.($m->s_last ?? '')), 'suspension_reason' => $m->suspension_reason,
                        'acceptance_pending_at' => $m->acceptance_pending_at, 'invited_by' => trim(($m->i_first ?? '').' '.($m->i_last ?? '')),
                        'invitation_delivery_status' => $m->invitation_delivery_status, 'invitation_sent_at' => $m->invitation_sent_at, 'invitation_expires_at' => $m->invitation_expires_at,
                        'invitation_expired_at' => $m->invitation_expired_at, 'created_at' => $m->created_at, 'updated_at' => $m->updated_at];
                }
            },
        ];
        if ($classified) {
            $sink->csv('fields/classified_values.csv', 'fields_classified_values', self::FILES['fields/values'], $rows['fields/values']());
            $sink->csv('fields/classified_changes.csv', 'fields_classified_changes', self::FILES['fields/changes'], $rows['fields/changes']());

            return;
        }
        foreach (self::FILES as $file => $columns) {
            $sink->csv("$file.csv", str_replace('/', '_', $file), $columns, $rows[$file]());
        }
        if ($withheld > 0) {
            $sink->exclude(':count custom field value(s) or change(s) of sensitive, encrypted or role-restricted fields', 'in core.settings:classified_field_values (sensitive : closed unless the owner\'s exposure policy opens it, then for members.sensitive_read)', 'field_values_classified', ['count' => $withheld]);
        }
        $sink->exclude('custom field values held on the person (shared by all the companies of that person)', 'individual — the person\'s own data, shared by all the companies of that person : an individual extraction, never a company archive', 'field_values_person');
    }
}
