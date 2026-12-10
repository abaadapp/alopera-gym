<?php

namespace App\Modules\Gym\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Notifications\StaffAlerts;
use App\Core\Support\BusinessRuleException;
use App\Core\Support\Money;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Services\InvoiceService;
use App\Modules\Gym\Events\MembershipActivated;
use App\Modules\Gym\Events\MembershipCancelled;
use App\Modules\Gym\Events\MembershipCreated;
use App\Modules\Gym\Events\MembershipExpired;
use App\Modules\Gym\Events\MembershipFrozen;
use App\Modules\Gym\Events\MembershipResumed;
use App\Modules\Gym\Models\Booking;
use App\Modules\Gym\Models\CheckIn;
use App\Modules\Gym\Models\GiftMembership;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Selling, activating, freezing, renewing, upgrading and ending memberships.
 *
 * Nothing here activates a membership except {@see activate()}, which is only
 * called when its invoice is fully paid (see ActivatePaidItems listener).
 */
final class MembershipService
{
    /** How each kind of sale is named on its invoice line. */
    public const KIND_LABELS = ['new' => 'اشتراك', 'renewal' => 'تجديد', 'upgrade' => 'ترقية'];

    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly CouponService $coupons,
        private readonly BookingService $bookings,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Sell a membership: creates it as `pending` and issues its invoice.
     *
     * @param  array{starts_on?: string|null, coupon_code?: string|null, discount?: string|float|null, branch_id?: int|null, notes?: string|null}  $options
     */
    public function sell(Member $member, MembershipPlan $plan, array $options = []): Membership
    {
        return $this->create($member, $plan, Membership::KIND_NEW, $options);
    }

    /**
     * Renew: the new period starts the day after the current one ends (or today
     * if nothing is running), so paying early never loses days.
     *
     * @param  array{coupon_code?: string|null, discount?: string|float|null, branch_id?: int|null, notes?: string|null}  $options
     */
    public function renew(Member $member, ?MembershipPlan $plan = null, array $options = []): Membership
    {
        [$plan, $kind, $terms] = $this->renewalTerms($member, $plan);

        return $this->create($member, $plan, $kind, $terms + $options);
    }

    /**
     * A membership on a customer invoice of several lines (the invoice editor's catalogue, owner's decision 2026-11-21):
     * made as renew() makes it — after the period running, or from today — and pending, with the same checks (one sale
     * awaiting payment per member, no overlap, the plan on sale, the member not blocked) and the same lines (the plan,
     * the signup fee of a first one), but no invoice of its own: the caller puts the lines on its one invoice and then
     * calls issuedOn(). It is activated as any sale is, by ActivatePaidItems once that invoice is paid in full.
     *
     * @param  array{discount?: string|float|null, branch_id?: int|null, notes?: string|null}  $options
     * @return array{0: Membership, 1: list<array<string, mixed>>}
     */
    public function pendingForInvoice(Member $member, MembershipPlan $plan, array $options = []): array
    {
        [$plan, $kind, $terms] = $this->renewalTerms($member, $plan);

        return DB::transaction(function () use ($member, $plan, $kind, $terms, $options) {
            [$membership, $lines] = $this->pending($member, $plan, $kind, $terms + $options);

            return [$membership, $lines];
        });
    }

    /**
     * What pendingForInvoice() would bill now, read only (the editor's paper, a draft): the plan line's description —
     * its kind and period — and the signup fee of a first membership. Nothing is made or locked.
     *
     * @return array{description: string, signup_fee: string}
     */
    public function quote(Member $member, MembershipPlan $plan): array
    {
        [$plan, $kind, $terms] = $this->renewalTerms($member, $plan);
        $start = CarbonImmutable::parse($terms['starts_on'])->startOfDay();
        $end = $plan->endDateFrom($start);
        $isFirst = ! $member->memberships()->whereNot('status', Membership::CANCELLED)->exists();

        return [
            'description' => self::KIND_LABELS[$kind].' — '.$plan->name.' (من '.$start->format('Y-m-d').' إلى '.$end->format('Y-m-d').')',
            'signup_fee' => $kind === Membership::KIND_NEW && $isFirst ? Money::normalize($plan->signup_fee) : '0.000',
        ];
    }

    /**
     * quote() for a customer not registered yet, whose member file the invoice will make: a first, new membership —
     * from today, with the plan's signup fee — as its sale will bill it once the member exists.
     *
     * @return array{description: string, signup_fee: string}
     */
    public function quoteForNewMember(MembershipPlan $plan): array
    {
        $start = CarbonImmutable::today();
        $end = $plan->endDateFrom($start);

        return [
            'description' => self::KIND_LABELS[Membership::KIND_NEW].' — '.$plan->name.' (من '.$start->format('Y-m-d').' إلى '.$end->format('Y-m-d').')',
            'signup_fee' => Money::normalize($plan->signup_fee),
        ];
    }

    /**
     * The lines selling ($renewal false) or renewing this plan would bill now, without selling it: every check a sale
     * makes (the plan on sale, the member not blocked, no sale already waiting, no overlap, the coupon), then nothing
     * kept — the rows a sale writes are rolled back. For a membership paid online before it is sold (MembershipCheckouts).
     *
     * @param  array{coupon_code?: string|null, discount?: string|float|null, starts_on?: string|null, notes?: string|null, branch_id?: int|null}  $options
     * @return list<array{description: string, unit_price: string, discount?: string}>
     */
    public function checkoutLines(Member $member, MembershipPlan $plan, bool $renewal, array $options = []): array
    {
        [$plan, $kind, $terms] = $renewal ? $this->renewalTerms($member, $plan) : [$plan, Membership::KIND_NEW, []];

        DB::beginTransaction();
        try {
            [, $lines] = $this->pending($member, $plan, $kind, $terms + array_filter($options, fn ($v) => $v !== null && $v !== ''));
        } finally {
            DB::rollBack();
        }

        return array_map(fn (array $l) => array_diff_key($l, ['itemable' => true]), $lines);
    }

