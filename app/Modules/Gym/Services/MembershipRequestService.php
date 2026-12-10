<?php

namespace App\Modules\Gym\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Notifications\StaffNotifier;
use App\Core\Support\BusinessRuleException;
use App\Core\Support\Money;
use App\Models\User;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\MembershipRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Approval requests on memberships (2026-12-10). Who may not make a change sends it whole: a move up (with the
 * difference it costs) or a new start date. A start date is done on approval; a move up is approved, then collected
 * at the desk — the money is taken there (the club's rule since 2026-11-25) — exactly as approved. Each step checks
 * again: a change that would now cost another amount, or that may no longer be made, is refused and the request stays
 * as it was. One open request per membership.
 */
final class MembershipRequestService
{
    private const DRY_RUN = 'membership-request:dry-run';

    private const PERMISSIONS = [MembershipRequest::UPGRADE => 'memberships.upgrade', MembershipRequest::START_DATE => 'memberships.start_date'];

    public function __construct(
        private readonly MembershipService $memberships,
        private readonly AuditLogger $audit,
        private readonly StaffNotifier $notifier,
    ) {}

    public static function permissionFor(string $type): string
    {
        return self::PERMISSIONS[$type];
    }

    public static function mayDecide(User $user, MembershipRequest $request): bool
    {
        return $user->can(self::permissionFor($request->type));
    }

    /** @param  array{membership_plan_id?: int, coupon_code?: ?string, starts_on?: string}  $data */
    public function create(Membership $membership, string $type, array $data, string $reason, User $by): MembershipRequest
    {
        if ($by->can(self::permissionFor($type))) {
            throw $this->refused('لديك صلاحية هذه العملية؛ نفّذيها مباشرة.');
        }

        return $this->guarded(function () use ($membership, $type, $data, $reason, $by) {
            return DB::transaction(function () use ($membership, $type, $data, $reason, $by) {
                $membership = Membership::whereKey($membership->id)->lockForUpdate()->firstOrFail();
                if (MembershipRequest::where('membership_id', $membership->id)->whereIn('status', [MembershipRequest::PENDING, MembershipRequest::APPROVED])->exists()) {
                    throw $this->refused('على هذه العضوية طلب مفتوح؛ انتظري قراره أو اسحبيه.');
                }
                [$payload, $difference] = $this->dryRun($membership, $type, $data);

                $request = MembershipRequest::create([
                    'member_id' => $membership->member_id, 'membership_id' => $membership->id, 'type' => $type,
                    'status' => MembershipRequest::PENDING, 'data' => $payload, 'difference' => $difference,
                    'reason' => $reason, 'requested_by' => $by->id,
                ]);
                $this->audit->log('membership_request.created', $request, ['type' => $type, 'member' => $membership->member?->full_name, 'difference' => $difference, 'reason' => $reason]);
                $this->notifier->notify(self::permissionFor($type), 'membership-request:'.$request->id.':pending', 'membership',
                    'طلب '.MembershipRequest::TYPES[$type].' لـ'.$membership->member?->full_name.' من '.$by->staffName().$this->detail($request),
                    route('club.membership-requests.index'));

                return $request;
            });
        });
    }

    public function approve(MembershipRequest $request, User $by, ?string $note = null): MembershipRequest
    {
        abort_unless(self::mayDecide($by, $request), 403);

        $request = $this->guarded(fn () => DB::transaction(function () use ($request, $by, $note) {
            $request = MembershipRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($request->status !== MembershipRequest::PENDING) {
                throw $this->refused('هذا الطلب لم يعد بانتظار الاعتماد.');
            }
            $membership = Membership::whereKey($request->membership_id)->lockForUpdate()->firstOrFail();

            if ($request->type === MembershipRequest::START_DATE) {
                $this->memberships->changeStart($membership, CarbonImmutable::parse($request->data['starts_on']), 'طلب: '.$request->reason);
                $request->update(['status' => MembershipRequest::DONE, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note, 'result_membership_id' => $membership->id]);
            } else {
                $this->sameDifference($request, $membership);
                $request->update(['status' => MembershipRequest::APPROVED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);
            }
            $this->audit->log('membership_request.approved', $request, ['type' => $request->type, 'difference' => $request->difference, 'note' => $note]);

            return $request;
        }));

        $this->tell($request, $request->status === MembershipRequest::APPROVED ? 'اعتُمد طلب الانتقال؛ حصّلي الفرق '.$request->difference : 'اعتُمد طلبك ونُفّذ');

        return $request;
    }

    /**
     * The desk collects an approved move up: the difference, paid in full, makes the move — as approved, nothing else.
     *
     * @param  array{method: string, reference?: ?string, account_id?: ?int}  $payment
     */
    public function collect(MembershipRequest $request, array $payment, User $by, ?int $branchId = null): Membership
    {
        return $this->guarded(fn () => DB::transaction(function () use ($request, $payment, $by, $branchId) {
            $request = MembershipRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($request->type !== MembershipRequest::UPGRADE || $request->status !== MembershipRequest::APPROVED) {
                throw $this->refused('هذا الطلب ليس معتمدًا بانتظار التحصيل.');
            }
            $membership = Membership::whereKey($request->membership_id)->lockForUpdate()->firstOrFail();
            $this->sameDifference($request, $membership);

            $options = array_filter(['coupon_code' => $request->data['coupon_code'] ?? null, 'branch_id' => $branchId]);
            $new = app(PaidSales::class)->upgrade($membership, MembershipPlan::findOrFail($request->data['membership_plan_id']), $options, $payment);
            $request->update(['status' => MembershipRequest::DONE, 'result_membership_id' => $new->id]);
            $this->audit->log('membership_request.collected', $request, ['invoice' => $new->invoice_id, 'by' => $by->staffName()]);
            $this->notifier->resolve('membership-request:'.$request->id.':*');

            return $new;
        }));
    }

    public function reject(MembershipRequest $request, User $by, ?string $note = null): MembershipRequest
    {
        abort_unless(self::mayDecide($by, $request), 403);

        $request = $this->close($request, MembershipRequest::REJECTED, ['decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);
        $this->tell($request, 'رُفض طلبك'.($note ? ': '.$note : ''));

        return $request;
    }

    /** The one who sent it, or whoever decides such requests. */
    public function withdraw(MembershipRequest $request, User $by): MembershipRequest
    {
        abort_unless($request->requested_by === $by->id || self::mayDecide($by, $request), 403);

        return $this->close($request, MembershipRequest::WITHDRAWN, []);
    }

    /** @return array{0: array<string, mixed>, 1: string} what the request holds, and what it would cost */
    private function dryRun(Membership $membership, string $type, array $data): array
    {
        if ($type === MembershipRequest::START_DATE) {
            $start = CarbonImmutable::parse($data['starts_on'] ?? '')->startOfDay();
            // The same rules as the change itself, made and undone (a savepoint): nothing of it is kept.
            try {
                DB::transaction(function () use ($membership, $start) {
                    $this->memberships->changeStart($membership, $start, 'فحص');
                    throw new LogicException(self::DRY_RUN);
                });
            } catch (LogicException $e) {
                if ($e->getMessage() !== self::DRY_RUN) {
                    throw $e;
                }
            }

            return [['starts_on' => $start->toDateString()], '0.000'];
        }

        $plan = MembershipPlan::findOrFail($data['membership_plan_id'] ?? 0);

        return [['membership_plan_id' => $plan->id, 'coupon_code' => $data['coupon_code'] ?? null], $this->difference($membership, $plan, $data['coupon_code'] ?? null)];
    }

    /** The difference a move up costs today: the plan's price less what the current membership is worth, less a coupon. */
    private function difference(Membership $membership, MembershipPlan $plan, ?string $coupon): string
    {
        $credit = $this->memberships->upgradeTerms($membership, $plan)['value'];
        $credit = Money::cmp($credit, $plan->price) > 0 ? Money::normalize($plan->price) : $credit;
        $discount = '0.000';
        if ($coupon) {
            $discount = app(CouponService::class)->validate($coupon, $membership->member, $plan, Money::sub($plan->price, $credit))
                ->discountFor(Money::sub($plan->price, $credit));
        }

        return Money::max(Money::sub(Money::sub($plan->price, $credit), $discount), 0);
    }

    private function sameDifference(MembershipRequest $request, Membership $membership): void
    {
        $plan = MembershipPlan::findOrFail($request->data['membership_plan_id']);
        $now = $this->difference($membership, $plan, $request->data['coupon_code'] ?? null);
        if (Money::cmp($now, $request->difference) !== 0) {
            throw $this->refused('تغيّر الفرق منذ الطلب (كان '.$request->difference.' وصار '.$now.'). ارفضيه ليُرسل من جديد.');
        }
    }

    private function close(MembershipRequest $request, string $status, array $values): MembershipRequest
    {
        $request = DB::transaction(function () use ($request, $status, $values) {
            $request = MembershipRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if (! $request->isOpen()) {
                throw $this->refused('هذا الطلب لم يعد مفتوحًا.');
            }
            $request->update(['status' => $status] + $values);
            $this->audit->log('membership_request.'.$status, $request, ['type' => $request->type, 'note' => $values['decision_note'] ?? null]);

            return $request;
        });
        $this->notifier->resolve('membership-request:'.$request->id.':*');

        return $request;
    }

    private function tell(MembershipRequest $request, string $text): void
    {
        $this->notifier->resolve('membership-request:'.$request->id.':pending');
        $this->notifier->notifyUser($request->requested_by, 'membership-request:'.$request->id.':'.$request->status, 'membership',
            $text.' — '.$request->member?->full_name, route('club.members.show', $request->member_id));
    }

    private function detail(MembershipRequest $request): string
    {
        return $request->type === MembershipRequest::UPGRADE
            ? ' (إلى '.$request->plan()?->name.'، الفرق '.$request->difference.')'
            : ' (من '.$request->data['starts_on'].')';
    }

    private function refused(string $message): ValidationException
    {
        return ValidationException::withMessages(['request' => $message]);
    }

    /** Any refusal of the change itself is said under «request», where the screens show it. */
    private function guarded(callable $work): mixed
    {
        try {
            return $work();
        } catch (BusinessRuleException $e) {
            throw $this->refused($e->getMessage());
        } catch (ValidationException $e) {
            if (array_key_exists('request', $e->errors())) {
                throw $e;
            }
            throw $this->refused((string) collect($e->errors())->flatten()->first());
        }
    }
}
