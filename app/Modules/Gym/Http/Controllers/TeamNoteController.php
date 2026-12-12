<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Audit\AuditLogger;
use App\Core\Support\SubmittedOnce;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Gym\Models\TeamNote;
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
 *   PATCH  /note/{note}      change the text and/or the status (notes.manage)
 *   DELETE /note/{note}      delete it for good (notes.manage)
 *
 * The author is shown to notes.manage only: the board itself shows the problem and its status, nothing else.
 */
class TeamNoteController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Gym/Notes', [
            'notes' => $this->list($request->user()),
            'v' => $this->version(),
            'sections' => collect(TeamNote::SECTIONS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'statuses' => collect(TeamNote::STATUSES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'canManage' => $request->user()->hasPermission('notes.manage'),
            'maxLength' => TeamNote::MAX_LENGTH,
        ]);
    }

    public function feed(Request $request): JsonResponse
    {
        $version = $this->version();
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
        $note = TeamNote::with(['author:id,name', 'statusChanger:id,name'])->findOrFail($id);

        return response()->json(['note' => $this->present($note, $user)], $created ? 201 : 200);
    }

    public function update(Request $request, TeamNote $note): JsonResponse
    {
        $data = $request->validate([
            'body' => ['sometimes', 'required', 'string', 'max:'.TeamNote::MAX_LENGTH],
            'status' => ['sometimes', 'required', 'string', Rule::in(array_keys(TeamNote::STATUSES))],
        ], $this->messages());
        if ($data === []) {
            throw ValidationException::withMessages(['body' => 'لا يوجد ما يُحفظ.']);
        }

        $user = $request->user();
        $note = DB::transaction(function () use ($note, $data, $user) {
            $note = TeamNote::whereKey($note->id)->lockForUpdate()->firstOrFail();
            $before = ['body' => $note->body, 'status' => $note->status];

            if (isset($data['body']) && $data['body'] !== $note->body) {
                $note->body = $data['body'];
            }
            if (isset($data['status']) && $data['status'] !== $note->status) {
                $note->status = $data['status'];
                $note->status_changed_by = $user->id;
                $note->status_changed_at = now();
            }
            if (! $note->isDirty()) {
                return $note;
            }
            $note->save();

            if ($note->body !== $before['body']) {
                $this->audit->log('notes.updated', $note, ['section' => $note->section], ['body' => $before['body']], ['body' => $note->body]);
            }
            if ($note->status !== $before['status']) {
                $this->audit->log('notes.status', $note, ['section' => $note->section], ['status' => $before['status']], ['status' => $note->status]);
            }

            return $note;
        });

        return response()->json(['note' => $this->present($note->load(['author:id,name', 'statusChanger:id,name']), $user)]);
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
            $query->with(['author:id,name', 'statusChanger:id,name']);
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
            'created_at' => $note->created_at?->toIso8601String(),
        ];
        if ($user->hasPermission('notes.manage')) {
            $row['author'] = $note->author?->name;
            $row['status_by'] = $note->status === TeamNote::NEW ? null : $note->statusChanger?->name;
        }

        return $row;
    }

    /**
     * What the board looks like now, in a few characters: every note's id and revision (a revision grows with each
     * change), so an addition, a change or a deletion — even two in the same second — gives another version.
     */
    private function version(): string
    {
        $row = TeamNote::query()->toBase()
            ->selectRaw("count(*) as n, coalesce(md5(string_agg(id::text || ':' || revision::text, ',' order by id)), '') as h")
            ->first();

        return $row->n.'-'.substr((string) $row->h, 0, 16);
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
        ];
    }
}
