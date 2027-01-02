<?php

namespace App\Modules\Gym\Access;

use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\PtSubscription;

final class AccessDecision
{
    public const REASONS = [
        'ok' => 'مسموح',
        'duplicate_scan' => 'مسموح — دخول مسجّل قبل قليل، لم يُحتسب مرة أخرى',
        'unknown_credential' => 'رمز/بطاقة/بصمة غير معروفة',
        'member_blocked' => 'حساب المشترك موقوف',
        'member_inactive' => 'حساب المشترك غير نشط',
        'no_membership' => 'لا يوجد اشتراك',
        'membership_expired' => 'انتهى الاشتراك',
        'membership_frozen' => 'الاشتراك مجمّد',
        'membership_not_started' => 'الاشتراك لم يبدأ بعد',
        'classes_without_booking' => 'باقة حصص: الدخول يوم حصة محجوزة فقط',
        'hour_pass_over' => 'انتهت ساعات الباقة: الدخول خلال ساعاتها من أول دخول في يومها',
        'pending_payment' => 'الاشتراك بانتظار الدفع',
        'dues_outstanding' => 'يوجد مبلغ مستحق متأخر',
        'device_not_for_members' => 'الجهاز غير مخصص للمشتركين',
    ];

    public function __construct(
        public readonly bool $allowed,
        public readonly string $reason,
        public readonly ?Member $member = null,
        public readonly ?Membership $membership = null,
        public readonly ?PtSubscription $training = null,
    ) {}

    public static function allow(Member $member, Membership $membership): self
    {
        return new self(true, 'ok', $member, $membership);
    }

    /** Let in by a paid training package, which counts as a membership (owner's decision, 2027-01-02). */
    public static function allowTraining(Member $member, PtSubscription $training): self
    {
        return new self(true, 'ok', $member, null, $training);
    }

    /** Still allowed (the gate opens), but a repeat of a recent entry: logged, not counted again. */
    public function asDuplicate(): self
    {
        return new self(true, 'duplicate_scan', $this->member, $this->membership, $this->training);
    }

    public function isDuplicate(): bool
    {
        return $this->reason === 'duplicate_scan';
    }

    public static function deny(string $reason, ?Member $member = null, ?Membership $membership = null): self
    {
        return new self(false, $reason, $member, $membership);
    }

    public function message(): string
    {
        return self::REASONS[$this->reason] ?? $this->reason;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'allowed' => $this->allowed,
            'reason' => $this->reason,
            'message' => $this->message(),
            'member' => $this->member ? [
                'id' => $this->member->id,
                'name' => $this->member->full_name,
                'member_no' => $this->member->member_no,
                'photo_url' => $this->member->photoThumbUrl(),
            ] : null,
            'membership' => $this->membership ? [
                'plan' => $this->membership->plan_snapshot['name'] ?? null,
                'ends_on' => $this->membership->ends_on->toDateString(),
                'days_left' => $this->membership->daysRemaining(),
                'sessions_left' => $this->membership->sessionsRemaining(),
            ] : ($this->training ? [
                'plan' => $this->training->package?->name,
                'ends_on' => $this->training->expires_on?->toDateString(),
                'days_left' => null,
                'sessions_left' => $this->training->sessionsRemaining(),
            ] : null),
        ];
    }
}
