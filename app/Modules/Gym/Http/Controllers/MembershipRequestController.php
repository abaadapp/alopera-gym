<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Support\Money;
use App\Core\Support\SubmittedOnce;
use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\TenantContext;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipRequest;
use App\Modules\Gym\Services\MembershipRequestService;
use App\Modules\Gym\Services\PaidSales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Approval requests on memberships (2026-12-10): send, list, approve, reject, withdraw, and collect an approved move up. */
class MembershipRequestController extends Controller
{
    public function __construct(private readonly MembershipRequestService $requests) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $decides = $user->can('memberships.upgrade') || $user->can('memberships.start_date');
        $base = fn () => MembershipRequest::with(['member:id,full_name,member_no', 'membership:id,plan_snapshot,starts_on,ends_on', 'requester:id,name', 'requester.employee:id,user_id,name', 'decider:id,name', 'decider.employee:id,user_id,name'])
            ->when(! $decides, fn ($q) => $q->where('requested_by', $user->id));
        $rows = fn ($q) => $q->get()->map(fn (MembershipRequest $r) => self::row($r, $user))->values();

        return Inertia::render('Gym/MembershipRequests/Index', [
            'pending' => $rows($base()->where('status', MembershipRequest::PENDING)->oldest()),
            'approved' => $rows($base()->where('status', MembershipRequest::APPROVED)->oldest()),
            'done' => $rows($base()->whereNotIn('status', [MembershipRequest::PENDING, MembershipRequest::APPROVED])->latest('updated_at')->limit(50)),
        ]);
    }

    public function store(Request $request, Membership $membership): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(MembershipRequest::TYPES))],
            'membership_plan_id' => ['required_if:type,upgrade', 'nullable', 'integer', TenantRule::exists('gym_membership_plans')],
            'coupon_code' => ['nullable', 'string', 'max:40'],
            'starts_on' => ['required_if:type,start_date', 'nullable', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:255'],
        ], [], ['membership_plan_id' => 'الباقة', 'starts_on' => 'تاريخ البداية', 'reason' => 'السبب']);

        $this->requests->create($membership, $data['type'], $data, $data['reason'], $request->user());

        return back()->with('success', 'أُرسل الطلب للإدارة.');
    }

    public function approve(Request $request, MembershipRequest $membershipRequest): RedirectResponse
    {
        $note = $request->validate(['note' => ['nullable', 'string', 'max:255']])['note'] ?? null;
        $done = $this->requests->approve($membershipRequest, $request->user(), $note);

        return back()->with('success', $done->status === MembershipRequest::APPROVED ? 'اعتُمد. يُحصَّل الفرق في الاستقبال فيُنفَّذ.' : 'اعتُمد ونُفّذ.');
    }

    public function reject(Request $request, MembershipRequest $membershipRequest): RedirectResponse
    {
        $note = $request->validate(['note' => ['nullable', 'string', 'max:255']])['note'] ?? null;
        $this->requests->reject($membershipRequest, $request->user(), $note);

        return back()->with('success', 'رُفض الطلب.');
    }

    public function withdraw(Request $request, MembershipRequest $membershipRequest): RedirectResponse
    {
        $this->requests->withdraw($membershipRequest, $request->user());

        return back()->with('success', 'سُحب الطلب.');
    }

    /** The desk takes the approved difference: paid in full, the move up is made as approved (a double click charges once). */
    public function collect(Request $request, MembershipRequest $membershipRequest): RedirectResponse
    {
        $data = $request->validate([
            'payment_method' => ['required', 'in:'.implode(',', PaidSales::METHODS)],
            'payment_reference' => ['nullable', 'string', 'max:120', 'required_if:payment_method,card'],
            'client_key' => SubmittedOnce::RULE,
        ], ['payment_method.required' => 'اختاري طريقة الدفع.', 'payment_reference.required_if' => 'أدخلي رقم العملية من جهاز الشبكة.']);

        $new = SubmittedOnce::run($data['client_key'] ?? null, 'membership-request-collect:'.$membershipRequest->id, fn () => $this->requests->collect(
            $membershipRequest, ['method' => $data['payment_method'], 'reference' => $data['payment_reference'] ?? null], $request->user(), app(BranchContext::class)->id()));

        return redirect()->route('club.invoices.show', $new->invoice_id)->with('success', 'حُصّل الفرق ونُفّذ الانتقال.');
    }

    /** A request as the screens show it. */
    public static function row(MembershipRequest $r, $viewer, bool $money = true): array
    {
        // What the desk will collect: the difference and the VAT on it, as the invoice adds it (InvoiceService).
        $rate = (float) app(TenantContext::class)->require()->setting('vat_rate', 0);
        $due = Money::add($r->difference, Money::fromMinor(max(0, (int) round(Money::toMinor($r->difference) * $rate / 100))));

        return ($money ? ['difference' => $r->difference, 'due' => $due] : []) + [
            'id' => $r->id, 'type' => $r->type, 'type_label' => MembershipRequest::TYPES[$r->type] ?? $r->type,
            'status' => $r->status, 'status_label' => MembershipRequest::STATUSES[$r->status] ?? $r->status,
            'member' => $r->member?->full_name, 'member_id' => $r->member_id, 'membership_id' => $r->membership_id, 'member_no' => $r->member?->member_no,
            'plan_from' => $r->membership?->plan_snapshot['name'] ?? null,
            'plan_to' => $r->type === MembershipRequest::UPGRADE ? $r->plan()?->name : null,
            'starts_on' => $r->data['starts_on'] ?? null, 'reason' => $r->reason,
            'requested_by' => $r->requester?->staffName(), 'created_at' => $r->created_at?->toIso8601String(),
            'decided_by' => $r->decider?->staffName(), 'decision_note' => $r->decision_note,
            'can_decide' => $r->status === MembershipRequest::PENDING && MembershipRequestService::mayDecide($viewer, $r),
            'can_withdraw' => $r->isOpen() && ($r->requested_by === $viewer->id || MembershipRequestService::mayDecide($viewer, $r)),
            'can_collect' => $r->status === MembershipRequest::APPROVED && $viewer->can('memberships.sell'),
        ];
    }
}
