<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Support\BusinessRuleException;
use App\Core\Support\SubmittedOnce;
use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\TenantContext;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Finance\Models\Payment;
use App\Modules\Gym\Http\GymPresenter;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipCheckout;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Services\MemberService;
use App\Modules\Gym\Services\MembershipCheckouts;
use App\Modules\Gym\Services\PaidSales;
use App\Modules\Gym\Support\HealthQuestions;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Services\WhatsAppService;
use App\Modules\Payments\Services\OnlinePaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «اشتراك جديد» (owner's decision, 2026-12-08): one guided page that takes a subscriber — one already registered, or a
 * new one typed in — a plan and the whole payment, and sells it in one step. Like the sale on the member's page it is
 * sold only paid (PaidSales): the member, the membership, the invoice and the payment are made in one transaction, and
 * anything refused (a phone already registered, an invalid coupon, a card without its reference, a closed drawer)
 * leaves none of them. The membership is activated as every sale is, by ActivatePaidItems once its invoice is paid.
 *
 * No cash here (owner's decision, 2026-12-10): cash stays at the till, the member's file and the invoices. Paying from
 * afar instead — «إرسال رابط الدفع بالواتساب», first while online payment works — is the member file's link sale
 * (MembershipCheckouts::open, channel link): nothing is sold now; her page is sent from the club's number with the
 * payment_link template, and the membership is sold and activated only once Paymob confirms the money. A new member
 * is registered with it (her page then asks her to confirm her health answers herself).
 *
 * Her health answers (HealthQuestions): required for a new member (the staff answers for her); for one registered,
 * shown and updated only by who may edit members.
 *
 * Who may: selling needs memberships.sell (the routes); picking a registered subscriber also needs members.view (the
 * search), and registering a new one needs members.manage (the members' own form).
 */
class SubscriptionWizardController extends Controller
{
    /** How this screen takes the money: no cash (it stays at the till, the member's file and the invoices). */
    public const METHODS = ['card', 'bank_transfer', 'link'];

    public function create(Request $request, OnlinePaymentService $online): Response
    {
        $user = $request->user();
        abort_unless($user->can('members.view') || $user->can('members.manage'), 403);

        return Inertia::render('Gym/Subscriptions/Create', [
            // The payment link is offered only while online payment works (as on the member's page).
            'onlinePayments' => $online->available(),
            'healthQuestions' => HealthQuestions::forFrontend(),
            // A payment link just sent (the redirect after it): the page says so, with the link to copy.
            'linkSent' => ($link = $request->integer('link')) ? $this->linkSent($link) : null,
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
        $answered = SubmittedOnce::answered($request->input('client_key'), $scope);
        if (is_int($answered)) {
            return redirect()->route('club.subscriptions.create', ['done' => $answered]);
        }
        if (is_array($answered) && isset($answered['link'])) {
            return redirect()->route('club.subscriptions.create', ['link' => (int) $answered['link']]);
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
            // Paid here and now by card or transfer, or from afar by the payment link sent on WhatsApp; never cash here.
            'payment_method' => ['required', 'in:'.implode(',', self::METHODS)],
            'payment_reference' => ['nullable', 'string', 'max:120', 'required_if:payment_method,card'],
            'client_key' => SubmittedOnce::RULE,
            ...HealthQuestions::rules(required: $isNew),
        ], [
            'payment_method.required' => 'اختاري طريقة الدفع.',
            'payment_method.in' => 'اختاري طريقة دفع من المعروضة: النقد في نقطة البيع أو ملف المشتركة.',
            'payment_reference.required_if' => 'أدخلي رقم العملية من جهاز الشبكة.',
        ] + HealthQuestions::messages(), [
            'full_name' => 'الاسم الكامل', 'phone' => 'رقم الهاتف', 'email' => 'البريد الإلكتروني', 'date_of_birth' => 'تاريخ الميلاد',
            'national_id' => 'الرقم المدني', 'membership_plan_id' => 'الباقة', 'starts_on' => 'تاريخ البدء',
        ]);

        if (! empty($data['discount']) && ! $user->can('plans.manage')) {
            throw new BusinessRuleException('discount.forbidden', 'الخصم اليدوي يحتاج صلاحية إدارة الباقات.', 'discount');
        }
        // A registered member's health answers are hers to change from her file: only who may edit members.
        $health = ! empty($data['health']) ? $data['health'] : null;
        if (! $isNew && $health !== null && ! $user->can('members.manage')) {
            throw ValidationException::withMessages(['health' => 'تعديل البيانات الصحية يحتاج صلاحية تعديل المشتركين.']);
        }
        $link = $data['payment_method'] === 'link';
        // Only while online payment works: the page offers no link otherwise, and a link sent then opens no page (RCP-11).
        if ($link && ! app(OnlinePaymentService::class)->available()) {
            throw new BusinessRuleException('sale.link_off', 'الدفع الإلكتروني غير مفعّل، فلا يُرسل رابط دفع. اختاري طريقة دفع أخرى.', 'payment_method');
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
        $identityData = collect($data)->only('full_name', 'phone', 'email', 'gender', 'date_of_birth', 'national_id', 'health_notes')->filter(fn ($v) => $v !== null && $v !== '')->all();
        // Her other health notes, typed with her answers (a registered member's, by who may edit them).
        $notes = ! $isNew && $health !== null && array_key_exists('health_notes', $data) ? (string) ($data['health_notes'] ?? '') : null;

        // All or nothing: the subscriber is registered only with the sale (or with her link), and a double click sells
        // (and charges, or sends) once.
        $result = SubmittedOnce::run($data['client_key'] ?? null, $scope, fn () => DB::transaction(function () use ($isNew, $members, $sales, $data, $identityData, $plan, $mode, $options, $payment, $health, $link, $notes) {
            $member = $isNew
                ? $members->create($identityData + ['branch_id' => app(BranchContext::class)->assign()])
                : Member::findOrFail($data['member_id']);
            if ($health !== null) {
                HealthQuestions::record($member, $health, 'reception', $notes);
            }

            if (! $link) {
                return $sales->membership($member, $plan, $mode, $options, $payment)->id;
            }

            // Paying from afar: nothing is sold now. The link sells it, invoice and all, when Paymob confirms the money.
            $checkout = app(MembershipCheckouts::class)->open($member, $plan, $mode === 'renewal' ? Membership::KIND_RENEWAL : Membership::KIND_NEW, 'link',
                $options['coupon_code'] ?? null, Arr::except($options, ['coupon_code']));
            // A full discount sold it at once: the sale made.
            if ($checkout->status === MembershipCheckout::COMPLETED) {
                return (int) $checkout->membership_id;
            }
            // A new member confirms her health answers herself on her page, before paying.
            if ($isNew) {
                $checkout->forceFill(['health_required' => true])->save();
            }
            $this->sendLink($member, $plan, $checkout);

            return ['link' => $checkout->id];
        }));

        return is_array($result)
            ? redirect()->route('club.subscriptions.create', ['link' => (int) $result['link']])->with('success', 'أُنشئ رابط الدفع للمشتركة. يُفعَّل الاشتراك تلقائيًا عند الدفع.')
            : redirect()->route('club.subscriptions.create', ['done' => $result])->with('success', 'تم الدفع والاشتراك.');
    }

    /**
     * Her page's address, sent from the club's number with the approved payment_link template (as a payment link of
     * the payment-links page is): her first name, the plan, the amount and the address — never anything else of hers.
     * Queued after the sale's transaction commits (WhatsAppService), skipped with its reason when it may not go.
     */
    private function sendLink(Member $member, MembershipPlan $plan, MembershipCheckout $checkout): void
    {
        $invoice = $checkout->invoice;
        if (! $invoice || ! $checkout->token) {
            return;
        }
        app(WhatsAppService::class)->queueTemplate($member, 'payment_link', [
            'member_name' => explode(' ', trim((string) $member->full_name))[0] ?: (string) $member->full_name,
            'item' => $plan->name,
            'amount' => number_format((float) $invoice->total, 3).' '.$invoice->currency,
            'payment_link' => self::linkUrl($checkout),
        ], null, 'checkout-link:'.$checkout->id.':'.now()->format('YmdHis'));
    }

    private static function linkUrl(MembershipCheckout $checkout): string
    {
        return route('site.checkout.show', ['club' => app(TenantContext::class)->require()->slug, 'token' => $checkout->token]);
    }

    /**
     * The page after a payment link was sent: her, the plan, the amount, the link to copy, and whether WhatsApp took it
     * (and why not, so the staff can send it from her phone). Once paid, the sale it became.
     *
     * @return array<string, mixed>|null
     */
    private function linkSent(int $id): ?array
    {
        $checkout = MembershipCheckout::with(['member:id,full_name,member_no,phone', 'plan:id,name', 'invoice'])->where('channel', 'link')->find($id);
        if (! $checkout || ! $checkout->member) {
            return null;
        }
        $message = Message::where('template_key', 'payment_link')->where('dedupe_key', 'like', 'checkout-link:'.$checkout->id.':%')->latest('id')->first();
        $whatsapp = app(WhatsAppService::class);

        return [
            'id' => $checkout->id,
            'status' => $checkout->status,
            'member' => $checkout->member->only('id', 'full_name', 'member_no', 'phone'),
            'plan' => $checkout->plan?->name,
            'amount' => $checkout->invoice?->total,
            'url' => $checkout->token && $checkout->status === MembershipCheckout::OPEN ? self::linkUrl($checkout) : null,
            'membership_id' => $checkout->membership_id,
            'whatsapp' => match (true) {
                $message !== null && $message->status !== Message::SKIPPED => ['sent' => true, 'why' => null],
                $message !== null => ['sent' => false, 'why' => 'لم تُرسل رسالة الواتساب: '.Message::failureReason($message->error_code).'.'],
                ! $whatsapp->enabled() => ['sent' => false, 'why' => 'واتساب النادي غير مفعّل، فلم تُرسل الرسالة.'],
                default => ['sent' => false, 'why' => 'لم تُرسل رسالة الواتساب.'],
            },
        ];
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