    /**
     * The invoice the lines of pendingForInvoice() were issued on: the membership is tied to it, as a sale is, and
     * announced (MembershipCreated: the invoice message to the member) — or later by announce(), once the money taken
     * with the invoice is recorded, so the message asks only what is still owed (none: no message).
     */
    public function issuedOn(Membership $membership, Invoice $invoice, bool $announce = true): Membership
    {
        $membership->forceFill(['invoice_id' => $invoice->id])->save();
        $membership->refresh();
        if ($announce) {
            $this->announce($membership);
        }

        return $membership;
    }

    public function announce(Membership $membership, bool $notify = true): void
    {
        MembershipCreated::dispatch($membership->refresh(), $notify);
    }

    /**
     * What a renewal is: the plan (the last one when none is given), its kind, and where it starts.
     *
     * @return array{0: MembershipPlan, 1: string, 2: array{starts_on: string, previous_membership_id: int|null}}
     */
    private function renewalTerms(Member $member, ?MembershipPlan $plan): array
    {
        $latest = $member->memberships()
            ->whereIn('status', [Membership::ACTIVE, Membership::FROZEN, Membership::SCHEDULED])
            ->orderByDesc('ends_on')
            ->first();

        $latestAny = $latest ?? $member->memberships()->whereIn('status', [Membership::EXPIRED])->orderByDesc('ends_on')->first();
        $plan ??= $latestAny?->plan;

        if (! $plan) {
            throw new BusinessRuleException('membership.no_plan', 'اختر الباقة للتجديد.', 'membership_plan_id');
        }

        $today = CarbonImmutable::today();
        // A frozen period has not ended where its date says: the renewal follows it, and moves when it resumes.
        // So has one waiting for her first day (2026-12-10): the renewal waits behind it and moves when it starts.
        $start = $latest && ($latest->ends_on->gte($today) || $latest->status === Membership::FROZEN || $latest->isWaiting()) ? $latest->ends_on->addDay() : $today;

        // A renewal starts where the current period ends, whatever start date the request still carries.
        return [$plan, $latestAny ? Membership::KIND_RENEWAL : Membership::KIND_NEW, [
            'starts_on' => $start->toDateString(),
            'previous_membership_id' => $latestAny?->id,
        ]];
    }

    /**
     * «الانتقال لباقة أعلى» (owner's choice, 2026-12-10): she pays the higher plan's price less what her current one is
     * worth (paidValue), and the higher plan runs from the same start day, with the freeze days she already took. Only
     * up: a dearer plan that does not end before the current one; not from a frozen membership (or one with a freeze booked), nor from one
     * that ended. The current membership keeps working until the difference is paid; then it is replaced (activate()).
     * A membership waiting for her first day moves up still waiting.
     *
     * @param  array{coupon_code?: string|null, discount?: string|float|null, notes?: string|null, branch_id?: int|null}  $options
     */
    public function upgrade(Membership $current, MembershipPlan $plan, array $options = []): Membership
    {
        $terms = $this->upgradeTerms($current, $plan);

        return $this->create($current->member, $plan, Membership::KIND_UPGRADE, $options + [
            'starts_on' => $terms['starts_on']->toDateString(),
            'ends_on' => $terms['ends_on'],
            'starts_on_activation' => $terms['waiting'],
            'previous_membership_id' => $current->id,
            'credit' => $terms['value'],
            'freeze_days_used' => (int) $current->freeze_days_used,
            'freezes_count' => (int) $current->freezes_count,
            'branch_id' => $current->branch_id,
        ]);
    }

    /**
     * What a move up from $current to $plan would be, or why it may not be.
     *
     * @return array{value: string, starts_on: CarbonImmutable, ends_on: CarbonImmutable, waiting: bool}
     */
    public function upgradeTerms(Membership $current, MembershipPlan $plan): array
    {
        if ($current->status === Membership::FROZEN || $current->openFreeze()->exists()) {
            throw new BusinessRuleException('membership.upgrade_frozen', 'الاشتراك مجمّد أو عليه تجميد مجدول. استأنفيه أو ألغي التجميد المجدول أولًا.');
        }
        if (! in_array($current->status, [Membership::ACTIVE, Membership::SCHEDULED], true)) {
            throw new BusinessRuleException('membership.upgrade_inactive', 'الانتقال لباقة أعلى من اشتراك قائم فقط؛ للمنتهية بيعي اشتراكًا جديدًا.');
        }
        if ($plan->id === $current->membership_plan_id) {
            throw new BusinessRuleException('membership.upgrade_same', 'اختاري باقة مختلفة.', 'membership_plan_id');
        }
        $gift = GiftMembership::where('membership_id', $current->id)->first(['id', 'price']);
        $reference = $gift ? Money::normalize($gift->price) : Money::normalize($current->price);
        if (Money::cmp($plan->price, $reference) <= 0) {
            throw new BusinessRuleException('membership.upgrade_not_higher', 'الانتقال لباقة أعلى سعرًا فقط؛ لا نزول لباقة أقل.', 'membership_plan_id');
        }
        $start = $current->starts_on;
        $end = $plan->endDateFrom($start)->addDays((int) $current->freeze_days_used);
        // The same length is fine (more for the same days); one ending before the current one is not a move up.
        // One waiting for her first day has only provisional dates: it is not over, whatever they say.
        if ((! $current->isWaiting() && $end->lt(CarbonImmutable::today())) || $end->lt($current->ends_on)) {
            throw new BusinessRuleException('membership.upgrade_shorter', 'هذه الباقة تنتهي قبل الحالية؛ بيعي تجديدًا بدلًا منها.', 'membership_plan_id');
        }

        return ['value' => $this->paidValue($current), 'starts_on' => $start, 'ends_on' => $end, 'waiting' => (bool) $current->starts_on_activation];
    }

