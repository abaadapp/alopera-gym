<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Gym\Http\TrainingPresenter;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\TrainingLog;
use App\Modules\Gym\Models\TrainingMeasurement;
use App\Modules\Gym\Models\TrainingProfile;
use App\Modules\Gym\Models\TrainingProgram;
use App\Modules\Gym\Services\TrainingAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «ملفات التدريب» (2026-12-10): the trainer's trainees — the members of the training packages assigned to her
 * (training.files), or of every training package (training.view_all) — and each one's training file. The scope is in
 * the query (TrainingAccess), so a member outside it is not found (404), and the pages carry only what her work needs:
 * the member's name, phone, age and emergency contact, the package and its sessions — no price, invoice or other
 * member.
 */
class TrainingController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $term = trim($request->string('q')->toString());

        $members = Member::query()
            ->whereIn('id', TrainingAccess::subscriptions($user)->select('member_id'))
            ->withExists(['ptSubscriptions as training_active' => fn ($q) => $q->whereIn('id', TrainingAccess::subscriptions($user)->select('id'))->where('status', PtSubscription::ACTIVE)])
            ->when(mb_strlen($term) >= 2, fn ($q) => $q->search($term))
            ->orderByDesc('training_active')->orderBy('full_name')->orderBy('id')
            ->paginate(25)->withQueryString();

        $ids = $members->getCollection()->pluck('id');
        $current = self::currentSubscriptions($user, $ids->all());
        $lastMeasured = TrainingMeasurement::whereIn('member_id', $ids)->groupBy('member_id')->selectRaw('member_id, max(measured_on) as last')->pluck('last', 'member_id');

        return Inertia::render('Gym/Training/Index', [
            'members' => $members->through(fn (Member $m) => [
                'id' => $m->id,
                'name' => $m->full_name,
                'phone' => $m->phone,
                'member_no' => $m->member_no,
                'age' => $m->date_of_birth?->age,
                'active' => (bool) $m->training_active,
                'subscription' => isset($current[$m->id]) ? self::row($current[$m->id]) : null,
                'last_measured_on' => isset($lastMeasured[$m->id]) ? substr((string) $lastMeasured[$m->id], 0, 10) : null,
            ]),
            'filters' => ['q' => $term],
            'all' => $user->can('training.view_all'),
            'linked' => $user->can('training.view_all') || $user->trainer !== null,
        ]);
    }

    /** Her training file: the member's basic data, the questionnaire, measurements, program and its versions, the log. */
    public function show(Request $request, int $member): Response
    {
        $user = $request->user();
        $member = Member::findOrFail($member);
        abort_unless(TrainingAccess::allows($user, $member->id), 404);

        $profile = TrainingProfile::where('member_id', $member->id)->first();
        $height = $profile?->height_cm;
        $subscriptions = TrainingAccess::subscriptions($user)->with(['package:id,name,sessions_count,session_minutes', 'trainer:id,name'])
            ->where('member_id', $member->id)
            ->orderByRaw("case status when 'active' then 0 when 'pending' then 1 else 2 end")->orderByDesc('id')->get();
        // Her private sessions to log: those still open, and those marked done without a log yet (newest 50).
        $sessions = PtSession::with('trainer:id,name')
            ->whereIn('pt_subscription_id', $subscriptions->pluck('id'))
            ->where(fn ($q) => $q->where('status', PtSession::SCHEDULED)
                ->orWhere(fn ($done) => $done->where('status', PtSession::COMPLETED)->whereDoesntHave('trainingLog')->where('starts_at', '>=', now()->subDays(30))))
            ->orderBy('starts_at')->limit(50)->get();

        return Inertia::render('Gym/Training/Show', [
            'member' => [
                'id' => $member->id,
                'name' => $member->full_name,
                'phone' => $member->phone,
                'member_no' => $member->member_no,
                'gender' => $member->gender,
                'date_of_birth' => $member->date_of_birth?->toDateString(),
                'age' => $member->date_of_birth?->age,
                'emergency_contact_name' => $member->emergency_contact_name,
                'emergency_contact_phone' => $member->emergency_contact_phone,
            ],
            'subscriptions' => $subscriptions->map(fn (PtSubscription $s) => self::row($s))->values(),
            'profile' => $profile ? $profile->only(['goal', 'fitness_level', 'conditions', 'doctor_clearance', 'days_per_week', 'preferred_times', 'height_cm', ...TrainingProfile::ENCRYPTED])
                + ['updated_at' => $profile->updated_at?->format('Y-m-d H:i')] : null,
            'measurements' => TrainingMeasurement::where('member_id', $member->id)->orderByDesc('measured_on')->orderByDesc('id')->limit(200)->get()
                ->reverse()->values()->map(fn (TrainingMeasurement $m) => TrainingPresenter::measurement($m, $height)),
            'program' => ($program = TrainingProgram::with('author:id,name')->where('member_id', $member->id)->orderByDesc('version')->first()) ? TrainingPresenter::program($program) : null,
            'versions' => TrainingProgram::with('author:id,name')->where('member_id', $member->id)->orderByDesc('version')->limit(100)
                ->get(['id', 'version', 'title', 'starts_on', 'created_at', 'created_by'])
                ->map(fn (TrainingProgram $p) => ['id' => $p->id, 'version' => $p->version, 'title' => $p->title, 'starts_on' => $p->starts_on?->toDateString(), 'created_at' => $p->created_at?->format('Y-m-d H:i'), 'author' => $p->author?->name]),
            'logs' => TrainingLog::with(['program:id,version', 'recorder:id,name'])->where('member_id', $member->id)
                ->orderByDesc('logged_on')->orderByDesc('id')->limit(100)->get()->map(fn (TrainingLog $l) => TrainingPresenter::log($l)),
            'sessions' => $sessions->map(fn (PtSession $p) => [
                'id' => $p->id,
                'starts_at' => $p->starts_at->format('Y-m-d H:i'),
                'ends_at' => $p->ends_at->format('H:i'),
                'status' => $p->status,
                'started' => $p->starts_at->lte(now()),
                'trainer' => $p->trainer?->name,
                'can_log' => TrainingAccess::canLogSession($user, $p),
            ])->values(),
            'can_close_early' => $user->can('pt.close_early'),
            // The club's day (Asia/Muscat), not the phone's.
            'today' => CarbonImmutable::today()->toDateString(),
        ]);
    }

    /**
     * Each member's current training package among those this user sees: an active one first, then awaiting payment,
     * then the latest.
     *
     * @param  list<int>  $memberIds
     * @return array<int, PtSubscription>
     */
    private static function currentSubscriptions(User $user, array $memberIds): array
    {
        return TrainingAccess::subscriptions($user)->with('package:id,name')->whereIn('member_id', $memberIds)
            ->orderByRaw("case status when 'active' then 0 when 'pending' then 1 else 2 end")->orderByDesc('id')->get()
            ->unique('member_id')->keyBy('member_id')->all();
    }

    /** @return array<string, mixed> */
    private static function row(PtSubscription $s): array
    {
        return [
            'id' => $s->id,
            'package' => $s->package?->name,
            'trainer' => $s->relationLoaded('trainer') ? $s->trainer?->name : null,
            'status' => $s->status,
            'starts_on' => $s->starts_on?->toDateString(),
            'expires_on' => $s->expires_on?->toDateString(),
            'sessions_total' => (int) $s->sessions_total,
            'sessions_used' => (int) $s->sessions_used,
            'remaining' => $s->sessionsRemaining(),
        ];
    }
}
