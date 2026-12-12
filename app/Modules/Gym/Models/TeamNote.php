<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A problem on «ملاحظات الفريق» (/note, owner's request 2026-12-12): one line of text in one of four sections, and its
 * status. Every staff role adds one (notes.view); the owner and the manager change its text or status and delete it
 * (notes.manage). Who added it is kept and shown to those who manage the board only. `revision` grows with every change,
 * so the board's poll knows within a second that something changed (TeamNoteController::version).
 */
class TeamNote extends Model
{
    use BelongsToTenant;

    public const SECTIONS = ['admin' => 'الإداري العام', 'reception' => 'الاستقبال', 'nutrition' => 'التغذية', 'training' => 'التدريب'];

    public const NEW = 'new';

    public const IN_PROGRESS = 'in_progress';

    public const SOLVED = 'solved';

    public const POSTPONED = 'postponed';

    public const STATUSES = [self::NEW => 'جديدة', self::IN_PROGRESS => 'قيد العمل', self::SOLVED => 'تم الحل', self::POSTPONED => 'مؤجلة'];

    public const MAX_LENGTH = 1000;

    protected $table = 'gym_notes';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['status' => self::NEW, 'revision' => 1];

    protected function casts(): array
    {
        return ['status_changed_at' => 'datetime', 'revision' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $note) {
            $note->revision = (int) $note->getOriginal('revision') + 1;
        });
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function statusChanger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_changed_by');
    }
}