    /**
     * What her current membership is worth when she moves up (2026-12-10): what was paid for its plan — its price less
     * its discount, without taking off the credit it carried (that credit was money paid before, in the chain of moves
     * up); a gift is worth what the gift cost. Signup fees are never part of it.
     */
    public function paidValue(Membership $membership): string
    {
        $gift = GiftMembership::where('membership_id', $membership->id)->first(['id', 'price']);
        $value = $gift ? Money::normalize($gift->price) : Money::sub($membership->price, $membership->discount);

        return Money::max($value, 0);
    }

    /**
     * Value of the days not yet used, pro rata on what was paid for the plan (fees excluded). A period redeemed from a
     * gift (#192) costs nothing on its own invoice: what was paid for it is the gift's price, paid once on the gift's
     * invoice. The upgrade that spends this credit cancels the period when it is paid, so the value is used once.
     */
    public function unusedValue(Membership $membership, ?CarbonImmutable $today = null): string
    {
        $today ??= CarbonImmutable::today();
        $gift = GiftMembership::where('membership_id', $membership->id)->first(['id', 'price']);
        $paidForPlan = $gift
            ? Money::normalize($gift->price)
            : Money::sub(Money::sub($membership->price, $membership->discount), $membership->credit_applied);
        $paidForPlan = Money::max($paidForPlan, 0);
        $remaining = $membership->daysRemaining($today);
        $total = max(1, $membership->totalDays());

        return Money::mul($paidForPlan, min(1, $remaining / $total));
    }

    /** @param array<string, mixed> $options */
    private function create(Member $member, MembershipPlan $plan, string $kind, array $options): Membership
    {
        return DB::transaction(function () use ($member, $plan, $kind, $options) {
            [$membership, $lines] = $this->pending($member, $plan, $kind, $options);
            $gift = $options['gift'] ?? null;
            $credit = Money::normalize($membership->credit_applied);

            $invoice = $this->invoices->issue($member, $lines, [
                'type' => 'membership',
                'branch_id' => $membership->branch_id,
                'notes' => match (true) {
                    $gift !== null => 'مدفوعة بهدية: الفاتورة '.($gift->invoice?->number ?? '').'. لا مبلغ على المستلم.',
                    Money::isZero($credit) => null,
                    default => 'رصيد مستخدم من الاشتراك السابق: '.$credit,
                },
            ]);

            // A sign-up on the website pays on the next screen: no invoice message before she has had the chance to
            // (owner's decision 2026-11-23). The payment and the activation are still announced as they happen.
            if (($options['invoice_message'] ?? true) === false) {
                $this->issuedOn($membership, $invoice, false);
                $this->announce($membership, notify: false);

                return $membership->refresh();
            }

            return $this->issuedOn($membership, $invoice);
        });
    }

