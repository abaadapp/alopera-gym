<?php

namespace App\Modules\Gym\Models;

use App\Core\Audit\Auditable;
use App\Core\Support\ImageStore;
use App\Core\Tenancy\BelongsToTenant;
use App\Core\Tenancy\TenantContext;
use App\Models\Branch;
use App\Modules\Finance\Contracts\Billable;
use App\Modules\Finance\Models\Invoice;
use Database\Factories\MemberFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Str;

/**
 * A club member (مشترك). Also the authenticatable model of the `member`
 * guard used by the member portal.
 */
#[UseFactory(MemberFactory::class)]
class Member extends Authenticatable implements Billable
{
    use Auditable, BelongsToTenant, HasFactory, SoftDeletes;

    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    public const BLOCKED = 'blocked';

    /** Arabic labels for exports (the UI has its own copy in resources/js/lib/labels.ts). */
    public const STATUS_LABELS = [self::ACTIVE => 'نشط', self::INACTIVE => 'غير نشط', self::BLOCKED => 'موقوف'];

    /** The languages a member may prefer WhatsApp messages in (a template approved in it is sent; else the Arabic one). */
    /** Her language. WhatsApp templates are Arabic or English: an Urdu reader gets the English one (messageLanguage). */
    public const MESSAGE_LANGUAGES = ['ar' => 'العربية', 'en' => 'English', 'ur' => 'اردو'];

    protected $table = 'gym_members';

    protected $guarded = ['id', 'tenant_id', 'qr_token', 'password', 'enrolled_at', 'enrolled_by', 'device_suspended_at', 'device_suspended_by'];

    protected $attributes = ['status' => 'active', 'gender' => 'female', 'whatsapp_opt_in' => true, 'marketing_opt_in' => false, 'message_language' => 'ar', 'loyalty_points' => 0];

    protected $hidden = ['password', 'remember_token', 'qr_token', 'health_answers'];

    /** @var list<string> */
    protected array $auditExclude = ['health_notes', 'health_answers', 'last_login_at', 'last_check_in_at'];

