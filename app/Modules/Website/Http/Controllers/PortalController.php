<?php

namespace App\Modules\Website\Http\Controllers;

use App\Core\Support\BusinessRuleException;
use App\Core\Support\ClubTime;
use App\Core\Support\Phone;
use App\Core\Support\SiteLanguage;
use App\Core\Tenancy\TenantContext;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Gym\Http\GymPresenter;
use App\Modules\Gym\Models\Booking;
use App\Modules\Gym\Models\CheckIn;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipCheckout;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\NutritionMeasurement;
use App\Modules\Gym\Models\NutritionPlan;
use App\Modules\Gym\Models\NutritionProfile;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\TrainingMeasurement;
use App\Modules\Gym\Models\TrainingProgram;
use App\Modules\Gym\Services\BookingService;
use App\Modules\Gym\Services\MembershipCheckouts;
use App\Modules\Payments\Services\OnlinePaymentService;
use App\Modules\Website\Http\RendersSite;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Member portal: status and expiry, QR for the door, renewal and payment, invoices, class booking. */
class PortalController extends Controller
{
    use RendersSite;

    /** A membership as the portal shows it: on the English or Urdu portal its plan's name in that language, when written. @return array<string, mixed> */
    private function membership(Membership $m): array
    {
        $row = GymPresenter::membership($m);
        if (SiteLanguage::isPrefixed() && ($plan = MembershipPlan::withTrashed()->whereKey($m->membership_plan_id)->first(['name', 'name_en', 'name_ur']))) {
            $row['plan'] = SiteLanguage::pick($row['plan'] ?? $plan->name, $plan->name_en, $plan->name_ur);
        }

        return $row;
    }

    private function member(Request $request): Member
    {
        /** @var Member $member */
        $member = $request->user('member');

        return $member;
    }

    public function dashboard(Request $request, OnlinePaymentService $online): Response
    {
        $member = $this->member($request);
        $current = Membership::where('member_id', $member->id)->whereIn('status', [Membership::ACTIVE, Membership::FROZEN])->orderByDesc('ends_on')->first();
        $next = Membership::where('member_id', $member->id)->whereIn('status', [Membership::SCHEDULED, Membership::PENDING])->orderBy('starts_on')->first();

        return $this->page('Portal/Dashboard', [
            'profile' => $member->only('full_name', 'member_no', 'phone', 'email') + ['qr_token' => $member->status === Member::ACTIVE ? $member->qr_token : null, 'photo_url' => $member->photoThumbUrl()],
            'current' => $current ? $this->membership($current) : null,
            'next' => $next ? $this->membership($next) : null,
            'upcoming' => Booking::with(['session.program:id,name,name_en,color', 'session.trainer:id,name,name_en'])->where('member_id', $member->id)
                ->where('status', Booking::BOOKED)->whereHas('session', fn ($q) => $q->where('ends_at', '>', now()))
                ->get()->sortBy(fn ($b) => $b->session->starts_at)->values()->take(5)
                ->map(fn ($b) => ['id' => $b->id, 'session' => GymPresenter::siteSession($b->session)]),
            // A membership bought online whose payment did not go through: nothing is sold yet; she may pay it here.
            'checkout' => ($checkout = MembershipCheckouts::openFor($member)) && $checkout->invoice ? [
                'plan' => SiteLanguage::pick($checkout->plan?->name, $checkout->plan?->name_en, $checkout->plan?->name_ur) ?? $checkout->plan?->name,
                'amount' => $checkout->invoice->total,
                'currency' => $checkout->invoice->currency,
            ] : null,
            'openInvoices' => Invoice::where('billable_type', 'member')->where('billable_id', $member->id)->open()->latest('id')->get()
                ->map(fn ($i) => $i->only('id', 'number', 'total') + ['balance' => $i->balance(), 'issue_date' => $i->issue_date->toDateString()]),
            'visits' => CheckIn::where('member_id', $member->id)->where('result', 'allowed')->where('checked_in_at', '>=', now()->subDays(30))->count(),
            'onlinePayments' => $online->available(),
        ], __('حسابي'));
    }

    public function renew(Request $request, OnlinePaymentService $online): Response
    {
        $member = $this->member($request);
        $last = Membership::where('member_id', $member->id)->whereNot('status', Membership::CANCELLED)->orderByDesc('ends_on')->first();

        return $this->page('Portal/Renew', [
            'plans' => MembershipPlan::public()->orderBy('sort')->get()->map(fn ($p) => GymPresenter::sitePlan($p)),
            'current' => $last ? GymPresenter::membership($last) : null,
            'hasPending' => Membership::where('member_id', $member->id)->where('status', Membership::PENDING)->exists(),
            // Without online payment nothing is sold here (storeRenewal): the page says so before the form (WEB-02).
            'onlinePayments' => $online->available(),
        ], __('تجديد الاشتراك'));
    }