    /**
     * The membership, pending, and its invoice lines (the plan, the signup fee of a first one), with every check a sale
     * makes; its invoice is the caller's. Inside the caller's transaction: the member's lock is held until it ends.
     *
     * @param  array<string, mixed>  $options
     * @return array{0: Membership, 1: list<array<string, mixed>>}
     */
    private function pending(Member $member, MembershipPlan $plan, string $kind, array $options): array
    {
        // A paid gift (#192) is redeemed into the plan it was bought for, even if that plan is no longer sold.
        if (! isset($options['gift']) && ! $plan->is_active) {
            throw new BusinessRuleException('membership.plan_inactive', 'هذه الباقة غير متاحة للبيع.', 'membership_plan_id');
        }
        // An offer is sold between its dates only, wherever it is sold (the desk too). A sale paid online while the
        // offer stood is made when Paymob confirms the money, even after its last day (MembershipCheckouts::complete).
        if (! isset($options['gift']) && empty($options['offer_honoured']) && ($refusal = $plan->offerRefusal())) {
            throw new BusinessRuleException('membership.offer_window', $refusal, 'membership_plan_id');
        }

        if ($member->status === Member::BLOCKED) {
            throw new BusinessRuleException('member.blocked', 'حساب المشترك موقوف.');
        }

        return DB::transaction(function () use ($member, $plan, $kind, $options) {
            /** @var GiftMembership|null $gift redeemed by GiftService::redeem(), which holds its lock */
            $gift = $options['gift'] ?? null;
            // One sale awaiting payment per member: a second one (a renewal on top, another upgrade carrying the same
            // credit) would overlap periods or spend the credit twice once both are paid. The portal already refused it.
            Member::whereKey($member->id)->lockForUpdate()->first();
            $waiting = Membership::where('member_id', $member->id)->where('status', Membership::PENDING)->with('invoice:id,number')->first();
            if ($waiting) {
                throw new BusinessRuleException('membership.pending', 'للمشترك اشتراك بانتظار الدفع'.($waiting->invoice ? ' (الفاتورة '.$waiting->invoice->number.')' : '').'. أكمل دفعه أو ألغِه قبل بيع اشتراك آخر.', 'membership_plan_id');
            }
            $start = CarbonImmutable::parse($options['starts_on'] ?? today())->startOfDay();
            // A move up gives its own end (its plan from the same start, with the freeze days already taken).
            $end = isset($options['ends_on']) ? CarbonImmutable::instance($options['ends_on'])->startOfDay() : ($gift ? $gift->durationPlan() : $plan)->endDateFrom($start);
            // An upgrade replaces the period it starts in, and moves the ones after it, when it is paid (activate()).
            if ($kind !== Membership::KIND_UPGRADE) {
                $this->assertNoOverlap($member, $start, $end, isset($options['starts_on']) ? 'starts_on' : 'membership_plan_id');
            }

            $isFirst = ! $member->memberships()->whereNot('status', Membership::CANCELLED)->exists();
            $signupFee = $kind === Membership::KIND_NEW && $isFirst && ! $gift ? Money::normalize($plan->signup_fee) : '0.000';
            // A gift was paid on its own invoice: the recipient's period costs nothing, so the money is counted once.
            $price = $gift ? '0.000' : Money::normalize($plan->price);

            $credit = Money::normalize($options['credit'] ?? 0);
            if (Money::cmp($credit, $price) > 0) {
                $credit = $price;
            }

            $coupon = null;
            $discount = '0.000';
            if (! empty($options['coupon_code'])) {
                $coupon = $this->coupons->validate($options['coupon_code'], $member, $plan, Money::sub($price, $credit));
                $discount = $coupon->discountFor(Money::sub($price, $credit));
            }

            if (! empty($options['discount'])) {
                $discount = Money::add($discount, $options['discount']);
            }

            if (Money::cmp(Money::add($discount, $credit), $price) > 0) {
                throw new BusinessRuleException('membership.discount', 'الخصم أكبر من سعر الباقة.', 'discount');
            }

            $membership = Membership::create([
                'branch_id' => $options['branch_id'] ?? $member->branch_id,
                'member_id' => $member->id,
                'membership_plan_id' => $plan->id,
                'previous_membership_id' => $options['previous_membership_id'] ?? null,
                'coupon_id' => $coupon?->id,
                'kind' => $kind,
                'status' => Membership::PENDING,
                'starts_on' => $start,
                'ends_on' => $end,
                'price' => $price,
                'signup_fee' => $signupFee,
                'discount' => $discount,
                'credit_applied' => $credit,
                'total' => Money::sub(Money::add($price, $signupFee), Money::add($discount, $credit)),
                // The freezes she already took stay counted on a move up (2026-12-10).
                'freeze_days_used' => (int) ($options['freeze_days_used'] ?? 0),
                'freezes_count' => (int) ($options['freezes_count'] ?? 0),
                'sessions_used' => (int) ($options['sessions_used'] ?? 0),
                'sessions_total' => $gift ? ($gift->plan_snapshot['sessions_limit'] ?? null) : $plan->sessions_limit,
                // A gift keeps the terms it was bought with.
                'plan_snapshot' => $gift ? array_diff_key($gift->plan_snapshot, array_flip(['name_en', 'duration_label'])) : $plan->snapshot(),
                'notes' => $gift ? 'هدية '.$gift->number : ($options['notes'] ?? null),
                // A new member not enrolled yet starts on her first day, not on the sale's (owner's rule, 2026-12-10),
                // unless staff chose another day themselves (she began training, then paid; or a day ahead).
                'starts_on_activation' => $options['starts_on_activation'] ?? ($kind === Membership::KIND_NEW && $member->enrolled_at === null
                    && (empty($options['starts_on']) || $start->equalTo(CarbonImmutable::today()))),
                'created_by' => Auth::guard('web')->id(),
            ]);

            $this->event($membership, 'created', ['kind' => $kind, 'total' => $membership->total]);
            // A website sign-up that waited for the desk is no longer waiting (StaffAlerts::websiteSignup).
            app(StaffAlerts::class)->websiteSignupSold($member->id);

            if ($coupon) {
                $this->coupons->redeem($coupon, $member, $membership, $discount);
            }

            $kindLabel = self::KIND_LABELS[$kind];
            $lines = [[
                'description' => ($gift ? 'هدية '.$gift->number.' — '.($gift->plan_snapshot['name'] ?? $plan->name) : $kindLabel.' — '.$plan->name)
                    .' (من '.$start->format('Y-m-d').' إلى '.$end->format('Y-m-d').')',
                'unit_price' => $price,
                'discount' => Money::add($discount, $credit),
                'itemable' => $membership,
            ]];
            if (! Money::isZero($signupFee)) {
                $lines[] = ['description' => 'رسوم التسجيل', 'unit_price' => $signupFee, 'itemable' => $membership];
            }

            return [$membership, $lines];
        });
    }

    /**
     * A sale or a renewal never covers a day that another paid, scheduled or frozen period of the member covers (#70),
     * whatever the plan: the same days would be paid twice and counted twice, and a freeze would stop only one of them.
     * A period sold after a frozen one waits behind it (heldByFreeze) and moves back with it when it resumes (pushBack),
     * so the frozen period's dates are compared as they stand. A renewal starts the day after the last period, so it
     * always passes. Read under the member's lock taken in create(), so two sales at once are checked one after the
     * other. Overlaps already in the data are left as they are.
     */
    private function assertNoOverlap(Member $member, CarbonImmutable $start, CarbonImmutable $end, string $field, ?int $except = null): void
    {
        $covering = Membership::where('member_id', $member->id)
            ->when($except, fn ($q) => $q->whereKeyNot($except))
            ->whereIn('status', [Membership::ACTIVE, Membership::SCHEDULED, Membership::FROZEN])
            ->where('starts_on', '<=', $end->toDateString())
            ->where('ends_on', '>=', $start->toDateString())
            ->orderBy('starts_on')
            ->first();

        if ($covering) {
            throw new BusinessRuleException('membership.overlap', 'للمشترك اشتراك حالته «'.(Membership::STATUS_LABELS[$covering->status] ?? '').'»'
                .' يغطي هذه الأيام (من '.$covering->starts_on->format('Y-m-d').' إلى '.$covering->ends_on->format('Y-m-d').'). '
                .'اختر «تجديد» ليبدأ الاشتراك الجديد بعد نهايته، أو «ترقية» لتغيير الباقة.', $field);
        }
    }

