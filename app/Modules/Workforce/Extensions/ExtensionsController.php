<?php

namespace App\Modules\Workforce\Extensions;

use App\Core\Workforce\Announcement;
use App\Core\Workforce\AnnouncementReceipt;
use App\Core\Workforce\Employee;
use App\Core\Workforce\Expense;
use App\Modules\Workforce\Communications\AnnouncementService;
use App\Modules\Workforce\Expenses\ExpenseService;
use App\Modules\Workforce\Reporting\HrReportService;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/** ADR-873 — expenses (self + decision), announcements (management + self), HR reporting. */
class ExtensionsController extends Controller
{
    public function __construct(private readonly ExpenseService $expenses, private readonly AnnouncementService $announcements, private readonly HrReportService $reports) {}

    // ── expenses ────────────────────────────────────────────────────────
    public function myExpenses(Request $request): JsonResponse
    {
        $me = $this->me($request);

        return response()->json(['expenses' => Expense::query()->where('company_id', $me->company_id)->where('employee_id', $me->id)->orderByDesc('spent_on')->limit(50)->get()->map(fn ($e) => $this->expense($e))]);
    }

    public function submitExpense(Request $request): JsonResponse
    {
        $d = $request->validate(['spent_on' => 'required|date', 'category' => 'required|string', 'amount' => 'required|numeric', 'description' => 'required|string|max:300']);

        return response()->json(['expense' => $this->expense($this->expenses->submit($this->me($request), $d))], 201);
    }

    public function cancelExpense(Request $request, int $id): JsonResponse
    {
        $me = $this->me($request);
        $e = Expense::query()->where('company_id', $me->company_id)->where('id', $id)->firstOrFail();
        $v = $request->validate(['expected_version' => 'required|integer']);
        try {
            return response()->json(['expense' => $this->expense($this->expenses->cancel($e, $me, (int) $v['expected_version']))]);
        } catch (\DomainException $x) {
            return response()->json(['message' => $x->getMessage()], 422);
        }
    }

    public function decideExpense(Request $request, int $id): JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id');
        $e = Expense::query()->where('company_id', $companyId)->where('id', $id)->firstOrFail();
        abort_unless(WorkforceAccess::hasViewAll($request, 'employee') || in_array((int) $e->employee_id, WorkforceAccess::visibleEmployeeIds($request, 'employee'), true), 404);
        abort_if((int) $e->employee_id === (int) Employee::query()->where('company_id', $companyId)->where('user_id', $request->user()->id)->value('id'), 403);
        $v = $request->validate(['approve' => 'required|boolean', 'expected_version' => 'required|integer', 'reason' => 'nullable|string|max:300']);
        try {
            return response()->json(['expense' => $this->expense($this->expenses->decide($e, $request->user(), (bool) $v['approve'], (int) $v['expected_version'], $v['reason'] ?? null))]);
        } catch (\DomainException $x) {
            return response()->json(['message' => $x->getMessage()], 422);
        }
    }

    // ── announcements ───────────────────────────────────────────────────
    public function announcements(Request $request): JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id');
        $rows = Announcement::query()->where('company_id', $companyId)->orderByDesc('id')->limit(50)->get();

        return response()->json(['announcements' => $rows->map(fn ($a) => $a->only(['id', 'title', 'audience', 'audience_id', 'ack_required', 'status', 'published_at']) + [
            'targeted' => $this->announcements->audience($a)->count(),
            'acknowledged' => AnnouncementReceipt::query()->where('announcement_id', $a->id)->count(),
        ])]);
    }

    public function publish(Request $request): JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id');
        // ADR-898 — a targeted audience names a department / position OF THIS company (else nobody, silently)
        $d = $request->validate(['title' => 'required|string|max:150', 'body' => 'required|string|max:5000', 'audience' => 'required|in:all,department,job_role',
            'audience_id' => ['nullable', 'integer', 'required_unless:audience,all', ...($request->input('audience') === 'all' ? [] : [
                \Illuminate\Validation\Rule::exists($request->input('audience') === 'department' ? 'workforce_departments' : 'workforce_job_roles', 'id')->where('company_id', $companyId)])],
            'ack_required' => 'nullable|boolean']);
        if ($d['audience'] === 'all') {
            $d['audience_id'] = null;
        }
        $a = $this->announcements->publish($request->attributes->get('company'), $request->user(), $d);

        return response()->json(['announcement' => $a->only(['id', 'title', 'status', 'published_at'])], 201);
    }

    public function myAnnouncements(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $read = AnnouncementReceipt::query()->where('employee_id', $me->id)->pluck('read_at', 'announcement_id');

        return response()->json(['announcements' => $this->announcements->forEmployee($me)->map(fn ($a) => $a->only(['id', 'title', 'body', 'ack_required', 'published_at']) + ['read_at' => $read[$a->id] ?? null])]);
    }

    public function acknowledge(Request $request, int $id): JsonResponse
    {
        $me = $this->me($request);
        $a = Announcement::query()->where('company_id', $me->company_id)->where('id', $id)->firstOrFail();

        return response()->json(['receipt' => ['read_at' => $this->announcements->acknowledge($me, $a)->read_at?->toIso8601String(), 'kind' => 'technical']]);
    }

    // ── reporting ───────────────────────────────────────────────────────
    public function report(Request $request): JsonResponse|Response
    {
        abort_unless(WorkforceAccess::hasViewAll($request, 'employee'), 403, __('reporting.collective_only'));
        $s = $this->reports->summary((int) $request->attributes->get('company_id'), (int) min(24, max(3, (int) $request->query('months', 12))));
        if ($request->query('format') === 'csv') {
            return response($this->reports->csv($s), 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="reporting-rh.csv"']);
        }

        return response()->json($s);
    }

    private function me(Request $request): Employee
    {
        return Employee::query()->where('company_id', $request->attributes->get('company_id'))->where('user_id', $request->user()->id)->firstOrFail();
    }

    private function expense(Expense $e): array
    {
        return ['id' => $e->id, 'spent_on' => $e->spent_on?->toDateString(), 'category' => $e->category, 'amount' => $e->amount_cents / 100, 'currency' => $e->currency,
            'description' => $e->description, 'status' => $e->status, 'decision_reason' => $e->decision_reason, 'version' => (int) $e->lock_version,
            // ADR-898 — receipt state ; « available » = an antivirus engine is configured (otherwise the feature says it is unavailable)
            'receipt' => ['status' => $e->receipt_status, 'name' => $e->receipt_status === 'clean' ? $e->receipt_name : null],
            'receipts_available' => \App\Modules\Workforce\Expenses\ExpenseReceiptService::available()];
    }
}
