<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Audit\AuditLogger;
use App\Core\Export\ExcelLimit;
use App\Core\Export\TableExporter;
use App\Core\Support\BusinessRuleException;
use App\Core\Support\Money;
use App\Core\Support\SubmittedOnce;
use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\TenantContext;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Http\GymPresenter;
use App\Modules\Gym\Models\Coupon;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipCheckout;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\MembershipRequest;
use App\Modules\Gym\Services\CouponService;
use App\Modules\Gym\Services\MembershipCheckouts;
use App\Modules\Gym\Services\MembershipService;
use App\Modules\Gym\Services\PaidSales;
use App\Modules\Payments\Services\OnlinePaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MembershipController extends Controller
{
    public function __construct(private readonly MembershipService $service) {}

    public function index(Request $request): Response|RedirectResponse
    {
        // An older address with ?format= (the list exported itself): the export's own address, its permission, its
        // rate limit and its record, with the same filters.
        if ($request->string('format')->toString()) {
            return redirect()->route('club.memberships.export', $request->query());
        }
        $filter = $request->string('filter')->toString() ?: 'all';
        $query = $this->listed($request);
        // «الإجمالي» and the invoice: for whoever sells memberships or sees the invoices, not a view-only trainer (CLS-03).
        $money = GymPresenter::seesMembershipMoney($request->user());

        return Inertia::render('Gym/Memberships/Index', [
            'seesMoney' => $money,
            'memberships' => $query->paginate(in_array($request->integer('per_page'), [25, 50, 100], true) ? $request->integer('per_page') : 25)->withQueryString()->through(fn (Membership $m) => GymPresenter::membership($m, $money) + [
                'member' => $m->member?->only('id', 'full_name', 'member_no', 'phone'),
            ]),
            'counts' => BranchContext::scope(Membership::selectRaw('status, count(*) as how_many'))->groupBy('status')->pluck('how_many', 'status')
                ->put('expiring', BranchContext::scope(Membership::expiringWithin(7))->count()),
            'plans' => MembershipPlan::orderBy('sort')->get(['id', 'name']),
            'filters' => $request->only('filter', 'plan_id', 'kind', 'q', 'sort', 'dir', 'per_page'),
        ]);
    }

    /**
     * The list's memberships for its filters, every page of them, in its order (the id last, so that reading in
     * pieces neither repeats nor skips memberships that end on the same day). Excel only while it fits (ExcelLimit).
     */
    public function export(Request $request, AuditLogger $audit): StreamedResponse|JsonResponse
    {
        $filter = $request->string('filter')->toString() ?: 'all';
        $format = $request->string('format')->toString() === 'xlsx' ? 'xlsx' : 'csv';
        $query = $this->listed($request)->orderBy('gym_memberships.id');
        $count = (clone $query)->count();
        if ($format === 'xlsx' && ($refusal = ExcelLimit::check($count))) {
            return $refusal;
        }
        // «الإجمالي» only in the file of whom the list shows it.
        $money = GymPresenter::seesMembershipMoney($request->user());
        $rows = function () use ($query, $money) {
            foreach ($query->lazy(500) as $m) {
                $row = [$m->member?->member_no, $m->member?->full_name, $m->member?->phone, $m->plan_snapshot['name'] ?? '',
                    Membership::KIND_LABELS[$m->kind] ?? $m->kind, Membership::STATUS_LABELS[$m->status] ?? $m->status,
                    $m->starts_on->toDateString(), $m->ends_on->toDateString()];

                yield $money ? [...$row, $m->total, $m->sessions_total, $m->sessions_used] : [...$row, $m->sessions_total, $m->sessions_used];
            }
        };
        // Who took the file, when, in what form, of which list and how many rows: the filters by name, never the words
        // searched for (they may be a member's name or phone).
        $audit->log('memberships.exported', null, ['format' => $format, 'rows' => $count, 'filter' => $filter,
            'plan_id' => $request->integer('plan_id') ?: null, 'kind' => $request->string('kind')->toString() ?: null, 'searched' => $request->filled('q')]);

        $head = ['رقم المشترك', 'الاسم', 'الهاتف', 'الباقة', 'النوع', 'الحالة', 'من', 'إلى'];

        return $money
            ? TableExporter::download('memberships-'.$filter, [...$head, 'الإجمالي', 'الحصص', 'المستخدم'], $rows(), $format,
                [8 => TableExporter::MONEY, 9 => TableExporter::INT, 10 => TableExporter::INT])
            : TableExporter::download('memberships-'.$filter, [...$head, 'الحصص', 'المستخدم'], $rows(), $format,
                [8 => TableExporter::INT, 9 => TableExporter::INT]);
    }

    /** Every membership unless a status is asked for (the dashboard and the alerts link to theirs), in the list's order. */
    private function listed(Request $request): Builder
    {
        $filter = $request->string('filter')->toString() ?: 'all';
        $dir = $request->string('dir')->toString() === 'desc' ? 'desc' : 'asc';

        return BranchContext::scope(Membership::with('member:id,full_name,member_no,phone'))
            ->when($filter === 'expiring', fn ($q) => $q->expiringWithin((int) ($request->integer('days') ?: 7)))
            ->when(in_array($filter, ['active', 'frozen', 'pending', 'scheduled', 'expired', 'cancelled'], true), fn ($q) => $q->where('status', $filter))
            ->when($request->integer('plan_id'), fn ($q, $id) => $q->where('membership_plan_id', $id))
            ->when($request->string('kind')->toString(), fn ($q, $k) => $q->where('kind', $k))
            ->when($request->string('q')->toString(), fn ($q, $term) => $q->whereHas('member', fn ($m) => $m->search($term)))
            ->tap(fn ($q) => match ($request->string('sort')->toString()) {
                'ends_on' => $q->orderBy('ends_on', $dir),
                'starts_on' => $q->orderBy('starts_on', $dir),
                // By price only for whom the price is shown: the order would tell it.
                'total' => GymPresenter::seesMembershipMoney($request->user()) ? $q->orderBy('total', $dir) : $q->latest('id'),
                default => $filter === 'expiring' ? $q->orderBy('ends_on') : $q->latest('id'),
            });
    }

    /**
     * Price preview for the sell form (coupon + signup fee + upgrade credit). Without a member it prices a subscriber
     * not registered yet («اشتراك جديد»): a first membership, so the signup fee. A manual discount (who may give one)
     * and a start date are optional, for a preview that matches what will be sold.
     */
    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'member_id' => ['nullable', TenantRule::exists('gym_members')],
            'membership_plan_id' => ['required', TenantRule::exists('gym_membership_plans')],
            'coupon_code' => ['nullable', 'string', 'max:40'],
            'upgrade_from' => ['nullable', TenantRule::exists('gym_memberships')],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'starts_on' => ['nullable', 'date'],
        ]);

        $member = ! empty($data['member_id']) ? Member::findOrFail($data['member_id']) : new Member;
        $plan = MembershipPlan::findOrFail($data['membership_plan_id']);
        $credit = '0.000';
        $upgradeError = null;
        $upgradeEnd = null;
        $upgradeStart = null;
        if (! empty($data['upgrade_from'])) {
            // A move up (2026-12-10): what her current membership is worth, from its own start; or why it may not be.
            try {
                $terms = $this->service->upgradeTerms(Membership::findOrFail($data['upgrade_from']), $plan);
                [$credit, $upgradeStart, $upgradeEnd] = [$terms['value'], $terms['starts_on'], $terms['ends_on']];
            } catch (BusinessRuleException $e) {
                $upgradeError = $e->getMessage();
                $credit = $this->service->paidValue(Membership::findOrFail($data['upgrade_from']));
            }
            $credit = Money::cmp($credit, $plan->price) > 0 ? Money::normalize($plan->price) : $credit;
        }
        $isFirst = ! $member->exists || ! $member->memberships()->whereNot('status', Membership::CANCELLED)->exists();
        $fee = $isFirst && empty($data['upgrade_from']) ? Money::normalize($plan->signup_fee) : '0.000';

        $discount = '0.000';
        $couponError = null;
        if (! empty($data['coupon_code'])) {
            try {
                $coupon = DB::transaction(fn () => app(CouponService::class)->validate($data['coupon_code'], $member, $plan, Money::sub($plan->price, $credit)));
                $discount = $coupon->discountFor(Money::sub($plan->price, $credit));
            } catch (BusinessRuleException $e) {
                $couponError = $e->getMessage();
            }
        }
        // As the sale adds it (MembershipService): on top of the coupon's, only from who may give one.
        if (! empty($data['discount']) && $request->user()->can('plans.manage')) {
            $discount = Money::add($discount, Money::normalize($data['discount']));
        }
        // The sale refuses it in the same words.
        $discountError = Money::cmp(Money::add($discount, $credit), $plan->price) > 0 ? 'الخصم أكبر من سعر الباقة.' : null;

        $start = ! empty($data['starts_on']) ? CarbonImmutable::parse($data['starts_on'])->startOfDay() : CarbonImmutable::today();
        $total = Money::sub(Money::add($plan->price, $fee), Money::add($discount, $credit));
        // VAT goes on top when the invoice is issued (InvoiceService: round(taxable × rate / 100) in thousandths).
        $rate = (float) app(TenantContext::class)->require()->setting('vat_rate', 0);
        $tax = Money::fromMinor(max(0, (int) round(Money::toMinor($total) * $rate / 100)));

        return response()->json([
            'price' => Money::normalize($plan->price),
            'signup_fee' => $fee,
            'credit' => $credit,
            'discount' => $discount,
            // Before VAT (the till adds it itself, per document).
            'total' => $total,
            'vat_rate' => $rate,
            'tax' => $tax,
            'due' => Money::add($total, $tax),
            'coupon_error' => $couponError,
            'discount_error' => $discountError,
            'upgrade_error' => $upgradeError,
            'starts_on' => ($upgradeStart ?? $start)->toDateString(),
            'ends_on' => ($upgradeEnd ?? $plan->endDateFrom($start))->toDateString(),
        ]);
    }

    public function store(Request $request, Member $member): RedirectResponse
    {
        $data = $request->validate([
            'membership_plan_id' => ['required', TenantRule::exists('gym_membership_plans')],
            'mode' => ['required', 'in:new,renewal'],
            'starts_on' => ['nullable', 'date', 'after_or_equal:'.today()->subDays(7)->toDateString()],
            'coupon_code' => ['nullable', 'string', 'max:40'],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'notes' => ['nullable', 'string', 'max:500'],
            // Sold only paid (owner's decision, 2026-11-25): the money now, or a payment link that sells it once paid.
            'payment_method' => ['required', 'in:cash,card,bank_transfer,link'],
            'payment_reference' => ['nullable', 'string', 'max:120', 'required_if:payment_method,card'],
            'client_key' => SubmittedOnce::RULE,
        ], ['payment_method.required' => 'اختاري طريقة الدفع.', 'payment_reference.required_if' => 'أدخلي رقم العملية من جهاز الشبكة.']);

        if (! empty($data['discount']) && ! $request->user()->can('plans.manage')) {
            throw new BusinessRuleException('discount.forbidden', 'الخصم اليدوي يحتاج صلاحية إدارة الباقات.', 'discount');
        }

        $plan = MembershipPlan::findOrFail($data['membership_plan_id']);
        $options = collect($data)->only('coupon_code', 'discount', 'notes', 'starts_on')->filter(fn ($v) => $v !== null && $v !== '')->all();
        // Sold where the staff member works (or the branch the panel shows); otherwise the member's own branch.
        if ($branch = app(BranchContext::class)->id()) {
            $options['branch_id'] = $branch;
        }

        // Paying from afar: nothing is sold now. The link sells it, invoice and all, when Paymob confirms the money.
        if ($data['payment_method'] === 'link') {
            // Only while online payment works: the form offers no link otherwise, and a link sent then opens no page (RCP-11).
            if (! app(OnlinePaymentService::class)->available()) {
                throw new BusinessRuleException('sale.link_off', 'الدفع الإلكتروني غير مفعّل، فلا يُرسل رابط دفع. اختاري طريقة دفع أخرى.', 'payment_method');
            }
            $checkout = app(MembershipCheckouts::class)->open($member, $plan, $data['mode'] === 'renewal' ? Membership::KIND_RENEWAL : Membership::KIND_NEW, 'link',
                $options['coupon_code'] ?? null, Arr::except($options, ['coupon_code']));

            return redirect()->route('club.members.show', $member)->with('success', $checkout->status === MembershipCheckout::COMPLETED
                ? 'تم تفعيل الاشتراك (لا مبلغ عليه).'
                : 'تم إنشاء رابط الدفع. أرسليه للمشتركة: تُصدر الفاتورة ويُفعَّل الاشتراك تلقائيًا عند الدفع.');
        }

        // One form, one sale: paid on the spot, a double click must not sell (and charge) twice.
        $invoiceId = SubmittedOnce::run($data['client_key'] ?? null, 'membership-sale:'.$member->id, fn () => app(PaidSales::class)
            ->membership($member, $plan, $data['mode'], $options, ['method' => $data['payment_method'], 'reference' => $data['payment_reference'] ?? null])->invoice_id);

        return redirect()->route('club.invoices.show', $invoiceId)->with('success', 'تم البيع والدفع وتفعيل الاشتراك.');
    }

    public function freeze(Request $request, Membership $membership): RedirectResponse
    {
        $data = $request->validate([
            'starts_on' => ['nullable', 'date', 'after_or_equal:today'],
            'ends_on' => ['nullable', 'date', 'after:starts_on', 'after:today'],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'reason' => ['nullable', 'string', 'max:255'],
        ], [], ['starts_on' => 'بداية التجميد', 'ends_on' => 'نهاية التجميد', 'days' => 'أيام التجميد']);
        $start = CarbonImmutable::parse($data['starts_on'] ?? today()->toDateString())->startOfDay();
        // An end date is the days between: frozen from the start up to the day before she is back.
        $days = isset($data['ends_on']) ? (int) $start->diffInDays(CarbonImmutable::parse($data['ends_on'])->startOfDay()) : ($data['days'] ?? null);
        if ($days !== null && $days > 365) {
            throw ValidationException::withMessages(['ends_on' => 'مدة التجميد أطول من سنة.']);
        }
        $m = $this->service->freeze($membership, $days, $data['reason'] ?? null, null, $start);
        // Left without a return date, a freeze takes the days the plan still allows and ends by itself on its planned
        // day (MembershipService::freeze); only a plan without a limit leaves it to be resumed by hand (RCP-08).
        $back = $m->freezes()->latest('id')->value('planned_end_on');
        $back = $back ? CarbonImmutable::parse($back)->toDateString() : null;

        return back()->with('success', $m->status === Membership::FROZEN
            ? 'تم تجميد الاشتراك'.($back ? ' لمدة '.(int) $start->diffInDays(CarbonImmutable::parse($back)).' يومًا؛ يُستأنف تلقائيًا في '.$back.' ويُمدَّد انتهاؤه بعدد أيام التجميد.' : '؛ يُستأنف يدويًا ويُمدَّد انتهاؤه بعدد الأيام.')
            : 'جُدول التجميد من '.$start->toDateString().($back ? ' حتى '.$back : '').'؛ يبقى الاشتراك نشطًا حتى ذلك اليوم.');
    }

    public function cancelFreeze(Membership $membership): RedirectResponse
    {
        $this->service->cancelScheduledFreeze($membership);

        return back()->with('success', 'أُلغي التجميد المجدول.');
    }

    public function resume(Membership $membership): RedirectResponse
    {
        $m = $this->service->resume($membership);

        return back()->with('success', 'تم استئناف الاشتراك. تاريخ الانتهاء الجديد: '.$m->ends_on->toDateString());
    }

    public function cancel(Request $request, Membership $membership): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        // Withdrawing a sale voids its invoice: not from a branch that may not reach that invoice.
        $invoice = $membership->status === Membership::PENDING ? $membership->invoice : null;
        abort_if($invoice && ! app(BranchContext::class)->allows($request->user(), $invoice->owningBranchId()), 404);
        $this->service->cancel($membership, $data['reason']);

        return back()->with('success', 'تم إلغاء الاشتراك.');
    }

    public function upgrade(Request $request, Membership $membership): RedirectResponse
    {
        $data = $request->validate([
            'membership_plan_id' => ['required', TenantRule::exists('gym_membership_plans')],
            'coupon_code' => ['nullable', 'string', 'max:40'],
            'payment_method' => ['required', 'in:'.implode(',', PaidSales::METHODS)],
            'payment_reference' => ['nullable', 'string', 'max:120', 'required_if:payment_method,card'],
            'client_key' => SubmittedOnce::RULE,
        ], ['payment_method.required' => 'اختاري طريقة الدفع.', 'payment_reference.required_if' => 'أدخلي رقم العملية من جهاز الشبكة.']);
        $this->noOpenRequest($membership);
        $options = array_filter(['coupon_code' => $data['coupon_code'] ?? null]);
        if ($branch = app(BranchContext::class)->id()) {
            $options['branch_id'] = $branch;
        }
        $invoiceId = SubmittedOnce::run($data['client_key'] ?? null, 'membership-upgrade:'.$membership->id, fn () => app(PaidSales::class)
            ->upgrade($membership, MembershipPlan::findOrFail($data['membership_plan_id']), $options, ['method' => $data['payment_method'], 'reference' => $data['payment_reference'] ?? null])->invoice_id);

        return redirect()->route('club.invoices.show', $invoiceId)->with('success', 'تم تغيير الباقة ودفعها، وطُبّقت.');
    }

    /** A new start for a membership she has not used yet (2026-12-10, memberships.start_date). */
    public function startDate(Request $request, Membership $membership): RedirectResponse
    {
        $data = $request->validate([
            'starts_on' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:255'],
        ], [], ['starts_on' => 'تاريخ البداية', 'reason' => 'السبب']);
        $this->noOpenRequest($membership);
        $this->service->changeStart($membership, CarbonImmutable::parse($data['starts_on']), $data['reason']);

        return back()->with('success', 'عُدّل تاريخ بداية الاشتراك.');
    }

    /** A request still open on it is decided first (2026-12-10): a change made beside it would leave it stranded. */
    private function noOpenRequest(Membership $membership): void
    {
        if (MembershipRequest::where('membership_id', $membership->id)->whereIn('status', [MembershipRequest::PENDING, MembershipRequest::APPROVED])->exists()) {
            throw ValidationException::withMessages(['request' => 'على هذا الاشتراك طلب موافقة مفتوح؛ اعتمديه أو ارفضيه من «طلبات الموافقة» أولًا.']);
        }
    }

    /** Withdraws a payment link reception sent (MembershipCheckouts::cancel). */
    public function cancelLink(MembershipCheckout $checkout): RedirectResponse
    {
        abort_unless($checkout->channel === 'link', 404);
        app(MembershipCheckouts::class)->cancel($checkout);

        return back()->with('success', 'أُلغي رابط الدفع.');
    }
}
