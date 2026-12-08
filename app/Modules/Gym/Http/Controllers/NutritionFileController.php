<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Gym\Http\Requests\NutritionRules;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\NutritionPlan;
use App\Modules\Gym\Services\NutritionAccess;
use App\Modules\Gym\Services\NutritionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Writing a member's nutrition file (#290) — her assessment, a measurement outside a session, a new plan version — and
 * printing a plan version. Behind nutrition.access; NutritionAccess decides the rest: no access 404, read-only 403.
 */
class NutritionFileController extends Controller
{
    public function __construct(private readonly NutritionService $nutrition) {}

    public function saveProfile(Request $request, int $member): RedirectResponse
    {
        $member = $this->writable($request, $member);
        $this->nutrition->saveProfile($member, $request->validate(NutritionRules::profile()));

        return back()->with('success', 'حُفظ التشخيص.');
    }

    public function storeMeasurement(Request $request, int $member): RedirectResponse
    {
        $member = $this->writable($request, $member);
        $this->nutrition->addMeasurement($member, $request->validate(NutritionRules::measurement()));

        return back()->with('success', 'أُضيف القياس.');
    }

    public function storePlan(Request $request, int $member): RedirectResponse
    {
        $member = $this->writable($request, $member);
        $plan = $this->nutrition->newPlan($member, $request->validate(NutritionRules::plan()));

        return back()->with('success', 'حُفظت الخطة (النسخة '.$plan->version.').');
    }

    public function printPlan(Request $request, int $plan): Response
    {
        $plan = NutritionPlan::with(['member:id,full_name,member_no', 'author:id,name'])->findOrFail($plan);
        abort_if(NutritionAccess::level($request->user(), $plan->member_id) === null, 404);

        return Inertia::render('Gym/Nutrition/PlanPrint', [
            'plan' => self::plan($plan),
            'member' => $plan->member?->full_name,
            'member_no' => $plan->member?->member_no,
            'author' => $plan->author?->name,
        ]);
    }

    /** A plan version as the screens show it. @return array<string, mixed> */
    public static function plan(NutritionPlan $plan): array
    {
        return $plan->only('id', 'version', 'calories', 'protein_g', 'carbs_g', 'fat_g', 'water_liters', 'meals', 'instructions') + [
            'starts_on' => $plan->starts_on?->toDateString(),
            'created_at' => $plan->created_at?->format('Y-m-d H:i'),
            'author' => $plan->relationLoaded('author') ? $plan->author?->name : null,
        ];
    }

    /** The member, when this user writes her file: 404 without access, 403 when she only reads it. */
    private function writable(Request $request, int $id): Member
    {
        $member = Member::findOrFail($id);
        $level = NutritionAccess::level($request->user(), $member->id);
        abort_if($level === null, 404);
        abort_unless($level === NutritionAccess::WRITE, 403, 'اشتراكها معكِ منتهٍ: الملف للقراءة فقط.');

        return $member;
    }
}
