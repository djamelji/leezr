<?php

namespace App\Modules\Core\Support\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\JsonProjection;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-6 (ADR-966) — the company's support tickets and the messages it can see. The Platform's internal notes are never
 * exported (they are the operator's, not the company's) ; Platform agents are « Leezr support », never named.
 */
final class SupportExtract implements DataExtractProvider
{
    private const TICKETS = ['ticket', 'title', 'status', 'priority', 'category', 'created_by', 'last_message_at', 'first_response_at', 'resolved_at', 'created_at', 'updated_at'];

    private const MESSAGES = ['ticket', 'message', 'sender', 'body', 'attachments', 'created_at'];

    public function datasets(): array
    {
        return [new DatasetDefinition(key: 'core.support:tickets', scope: 'company', order: 290, format: 'csv', paths: ['support/tickets.csv', 'support/messages.csv'],
            columns: array_values(array_unique([...self::TICKETS, ...self::MESSAGES])), sensitivity: 'standard', permission: 'support.view',
            tables: ['support_tickets', 'support_messages'],
            columnTypes: ['ticket' => 'uuid', 'message' => 'uuid?', 'title' => 'text', 'body' => 'text?', 'status,priority' => 'code', 'category' => 'code?',
                'created_by,sender' => 'text?', 'attachments' => 'json?', 'created_at' => 'datetime_utc', 'updated_at,last_message_at,first_response_at,resolved_at' => 'datetime_utc?'],
            references: ['messages.csv#ticket' => 'support/tickets.csv#ticket'], // P1c-3 (ADR-966.27)
            sourceColumns: [
                'support_tickets' => ['uuid', 'subject', 'status', 'priority', 'category', 'created_by_user_id', 'last_message_at', 'first_response_at', 'resolved_at', 'created_at', 'updated_at'],
                'support_messages' => ['ticket_id', 'message_uuid', 'sender_type', 'sender_id', 'body', 'attachments', 'is_internal', 'created_at'],
            ],
            excludedColumns: [
                'support_tickets' => ['id' => 'technical id (the ticket is its uuid)', 'company_id' => 'tenant key (implicit : the archive is one company)',
                    'assigned_to_platform_user_id' => 'Platform agent (operator internal)', 'closed_by_platform_user_id' => 'Platform agent (operator internal)'],
                'support_messages' => ['id' => 'technical id (the message is its uuid)'],
            ],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        $tickets = DB::table('support_tickets')->where('company_id', $id)->orderBy('created_at')->orderBy('id')->get();
        $uuid = $tickets->pluck('uuid', 'id');
        $sink->csv('support/tickets.csv', 'support_tickets', self::TICKETS, $tickets->map(fn ($t) => ['ticket' => $t->uuid, 'title' => $t->subject, 'status' => $t->status,
            'priority' => $t->priority, 'category' => $t->category, 'created_by' => $names[$t->created_by_user_id] ?? '', 'last_message_at' => $t->last_message_at,
            'first_response_at' => $t->first_response_at, 'resolved_at' => $t->resolved_at, 'created_at' => $t->created_at, 'updated_at' => $t->updated_at]));
        $json = new JsonProjection;
        $messages = DB::table('support_messages')->whereIn('ticket_id', $uuid->keys())->where('is_internal', false)->orderBy('created_at')->orderBy('id')->cursor();
        $sink->csv('support/messages.csv', 'support_messages', self::MESSAGES, (function () use ($messages, $uuid, $names, $json) {
            foreach ($messages as $m) {
                yield ['ticket' => $uuid[$m->ticket_id], 'message' => $m->message_uuid, 'sender' => $m->sender_type === 'company_user' ? ($names[$m->sender_id] ?? '') : 'Leezr support',
                    'body' => $m->body, 'attachments' => $json->keep($m->attachments, [], 'support_messages.attachments'), 'created_at' => $m->created_at];
            }
        })());
        $json->declareDropped($sink);
    }
}