    public function storeRenewal(Request $request, MembershipCheckouts $checkouts, OnlinePaymentService $online): HttpResponse
    {
        $member = $this->member($request);
        $data = $request->validate([
            'membership_plan_id' => ['required', TenantRule::exists('gym_membership_plans')->where('is_public', true)->where('is_active', true)->whereNull('deleted_at')],
            'coupon_code' => ['nullable', 'string', 'max:40'],
        ]);

        if (Membership::where('member_id', $member->id)->where('status', Membership::PENDING)->exists()) {
            throw new BusinessRuleException('renew.pending', 'لديك طلب اشتراك بانتظار الدفع. أكمل دفعه من صفحة الفواتير.', 'membership_plan_id');
        }

        // The sale happens after the payment (owner's decision, 2026-11-24): online, the renewal is sold when Paymob
        // confirms the money (MembershipCheckouts); without online payment nothing is sold here — the desk renews it.
        if (! $online->available()) {
            throw new BusinessRuleException('renew.offline', __('الدفع الإلكتروني غير متاح حاليًا. جدّدي اشتراكك في الاستقبال.'), 'membership_plan_id');
        }
        $checkout = $checkouts->open($member, MembershipPlan::findOrFail($data['membership_plan_id']), Membership::KIND_RENEWAL, 'portal', $data['coupon_code'] ?? null);
        if ($checkout->status === MembershipCheckout::COMPLETED) {
            return redirect()->route('portal.dashboard')->with('success', __('تم التجديد.'));
        }

        return Inertia::location($online->start($checkout->invoice, 'portal')->checkout_url);
    }

    /** Pays the member's membership bought online and not paid yet (a payment that failed, or a page she left). */
    public function payCheckout(Request $request, OnlinePaymentService $online): HttpResponse
    {
        $checkout = MembershipCheckouts::openFor($this->member($request));
        abort_unless($checkout?->invoice !== null, 404);

        return Inertia::location($online->start($checkout->invoice, 'portal')->checkout_url);
    }

    public function invoices(Request $request, OnlinePaymentService $online): Response
    {
        $member = $this->member($request);

        return $this->page('Portal/Invoices', [
            'invoices' => Invoice::with(['items:id,invoice_id,description,line_total', 'payments' => fn ($q) => $q->where('status', 'completed')])
                ->where('billable_type', 'member')->where('billable_id', $member->id)
                ->latest('id')->limit(100)->get()
                ->map(fn (Invoice $i) => $i->only('id', 'number', 'status', 'total', 'paid_total', 'currency') + [
                    'balance' => $i->balance(), 'issue_date' => $i->issue_date->toDateString(),
                    'items' => $i->items->map(fn ($it) => $it->only('description', 'line_total')),
                    'payments' => $i->payments->map(fn ($p) => $p->only('receipt_number', 'kind', 'method', 'amount') + ['paid_at' => $p->paid_at?->format('Y-m-d')]),
                    'public_url' => route('site.invoice', ['token' => $i->public_token]),
                ]),
            'onlinePayments' => $online->available(),
            'history' => Membership::where('member_id', $member->id)->latest('id')->get()->map(fn ($m) => GymPresenter::membership($m)),
        ], __('الفواتير والسجل'));
    }

    public function pay(Request $request, Invoice $invoice, OnlinePaymentService $online): HttpResponse
    {
        $member = $this->member($request);
        abort_unless($invoice->billable_type === 'member' && (int) $invoice->billable_id === $member->id, 404);

        return Inertia::location($online->start($invoice, 'portal')->checkout_url);
    }

