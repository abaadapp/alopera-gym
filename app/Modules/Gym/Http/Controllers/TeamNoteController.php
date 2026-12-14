<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Audit\AuditLogger;
use App\Core\Support\SubmittedOnce;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Gym\Models\TeamNote;
use App\Modules\Gym\Services\TeamNoteEditor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «ملاحظات الفريق» at /note (owner's request, 2026-12-12). The page, a feed it polls every few seconds, and the writes,
 * all answered as JSON so the page never reloads under someone typing:
 *
 *   GET    /note             the board (notes.view)
 *   GET    /note/feed?v=     every note, or {changed: false} while the version the page holds is still current
 *   POST   /note             add a problem (notes.view; 30 a minute a person; a repeated client_key adds nothing)
 *   PATCH  /note/{note}      change the text and/or the status (notes.view, owner's decision 2026-12-13), from the
 *                            revision the page holds: an older one gets 409 and the latest row (TeamNoteEditor)
 *   DELETE /note/{note}      delete it for good (notes.manage)
 *
 * Who added a problem and who changed it last are shown to notes.manage only: the board itself shows the problem and its
 * status, nothing else. A problem added or changed from the public link (PublicTeamNoteController) has no name: managers
 * see that it came from the public link instead.
 */
class TeamNoteController extends Controller
{
    /** The names a manager sees under a problem: who added it, who set its status, who changed it last. */
    private const NAMES = ['author:id,name', 'statusChanger:id,name', 'changer:id,name'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Gym/Notes', [
            'notes' => $this->list($request->user()),
            'v' => TeamNote::boardVersion(),
            'sections' => TeamNote::sectionOptions(),
            'statuses' => TeamNote::statusOptions(),
            'canManage' => $request->user()->hasPermission('notes.manage'),
            'maxLength' => TeamNote::MAX_LENGTH,
        ]);
    }

    public function feed(Request $request): JsonResponse
    {
        $version = TeamNote::boardVersion();
        if ($request->query('v') === $version) {
            return response()->json(['v' => $version, 'changed' => false]);
        }

        return response()->json(['v' => $version, 'changed' => true, 'notes' => $this->list($request->user())]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section' => ['required', 'string', Rule::in(array_keys(TeamNote::SECTIONS))],
            'body' => ['required', 'string', 'max:'.TeamNote::MAX_LENGTH],
            'client_key' => SubmittedOnce::RULE,
        ], $this->messages());

        $user = $request->user();
        $created = false;
        $id = SubmittedOnce::run($data['client_key'] ?? null, 'notes.create', function () use ($data, $user, &$created) {
            $note = TeamNote::create(['section' => $data['section'], 'body' => $data['body'], 'status' => TeamNote::NEW, 'created_by' => $user->id]);
            $this->audit->log('notes.created', $note, ['section' => $note->section], null, ['body' => $note->body, 'status' => $note->status]);
            $created = true;

            return $note->id;
        });

        // The same submission sent again (a double tap, a retried request) gets the note it already added.
        $note = TeamNote::with(self::NAMES)->findOrFail($id);

        return response()->json(['note' => $this->present($note, $user)], $created ? 201 : 200);
    }

    public function update(Request $request, TeamNote $note, TeamNoteEditor $editor): JsonResponse
    {
        $data = $request->validate([
            'body' => ['sometimes', 'required', 'string', 'max:'.TeamNote::MAX_LENGTH],
            'status' => ['sometimes', 'required', 'string', Rule::in(array_keys(TeamNote::STATUSES))],
            'revision' => ['required', 'integer', 'min:1'],
        ], $this->messages());
        if (! isset($data['body']) && ! isset($data['status'])) {
            throw ValidationException::withMessages(['body' => 'لا يوجد ما يُحفظ.']);
        }

        $user = $request->user();
        $result = $editor->change($note, $data, (int) $data['revision'], $user);
        $row = $this->present($result['note']->load(self::NAMES), $user);

        return $result['stale']
            ? response()->json(['message' => TeamNoteEditor::STALE_MESSAGE, 'note' => $row], 409)
            : response()->json(['note' => $row]);
    }

    public function destroy(TeamNote $note): JsonResponse
    {
        DB::transaction(function () use ($note) {
            $this->audit->log('notes.deleted', $note, ['section' => $note->section], ['body' => $note->body, 'status' => $note->status, 'created_by' => $note->created_by]);
            $note->delete();
        });

        return response()->json(['deleted' => $note->id]);
    }

    /** @return list<array<string, mixed>> */
    private function list(User $user): array
    {
        $query = TeamNote::query()->orderBy('id');
        if ($user->hasPermission('notes.manage')) {
            $query->with(self::NAMES);
        }

        return $query->get()->map(fn (TeamNote $note) => $this->present($note, $user))->all();
    }

    /** @return array<string, mixed> */
    private function present(TeamNote $note, User $user): array
    {
        $row = [
            'id' => $note->id,
            'section' => $note->section,
            'body' => $note->body,
            'status' => $note->status,
            'revision' => $note->revision,
            'created_at' => $note->created_at?->toIso8601String(),
        ];
        if ($user->hasPermission('notes.manage')) {
            $row['author'] = $note->author?->name;
            $row['source'] = $note->source;
            $row['status_by'] = $note->status === TeamNote::NEW ? null : $note->statusChanger?->name;
            // The last change: a staff member's name, or the public link (no name), or nothing yet.
            $row['last_source'] = $note->changed_source;
            $row['last_by'] = $note->changed_source === TeamNote::FROM_PANEL ? $note->changer?->name : null;
        }

        return $row;
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'body.required' => 'اكتبي المشكلة أولًا.',
            'body.string' => 'اكتبي المشكلة نصًّا.',
            'body.max' => 'المشكلة أطول من '.TeamNote::MAX_LENGTH.' حرف، اختصريها.',
            'section.required' => 'اختاري القسم.',
            'section.in' => 'القسم غير معروف: الإداري العام أو الاستقبال أو التغذية أو التدريب.',
            'status.required' => 'اختاري الحالة.',
            'status.in' => 'الحالة غير معروفة: جديدة أو قيد العمل أو تم الحل أو مؤجلة.',
            'revision.required' => 'أعيدي تحميل الصفحة ثم حاولي مرة أخرى.',
            'revision.integer' => 'أعيدي تحميل الصفحة ثم حاولي مرة أخرى.',
            'revision.min' => 'أعيدي تحميل الصفحة ثم حاولي مرة أخرى.',
        ];
    }
}
