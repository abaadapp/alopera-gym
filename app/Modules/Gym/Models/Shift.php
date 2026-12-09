<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Core\Tenancy\BranchOwned;
use App\Core\Tenancy\OwnedByBranch;
use App\Core\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A shift management defines (2026-12-09): «صباحي 8:00–12:30». A break shift holds nobody: it fills a known gap between
 * two shifts. Archived, never deleted once it has days.
 */
class Shift extends Model implements BranchOwned
{
    use BelongsToTenant, OwnedByBranch;

    public const WORK = 'work';

    public const BREAK = 'break';

    protected $table = 'gym_shifts';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['kind' => self::WORK, 'sort' => 0];

    protected function casts(): array
    {
        return ['archived_at' => 'datetime', 'sort' => 'integer'];
    }

    /** The club's timezone: shift times are the club's wall clock. */
    public static function zone(): string
    {
        return app(TenantContext::class)->get()?->timezone ?: (string) config('app.timezone');
    }

    /** «08:00» from the stored «08:00:00». */
    public static function hm(?string $time): ?string
    {
        return $time === null ? null : substr($time, 0, 5);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function isBreak(): bool
    {
        return $this->kind === self::BREAK;
    }

    public function patterns(): HasMany
    {
        return $this->hasMany(ShiftPattern::class);
    }

    public function days(): HasMany
    {
        return $this->hasMany(ShiftDay::class);
    }
}