    /**
     * Called when the membership's invoice is fully paid.
     *
     * The period is the one that was sold and printed on the invoice: a start chosen before the payment (a member who
     * began training, then paid) is kept, and so is the period of a sale paid late. The payment keeps its own real date.
     */
    public function activate(Membership $membership, ?CarbonImmutable $today = null): Membership
    {
        $today ??= CarbonImmutable::today();
        $membership = Membership::whereKey($membership->id)->lockForUpdate()->firstOrFail();

        if ($membership->status !== Membership::PENDING) {
            return $membership;
        }

        $membership->status = match (true) {
            // Waiting for her first day: scheduled whatever its provisional dates (startOnActivation starts it).
            (bool) $membership->starts_on_activation => Membership::SCHEDULED,
            $membership->starts_on->gt($today), $membership->heldByFreeze() => Membership::SCHEDULED,
            $membership->ends_on->lt($today) => Membership::EXPIRED,
            default => Membership::ACTIVE,
        };
        $membership->activated_at = now();
        $membership->save();

        $this->event($membership, 'activated', ['status' => $membership->status, 'paid_on' => $today->toDateString(),
            'starts_on' => $membership->starts_on->toDateString(), 'ends_on' => $membership->ends_on->toDateString()]);

        // An upgrade whose own period went by unpaid replaces nothing: the membership the member still has stays.
        if ($membership->kind === Membership::KIND_UPGRADE && $membership->previous_membership_id && $membership->status !== Membership::EXPIRED) {
            $previous = Membership::whereKey($membership->previous_membership_id)->lockForUpdate()->first();
            if ($previous && in_array($previous->status, [Membership::ACTIVE, Membership::FROZEN, Membership::SCHEDULED], true)) {
                $previous->forceFill([
                    'status' => Membership::CANCELLED,
                    'cancelled_at' => now(),
                    'cancel_reason' => 'upgraded',
                ])->save();
                $previous->openFreeze?->update(['ended_on' => $today, 'days' => 0]);
                // The same period (2026-12-10): the classes she already used stay used on the plan above. Those of her
                // future bookings are counted when the bookings move to it (BookingService::carryFuture), not twice.
                $moving = Booking::where('membership_id', $previous->id)->where('status', Booking::BOOKED)->where('consumed_session', true)
                    ->whereHas('session', fn ($q) => $q->where('starts_at', '>', $previous->cancelled_at ?? now()))->count();
                $membership->forceFill(['sessions_used' => (int) $membership->sessions_used + max(0, (int) $previous->sessions_used - $moving)])->save();
                $this->event($previous, 'upgraded', ['to' => $membership->id]);
                // What hung on the old period moves to the new one: a renewal already sold now, its future bookings once
                // this transaction (the payment's) has committed.
                $this->settleBookingsAfterCommit($previous);
                $this->pushBack($membership, $previous->ends_on);
            }
        }

        MembershipActivated::dispatch($membership);

        return $membership;
    }

    /**
     * Freeze an active membership from today, or from a later day she chose (owner's decision, 2026-12-01): a freeze
     * that starts later is kept on the membership, which stays active until that day (runDailyTransitions starts it).
     * With days, it ends by itself after them; the end date moves forward by the days actually frozen.
     */
    public function freeze(Membership $membership, ?int $days, ?string $reason = null, ?CarbonImmutable $today = null, ?CarbonImmutable $startsOn = null): Membership
    {
        $today ??= CarbonImmutable::today();
        $startsOn = $startsOn && $startsOn->gt($today) ? $startsOn->startOfDay() : $today;

        return DB::transaction(function () use ($membership, $days, $reason, $today, $startsOn) {
            $membership = Membership::whereKey($membership->id)->lockForUpdate()->firstOrFail();
            $rules = $membership->plan_snapshot;

            if ($membership->status !== Membership::ACTIVE) {
                throw new BusinessRuleException('freeze.inactive', 'يمكن تجميد اشتراك نشط فقط.');
            }
            if ($membership->openFreeze()->exists()) {
                throw new BusinessRuleException('freeze.scheduled', 'لهذا الاشتراك تجميد مجدول بالفعل؛ ألغه أولًا لتحديد موعد آخر.', 'starts_on');
            }
            if ($startsOn->gt($today) && $startsOn->gt($membership->ends_on)) {
                throw new BusinessRuleException('freeze.after_end', 'تاريخ بداية التجميد بعد انتهاء الاشتراك ('.$membership->ends_on->toDateString().').', 'starts_on');
            }
            if (! ($rules['freeze_allowed'] ?? false)) {
                throw new BusinessRuleException('freeze.not_allowed', 'هذه الباقة لا تسمح بالتجميد.');
            }
            if (($used = self::freezesUsedUp($membership)) !== null) {
                throw new BusinessRuleException($used[0], $used[1]);
            }
            $maxDays = (int) ($rules['max_freeze_days'] ?? 0);
            $left = $maxDays > 0 ? $maxDays - $membership->freeze_days_used : null;
            if ($days !== null && ($days < 1 || ($left !== null && $days > $left))) {
                throw new BusinessRuleException('freeze.days', 'عدد أيام التجميد غير مسموح (المتاح: '.($left ?? '∞').').', 'days');
            }
            $days ??= $left;

            $membership->freezes()->create([
                'starts_on' => $startsOn,
                'planned_end_on' => $days ? $startsOn->addDays($days) : null,
                'reason' => $reason,
                'created_by' => Auth::guard('web')->id(),
            ]);

            if ($startsOn->gt($today)) {
                $membership->forceFill(['freezes_count' => $membership->freezes_count + 1])->save();
                $this->event($membership, 'freeze_scheduled', ['days' => $days, 'reason' => $reason, 'starts_on' => $startsOn->toDateString()]);

                return $membership;
            }

            $membership->forceFill([
                'status' => Membership::FROZEN,
                'freezes_count' => $membership->freezes_count + 1,
            ])->save();

            // Bookings during the freeze would consume a membership she cannot use; so would those on the paid periods
            // after it, which now wait for the resume (heldByFreeze), book nothing and do not open the door. Released once
            // the freeze has committed (BookingService::settleFrozen), never under its lock on the membership.
            $this->settleBookingsAfterCommit($membership);

            $this->event($membership, 'frozen', ['days' => $days, 'reason' => $reason]);
            MembershipFrozen::dispatch($membership);

            return $membership;
        });
    }

