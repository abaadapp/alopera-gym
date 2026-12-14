<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A problem on «ملاحظات الفريق» (/note, owner's request 2026-12-12): one line of text in one of four sections, and its
 * status. Every staff role adds one, edits its text and changes its status (notes.view; owner's decision 2026-12-13); the
 * owner and the manager also delete it (notes.manage). Who added it, and who changed it last (changed_by / changed_source),
 * are kept and shown to those who manage the board only. `revision` grows with every change: the board's poll knows
 * within a second that something changed (self::boardVersion), and a change made from an older revision is refused
 * (TeamNoteEditor), so two people never overwrite each other unknowingly.
 *
 * The board is also open without a sign-in at the website's /note (owner's decision, 2026-12-12, "fully open"): a
 * problem added there has no author, `source` = public, and a keyed hash of the sender's address (`ip_hash`) for tracing
 * abuse — never shown, never sent.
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

    /** The shortest problem the public link takes (the panel takes any non-empty text, as before). */
    public const PUBLIC_MIN_LENGTH = 3;

    public const FROM_PANEL = 'panel';

    public const FROM_PUBLIC = 'public';

    protected $table = 'gym_notes';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['status' => self::NEW, 'revision' => 1, 'source' => self::FROM_PANEL];

    protected $hidden = ['ip_hash', 'changed_ip_hash'];

    protected function casts(): array
    {
        return ['status_changed_at' => 'datetime', 'changed_at' => 'datetime', 'revision' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $note) {
            $note->revision = (int) $note->getOriginal('revision') + 1;
        });
    }

    /**
     * What the board looks like now, in a few characters: every note's id and revision (a revision grows with each
     * change), so an addition, a change or a deletion — even two in the same second — gives another version.
     */
    public static function boardVersion(): string
    {
        $row = static::query()->toBase()
            ->selectRaw("count(*) as n, coalesce(md5(string_agg(id::text || ':' || revision::text, ',' order by id)), '') as h")
            ->first();

        return $row->n.'-'.substr((string) $row->h, 0, 16);
    }

    /** @return list<array{key: string, label: string}> */
    public static function sectionOptions(): array
    {
        return collect(self::SECTIONS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all();
    }

    /** @return list<array{key: string, label: string}> */
    public static function statusOptions(): array
    {
        return collect(self::STATUSES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all();
    }

    /** The address a public problem came from, kept only as a keyed hash (the app key): comparable, not readable. */
    public static function hashAddress(?string $ip): ?string
    {
        return $ip === null || $ip === '' ? null : hash_hmac('sha256', 'team-notes|'.$ip, (string) config('app.key'));
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function statusChanger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_changed_by');
    }

    /** The staff member who changed the text or the status last (none when it was the public link). */
    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
