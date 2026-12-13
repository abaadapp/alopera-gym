<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Audit\AuditLogger;
use App\Core\Support\SubmittedOnce;
use App\Core\Tenancy\SiteDomains;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Models\TeamNote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «ملاحظات الفريق» without a sign-in, at the website's /note (owner's decision, 2026-12-12: "fully open" — she was told
 * that anyone who learns the address can read and add). The club is the website's (ResolveSiteTenant, from the domain
 * or /c/{club}). Anyone views the board and adds a problem; nothing more: no edit, no status change, no delete (those stay
 * in the panel, notes.manage), and nothing about who added or changed what.
 *
 *   GET  /note             the board (Site/TeamNotes): sections, statuses, and each note's id, section, text and status
 *   GET  /note/feed?v=     the same notes, or {changed: false} while the page's version is still current
 *   POST /note             add a problem: section and text only (3–1000 characters); kept with no author,
 *                          source = public and a hash of the sender's address; audit-logged with source public; a
 *                          repeated client_key (a retried request) gets the note it already added
 *
 * Safeguards that ask nothing of the person: not indexed (X-Robots-Tag and the page's robots meta, not in the sitemap),
 * limits per address (adding 10 a minute and 100 a day; the feed 120 a minute), a hidden field only a robot fills, and
 * the site's usual CSRF token.
 */
class PublicTeamNoteController extends Controller
{
    /** The hidden field a person never sees (a robot filling every field fills it). */
    public const HONEYPOT = 'website';

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(SiteDomains $domains): Response
    {
        return Inertia::render('Site/TeamNotes', [
            'notes' => $this->list(),
            'v' => TeamNote::boardVersion(),
            'sections' => TeamNote::sectionOptions(),
            'statuses' => TeamNote::statusOptions(),
            'maxLength' => TeamNote::MAX_LENGTH,
            'minLength' => TeamNote::PUBLIC_MIN_LENGTH,
            'urls' => ['feed' => route('site.team-notes.feed'), 'store' => route('site.team-notes.store')],
            // «للإدارة: تغيير الحالات»: the panel's board, through the sign-in (TeamNotesGuest).
            'panelUrl' => $domains->adminRoot().'/note?login=1',
            'honeypot' => self::HONEYPOT,
        ]);
    }

    public function feed(Request $request): JsonResponse
    {
        $version = TeamNote::boardVersion();
        if ($request->query('v') === $version) {
            return response()->json(['v' => $version, 'changed' => false]);
        }

        return response()->json(['v' => $version, 'changed' => true, 'notes' => $this->list()]);
    }

    public function store(Request $request): JsonResponse
    {
        if (filled($request->input(self::HONEYPOT))) {
            throw ValidationException::withMessages(['body' => 'تعذّر الحفظ. أعيدي تحميل الصفحة ثم حاولي مرة أخرى.']);
        }

        // Plain text: kept as typed (the page shows it as text, never as HTML), less invisible control characters.
        if (is_string($request->input('body'))) {
            $request->merge(['body' => trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $request->input('body')))]);
        }

        $data = $request->validate([
            'section' => ['required', 'string', Rule::in(array_keys(TeamNote::SECTIONS))],
            'body' => ['required', 'string', 'min:'.TeamNote::PUBLIC_MIN_LENGTH, 'max:'.TeamNote::MAX_LENGTH],
            'client_key' => SubmittedOnce::RULE,
        ], [
            'body.required' => 'اكتبي المشكلة أولًا.',
            'body.string' => 'اكتبي المشكلة نصًّا.',
            'body.min' => 'اكتبي المشكلة في '.TeamNote::PUBLIC_MIN_LENGTH.' أحرف على الأقل.',
            'body.max' => 'المشكلة أطول من '.TeamNote::MAX_LENGTH.' حرف، اختصريها.',
            'section.required' => 'اختاري القسم.',
            'section.in' => 'القسم غير معروف: الإداري العام أو الاستقبال أو التغذية أو التدريب.',
        ]);

        $created = false;
        $id = SubmittedOnce::run($data['client_key'] ?? null, 'notes.public-create', function () use ($data, $request, &$created) {
            // Only these fields are set: whatever else was sent (a status, an author, a club) is ignored.
            $note = new TeamNote;
            $note->forceFill([
                'section' => $data['section'],
                'body' => $data['body'],
                'status' => TeamNote::NEW,
                'created_by' => null,
                'source' => TeamNote::FROM_PUBLIC,
                'ip_hash' => TeamNote::hashAddress($request->ip()),
            ])->save();
            $this->audit->log('notes.created', $note, ['section' => $note->section, 'source' => TeamNote::FROM_PUBLIC], null, ['body' => $note->body, 'status' => $note->status]);
            $created = true;

            return $note->id;
        });

        return response()->json(['note' => $this->present(TeamNote::findOrFail($id))], $created ? 201 : 200);
    }

    /** @return list<array{id: int, section: string, body: string, status: string}> */
    private function list(): array
    {
        return TeamNote::query()->orderBy('id')->get(['id', 'section', 'body', 'status'])->map(fn (TeamNote $note) => $this->present($note))->all();
    }

    /** @return array{id: int, section: string, body: string, status: string} */
    private function present(TeamNote $note): array
    {
        return ['id' => $note->id, 'section' => $note->section, 'body' => $note->body, 'status' => $note->status];
    }
}