    /**
     * The plan's freezes, or its freeze days, all used: why no other freeze is allowed (freeze() refuses it in these
     * words; the member's page shows them instead of the button, RCP-13). Null while one is left.
     *
     * @return array{0: string, 1: string}|null [code, message]
     */
    public static function freezesUsedUp(Membership $membership): ?array
    {
        $rules = $membership->plan_snapshot ?? [];
        $maxFreezes = (int) ($rules['max_freezes'] ?? 0);
        if ($maxFreezes > 0 && $membership->freezes_count >= $maxFreezes) {
            return ['freeze.count', 'تم استهلاك عدد مرات التجميد المسموحة.'];
        }
        $maxDays = (int) ($rules['max_freeze_days'] ?? 0);
        if ($maxDays > 0 && $maxDays - $membership->freeze_days_used <= 0) {
            return ['freeze.days', 'تم استهلاك أيام التجميد المسموحة.'];
        }

        return null;
    }

    /** A freeze set for a later day, called off before it began: nothing was frozen, and it is not counted. */
    public function cancelScheduledFreeze(Membership $membership): Membership
    {
        return DB::transaction(function () use ($membership) {
            $membership = Membership::whereKey($membership->id)->lockForUpdate()->firstOrFail();
            $freeze = $membership->openFreeze()->first();
            if ($membership->status !== Membership::ACTIVE || ! $freeze) {
                throw new BusinessRuleException('freeze.none_scheduled', 'لا يوجد تجميد مجدول لهذا الاشتراك.');
            }
            $freeze->delete();
            $membership->forceFill(['freezes_count' => max(0, $membership->freezes_count - 1)])->save();
            $this->event($membership, 'freeze_cancelled', ['starts_on' => $freeze->starts_on->toDateString()]);

            return $membership;
        });
    }

    /** A freeze set for a later day begins: the membership is frozen from then, as if frozen on that day. */
    private function startScheduledFreeze(Membership $membership, CarbonImmutable $today): bool
    {
        return DB::transaction(function () use ($membership, $today) {
            $membership = Membership::whereKey($membership->id)->lockForUpdate()->first();
            $freeze = $membership?->openFreeze()->first();
            if (! $membership || $membership->status !== Membership::ACTIVE || ! $freeze || $freeze->starts_on->gt($today)) {
                return false;
            }
            $membership->forceFill(['status' => Membership::FROZEN])->save();
            $this->settleBookingsAfterCommit($membership);
            $this->event($membership, 'frozen', ['days' => $freeze->planned_end_on ? (int) $freeze->starts_on->diffInDays($freeze->planned_end_on) : null, 'reason' => $freeze->reason, 'scheduled' => true]);
            MembershipFrozen::dispatch($membership);

            return true;
        });
    }

    /** Resume a frozen membership; the end date moves forward by the days spent frozen. */
    public function resume(Membership $membership, ?CarbonImmutable $today = null): Membership
    {
        $today ??= CarbonImmutable::today();

        return DB::transaction(function () use ($membership, $today) {
            // The member first, as a sale takes it (create()): a period being sold meanwhile is saved before the resume
            // reads what it moves back (pushBack), so it moves with the others and no day is covered twice (#70).
            Member::whereKey($membership->member_id)->lockForUpdate()->first();
            $membership = Membership::whereKey($membership->id)->lockForUpdate()->firstOrFail();

            if ($membership->status !== Membership::FROZEN) {
                throw new BusinessRuleException('resume.not_frozen', 'الاشتراك ليس مجمّدًا.');
            }

            $freeze = $membership->openFreeze()->first();
            $resumeOn = $freeze?->planned_end_on && $freeze->planned_end_on->lt($today) ? $freeze->planned_end_on : $today;
            $days = $freeze ? (int) $freeze->starts_on->diffInDays($resumeOn) : 0;

            $maxDays = (int) ($membership->plan_snapshot['max_freeze_days'] ?? 0);
            if ($maxDays > 0) {
                $days = min($days, max(0, $maxDays - $membership->freeze_days_used));
            }

            $freeze?->update(['ended_on' => $resumeOn, 'days' => $days, 'resumed_by' => Auth::guard('web')->id()]);

            $endedOn = $membership->ends_on;
            $membership->forceFill([
                'status' => Membership::ACTIVE,
                'ends_on' => $membership->ends_on->addDays($days),
                'freeze_days_used' => $membership->freeze_days_used + $days,
            ])->save();
            $this->pushBack($membership, $endedOn);

            $this->event($membership, 'resumed', ['days' => $days, 'new_end' => $membership->ends_on->toDateString()]);
            MembershipResumed::dispatch($membership);

            return $membership;
        });
    }

