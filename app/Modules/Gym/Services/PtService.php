<?php

namespace App\Modules\Gym\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Notifications\StaffAlerts;
use App\Core\Support\BusinessRuleException;
use App\Core\Tenancy\BranchContext;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Services\InvoiceService;
use App\Modules\Gym\Events\PtSessionBooked;
use App\Modules\Gym\Events\PtSessionCancelled;
use App\Modules\Gym\Events\PtSubscriptionActivated;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\GiftMembership;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Models\TrainerAvailability;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Personal training: packages sold, then sessions booked inside the trainer's availability. */
final class PtService
{
    /** Where the booking locks sit among PostgreSQL's advisory locks: (TRAINER_LOCKS, trainer id), (MEMBER_LOCKS, member id). */
    public const TRAINER_LOCKS = 74202;

    public const MEMBER_LOCKS = 74203;

    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Sell a package: pending until its invoice is paid. The invoice belongs to the branch where it is sold (the point
     * of sale's, else the seller's), so whoever sold it can open it and the revenue lands in that branch.
     */
    public function sell(Member $member, PtPackage $package, ?Trainer $trainer = null, ?int $branchId = null): PtSubscription
    {
        $branchId ??= app(BranchContext::class)->assign() ?? $member->branch_id;

        return DB::transaction(function () use ($member, $package, $trainer, $branchId) {
            [$subscription, $line] = $this->pendingForInvoice($member, $package, $trainer);
            $invoice = $this->invoices->issue($member, [$line], ['type' => 'pt', 'branch_id' => $branchId]);

            return $this->issuedOn($subscription, $invoice);
        });
    }

    /**
     * A package on a customer invoice of several lines (the invoice editor's catalogue, owner's decision 2026-11-21):
     * pending, with sell()'s checks (on sale; the same package not already awaiting payment) and its line, but no invoice
     * of its own: the caller puts the line on its one invoice, then calls issuedOn(). It is activated as any package is,
     * by ActivatePaidItems once that invoice is paid in full; nothing is booked.
     *
     * @return array{0: PtSubscription, 1: array<string, mixed>}
     */
    public function pendingForInvoice(Member $member, PtPackage $package, ?Trainer $trainer = null, ?GiftMembership $gift = null): array
    {
        // A paid gift is redeemed into the package it was bought for, even if that package is no longer sold.
        if (! $gift && ! $package->is_active) {
            throw new BusinessRuleException('pt.package_inactive', 'الباقة غير متاحة.', 'pt_package_id');
        }

        return DB::transaction(function () use ($member, $package, $trainer, $gift) {
            // The same package waiting for payment is not sold again: a resent request (a double click) made two
            // subscriptions and two invoices.
            Member::whereKey($member->id)->lockForUpdate()->first();
            $waiting = PtSubscription::with('invoice:id,number')->where('member_id', $member->id)->where('pt_package_id', $package->id)->where('status', PtSubscription::PENDING)->first();
            if ($waiting) {
                throw new BusinessRuleException('pt.pending', 'للمشترك هذه الباقة بانتظار الدفع'.($waiting->invoice ? ' (الفاتورة '.$waiting->invoice->number.')' : '').'. أكمل دفعها أو ألغِها قبل بيعها مرة أخرى.', 'pt_package_id');
            }
            // A gift keeps the terms it was bought with, and was paid on its own invoice: the recipient's package costs
            // nothing, so the money (and the coach's commission on it) is counted once.
            $terms = $gift?->plan_snapshot ?? [];
            $sessions = (int) ($gift ? ($terms['sessions_count'] ?? $package->sessions_count) : $package->sessions_count);
            $price = $gift ? '0.000' : $package->price;
            $subscription = PtSubscription::create([
                'member_id' => $member->id,
                'pt_package_id' => $package->id,
                // No coach chosen, none on the gift or the package: the fair share (FairAssignment).
                'trainer_id' => $trainer?->id ?? ($gift ? ($terms['trainer_id'] ?? null) : null) ?? $package->trainer_id ?? FairAssignment::pick($package)?->id,
                'status' => PtSubscription::PENDING,
                'sessions_total' => $sessions,
                'price' => $price,
                'created_by' => Auth::guard('web')->id(),
            ]);
            // A website sign-up that waited for the desk is no longer waiting (StaffAlerts::websiteSignup).
            if (! $gift) {
                app(StaffAlerts::class)->websiteSignupSold($member->id);
            }

            return [$subscription, [
                'description' => $gift
                    ? 'هدية '.$gift->number.' — '.GiftMembership::KIND_LABELS[$gift->kind()].' — '.($terms['name'] ?? $package->name).' ('.($sessions === 0 ? 'دون جلسات متابعة' : $sessions.' جلسات').')'
                    : $package->invoiceDescription(),
                'unit_price' => $price,
                'itemable' => $subscription,
            ]];
        });
    }