    /**
     * «تغذيتي» (#290): her current plan, her measurements and her next nutrition follow-up — never the nutritionist's
     * notes, the assessment or the adherence score. Only when she has a plan or a measurement (else 404).
     */
    public function nutrition(Request $request): Response
    {
        $member = $this->member($request);
        $plan = NutritionPlan::where('member_id', $member->id)->orderByDesc('version')->first();
        $measurements = NutritionMeasurement::where('member_id', $member->id)->orderByDesc('measured_on')->orderByDesc('id')->limit(100)->get()->reverse()->values();
        abort_if(! $plan && $measurements->isEmpty(), 404);

        $height = NutritionProfile::where('member_id', $member->id)->value('height_cm');
        $next = PtSession::with('trainer:id,name,name_en,name_ur')->where('member_id', $member->id)->where('status', PtSession::SCHEDULED)
            ->where('starts_at', '>', now())->whereHas('subscription.package', fn ($q) => $q->withTrashed()->where('service', 'nutrition'))
            ->orderBy('starts_at')->first();

        return $this->page('Portal/Nutrition', [
            'plan' => $plan ? $plan->only('version', 'calories', 'protein_g', 'carbs_g', 'fat_g', 'water_liters', 'meals', 'instructions') + ['starts_on' => $plan->starts_on?->toDateString()] : null,
            'measurements' => $measurements->map(fn (NutritionMeasurement $m) => ['measured_on' => $m->measured_on->toDateString()]
                + $m->only('weight_kg', 'body_fat_pct', 'muscle_kg', 'waist_cm', 'hip_cm') + ['bmi' => $m->bmi($height !== null ? (float) $height : null)]),
            'next_session' => $next ? ['starts_at' => $next->starts_at->format('Y-m-d H:i'), 'nutritionist' => SiteLanguage::pick($next->trainer?->name, $next->trainer?->name_en, $next->trainer?->name_ur)] : null,
        ], __('تغذيتي'));
    }

    /**
     * «برنامجي التدريبي» (2026-12-10): her current training program, her measurements and fitness tests, and her next
     * private training session — never the trainer's notes, the questionnaire or the session log. Only when she has or
     * had a training package (else 404).
     */
    public function training(Request $request): Response
    {
        $member = $this->member($request);
        abort_unless(self::hasTraining($member->id), 404);

        $program = TrainingProgram::where('member_id', $member->id)->orderByDesc('version')->first();
        $measurements = TrainingMeasurement::where('member_id', $member->id)->orderByDesc('measured_on')->orderByDesc('id')->limit(100)->get()->reverse()->values();
        $next = PtSession::with('trainer:id,name,name_en,name_ur')->where('member_id', $member->id)->where('status', PtSession::SCHEDULED)
            ->where('starts_at', '>', now())->whereHas('subscription.package', fn ($q) => $q->withTrashed()->where('service', 'training'))
            ->orderBy('starts_at')->first();

        return $this->page('Portal/Training', [
            'program' => $program ? $program->only('version', 'title', 'days', 'instructions') + ['starts_on' => $program->starts_on?->toDateString(), 'ends_on' => $program->ends_on?->toDateString()] : null,
            'measurements' => $measurements->map(fn (TrainingMeasurement $m) => ['measured_on' => $m->measured_on->toDateString()] + $m->only(TrainingMeasurement::VALUES)),
            'next_session' => $next ? ['starts_at' => $next->starts_at->format('Y-m-d H:i'), 'trainer' => SiteLanguage::pick($next->trainer?->name, $next->trainer?->name_en, $next->trainer?->name_ur)] : null,
        ], __('برنامجي التدريبي'));
    }

    /** Whether she has or had a training package (one cancelled only does not count): «برنامجي التدريبي» shows. */
    public static function hasTraining(int $memberId): bool
    {
        return PtSubscription::where('member_id', $memberId)->where('status', '!=', PtSubscription::CANCELLED)
            ->whereHas('package', fn ($q) => $q->withTrashed()->where('service', 'training'))->exists();
    }