    /** An email is kept in lower case: the portal signs in by it, and PostgreSQL compares case. */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => $value === null ? null : Str::lower(trim($value)));
    }

    protected function casts(): array
    {
        return [
            'loyalty_points' => 'integer',
            'date_of_birth' => 'date',
            'joined_on' => 'date',
            'last_check_in_at' => 'datetime',
            'enrolled_at' => 'datetime',
            'device_suspended_at' => 'datetime',
            'last_login_at' => 'datetime',
            'marketing_consent_at' => 'datetime',
            'marketing_opt_out_at' => 'datetime',
            'whatsapp_opt_in' => 'boolean',
            'marketing_opt_in' => 'boolean',
            'password' => 'hashed',
            'health_notes' => 'encrypted',
            // The health questionnaire (App\Modules\Gym\Support\HealthQuestions): encrypted like her notes.
            'health_answers' => 'encrypted:array',
            'health_answered_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Member $member): void {
            $member->qr_token ??= Str::random(40);
        });
    }

    /**
     * The portal is entered by the phone number alone (owner's decision, 2026-12-24), so most members have no password.
     * An empty string, not null, for them: Laravel's «remember me» cookie restores only an account whose password is a
     * string (SessionGuard::userFromRecaller), and the session check (SessionPassword) passes an empty one as it passed
     * none. A member who set a password before keeps it, and her sessions keep their fingerprint.
     */
    public function getAuthPassword(): string
    {
        return (string) $this->password;
    }

    /** Reception confirmed the face and the fingerprint were taken on the first visit (تفعيل المشترك). */
    public function isEnrolled(): bool
    {
        return $this->enrolled_at !== null;
    }

    /**
     * May the member's face and fingerprint be taken (تفعيل المشترك)? Only with a paid membership that has not ended:
     * active, frozen or scheduled, ending today or later in the club's day. Unpaid, expired and cancelled do not count.
     * A paid personal training package counts as one (owner's decision, 2027-01-02).
     */
    public function hasPaidMembership(): bool
    {
        $zone = app(TenantContext::class)->get()?->timezone ?: (string) config('app.timezone');

        // One waiting for her first day counts whatever its provisional end: her enrolment is what starts it.
        return $this->memberships()
            ->whereIn('status', [Membership::ACTIVE, Membership::FROZEN, Membership::SCHEDULED])
            ->where(fn ($q) => $q->whereDate('ends_on', '>=', now($zone)->toDateString())
                ->orWhere(fn ($q) => $q->where('status', Membership::SCHEDULED)->where('starts_on_activation', true)))
            ->exists() || $this->ptSubscriptions()->countsAsMembership()->exists();
    }

    /** The owner's words for why a member without one may not be enrolled. */
    public const NO_MEMBERSHIP_TO_ENROLL = 'لا يمكن تسجيل بصمة مشترك ليس عنده اشتراك أو باقة تدريب شخصي مدفوعة وسارية. بِع له اشتراكًا أولًا.';

    /** «إيقاف مؤقت» on the door device: kept on it, let in no more until «إعادة التفعيل». */
    public function isDeviceSuspended(): bool
    {
        return $this->device_suspended_at !== null;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * The membership that currently grants access, if any.
     *
     * The status filter goes inside ofMany()'s closure: Laravel builds the MAX() subquery from a fresh query, so a
     * where() on the relation itself would only filter its outer row. A paid renewal (scheduled, ending later) then
     * won the MAX(ends_on), was filtered out, and the member showed no membership at all.
     */
    public function currentMembership(): HasOne
    {
        return $this->hasOne(Membership::class)->ofMany(
            ['ends_on' => 'max', 'id' => 'max'],
            fn ($q) => $q->whereIn('gym_memberships.status', [Membership::ACTIVE, Membership::FROZEN]),
        );
    }

    /** The paid training package that counts as her membership, if any (PtSubscription::scopeCountsAsMembership). */
    public function currentTraining(): HasOne
    {
        return $this->hasOne(PtSubscription::class)->ofMany(['id' => 'max'], fn ($q) => $q->countsAsMembership());
    }

    /** A sold membership not running yet (awaiting payment or a future start) — for display in lists. */
    public function upcomingMembership(): HasOne
    {
        return $this->hasOne(Membership::class)->ofMany(
            ['id' => 'max'],
            fn ($q) => $q->whereIn('gym_memberships.status', [Membership::PENDING, Membership::SCHEDULED]),
        );
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function checkIns(): HasMany
    {
        return $this->hasMany(CheckIn::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(MemberDocument::class);
    }

    /** The nutrition file (#290): her assessment, measurements and plan versions. */
    public function nutritionProfile(): HasOne
    {
        return $this->hasOne(NutritionProfile::class);
    }

    public function nutritionMeasurements(): HasMany
    {
        return $this->hasMany(NutritionMeasurement::class);
    }

    public function nutritionPlans(): HasMany
    {
        return $this->hasMany(NutritionPlan::class);
    }

    /** The training file: her questionnaire, measurements, program versions and session log. */
    public function trainingProfile(): HasOne
    {
        return $this->hasOne(TrainingProfile::class);
    }

    public function trainingMeasurements(): HasMany
    {
        return $this->hasMany(TrainingMeasurement::class);
    }

    public function trainingPrograms(): HasMany
    {
        return $this->hasMany(TrainingProgram::class);
    }

    public function trainingLogs(): HasMany
    {
        return $this->hasMany(TrainingLog::class);
    }

    public function notesLog(): HasMany
    {
        return $this->hasMany(MemberNote::class);
    }

    public function ptSubscriptions(): HasMany
    {
        return $this->hasMany(PtSubscription::class);
    }

    public function invoices(): MorphMany
    {
        return $this->morphMany(Invoice::class, 'billable');
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $query;
        }

        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
        $digits = preg_replace('/\D/', '', $term);

        return $query->where(function (Builder $q) use ($like, $digits, $term) {
            $q->where('full_name', 'ilike', $like)
                ->orWhere('member_no', 'ilike', $like)
                ->orWhere('email', 'ilike', $like);
            if ($digits !== '' && strlen($digits) >= 3) {
                $q->orWhere('phone', 'like', '%'.$digits.'%');
            }
            if (ctype_digit($term)) {
                $q->orWhere('national_id', $term);
            }
        });
    }

    public function rotateQrToken(): void
    {
        $this->forceFill(['qr_token' => Str::random(40)])->save();
    }

    public function photoUrl(): ?string
    {
        return ImageStore::url($this->photo_path);
    }

    /** The light copy for lists, avatars and the door check (an older photo: the photo itself). */
    public function photoThumbUrl(): ?string
    {
        return ImageStore::thumbUrl($this->photo_path);
    }

    public function canReceiveMarketing(): bool
    {
        return $this->marketing_opt_in && $this->marketing_opt_out_at === null && $this->status !== self::BLOCKED;
    }

    public function billingName(): string
    {
        return $this->full_name;
    }

    public function billingPhone(): ?string
    {
        return $this->phone;
    }

    public function billingEmail(): ?string
    {
        return $this->email;
    }

    /** The language of her WhatsApp messages: Arabic or English; Urdu is sent in English, as on the Urdu website. */
    public function messageLanguage(): string
    {
        return match ((string) $this->message_language) {
            'en', 'ur' => 'en',
            default => 'ar',
        };
    }
}