    /**
     * A package gift redeemed (#192, package gifts; GiftService::redeem, which holds the gift's lock): the package sold
     * to the recipient on a zero invoice that InvoiceService pays on issue, so ActivatePaidItems activates it by the
     * only path there is. The gift names its subscription before that invoice is paid, so the activation reads the
     * gift's terms (its validity), not the package's of today.
     */
    public function sellGift(Member $member, GiftMembership $gift, ?Trainer $trainer = null, ?int $branchId = null): PtSubscription
    {
        $package = PtPackage::withTrashed()->findOrFail($gift->pt_package_id);

        return DB::transaction(function () use ($member, $gift, $package, $trainer, $branchId) {
            [$subscription, $line] = $this->pendingForInvoice($member, $package, $trainer, $gift);
            $gift->forceFill(['pt_subscription_id' => $subscription->id])->save();
            $invoice = $this->invoices->issue($member, [$line], [
                'type' => 'pt',
                'branch_id' => $branchId ?? $member->branch_id,
                'notes' => 'مدفوعة بهدية: الفاتورة '.(Invoice::whereKey($gift->invoice_id)->value('number') ?? '').'. لا مبلغ على المستلم.',
            ]);

            return $this->issuedOn($subscription, $invoice);
        });
    }

    /**
     * The last day of a subscription activated on $today, or null when it does not expire: a gift's validity as it was
     * bought (days or months), else the package's.
     */
    public function expiryFor(PtSubscription $subscription, CarbonImmutable $today): ?CarbonImmutable
    {
        $package = PtPackage::withTrashed()->find($subscription->pt_package_id);
        $gift = GiftMembership::where('pt_subscription_id', $subscription->id)->first(['id', 'plan_snapshot']);
        $terms = $gift?->plan_snapshot ?? [];
        if ($gift && (array_key_exists('validity_days', $terms) || array_key_exists('validity_months', $terms))) {
            $package = (new PtPackage)->forceFill(['validity_days' => $terms['validity_days'] ?? null, 'validity_months' => $terms['validity_months'] ?? null]);
        }

        return $package?->expiryFrom($today);
    }

    /** The invoice the line of pendingForInvoice() was issued on. */
    public function issuedOn(PtSubscription $subscription, Invoice $invoice): PtSubscription
    {
        $subscription->forceFill(['invoice_id' => $invoice->id])->save();

        return $subscription->refresh();
    }

    public function activate(PtSubscription $subscription, ?CarbonImmutable $today = null): PtSubscription
    {
        $today ??= CarbonImmutable::today();
        $subscription = PtSubscription::whereKey($subscription->id)->lockForUpdate()->firstOrFail();

        if ($subscription->status !== PtSubscription::PENDING) {
            return $subscription;
        }

        // No validity: no end date. A package without sessions and without an end date has nothing left to give once
        // it is paid, so it completes at once; with an end date it stays active until then (expireDue), as the
        // follow-up it is. A gift runs for the validity it was bought with.
        $expires = $this->expiryFor($subscription, $today);
        $subscription->forceFill([
            'status' => (int) $subscription->sessions_total === 0 && $expires === null ? PtSubscription::COMPLETED : PtSubscription::ACTIVE,
            'starts_on' => $today,
            'expires_on' => $expires,
            'activated_at' => now(),
        ])->save();

        $this->audit->log('pt_subscription.activated', $subscription);
        PtSubscriptionActivated::dispatch($subscription);

        return $subscription;
    }

