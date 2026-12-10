<?php

namespace App\Modules\Platform\Support\Http;

use App\Core\Models\User;
use App\Core\Notifications\NotificationDispatcher;
use App\Core\Support\SupportTicket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlatformSupportTicketController
{
    public function index(Request $request): JsonResponse
    {
        $query = SupportTicket::with([
            'company:id,name',
            'creator:id,first_name,last_name',
            'assignee:id,first_name,last_name',
        ])->orderByDesc('last_message_at')
            ->orderByDesc('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('priority')) {
            $query->where('priority', $request->input('priority'));
        }
        if ($request->filled('category')) {
            $query->where('category', $request->input('category'));
        }
        if ($request->filled('company_id')) {
            $query->where('company_id', $request->input('company_id'));
        }
        if ($request->filled('assigned_to')) {
            $query->where('assigned_to_platform_user_id', $request->input('assigned_to'));
        }
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('subject', 'like', "%{$search}%")
                    ->orWhereHas('company', fn ($c) => $c->where('name', 'like', "%{$search}%"));
            });
        }

        $perPage = min((int) $request->input('per_page', 15), 50);

        return response()->json($query->paginate($perPage));
    }

    public function show(int $id): JsonResponse
    {
        $ticket = SupportTicket::with([
            'company:id,name,slug',
            'creator:id,first_name,last_name,email',
            'assignee:id,first_name,last_name',
        ])->findOrFail($id);

        return response()->json($ticket);
    }

    public function assign(Request $request, int $id): JsonResponse
    {
        $ticket = SupportTicket::findOrFail($id);
        $platformUser = $request->user('platform');

        $validated = $request->validate([
            'platform_user_id' => 'nullable|exists:platform_users,id',
        ]);

        $assigneeId = $validated['platform_user_id'] ?? $platformUser->id;

        // ADR-801.1 — only an agent who can take charge of the ticket (manage_support / super_admin) can
        // be assigned. Historical assignments are untouched ; only NEW assignments are checked.
        if (! \App\Modules\Platform\Support\SupportAssignees::isEligible((int) $assigneeId)) {
            return response()->json(['message' => 'This user cannot take charge of support tickets.', 'code' => 'assignee_not_eligible'], 422);
        }

        $previous = $ticket->assigned_to_platform_user_id;
        $ticket->update([
            'assigned_to_platform_user_id' => $assigneeId,
            'status' => $ticket->status === 'open' ? 'in_progress' : $ticket->status,
        ]);

        // ADR-962.64 (H5.3d S2) — the declared topic was never sent : the assignee is told (not on a re-assignment to
        // the same person, not when operators take a ticket themselves)
        if ((int) $previous !== (int) $assigneeId && (int) $assigneeId !== (int) $platformUser->id) {
            \App\Core\Notifications\NotificationDispatcher::send(
                'support.ticket_assigned',
                \App\Platform\Models\PlatformUser::whereKey($assigneeId)->get(),
                ['ticket_id' => $ticket->id, 'subject' => $ticket->subject, 'company_name' => $ticket->company?->name, 'link' => "/platform/support/{$ticket->id}"],
            );
        }

        return response()->json($ticket->fresh()->load('assignee:id,first_name,last_name'));
    }

    public function resolve(Request $request, int $id): JsonResponse
    {
        $ticket = SupportTicket::findOrFail($id);

        $ticket->update([
            'status' => 'resolved',
            'resolved_at' => now(),
        ]);

        // Notify the ticket creator
        $creator = User::find($ticket->created_by_user_id);
        if ($creator) {
            $company = $ticket->company;
            NotificationDispatcher::send(
                'support.ticket_resolved',
                collect([$creator]),
                [
                    'ticket_id' => $ticket->id,
                    'subject' => $ticket->subject,
                    'link' => "/company/support/{$ticket->id}",
                ],
                $company,
            );
        }

        return response()->json($ticket->fresh());
    }

    public function close(Request $request, int $id): JsonResponse
    {
        $ticket = SupportTicket::findOrFail($id);
        $platformUser = $request->user('platform');

        $ticket->update([
            'status' => 'closed',
            'closed_by_platform_user_id' => $platformUser->id,
            'resolved_at' => $ticket->resolved_at ?? now(),
        ]);

        return response()->json($ticket->fresh());
    }

    public function updatePriority(Request $request, int $id): JsonResponse
    {
        $ticket = SupportTicket::findOrFail($id);

        $validated = $request->validate([
            'priority' => 'required|string|in:low,normal,high,urgent',
        ]);

        $ticket->update(['priority' => $validated['priority']]);

        return response()->json($ticket->fresh());
    }

    public function metrics(): JsonResponse
    {
        $open = SupportTicket::where('status', 'open')->count();
        $inProgress = SupportTicket::where('status', 'in_progress')->count();
        $waitingCustomer = SupportTicket::where('status', 'waiting_customer')->count();
        $resolved = SupportTicket::where('status', 'resolved')->count();

        $unassigned = SupportTicket::whereNull('assigned_to_platform_user_id')
            ->whereNotIn('status', ['closed', 'resolved'])
            ->count();

        // SLA metrics — computed on active (non-closed) tickets
        $activeTickets = SupportTicket::whereNotIn('status', ['closed'])->get();

        $totalBreached = 0;
        $totalActive = $activeTickets->count();

        foreach ($activeTickets as $ticket) {
            $sla = $ticket->sla_status;
            if ($sla['response']['status'] === 'breached' || $sla['resolution']['status'] === 'breached') {
                $totalBreached++;
            }
        }

        // Average first-response time (hours) — only tickets that have been responded to
        $respondedTickets = SupportTicket::whereNotNull('first_response_at')->get();
        $avgResponseTime = $respondedTickets->count() > 0
            ? round($respondedTickets->avg(fn ($t) => abs($t->created_at->diffInMinutes($t->first_response_at)) / 60), 1)
            : 0;

        // SLA compliance = % of active tickets NOT breached
        $slaCompliancePercent = $totalActive > 0
            ? round((($totalActive - $totalBreached) / $totalActive) * 100, 1)
            : 100;

        return response()->json([
            'open' => $open,
            'in_progress' => $inProgress,
            'waiting_customer' => $waitingCustomer,
            'resolved' => $resolved,
            'unassigned' => $unassigned,
            'total_open' => $open + $inProgress + $waitingCustomer,
            'total_breached' => $totalBreached,
            'avg_response_time' => $avgResponseTime,
            'sla_compliance_percent' => $slaCompliancePercent,
        ]);
    }
}
