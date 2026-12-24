<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Http\GymPresenter;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\Program;
use App\Modules\Gym\Models\PtPackage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Membership plans: what each gives (the door, the classes), prices, durations, freeze rules, linked programs. Only
 * plans.manage reaches these routes: the owner, or whoever the owner grants it to by name (a sensitive permission, so
 * a holder cannot pass it on; a new club's manager does not hold it).
 */
class PlanController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Gym/Plans/Index', [
            'plans' => MembershipPlan::with('programs:id')->withCount(['programs'])->orderBy('sort')->orderBy('id')->get()
                ->map(fn ($p) => GymPresenter::plan($p) + [
                    'active_count' => Membership::where('membership_plan_id', $p->id)->where('status', Membership::ACTIVE)->count(),
                    // Sold and not over (paid, waiting to start, frozen or awaiting payment): they keep the terms they
                    // were sold with whatever the owner changes now, which the form says before saving.
                    'live_count' => Membership::where('membership_plan_id', $p->id)
                        ->whereIn('status', [Membership::ACTIVE, Membership::SCHEDULED, Membership::FROZEN, Membership::PENDING])->count(),
                ]),
            'programs' => Program::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'categories' => MembershipPlan::CATEGORIES,
            // Every package the club sells on one page (owner, 2026-12-10): the nutrition and training packages too,
            // shown here, edited where they live (club.pt-packages.index).
            'packages' => PtPackage::with('trainer:id,name')->orderBy('sort')->orderBy('price')->orderBy('id')->get()
                ->map(fn (PtPackage $p) => $p->only('id', 'name', 'service', 'sessions_count', 'price', 'is_active', 'is_public') + ['validity_label' => $p->validityLabel(), 'trainer' => $p->trainer?->name])->values(),
            'can' => ['managePackages' => request()->user()->can('pt.manage'), 'viewPackages' => request()->user()->can('pt.records')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        // The plan and the programs it opens together or not at all: never a plan sold without its programs.
        DB::transaction(function () use ($data) {
            $plan = MembershipPlan::create(collect($data)->except('program_ids')->all());
            $plan->programs()->sync($data['program_ids'] ?? []);
        });

        return back()->with('success', 'تمت إضافة الباقة.');
    }

    public function update(Request $request, MembershipPlan $plan): RedirectResponse
    {
        $data = $this->validated($request);
        // Existing memberships keep the terms they were sold with (plan_snapshot). The terms and the programs are saved
        // together or not at all (never the new price with old or missing programs), one save at a time: the row is
        // held until this one commits, so two saves at once each land whole, the later on top.
        DB::transaction(function () use ($plan, $data) {
            $plan = MembershipPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $plan->fill(collect($data)->except('program_ids')->all());
            // An offer moved to a first day still to come is a new period: announced again on that day (OfferAnnouncer).
            if ($plan->isDirty('offer_starts_on') && $plan->offer_starts_on?->gte(MembershipPlan::clubToday())) {
                $plan->offer_announced_at = null;
            }
            $plan->save();
            $plan->programs()->sync($data['program_ids'] ?? []);
        });

        return back()->with('success', 'تم حفظ الباقة. الاشتراكات الحالية تحتفظ بشروطها الأصلية.');
    }

    public function destroy(MembershipPlan $plan): RedirectResponse
    {
        DB::transaction(function () use ($plan) {
            $plan->update(['is_active' => false]);
            $plan->delete();
        });

        return back()->with('success', 'تم حذف الباقة من البيع. الاشتراكات السابقة لم تتأثر.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            // «صلاحيات الباقة»: chosen by the owner on every save, never guessed from the name or the price. The type
            // is worked out from them here; one sent with the form is not read.
            'allows_gym' => ['required', 'boolean'],
            'allows_classes' => ['required', 'boolean'],
            'description' => ['nullable', 'string', 'max:2000'],
            // The English website's words (#68); without them the English site shows the Arabic.
            'name_en' => ['nullable', 'string', 'max:120'],
            'description_en' => ['nullable', 'string', 'max:2000'],
            'features_en' => ['nullable', 'array', 'max:12'],
            'features_en.*' => ['string', 'max:120'],
            'duration_value' => ['required', 'integer', 'min:1', 'max:1000'],
            'duration_unit' => ['required', 'in:'.implode(',', MembershipPlan::UNITS)],
            'price' => ['required', 'numeric', 'min:0', 'max:99999'],
            'signup_fee' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'sessions_limit' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'freeze_allowed' => ['boolean'],
            'max_freeze_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'max_freezes' => ['nullable', 'integer', 'min:0', 'max:50'],
            'features' => ['nullable', 'array', 'max:12'],
            'features.*' => ['string', 'max:120'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'is_public' => ['boolean'],
            'is_featured' => ['boolean'],
            'is_active' => ['boolean'],
            'giftable' => ['boolean'],
            'sort' => ['nullable', 'integer'],
            // The website's group (MembershipPlan::CATEGORIES) and an offer's dates: outside them the plan is not
            // listed on the website and is not sold anywhere (MembershipService refuses the sale).
            'category' => ['nullable', Rule::in(array_keys(MembershipPlan::CATEGORIES))],
            // An offer has both its days (owner's request, 2026-12-24): it shows «من … إلى …» on the website and in
            // WhatsApp, and is listed and sold only between them.
            'offer_starts_on' => ['nullable', 'required_if:category,offer', 'date'],
            'offer_ends_on' => ['nullable', 'required_if:category,offer', 'date', 'after_or_equal:offer_starts_on'],
            'program_ids' => ['array'],
            'program_ids.*' => [TenantRule::exists('gym_programs')],
        ], [
            'offer_starts_on.required_if' => 'حدّد أول يوم للعرض.',
            'offer_ends_on.required_if' => 'حدّد آخر يوم للعرض.',
            'offer_ends_on.after_or_equal' => 'آخر يوم للعرض بعد أوله أو في يومه.',
        ]);
        $type = MembershipPlan::typeFor((bool) $data['allows_gym'], (bool) $data['allows_classes']);
        if ($type === null) {
            throw ValidationException::withMessages(['access' => 'اختر صلاحية واحدة على الأقل: دخول النادي أو حجز الحصص.']);
        }
        $data['type'] = $type;
        // Without classes, a sessions count and a programs list would mean nothing: none is kept.
        if (! MembershipPlan::ACCESS[$type]['classes']) {
            $data['sessions_limit'] = null;
            $data['program_ids'] = [];
        }
        // An hour pass is one day: its hours fit in it, and there is nothing to freeze.
        if ($data['duration_unit'] === 'hour') {
            if ((int) $data['duration_value'] > 24) {
                throw ValidationException::withMessages(['duration_value' => 'باقة الساعات لا تزيد على 24 ساعة: مدتها يوم واحد.']);
            }
            $data['freeze_allowed'] = false;
            $data['max_freeze_days'] = 0;
            $data['max_freezes'] = 0;
        }
        $data['category'] ??= 'regular';
        $data['offer_starts_on'] ??= null;
        $data['offer_ends_on'] ??= null;
        unset($data['allows_gym'], $data['allows_classes']);
        $data['features'] ??= [];
        $data['signup_fee'] ??= 0;
        $data['max_freeze_days'] ??= 0;
        $data['max_freezes'] ??= 0;
        $data['sort'] ??= 0;

        return $data;
    }
}