    public function schedule(PtSubscription $subscription, CarbonImmutable $startsAt, ?int $trainerId = null, ?string $notes = null): PtSession
    {
        return DB::transaction(function () use ($subscription, $startsAt, $trainerId, $notes) {
            $subscription = PtSubscription::whereKey($subscription->id)->lockForUpdate()->firstOrFail();
            $trainerId ??= $subscription->trainer_id;
            $package = PtPackage::withTrashed()->whereKey($subscription->pt_package_id)->first();
            // A nutrition follow-up is booked with a nutritionist, for a member: its messages say so.
            $nutrition = $package?->serviceKind() === 'nutrition';

            if ($subscription->status !== PtSubscription::ACTIVE) {
                $this->fail('pt.inactive', $nutrition ? 'باقة المتابعة الغذائية غير نشطة.' : 'باقة التدريب الشخصي غير نشطة.');
            }
            if (! $trainerId) {
                $this->fail('pt.no_trainer', $nutrition ? 'اختاري الأخصائية.' : 'اختر المدرب.');
            }
            if ($startsAt->isPast()) {
                $this->fail('pt.past', 'لا يمكن جدولة جلسة في وقت مضى.');
            }
            if ($subscription->expires_on && $startsAt->startOfDay()->gt($subscription->expires_on)) {
                $this->fail('pt.expired', 'موعد الجلسة بعد انتهاء صلاحية الباقة.');
            }

            if ((int) $subscription->sessions_total === 0) {
                $this->fail('pt.no_follow_up', 'هذه الباقة بلا جلسات متابعة، فلا تُجدول عليها جلسة.');
            }
            $booked = PtSession::where('pt_subscription_id', $subscription->id)
                ->whereIn('status', [PtSession::SCHEDULED, PtSession::COMPLETED, PtSession::NO_SHOW])->count();
            if ($booked >= $subscription->sessions_total) {
                $this->fail('pt.no_sessions', 'تم جدولة أو استهلاك كل جلسات الباقة.');
            }

            $minutes = (int) ($package?->session_minutes ?: 60);
            $endsAt = $startsAt->addMinutes($minutes);

            // One booking at a time for this trainer and for this member, until this transaction ends: without it two
            // bookings at once (two members, or one member's two packages) both find the hour free and both are saved.
            // PostgreSQL transaction locks — let go at commit or rollback, shared by every process and server; always
            // the trainer first, then the member, so two bookings never wait on each other in a circle.
            DB::select('select pg_advisory_xact_lock(?, ?)', [self::TRAINER_LOCKS, $trainerId]);
            DB::select('select pg_advisory_xact_lock(?, ?)', [self::MEMBER_LOCKS, $subscription->member_id]);

            $this->assertTrainerFree($trainerId, $startsAt, $endsAt, nutrition: $nutrition);
            $this->assertMemberFree($subscription->member_id, $startsAt, $endsAt, $nutrition);

            $session = PtSession::create([
                // Where the package was sold (its invoice's branch), else where it is booked.
                'branch_id' => Invoice::whereKey($subscription->invoice_id)->value('branch_id') ?? app(BranchContext::class)->assign(),
                'pt_subscription_id' => $subscription->id,
                'trainer_id' => $trainerId,
                'member_id' => $subscription->member_id,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'status' => PtSession::SCHEDULED,
                'notes' => $notes,
            ]);
            PtSessionBooked::dispatch($session);

            return $session;
        });
    }

    public function assertTrainerFree(int $trainerId, CarbonImmutable $start, CarbonImmutable $end, ?int $ignoreSessionId = null, bool $nutrition = false): void
    {
        $windows = TrainerAvailability::where('trainer_id', $trainerId)->where('weekday', $start->dayOfWeek)->get();
        $inside = $windows->contains(function (TrainerAvailability $w) use ($start, $end) {
            $wStart = CarbonImmutable::parse($start->toDateString().' '.$w->starts_at);
            $wEnd = CarbonImmutable::parse($start->toDateString().' '.$w->ends_at);

            return $start->gte($wStart) && $end->lte($wEnd);
        });

        if (! $inside) {
            $this->fail('pt.outside_availability', $nutrition ? 'الموعد خارج أوقات توفر الأخصائية.' : 'الموعد خارج أوقات توفر المدرب.');
        }

        $ptClash = PtSession::where('trainer_id', $trainerId)->where('status', PtSession::SCHEDULED)
            ->when($ignoreSessionId, fn ($q) => $q->whereKeyNot($ignoreSessionId))
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists();
        $classClash = ClassSession::where('trainer_id', $trainerId)->where('status', ClassSession::SCHEDULED)
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists();

        if ($ptClash || $classClash) {
            $this->fail('pt.trainer_busy', $nutrition ? 'لدى الأخصائية موعد آخر في هذا الوقت.' : 'المدرب لديه موعد آخر في هذا الوقت.');
        }
    }