    public function cancel(Membership $membership, string $reason): Membership
    {
        return DB::transaction(function () use ($membership, $reason) {
            // The invoice before the membership, the order every payment takes (the invoice, then InvoicePaid activating
            // the membership): a cancellation and a payment at once then wait for each other instead of deadlocking
            // (SQLSTATE 40P01), and what the invoice holds is read under its lock. Its id is set once, when it is sold.
            $invoiceId = Membership::whereKey($membership->id)->value('invoice_id');
            if ($invoiceId) {
                Invoice::whereKey($invoiceId)->lockForUpdate()->first();
            }
            $membership = Membership::whereKey($membership->id)->lockForUpdate()->firstOrFail();

            if (in_array($membership->status, [Membership::CANCELLED, Membership::EXPIRED], true)) {
                throw new BusinessRuleException('membership.closed', 'الاشتراك منتهٍ أو ملغى بالفعل.');
            }

            $wasPending = $membership->status === Membership::PENDING;

            // A sale with money on it is not withdrawn behind finance: its invoice would stay open, and paying the rest
            // would activate nothing. The payment is cancelled (or refunded) in finance first.
            $invoice = $membership->invoice;
            if ($wasPending && $invoice && (! Money::isZero($invoice->paid_total) || $invoice->payments()->where('status', Payment::PENDING)->exists())) {
                throw new BusinessRuleException('membership.partly_paid', 'على فاتورة هذا الاشتراك '.$invoice->number.' دفعة مسجّلة. ألغِ الدفعة أو ردّها من المالية أولًا، ثم ألغِ الاشتراك.');
            }
            // Sold on a customer invoice with other lines (the invoice catalogue): withdrawing it here would void the
            // whole invoice — the products, the other services — behind finance. The invoice is voided there instead,
            // which withdraws the memberships still pending on it and nothing else (cancelForVoidedInvoice).
            if ($wasPending && $invoice && $invoice->items()->where(fn ($q) => $q->whereNull('itemable_type')->orWhere('itemable_type', '!=', 'membership')->orWhere('itemable_id', '!=', $membership->id))->exists()) {
                throw new BusinessRuleException('membership.shared_invoice', 'هذا الاشتراك على الفاتورة '.$invoice->number.' مع أصناف أخرى. ألغِ الفاتورة من «فواتير العملاء»، فيُلغى الاشتراك المعلّق معها دون غيره.');
            }

            $membership->forceFill([
                'status' => Membership::CANCELLED,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
                'cancelled_by' => Auth::guard('web')->id(),
            ])->save();

            $membership->openFreeze?->update(['ended_on' => today(), 'days' => 0]);
            $this->settleBookingsAfterCommit($membership);

            if ($wasPending) {
                $this->coupons->release($membership);
            }

            // An unpaid sale is simply withdrawn; money already taken is refunded by finance.
            if ($wasPending && $membership->invoice && Money::isZero($membership->invoice->paid_total) && Money::isZero($membership->invoice->credited_total) && $membership->invoice->isOpen()) {
                $this->invoices->void($membership->invoice, 'إلغاء الاشتراك: '.$reason);
            }

            $this->event($membership, 'cancelled', ['reason' => $reason]);
            MembershipCancelled::dispatch($membership);

            return $membership;
        });
    }

