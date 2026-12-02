<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «مشتركات التغذية»: the subscribers of the nutrition packages (a PtPackage whose service is nutrition), for the
 * nutritionist. With nutrition.view she sees only the subscriptions assigned to her (her trainer record, linked to her
 * account, is the subscription's trainer); with nutrition.view_all, every one. The scope is in the query, so a
 * subscription outside it is not found (404), and the page carries only what her work needs: the member's name and
 * phone, the package, its dates and status, and the follow-up sessions left — no price, invoice or other member.
 */
class NutritionController extends Controller
{
    public const STATUSES = ['active', 'pending', 'completed', 'expired', 'cancelled'];

    public function index(Request $request): Response
    {
        $status = in_array($request->string('status')->toString(), [...self::STATUSES, 'all'], true) ? $request->string('status')->toString() : 'active';
        $term = trim($request->string('q')->toString());
        $digits = preg_replace('/\D/', '', $term);

        $subscriptions = self::visibleTo($request->user())
            ->with(['member:id,full_name,phone,member_no', 'package:id,name,service', 'trainer:id,name'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when(mb_strlen($term) >= 2, fn ($q) => $q->whereHas('member', fn ($m) => $m->where(fn ($w) => $w->where('full_name', 'ilike', '%'.addcslashes($term, '%_\\').'%')
                ->when(strlen($digits) >= 3, fn ($x) => $x->orWhere('phone', 'like', '%'.$digits.'%')))))
            ->orderByRaw("case status when 'active' then 0 when 'pending' then 1 else 2 end")->orderBy('expires_on')->orderByDesc('id')
            ->paginate(25)->withQueryString()
            ->through(fn (PtSubscription $s) => self::row($s));

        return Inertia::render('Gym/Nutrition/Index', [
            'subscriptions' => $subscriptions,
            'counts' => self::visibleTo($request->user())->toBase()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'filters' => ['status' => $status, 'q' => $term],
            'all' => $request->user()->can('nutrition.view_all'),
            'linked' => $request->user()->can('nutrition.view_all') || $request->user()->trainer !== null,
        ]);
    }

    public function show(Request $request, int $subscription): Response
    {
        $sub = self::visibleTo($request->user())->with(['member:id,full_name,phone,member_no', 'package:id,name,service,sessions_count,session_minutes', 'trainer:id,name'])
            ->findOrFail($subscription);

        return Inertia::render('Gym/Nutrition/Show', [
            'subscription' => self::row($sub) + ['session_minutes' => $sub->package?->session_minutes],
            'sessions' => PtSession::where('pt_subscription_id', $sub->id)->orderByDesc('starts_at')->limit(100)->get()
                ->map(fn (PtSession $p) => ['id' => $p->id, 'starts_at' => $p->starts_at->format('Y-m-d H:i'), 'ends_at' => $p->ends_at->format('H:i'), 'status' => $p->status, 'notes' => $p->notes]),
        ]);
    }

    /**
     * The nutrition subscriptions this user may see: every one with nutrition.view_all; else those whose trainer is the
     * user's own trainer record (none when the account is not linked to one).
     *
     * @return Builder<PtSubscription>
     */
    public static function visibleTo(User $user): Builder
    {
        return PtSubscription::query()
            ->whereHas('package', fn ($q) => $q->where('service', 'nutrition'))
            ->when(! $user->can('nutrition.view_all'), fn ($q) => $q->where('trainer_id', $user->trainer?->id ?? 0));
    }

    /** @return array<string, mixed> */
    private static function row(PtSubscription $s): array
    {
        return [
            'id' => $s->id,
            'member' => $s->member ? ['name' => $s->member->full_name, 'phone' => $s->member->phone, 'member_no' => $s->member->member_no] : null,
            'package' => $s->package?->name,
            'trainer' => $s->trainer?->name,
            'starts_on' => $s->starts_on?->toDateString(),
            'expires_on' => $s->expires_on?->toDateString(),
            'status' => $s->status,
            'sessions_total' => (int) $s->sessions_total,
            'sessions_used' => (int) $s->sessions_used,
            'remaining' => $s->sessionsRemaining(),
        ];
    }
}
