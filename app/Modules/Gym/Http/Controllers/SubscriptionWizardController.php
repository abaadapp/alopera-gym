<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Support\BusinessRuleException;
use App\Core\Support\SubmittedOnce;
use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Finance\Models\Payment;
use App\Modules\Gym\Http\GymPresenter;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Services\MemberService;
use App\Modules\Gym\Services\PaidSales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «اشتراك جديد» (owner's decision, 2026-12-08): one guided page that takes a subscriber — one already registered, or a
 * new one typed in — a plan and the whole payment, and sells it in one step. Like the sale on the member's page it is
 * sold only paid (PaidSales): the member, the membership, the invoice and the payment are made in one transaction, and
 * anything refused (a phone already registered, an invalid coupon, a card without its reference, a closed drawer)
 * leaves none of them. The membership is activated as every sale is, by ActivatePaidItems once its invoice is paid.
 *
 * Who may: selling needs memberships.sell (the routes); picking a registered subscriber also needs members.view (the
 * search), and registering a new one needs members.manage (the members' own form).
 */
class SubscriptionWizardController extends Controller
{
    public function create(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user->can('members.view') || $user->can('members.manage'), 403);

        return Inertia::render('Gym/Subscriptions/Create', [
            // As the member page's sale lists them: the active plans, those outside their offer window shown as such.
            'plans' => MembershipPlan::active()->with('programs:id')->orderBy('sort')->get()->map(fn ($p) => GymPresenter::plan($p)),
            'earliestStart' => today()->subDays(7)->toDateString(),
            'today' => today()->toDateString(),
            // The sale just made (the redirect after it): the page opens on its last step. A refresh shows it again.
            'done' => ($id = $request->integer('done')) ? $this->done($id, $user) : null,
        ]);
    }

    public function store(Request $request, MemberService $members, PaidSales $sales): RedirectResponse
    {
        $user = $request->user();
        $isNew = ! $request->filled('member_id');
        abort_unless($user->can($isNew ? 'members.manage' : 'members.view'), 403);
        $scope = 'subscription-wizard:'.($isNew ? 'new' : (int) $request->input('member_id'));

        // The same form sent again after it sold: its sale, before checks its own success would now fail (her e-mail).
        if (is_int($done = SubmittedOnce::answered($request->input('client_key'), $scope))) {
            return redirect()->route('club.subscriptions.create', ['done' => $done]);
        }

        // Compared as stored: in lower case (MemberController::validated).
        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower(trim($request->input('email')))]);
        }
        $identity = MemberService::identityRules();
        $data = $request->validate([
            'member_id' => ['nullable', TenantRule::exists('gym_members')->whereNull('deleted_at')],
            'full_name' => $isNew ? $identity['full_name'] : ['nullable'],
            'phone' => $isNew ? $identity['phone'] : ['nullable'],
            'email' => $isNew ? $identity['email'] : ['nullable'],
            'gender' => ['nullable', 'in:female,male'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'national_id' => ['nullable', 'string', 'max:40'],
            'membership_plan_id' => ['required', TenantRule::exists('gym_membership_plans')],
            'mode' => ['required', 'in:new,renewal'],
            'starts_on' => ['nullable', 'date', 'after_or_equal:'.today()->subDays(7)->toDateString()],
            'coupon_code' => ['nullable', 'string', 'max:40'],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'notes' => ['nullable', 'string', 'max:500'],
            // Paid here and now: no payment link in this flow (the member's page sends one).
            'payment_method' => ['required', 'in:'.implode(',', PaidSales::METHODS)],
            'payment_reference' => ['nullable', 'string', 'max:120', 'required_if:payment_method,card'],
            'client_key' => SubmittedOnce::RULE,
        ], [
            'payment_method.required' => 'اختاري طريقة الدفع.',
            'payment_reference.required_if' => 'أدخلي رقم العملية من جهاز الشبكة.',
        ], [
            'full_name' => 'الاسم الكامل', 'phone' => 'رقم الهاتف', 'email' => 'البريد الإلكتروني', 'date_of_birth' => 'تاريخ الميلاد',
            'national_id' => 'الرقم المدني', 'membership_plan_id' => 'الباقة', 'starts_on' => 'تاريخ البدء',
        ]);

        if (! empty($data['discount']) && ! $user->can('plans.manage')) {
            throw new BusinessRuleException('discount.forbidden', 'الخصم اليدوي يحتاج صلاحية إدارة الباقات.', 'discount');
        }

        $plan = MembershipPlan::findOrFail($data['membership_plan_id']);
        // A new subscriber has nothing to renew: hers is a new membership from the day chosen.
        $mode = $isNew ? 'new' : $data['mode'];
        $options = collect($data)->only('coupon_code', 'discount', 'notes', 'starts_on')->filter(fn ($v) => $v !== null && $v !== '')->all();
        // Sold where the staff member works (or the branch the panel shows), as on the member's page.
        if ($branch = app(BranchContext::class)->id()) {
            $options['branch_id'] = $branch;
        }
        $payment = ['method' => $data['payment_method'], 'reference' => $data['payment_reference'] ?? null];
        $identityData = collect($data)->only('full_name', 'phone', 'email', 'gender', 'date_of_birth', 'national_id')->filter(fn ($v) => $v !== null && $v !== '')->all();

        // All or nothing: the subscriber is registered only with the sale, and a double click sells (and charges) once.
        $membershipId = SubmittedOnce::run($data['client_key'] ?? null, $scope, fn () => DB::transaction(function () use ($isNew, $members, $sales, $data, $identityData, $plan, $mode, $options, $payment) {
            $member = $isNew
                ? $members->create($identityData + ['branch_id' => app(BranchContext::class)->assign()])
                : Member::findOrFail($data['member_id']);

            return $sales->membership($member, $plan, $mode, $options, $payment)->id;
        }));

        return redirect()->route('club.subscriptions.create', ['done' => $membershipId])->with('success', 'تم الدفع والاشتراك.');
    }

    /**
     * The last step: the membership sold, its subscriber, its invoice and the payment's receipt (each with whether this
     * user's branch reaches it, as on the member's page).
     *
     * @return array<string, mixed>|null
     */
    private function done(int $id, User $user): ?array
    {
        $membership = Membership::with(['member', 'invoice'])->find($id);
        if (! $membership || ! $membership->member) {
            return null;
        }
        $branches = app(BranchContext::class);
        $invoice = $membership->invoice;
        $payment = $invoice ? Payment::where('invoice_id', $invoice->id)->where('status', Payment::COMPLETED)->latest('id')->first() : null;

        return [
            'membership' => GymPresenter::membership($membership),
            'member' => $membership->member->only('id', 'full_name', 'member_no', 'phone') + ['enrolled' => $membership->member->isEnrolled()],
            'invoice' => $invoice ? $invoice->only('id', 'number', 'total') + ['reachable' => $branches->allows($user, $invoice->owningBranchId())] : null,
            'payment' => $payment ? $payment->only('id', 'method', 'amount') + ['reachable' => $branches->allows($user, $payment->owningBranchId())] : null,
        ];
    }
}
