<?php

namespace App\Modules\Gym\Models;

use App\Core\Audit\Auditable;
use App\Core\Tenancy\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A personal-training or nutrition package (e.g. 8 sessions in 60 days, or a 3-month nutrition follow-up).
 *
 * - Validity is optional: validity_months (when set) or validity_days from the day it is activated; neither means
 *   the package does not expire (expires_on null).
 * - sessions_count may be 0: a package without follow-up sessions (a one-off consultation, files only). Nothing is
 *   booked on it; it stays active until its end date, or completes at once when it has none (PtService::activate).
 * - whatsapp_group: the subscriber is added to the club's WhatsApp group with the nutritionists for the subscription
 *   (a note on the website and on her subscription; nothing is sent by the system).
 */
class PtPackage extends Model
{
    use Auditable, BelongsToTenant, SoftDeletes;

    public const SERVICES = ['training' => 'تدريب شخصي', 'nutrition' => 'متابعة غذائية'];

    protected $table = 'gym_pt_packages';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['is_active' => true, 'is_public' => true, 'session_minutes' => 60, 'validity_days' => 60, 'service' => 'training', 'sort' => 0, 'whatsapp_group' => false, 'giftable' => true];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:3', 'is_public' => 'boolean', 'is_active' => 'boolean', 'whatsapp_group' => 'boolean', 'giftable' => 'boolean',
            'features' => 'array', 'features_en' => 'array', 'features_ur' => 'array', 'validity_months' => 'integer', 'validity_days' => 'integer',
        ];
    }

    /** Nutrition, or personal training (every package from before the service existed). */
    public function serviceKind(): string
    {
        return $this->service === 'nutrition' ? 'nutrition' : 'training';
    }

    /**
     * The package's terms as a gift keeps them (#192, package gifts): what the recipient is given whatever the package
     * becomes later.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'name' => $this->name,
            'name_en' => $this->name_en,
            'service' => $this->serviceKind(),
            'sessions_count' => (int) $this->sessions_count,
            'session_minutes' => (int) $this->session_minutes,
            'validity_days' => $this->validity_days !== null ? (int) $this->validity_days : null,
            'validity_months' => $this->validity_months !== null ? (int) $this->validity_months : null,
            'price' => (string) $this->price,
            'trainer_id' => $this->trainer_id,
        ];
    }

    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    /**
     * The last day of a subscription activated on $start, or null when the package does not expire. Months end the
     * day before the same date (a month from 2 December is through 1 January); days keep their old count (60 days
     * from the 1st expire on the 61st, as every package sold before).
     */
    public function expiryFrom(CarbonImmutable $start): ?CarbonImmutable
    {
        if ($this->validity_months) {
            return $start->addMonthsNoOverflow($this->validity_months)->subDay();
        }

        return $this->validity_days ? $start->addDays($this->validity_days) : null;
    }

    /** Its validity in the panel's words: «3 أشهر», «صالحة 60 يومًا», «بلا انتهاء». */
    public function validityLabel(): string
    {
        if ($this->validity_months) {
            $n = (int) $this->validity_months;

            return match (true) {
                $n === 1 => 'شهر',
                $n === 2 => 'شهران',
                $n <= 10 => $n.' أشهر',
                default => $n.' شهرًا',
            };
        }

        return $this->validity_days ? 'صالحة '.$this->validity_days.' يومًا' : 'بلا انتهاء';
    }

    /** How the invoice names a sale of it: «تدريب شخصي — 8 جلسات» / «متابعة غذائية — 3 أشهر، دون جلسات متابعة». */
    public function invoiceDescription(): string
    {
        $sessions = (int) $this->sessions_count === 0 ? 'دون جلسات متابعة' : $this->sessions_count.' جلسات';

        return (self::SERVICES[$this->service] ?? self::SERVICES['training']).' — '.$this->name.' ('.$sessions.')';
    }
}
