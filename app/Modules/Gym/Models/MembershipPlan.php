<?php

namespace App\Modules\Gym\Models;

use App\Core\Audit\Auditable;
use App\Core\Support\SiteLanguage;
use App\Core\Tenancy\BelongsToTenant;
use App\Core\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class MembershipPlan extends Model
{
    use Auditable, BelongsToTenant, SoftDeletes;

    /**
     * «hour»: a pass of N hours (owner's request, 2026-12-02). Its period is the single day it starts (starts_on =
     * ends_on), and the door lets her in from her first entry that day until N hours after it
     * (AccessControlService::hourPassOver).
     */
    public const UNITS = ['hour', 'day', 'week', 'month', 'year'];

    /**
     * The groups the website lists plans in, in this order (owner's request, 2026-12-02). Another group is one more
     * line here (and its English in lang/en.json).
     */
    public const CATEGORIES = ['regular' => 'اشتراكات اللياقة والأجهزة', 'offer' => 'العروض'];

    public const TYPES = ['gym' => 'دخول النادي', 'classes' => 'حصص جماعية', 'combo' => 'شاملة'];

    /**
     * What each type gives, as the owner sets it on the plan («صلاحيات الباقة»): the door any day of the period, and
     * class bookings. The type is what is stored and sold (plan_snapshot); the two switches are how the owner chooses
     * it. A plan with neither is not a plan the club can sell.
     */
    public const ACCESS = ['gym' => ['gym' => true, 'classes' => false], 'classes' => ['gym' => false, 'classes' => true], 'combo' => ['gym' => true, 'classes' => true]];

    /** The type for the owner's two switches, or null when both are off. */
    public static function typeFor(bool $gym, bool $classes): ?string
    {
        foreach (self::ACCESS as $type => $access) {
            if ($access['gym'] === $gym && $access['classes'] === $classes) {
                return $type;
            }
        }

        return null;
    }

    /** New sales open the door any day of the period (a classes-only plan opens it on a day with a class booked). */
    public function allowsGym(): bool
    {
        return self::ACCESS[$this->type]['gym'] ?? false;
    }

    /** New sales book classes, within the plan's programs and sessions. */
    public function allowsClasses(): bool
    {
        return self::ACCESS[$this->type]['classes'] ?? false;
    }

    protected $table = 'gym_membership_plans';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['category' => 'regular', 'type' => 'gym', 'is_active' => true, 'is_public' => true, 'is_featured' => false, 'giftable' => true, 'freeze_allowed' => true, 'signup_fee' => 0, 'max_freeze_days' => 0, 'max_freezes' => 0, 'sort' => 0];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:3',
            'signup_fee' => 'decimal:3',
            'features' => 'array',
            'features_en' => 'array',
            'features_ur' => 'array',
            'freeze_allowed' => 'boolean',
            'is_public' => 'boolean',
            'is_featured' => 'boolean',
            'is_active' => 'boolean',
            'giftable' => 'boolean',
            'offer_starts_on' => 'immutable_date',
            'offer_ends_on' => 'immutable_date',
            'offer_announced_at' => 'datetime',
        ];
    }

    public function programs(): BelongsToMany
    {
        return $this->belongsToMany(Program::class, 'gym_plan_program', 'membership_plan_id', 'program_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * On the website, the sign-up, the portal and the WhatsApp assistant: active, public, and inside its offer window
     * (a plan sold between two dates is not listed before or after them).
     */
    public function scopePublic(Builder $query): Builder
    {
        return self::withinOffer($query->where('is_active', true)->where('is_public', true));
    }

    /** Plans whose offer window holds the club's today (a plan without a window always does). */
    public static function withinOffer(Builder $query, ?CarbonImmutable $today = null): Builder
    {
        $day = ($today ?? self::clubToday())->toDateString();

        return $query->where(fn ($q) => $q->whereNull('offer_starts_on')->orWhere('offer_starts_on', '<=', $day))
            ->where(fn ($q) => $q->whereNull('offer_ends_on')->orWhere('offer_ends_on', '>=', $day));
    }

    /** Is the plan inside its offer window on $today (the club's day)? A plan without a window always is. */
    public function onOffer(?CarbonImmutable $today = null): bool
    {
        $today ??= self::clubToday();

        return ($this->offer_starts_on === null || $this->offer_starts_on->lte($today))
            && ($this->offer_ends_on === null || $this->offer_ends_on->gte($today));
    }

    /** Why the plan cannot be sold today because of its offer window, or null when it can. */
    public function offerRefusal(?CarbonImmutable $today = null): ?string
    {
        $today ??= self::clubToday();
        if ($this->offer_starts_on !== null && $this->offer_starts_on->gt($today)) {
            return 'عرض هذه الباقة يبدأ يوم '.$this->offer_starts_on->toDateString().'، ولا تُباع قبله.';
        }
        if ($this->offer_ends_on !== null && $this->offer_ends_on->lt($today)) {
            return 'انتهى عرض هذه الباقة يوم '.$this->offer_ends_on->toDateString().'، ولم تعد تُباع.';
        }

        return null;
    }

    /** The club's date (its timezone), as a date of the app: the offer's dates are the club's days. */
    public static function clubToday(): CarbonImmutable
    {
        $zone = app(TenantContext::class)->get()?->timezone ?: (string) config('app.timezone');

        return CarbonImmutable::parse(CarbonImmutable::now($zone)->toDateString());
    }

    /** A pass of N hours: one day, the door open N hours from the first entry. */
    public function isHourly(): bool
    {
        return $this->duration_unit === 'hour';
    }

    /** Last day of a membership on this plan that starts on $start (inclusive). An hour pass is its one day. */
    public function endDateFrom(CarbonImmutable $start): CarbonImmutable
    {
        if ($this->duration_unit === 'hour') {
            return $start;
        }
        $end = match ($this->duration_unit) {
            'day' => $start->addDays($this->duration_value),
            'week' => $start->addWeeks($this->duration_value),
            'month' => $start->addMonthsNoOverflow($this->duration_value),
            'year' => $start->addYearsNoOverflow($this->duration_value),
        };

        return $end->subDay();
    }

    /** The plan's length in the website's language: «3 أشهر» on the Arabic site, "3 months" on the English one, «3 مہینے» on the Urdu one. */
    public function siteDurationLabel(): string
    {
        return SiteLanguage::current() === SiteLanguage::DEFAULT
            ? $this->durationLabel()
            : SiteLanguage::count((int) $this->duration_value, (string) $this->duration_unit, $this->durationLabel());
    }

    /** Arabic number agreement: «شهر»، «شهران»، «3 أشهر»، «12 شهرًا»; «ساعة»، «ساعتان»، «3 ساعات»، «11 ساعة». */
    public function durationLabel(): string
    {
        $forms = [
            'hour' => ['ساعة', 'ساعتان', 'ساعات', 'ساعة'],
            'day' => ['يوم', 'يومان', 'أيام', 'يومًا'],
            'week' => ['أسبوع', 'أسبوعان', 'أسابيع', 'أسبوعًا'],
            'month' => ['شهر', 'شهران', 'أشهر', 'شهرًا'],
            'year' => ['سنة', 'سنتان', 'سنوات', 'سنة'],
        ];
        $n = (int) $this->duration_value;
        $f = $forms[$this->duration_unit] ?? null;
        if (! $f) {
            return $n.' '.$this->duration_unit;
        }

        return match (true) {
            $n === 1 => $f[0],
            $n === 2 => $f[1],
            $n >= 3 && $n <= 10 => $n.' '.$f[2],
            default => $n.' '.$f[3],
        };
    }

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'duration_value' => $this->duration_value,
            'duration_unit' => $this->duration_unit,
            'price' => $this->price,
            'sessions_limit' => $this->sessions_limit,
            'freeze_allowed' => $this->freeze_allowed,
            'max_freeze_days' => $this->max_freeze_days,
            'max_freezes' => $this->max_freezes,
            'program_ids' => $this->programs()->pluck('gym_programs.id')->all(),
            // Sold with the type as a rule (#70): the door and the classes follow it (Membership::opensDoorAnyDay,
            // booksClasses). Periods sold before have no such key and keep the door and the classes until they end.
            'type_enforced' => true,
        ];
    }
}
