<?php

namespace App\Modules\Gym\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Papers\PaperFormat;
use App\Core\Support\BusinessRuleException;
use App\Core\Support\Money;
use App\Core\Tenancy\TenantContext;
use App\Models\Tenant;
use App\Modules\Finance\Http\Controllers\InvoiceController;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Gym\Models\Coupon;
use App\Modules\Gym\Models\LoyaltyEntry;
use App\Modules\Gym\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Loyalty points (owner's decision, 2026-12-01), as the club sets them (settings.loyalty):
 *
 *   earn     an invoice of a member paid in full earns points on what it charged for the kinds chosen (memberships
 *            and renewals, personal training, programs, products, other), once; they expire after the months set
 *   redeem   points become a discount code of her own (fixed amount, once, for her only), oldest points first
 *   expire   the daily run takes away what is left of an earning past its date
 *   reverse  an invoice voided after it earned takes back its points (what she still has of them)
 *
 * Every movement is a row; the member's balance is kept on her for the lists and read again under her lock.
 */
final class LoyaltyService
{
    public const DEFAULTS = [
        'enabled' => false,
        'points_per_omr' => 1,          // points for each rial paid
        'value_per_100' => '1.000',     // what 100 points are worth, in rials
        'min_redeem' => 100,            // the fewest points turned into a code at once
        'expiry_months' => 12,          // 0: never
        'code_days' => 90,              // how long a code from points can be used
        'earn_on' => ['membership' => true, 'pt' => true, 'program' => true, 'products' => true, 'other' => false],
    ];

    public function __construct(private readonly TenantContext $tenants, private readonly AuditLogger $audit) {}

    /** @return array<string, mixed> */
    public static function settings(?Tenant $tenant): array
    {
        $saved = (array) ($tenant?->settings['loyalty'] ?? []);

        return array_replace(self::DEFAULTS, $saved, ['earn_on' => array_replace(self::DEFAULTS['earn_on'], (array) ($saved['earn_on'] ?? []))]);
    }

    /** What these points are worth now, in rials (3 dp). */
    public static function worth(int $points, array $settings): string
    {
        return Money::normalize(round($points * (float) $settings['value_per_100'] / 100, 3));
    }

    /** The points an invoice paid in full earns its member (once). Null when it earns none. */
    public function earn(Invoice $invoice): ?LoyaltyEntry
    {
        $settings = self::settings($this->fresh());
        if (! $settings['enabled'] || $invoice->billable_type !== 'member' || $invoice->status !== Invoice::PAID) {
            return null;
        }

        $amount = $this->earning($invoice, $settings['earn_on']);
        $points = (int) floor((float) $amount * (int) $settings['points_per_omr']);
        if ($points <= 0) {
            return null;
        }

        try {
            return DB::transaction(function () use ($invoice, $points, $settings) {
                $member = Member::whereKey($invoice->billable_id)->lockForUpdate()->first();
                if (! $member || LoyaltyEntry::where('invoice_id', $invoice->id)->where('kind', 'earn')->exists()) {
                    return null;
                }
                $entry = LoyaltyEntry::create([
                    'member_id' => $member->id, 'kind' => 'earn', 'points' => $points, 'remaining' => $points, 'invoice_id' => $invoice->id,
                    'expires_on' => (int) $settings['expiry_months'] > 0 ? CarbonImmutable::today()->addMonthsNoOverflow((int) $settings['expiry_months']) : null,
                    'note' => 'فاتورة '.$invoice->number,
                ]);
                $member->forceFill(['loyalty_points' => $member->loyalty_points + $points])->save();

                return $entry;
            });
        } catch (UniqueConstraintViolationException) {
            return null; // earned a moment ago, by the same payment seen twice
        }
    }

    /** An invoice voided after it earned: its points are taken back, as many as she still has of them. */
    public function reverse(Invoice $invoice): void
    {
        DB::transaction(function () use ($invoice) {
            $earned = LoyaltyEntry::where('invoice_id', $invoice->id)->where('kind', 'earn')->lockForUpdate()->first();
            if (! $earned || LoyaltyEntry::where('invoice_id', $invoice->id)->where('kind', 'reverse')->exists()) {
                return;
            }
            $member = Member::whereKey($earned->member_id)->lockForUpdate()->firstOrFail();
            $back = min($earned->points, max(0, $member->loyalty_points));
            // What is left of this earning goes first; what she already spent of it comes from her other points.
            $own = min($back, $earned->remaining);
            $earned->forceFill(['remaining' => $earned->remaining - $own])->save();
            $this->take($member, $back - $own);
            LoyaltyEntry::create(['member_id' => $member->id, 'kind' => 'reverse', 'points' => -$back, 'invoice_id' => $invoice->id, 'note' => 'إلغاء الفاتورة '.$invoice->number]);
            $member->forceFill(['loyalty_points' => $member->loyalty_points - $back])->save();
        });
    }

    /** Points turned into a discount code of her own. */
    public function redeem(Member $member, int $points): Coupon
    {
        $settings = self::settings($this->fresh());
        if (! $settings['enabled']) {
            throw new BusinessRuleException('loyalty.off', 'نقاط الولاء غير مفعّلة. فعّليها من الإعدادات ← نقاط الولاء.', 'points');
        }
        if ($points < (int) $settings['min_redeem']) {
            throw new BusinessRuleException('loyalty.min', 'أقل عدد يُستبدل '.$settings['min_redeem'].' نقطة.', 'points');
        }

        return DB::transaction(function () use ($member, $points, $settings) {
            $member = Member::whereKey($member->id)->lockForUpdate()->firstOrFail();
            if ($points > $member->loyalty_points) {
                throw new BusinessRuleException('loyalty.balance', 'رصيدها '.$member->loyalty_points.' نقطة فقط.', 'points');
            }
            $value = self::worth($points, $settings);
            if (Money::cmp($value, 0) <= 0) {
                throw new BusinessRuleException('loyalty.value', 'هذه النقاط لا تساوي مبلغًا بعد؛ راجعي قيمة النقاط في الإعدادات.', 'points');
            }
            $coupon = Coupon::create([
                'code' => 'NQ'.Str::upper(Str::random(6)),
                'description' => "استبدال {$points} نقطة ولاء — {$member->full_name}",
                'type' => 'fixed', 'value' => $value, 'min_amount' => 0, 'max_uses' => 1, 'per_member_limit' => 1,
                'valid_from' => CarbonImmutable::today(), 'valid_until' => CarbonImmutable::today()->addDays((int) $settings['code_days']),
                'is_active' => true, 'member_id' => $member->id,
            ]);
            $this->take($member, $points);
            LoyaltyEntry::create(['member_id' => $member->id, 'kind' => 'redeem', 'points' => -$points, 'coupon_id' => $coupon->id,
                'note' => 'كود خصم '.$coupon->code.' بقيمة '.PaperFormat::money($value, $this->tenants->require()->currency), 'created_by' => Auth::guard('web')->id()]);
            $member->forceFill(['loyalty_points' => $member->loyalty_points - $points])->save();
            $this->audit->log('loyalty.redeemed', $member, ['points' => $points, 'coupon' => $coupon->code, 'value' => $value]);

            return $coupon;
        });
    }

    /** Points added or taken by hand (a gesture, a correction), with the reason. */
    public function adjust(Member $member, int $points, string $note): LoyaltyEntry
    {
        return DB::transaction(function () use ($member, $points, $note) {
            $member = Member::whereKey($member->id)->lockForUpdate()->firstOrFail();
            if ($points === 0 || $member->loyalty_points + $points < 0) {
                throw new BusinessRuleException('loyalty.adjust', $points === 0 ? 'أدخلي عددًا غير الصفر.' : 'لا يصبح الرصيد سالبًا.', 'points');
            }
            if ($points < 0) {
                $this->take($member, -$points);
            }
            $settings = self::settings($this->fresh());
            $entry = LoyaltyEntry::create(['member_id' => $member->id, 'kind' => 'adjust', 'points' => $points, 'remaining' => max(0, $points), 'note' => $note,
                'expires_on' => $points > 0 && (int) $settings['expiry_months'] > 0 ? CarbonImmutable::today()->addMonthsNoOverflow((int) $settings['expiry_months']) : null,
                'created_by' => Auth::guard('web')->id()]);
            $member->forceFill(['loyalty_points' => $member->loyalty_points + $points])->save();
            $this->audit->log('loyalty.adjusted', $member, ['points' => $points, 'note' => $note]);

            return $entry;
        });
    }

    /** The daily run: what is left of earnings past their date expires. Returns the members touched. */
    public function expireDue(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();
        $members = LoyaltyEntry::where('remaining', '>', 0)->whereNotNull('expires_on')->where('expires_on', '<', $today)->distinct()->pluck('member_id');
        foreach ($members as $memberId) {
            DB::transaction(function () use ($memberId, $today) {
                $member = Member::whereKey($memberId)->lockForUpdate()->first();
                $due = LoyaltyEntry::where('member_id', $memberId)->where('remaining', '>', 0)->whereNotNull('expires_on')->where('expires_on', '<', $today)->lockForUpdate()->get();
                $points = min((int) $due->sum('remaining'), max(0, (int) $member?->loyalty_points));
                LoyaltyEntry::whereIn('id', $due->pluck('id'))->update(['remaining' => 0]);
                if ($member && $points > 0) {
                    LoyaltyEntry::create(['member_id' => $memberId, 'kind' => 'expire', 'points' => -$points, 'note' => 'انتهت صلاحية نقاط قبل '.$today->locale('ar')->translatedFormat('j F Y')]);
                    $member->forceFill(['loyalty_points' => $member->loyalty_points - $points])->save();
                }
            });
        }

        return $members->count();
    }

    /** Spend points from what is left of her earnings, oldest first (to expire first). Under the member's lock. */
    private function take(Member $member, int $points): void
    {
        if ($points <= 0) {
            return;
        }
        $left = $points;
        $earnings = LoyaltyEntry::where('member_id', $member->id)->where('remaining', '>', 0)
            ->orderByRaw('expires_on IS NULL')->orderBy('expires_on')->orderBy('id')->lockForUpdate()->get();
        foreach ($earnings as $earning) {
            $use = min($left, $earning->remaining);
            $earning->forceFill(['remaining' => $earning->remaining - $use])->save();
            $left -= $use;
            if ($left === 0) {
                break;
            }
        }
    }

    /** What the invoice charged for the kinds that earn, no more than it was paid. */
    private function earning(Invoice $invoice, array $earnOn): string
    {
        $byType = [];
        foreach (InvoiceController::CATEGORIES as $kind => $types) {
            foreach ($types as $type) {
                $byType[$type] = $kind;
            }
        }
        $sum = '0';
        foreach ($invoice->items()->get(['itemable_type', 'line_total']) as $line) {
            $kind = $byType[$line->itemable_type] ?? 'other';
            if ($earnOn[$kind] ?? false) {
                $sum = Money::add($sum, Money::max(0, $line->line_total));
            }
        }

        return Money::min($sum, $invoice->paid_total);
    }

    private function fresh(): ?Tenant
    {
        $id = $this->tenants->get()?->id;

        return $id ? Tenant::query()->whereKey($id)->first() : null;
    }
}