    /**
     * The bookings of a membership just cancelled, frozen or expired, carried or released (BookingService::settle) once
     * the transaction holding this membership has committed — outside its locks, so it never waits on a class while a
     * booking waits on the membership. A failure here, or a crash before it, leaves the bookings as they were (booked on
     * that membership) for gym:settle-bookings, every minute; it is not this transaction's failure.
     */
    private function settleBookingsAfterCommit(Membership $membership): void
    {
        $id = $membership->id;
        DB::afterCommit(function () use ($id) {
            try {
                if ($membership = Membership::find($id)) {
                    app(BookingService::class)->settle($membership);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /** Withdraw pending memberships whose invoice was voided. */
    public function cancelForVoidedInvoice(Invoice $invoice): void
    {
        Membership::where('invoice_id', $invoice->id)->where('status', Membership::PENDING)->get()
            ->each(function (Membership $m) {
                $m->forceFill(['status' => Membership::CANCELLED, 'cancelled_at' => now(), 'cancel_reason' => 'invoice_voided'])->save();
                $this->coupons->release($m);
                $this->event($m, 'cancelled', ['reason' => 'invoice_voided']);
            });
    }

    /**
     * Daily housekeeping for the current tenant: start scheduled periods,
     * resume freezes that reached their planned end, expire finished periods.
     *
     * @return array{started: int, resumed: int, expired: int}
     */
    public function runDailyTransitions(?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $counts = ['started' => 0, 'resumed' => 0, 'expired' => 0, 'frozen' => 0];
        // By id, not by offset: each row leaves the filter as it is handled, and paging by offset skipped every other page.

        // Freezes set for a later day begin on it (before the resumes below: one already over resumes the same run).
        Membership::where('status', Membership::ACTIVE)
            ->whereHas('openFreeze', fn ($q) => $q->where('starts_on', '<=', $today))
            ->eachById(function (Membership $m) use ($today, &$counts) {
                $counts['frozen'] += (int) $this->startScheduledFreeze($m, $today);
            });

        Membership::where('status', Membership::FROZEN)
            ->whereHas('openFreeze', fn ($q) => $q->whereNotNull('planned_end_on')->where('planned_end_on', '<=', $today))
            ->eachById(function (Membership $m) use ($today, &$counts) {
                $this->resume($m, $today);
                $counts['resumed']++;
            });

        // Each period is read again under its lock before its status changes: staff may have cancelled, frozen or moved
        // it since the list was read, and writing the status from that copy brought a cancelled period back to life.
        // A membership waiting for her first day is started by that day (startOnActivation), never by the clock.
        Membership::where('status', Membership::SCHEDULED)->where('starts_on', '<=', $today)->where('starts_on_activation', false)
            ->eachById(function (Membership $m) use ($today, &$counts) {
                $started = DB::transaction(function () use ($m, $today) {
                    $m = Membership::whereKey($m->id)->lockForUpdate()->first();
                    if (! $m || $m->status !== Membership::SCHEDULED || $m->starts_on->gt($today) || $m->heldByFreeze()) {
                        return false; // changed since it was read, or waits for the frozen period to resume (which moves it back)
                    }
                    $m->forceFill(['status' => Membership::ACTIVE])->save();
                    $this->event($m, 'started');

                    return true;
                });
                $counts['started'] += (int) $started;
            });

        Membership::where('status', Membership::ACTIVE)->where('ends_on', '<', $today)
            ->eachById(function (Membership $m) use ($today, &$counts) {
                $m = DB::transaction(function () use ($m, $today) {
                    $m = Membership::whereKey($m->id)->lockForUpdate()->first();
                    if (! $m || $m->status !== Membership::ACTIVE || ! $m->ends_on->lt($today)) {
                        return null; // cancelled, frozen or extended since it was read
                    }
                    $m->forceFill(['status' => Membership::EXPIRED])->save();

                    return $m;
                });
                if (! $m) {
                    return;
                }
                $this->settleBookingsAfterCommit($m); // its own transaction has committed: at once
                $this->event($m, 'expired');
                MembershipExpired::dispatch($m);
                $counts['expired']++;
            });

        return $counts;
    }

    /**
     * Her first day (owner's rule, 2026-12-10): a membership waiting for it starts on $day — enrolment or her first entry
     * let in, whichever comes first — and lasts its plan's length from there; later periods move back with it. Under
     * the row's lock, once: whoever comes second finds it started and changes nothing. The invoice is not touched.
     */
    public function startOnActivation(Membership $membership, CarbonImmutable $day): bool
    {
        return DB::transaction(function () use ($membership, $day) {
            $membership = Membership::whereKey($membership->id)->lockForUpdate()->first();
            if (! $membership || ! $membership->isWaiting()) {
                return false;
            }
            $day = $day->startOfDay();
            $gift = GiftMembership::where('membership_id', $membership->id)->first();
            $from = $membership->starts_on;
            $oldEnd = $membership->ends_on;
            $end = ($gift ? $gift->durationPlan() : $membership->plan)->endDateFrom($day);
            $membership->forceFill(['starts_on' => $day, 'ends_on' => $end, 'status' => Membership::ACTIVE, 'starts_on_activation' => false])->save();
            $this->pushBack($membership, $oldEnd);
            $this->event($membership, 'started_on_activation', ['from' => $from->toDateString(), 'to' => $day->toDateString(), 'ends_on' => $end->toDateString()]);
            // Announced now, with its real dates: its payment did not announce it (MemberNotifier::membershipActivated).
            MembershipActivated::dispatch($membership);

            return true;
        });
    }

    /**
     * A new start for a membership she has not used yet (2026-12-10): from today on, its length kept, her later periods
     * moved back with it; never over another of her periods. Not one she was let in with, nor a frozen one. A
     * membership waiting for her first day waits no more: the day is now chosen. The invoice is not touched.
     */
    public function changeStart(Membership $membership, CarbonImmutable $start, string $reason): Membership
    {
        $start = $start->startOfDay();
        if ($start->lt(CarbonImmutable::today())) {
            throw new BusinessRuleException('membership.start_past', 'اختاري تاريخ بداية من اليوم فصاعدًا.', 'starts_on');
        }

        return DB::transaction(function () use ($membership, $start, $reason) {
            Member::whereKey($membership->member_id)->lockForUpdate()->first();
            $membership = Membership::whereKey($membership->id)->lockForUpdate()->firstOrFail();
            if (! in_array($membership->status, [Membership::ACTIVE, Membership::SCHEDULED], true) || $membership->openFreeze()->exists()) {
                throw new BusinessRuleException('membership.start_status', 'يُعدَّل تاريخ البداية لاشتراك قائم غير مجمّد فقط.', 'starts_on');
            }
            if (CheckIn::where('membership_id', $membership->id)->where('result', 'allowed')->exists()) {
                throw new BusinessRuleException('membership.used', 'دخلت المشتركة النادي بهذا الاشتراك، فلا يُغيَّر تاريخ بدايتها.', 'starts_on');
            }

            $from = $membership->starts_on;
            $oldEnd = $membership->ends_on;
            $wasWaiting = $membership->isWaiting();
            $end = $oldEnd->addDays((int) round($from->diffInDays($start, false)));
            $membership->forceFill([
                'starts_on' => $start, 'ends_on' => $end, 'starts_on_activation' => false,
                'status' => $start->gt(CarbonImmutable::today()) ? Membership::SCHEDULED : Membership::ACTIVE,
            ])->save();
            $this->pushBack($membership, $oldEnd);
            $this->assertNoOverlap($membership->member, $start, $end, 'starts_on', $membership->id);
            $this->event($membership, 'start_changed', ['from' => $from->toDateString(), 'to' => $start->toDateString(), 'ends_on' => $end->toDateString(), 'reason' => $reason]);
            // Its activation was held for her first day: with a day chosen now, it is announced with its real dates.
            if ($wasWaiting) {
                MembershipActivated::dispatch($membership);
            }

            return $membership;
        });
    }

    /** On enrolment: each of her memberships waiting for her first day starts today. */
    public function startWaitingFor(Member $member, CarbonImmutable $day): int
    {
        return Membership::where('member_id', $member->id)->where('status', Membership::SCHEDULED)->where('starts_on_activation', true)->get()
            ->filter(fn (Membership $m) => $this->startOnActivation($m, $day))->count();
    }

    /**
     * The member's later periods (sold or paid, not started) move back by as many days as this one now ends after
     * `$endedOn`, keeping their length: a freeze or an upgrade never leaves two periods running together.
     */
    private function pushBack(Membership $membership, CarbonImmutable $endedOn): void
    {
        $days = (int) round($endedOn->diffInDays($membership->ends_on));
        if ($days <= 0) {
            return;
        }

        Membership::where('member_id', $membership->member_id)->whereKeyNot($membership->id)
            ->whereIn('status', [Membership::PENDING, Membership::SCHEDULED])
            ->where('starts_on', '>', $endedOn)
            ->lockForUpdate()->get()
            ->each(function (Membership $later) use ($days) {
                $later->forceFill(['starts_on' => $later->starts_on->addDays($days), 'ends_on' => $later->ends_on->addDays($days)])->save();
                $this->event($later, 'moved', ['days' => $days, 'starts_on' => $later->starts_on->toDateString()]);
            });
    }

    /** @param array<string, mixed> $data */
    private function event(Membership $membership, string $type, array $data = []): void
    {
        $membership->events()->create([
            'type' => $type,
            'data' => $data ?: null,
            'user_id' => Auth::guard('web')->id(),
        ]);

        $this->audit->log('membership.'.$type, $membership, $data);
    }
}
