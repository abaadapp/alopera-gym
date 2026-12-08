<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Support\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Http\NutritionPresenter;
use App\Modules\Gym\Http\Requests\NutritionRules;
use App\Modules\Gym\Models\NutritionMeasurement;
use App\Modules\Gym\Models\NutritionPlan;
use App\Modules\Gym\Models\NutritionProfile;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Services\NutritionAccess;
use App\Modules\Gym\Services\NutritionService;
use App\Modules\Gym\Services\PtService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «ابدئي الجلسة» (#290): one page that records a nutrition follow-up and closes it, then books the next one; and the
 * nutritionist's own booking of follow-ups for her packages (without the general pt.sessions permission).
 */
class NutritionVisitController extends Controller
{
    public function __construct(
        private readonly NutritionService $nutrition,
        private readonly PtService $pt,
    ) {}

    public function create(Request $request, PtSession $ptSession): Response|RedirectResponse
    {
        $subscription = $this->runnable($request, $ptSession);
        if ($ptSession->status !== PtSession::SCHEDULED) {
            return redirect()->route('club.nutrition.show', $subscription->id)->with('error', 'أُغلقت هذه الجلسة من قبل.');
        }

        $height = NutritionProfile::where('member_id', $ptSession->member_id)->value('height_cm');
        $last = NutritionMeasurement::where('member_id', $ptSession->member_id)->orderByDesc('measured_on')->orderByDesc('id')->first();
        $plan = NutritionPlan::with('author:id,name')->where('member_id', $ptSession->member_id)->orderByDesc('version')->first();

        return Inertia::render('Gym/Nutrition/Visit', [
            'session' => ['id' => $ptSession->id, 'starts_at' => $ptSession->starts_at->format('Y-m-d H:i'), 'ends_at' => $ptSession->ends_at->format('H:i'), 'started' => $ptSession->starts_at->lte(now())],
            'subscription' => NutritionController::row($subscription),
            'last_measurement' => $last ? NutritionPresenter::measurement($last, $height !== null ? (float) $height : null) : null,
            'current_plan' => $plan ? NutritionPresenter::plan($plan) : null,
            // Follow-ups still to book once this one is closed (PtService::schedule's own count).
            'remaining' => max(0, (int) $subscription->sessions_total - PtSession::where('pt_subscription_id', $subscription->id)
                ->whereIn('status', [PtSession::SCHEDULED, PtSession::COMPLETED, PtSession::NO_SHOW])->count()),
            'can_close_early' => $request->user()->can('pt.close_early'),
        ]);
    }

    public function store(Request $request, PtSession $ptSession): RedirectResponse
    {
        $subscription = $this->runnable($request, $ptSession);
        $data = $request->validate(NutritionRules::measurement('measurement.') + NutritionRules::plan('plan.') + [
            'measurement' => ['nullable', 'array'],
            'plan' => ['nullable', 'array'],
            'adherence' => ['nullable', 'integer', 'between:1,5'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'next_at' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->nutrition->finishVisit($ptSession, $data);

        $done = redirect()->route('club.nutrition.show', $subscription->id)->with('success', 'حُفظت الزيارة وأُغلقت الجلسة.');
        if (! empty($data['next_at'])) {
            // After the visit, on its own: a refused appointment (her hours, a clash, no sessions left) loses nothing.
            try {
                $this->pt->schedule($subscription, CarbonImmutable::parse($data['next_at']));
            } catch (BusinessRuleException $e) {
                return $done->with('warning', 'لم يُحجز الموعد القادم: '.$e->getMessage().' احجزيه من الملف.');
            }
        }

        return $done;
    }

    public function book(Request $request, int $subscription): RedirectResponse
    {
        $subscription = NutritionController::visibleTo($request->user())->findOrFail($subscription);
        $level = NutritionAccess::level($request->user(), $subscription->member_id);
        abort_unless($level === NutritionAccess::WRITE, $level === null ? 404 : 403);
        $data = $request->validate(['starts_at' => ['required', 'date']]);

        // With her own package's nutritionist, whoever books it.
        $this->pt->schedule($subscription, CarbonImmutable::parse($data['starts_at']));

        return back()->with('success', 'تم حجز الموعد.');
    }

    /** The follow-up's package, when this user may record its visit: else 404. */
    private function runnable(Request $request, PtSession $session): PtSubscription
    {
        $subscription = NutritionController::visibleTo($request->user())->find($session->pt_subscription_id);
        abort_unless($subscription && NutritionAccess::canRunSession($request->user(), $session), 404);

        return $subscription;
    }
}
