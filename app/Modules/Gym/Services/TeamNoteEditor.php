<?php

namespace App\Modules\Gym\Services;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Gym\Models\TeamNote;
use Illuminate\Support\Facades\DB;

/**
 * A change to a problem on «ملاحظات الفريق» — its text, its status or both — from the panel (a signed-in staff member) or
 * the public link (no sign-in). Anyone on the board makes one (owner's decision, 2026-12-13); one rule keeps it safe:
 *
 * - The change carries the revision the person saw. If the note has changed since (someone else saved first), nothing is
 *   written and the latest row is given back, so the page shows it and the person decides again. Asking for what the
 *   note already says is no change and no conflict, whatever the revision.
 * - Who changed it last is kept: the staff member, or the public link with a keyed hash of the address.
 * - Each change is in the audit trail, before and after, with where it came from (panel or public).
 */
class TeamNoteEditor
{
    public const STALE_MESSAGE = 'غيّر أحدٌ هذه المشكلة قبل قليل، فلم يُحفظ تغييرك. هذه آخر نسخة منها، فأعيدي التغيير إن لزم.';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{body?: string, status?: string}  $data
     * @return array{note: TeamNote, stale: bool}
     */
    public function change(TeamNote $note, array $data, int $revision, ?User $user, ?string $ipHash = null): array
    {
        return DB::transaction(function () use ($note, $data, $revision, $user, $ipHash) {
            $note = TeamNote::whereKey($note->id)->lockForUpdate()->firstOrFail();
            $before = ['body' => $note->body, 'status' => $note->status];

            $body = isset($data['body']) && $data['body'] !== $note->body;
            $status = isset($data['status']) && $data['status'] !== $note->status;
            if (! $body && ! $status) {
                return ['note' => $note, 'stale' => false];
            }
            if ($note->revision !== $revision) {
                return ['note' => $note, 'stale' => true];
            }

            $source = $user ? TeamNote::FROM_PANEL : TeamNote::FROM_PUBLIC;
            if ($body) {
                $note->body = $data['body'];
            }
            if ($status) {
                $note->status = $data['status'];
                $note->status_changed_by = $user?->id;
                $note->status_changed_at = now();
            }
            $note->forceFill([
                'changed_by' => $user?->id,
                'changed_source' => $source,
                'changed_ip_hash' => $user ? null : $ipHash,
                'changed_at' => now(),
            ])->save();

            $properties = ['section' => $note->section, 'source' => $source, 'revision' => $note->revision];
            if ($body) {
                $this->audit->log('notes.updated', $note, $properties, ['body' => $before['body']], ['body' => $note->body]);
            }
            if ($status) {
                $this->audit->log('notes.status', $note, $properties, ['status' => $before['status']], ['status' => $note->status]);
            }

            return ['note' => $note, 'stale' => false];
        });
    }
}