    private function assertMemberFree(int $memberId, CarbonImmutable $start, CarbonImmutable $end, bool $nutrition = false): void
    {
        $clash = PtSession::where('member_id', $memberId)->where('status', PtSession::SCHEDULED)
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists();

        if ($clash) {
            $this->fail('pt.member_busy', $nutrition ? 'لدى المشتركة جلسة أخرى في هذا الوقت.' : 'لدى المشترك جلسة أخرى في هذا الوقت.');
        }
    }

    /** Completed and no-show both consume a session. */
    /**
     * Completed / no-show consume a session; cancelled does not. Closing before the start time is
     * an early close: only with pt.close_early, always with a reason, and written to the audit log.
     * An early-closed session keeps its status (completed or no-show) — it is not a cancellation.
     */
    public function close(PtSession $session, string $status, ?string $notes = null, ?string $earlyReason = null): PtSession
    {
        if (! in_array($status, [PtSession::COMPLETED, PtSession::NO_SHOW, PtSession::CANCELLED], true)) {
            $this->fail('pt.status', 'حالة غير صالحة.');
        }

        return DB::transaction(function () use ($session, $status, $notes, $earlyReason) {
            $session = PtSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

            if ($session->status !== PtSession::SCHEDULED) {
                $this->fail('pt.closed', 'تم إغلاق هذه الجلسة بالفعل.');
            }

            $early = $status !== PtSession::CANCELLED && now()->lt($session->starts_at);
            if ($early && ! Auth::guard('web')->user()?->can('pt.close_early')) {
                $this->fail('pt.too_early', 'لم يبدأ موعد الجلسة بعد. الإغلاق المبكر متاح للإدارة مع ذكر السبب.');
            }
            if ($early && blank($earlyReason)) {
                $this->fail('pt.early_reason', 'اذكر سبب إغلاق الجلسة قبل موعدها.');
            }

            $session->forceFill([
                'status' => $status,
                'notes' => $notes ?? $session->notes,
                'cancel_reason' => $status === PtSession::CANCELLED ? $notes : null,
                'completed_by' => Auth::guard('web')->id(),
                'closed_at' => now(),
                'closed_early' => $early,
                'early_reason' => $early ? $earlyReason : null,
            ])->save();

            if ($early) {
                $this->audit->log('pt.closed_early', $session, [
                    'status' => $status, 'reason' => $earlyReason,
                    'scheduled_at' => $session->starts_at->toIso8601String(), 'closed_at' => now()->toIso8601String(),
                ]);
            }

            if ($status === PtSession::CANCELLED) {
                PtSessionCancelled::dispatch($session);
            } else {
                $subscription = PtSubscription::whereKey($session->pt_subscription_id)->lockForUpdate()->firstOrFail();
                $used = $subscription->sessions_used + 1;
                $subscription->forceFill([
                    'sessions_used' => $used,
                    'status' => $used >= $subscription->sessions_total ? PtSubscription::COMPLETED : $subscription->status,
                ])->save();
            }

            return $session;
        });
    }

    /** @return int number of subscriptions expired */
    public function expireDue(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();

        return PtSubscription::where('status', PtSubscription::ACTIVE)
            ->whereNotNull('expires_on')->where('expires_on', '<', $today)
            ->update(['status' => PtSubscription::EXPIRED, 'updated_at' => now()]);
    }

    private function fail(string $rule, string $message): never
    {
        throw new BusinessRuleException($rule, $message, 'starts_at');
    }
}