    public function classes(Request $request, TenantContext $tenants): Response
    {
        $member = $this->member($request);
        $tenant = $tenants->require();
        $start = CarbonImmutable::now();
        $window = (int) $tenant->setting('booking_window_days', 14);

        $zone = ClubTime::zone();

        // Her bookings (not cancelled) from today on, by the club's day: the days she has a class (one a day, an ended
        // one today included); those on classes that have not ended are «حجوزاتي» and carry the cancel button. A class
        // that has ended leaves the lists; its booking stays on record.
        $mine = Booking::with(['session.program:id,name,name_en,name_ur', 'session.trainer:id,name,name_en,name_ur'])->where('member_id', $member->id)
            ->where('status', '!=', Booking::CANCELLED)
            ->whereHas('session', fn ($q) => $q->where('status', '!=', ClassSession::CANCELLED)->where('starts_at', '>=', $start->setTimezone($zone)->startOfDay()))
            ->get()->sortBy(fn (Booking $b) => $b->session->starts_at)->values();
        $live = $mine->filter(fn (Booking $b) => $b->session->ends_at->gt($start))->values();
        $myBookings = $live->where('status', Booking::BOOKED)->pluck('id', 'class_session_id');
        $bookedDays = $mine->groupBy(fn (Booking $b) => $b->session->starts_at->setTimezone($zone)->toDateString())
            ->map(fn ($day) => $day->pluck('class_session_id')->all());

        return $this->page('Portal/Classes', [
            // Until each class ends: one she has not booked can be booked from 06:00 on its day until it starts.
            'sessions' => ClassSession::with(['program:id,name,name_en,name_ur,color', 'trainer:id,name,name_en,name_ur'])
                ->where('status', ClassSession::SCHEDULED)->where('ends_at', '>', $start)->where('starts_at', '<', $start->addDays($window))
                ->whereHas('program', fn ($q) => $q->where('is_active', true))
                ->orderBy('starts_at')->get()
                ->map(function (ClassSession $s) use ($myBookings, $bookedDays, $start, $zone) {
                    $opens = BookingService::opensAt($s);
                    $day = $s->starts_at->setTimezone($zone)->toDateString();

                    return GymPresenter::siteSession($s) + [
                        'booking_id' => $myBookings[$s->id] ?? null,
                        'opens_at' => $opens->setTimezone($zone)->format('Y-m-d H:i'),
                        'is_open' => $start->gte($opens),
                        'started' => $s->starts_at->lte($start),
                        'day_taken' => array_diff($bookedDays[$day] ?? [], [$s->id]) !== [],
                    ];
                }),
            'membership' => ($m = Membership::where('member_id', $member->id)
                ->whereIn('status', [Membership::ACTIVE, Membership::FROZEN, Membership::SCHEDULED])
                ->orderByRaw("case status when 'active' then 0 when 'frozen' then 1 else 2 end")->orderBy('starts_on')->first())
                ? GymPresenter::membership($m) : null,
            'cutoffHours' => (int) $tenant->setting('booking_cancel_cutoff_hours', 3),
            'bookings' => $live->map(fn (Booking $b) => [
                'id' => $b->id, 'status' => $b->status, 'session_id' => $b->class_session_id,
                'program' => SiteLanguage::pick($b->session->program?->name, $b->session->program?->name_en, $b->session->program?->name_ur),
                'trainer' => SiteLanguage::pick($b->session->trainer?->name, $b->session->trainer?->name_en, $b->session->trainer?->name_ur),
                'starts_at' => $b->session->starts_at->setTimezone($zone)->format('Y-m-d H:i'),
            ]),
        ], __('حجز الحصص'));
    }

    public function book(Request $request, ClassSession $session, BookingService $bookings): RedirectResponse
    {
        $bookings->book($this->member($request), $session, 'portal');

        return back()->with('success', __('تم تأكيد حجزك.'));
    }

    public function cancelBooking(Request $request, Booking $booking, BookingService $bookings): RedirectResponse
    {
        abort_unless($booking->member_id === $this->member($request)->id, 404);
        $bookings->cancel($booking, false, 'إلغاء من العضو');

        return back()->with('success', __('تم إلغاء الحجز.'));
    }

    public function profile(Request $request): Response
    {
        $member = $this->member($request);

        return $this->page('Portal/Profile', [
            'profile' => $member->only('full_name', 'phone', 'email', 'marketing_opt_in', 'emergency_contact_name', 'emergency_contact_phone') + [
                'date_of_birth' => $member->date_of_birth?->toDateString(),
            ],
        ], __('ملفي الشخصي'));
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $member = $this->member($request);
        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower(trim($request->input('email')))]);
        }
        $data = $request->validate([
            'email' => ['nullable', 'email', 'max:255', TenantRule::unique('gym_members', 'email')->ignore($member->id)],
            'emergency_contact_name' => ['nullable', 'string', 'max:120'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:32', Phone::rule(SiteLanguage::word(Phone::INVALID))],
            'marketing_opt_in' => ['boolean'],
            'current_password' => ['nullable', 'required_with:password', 'current_password:member'],
            'password' => ['nullable', 'confirmed', Password::min(8)],
        ]);

        if (array_key_exists('marketing_opt_in', $data)) {
            $optIn = (bool) $data['marketing_opt_in'];
            if ($optIn !== $member->marketing_opt_in) {
                $member->forceFill($optIn
                    ? ['marketing_opt_in' => true, 'marketing_consent_at' => now(), 'marketing_opt_out_at' => null]
                    : ['marketing_opt_in' => false, 'marketing_opt_out_at' => now()]);
            }
        }
        if (! empty($data['emergency_contact_phone'])) {
            $data['emergency_contact_phone'] = Phone::normalize($data['emergency_contact_phone']);
        }
        $member->fill(collect($data)->only('email', 'emergency_contact_name', 'emergency_contact_phone')->all());
        if (! empty($data['password'])) {
            // A new remember token ends the sessions remembered on other devices; this one stays signed in.
            $member->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60)]);
        }
        $member->save();

        return back()->with('success', __('تم حفظ بياناتك.'));
    }
}
