<?php

namespace App\Modules\Gym\Models;

use App\Core\Audit\Auditable;
use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Personal-training package (e.g. 8 sessions in 60 days). */
class PtPackage extends Model
{
    use Auditable, BelongsToTenant, SoftDeletes;

    protected $table = 'gym_pt_packages';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['is_active' => true, 'is_public' => true, 'session_minutes' => 60, 'validity_days' => 60, 'service' => 'training', 'giftable' => true];

    protected function casts(): array
    {
        return ['price' => 'decimal:3', 'is_public' => 'boolean', 'is_active' => 'boolean', 'giftable' => 'boolean'];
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
            'price' => (string) $this->price,
            'trainer_id' => $this->trainer_id,
        ];
    }

    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }
}
