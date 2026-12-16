<?php

namespace App\Modules\Website\Http\Controllers;

use App\Core\Auth\DemoAccounts;
use App\Core\Notifications\StaffAlerts;
use App\Core\Support\BusinessRuleException;
use App\Core\Support\Phone;
use App\Core\Support\SiteLanguage;
use App\Core\Tenancy\TenantContext;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Http\GymPresenter;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\MemberNote;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipCheckout;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Services\MemberService;
use App\Modules\Gym\Services\MembershipCheckouts;
use App\Modules\Gym\Services\MembershipService;
use App\Modules\Gym\Services\PtService;
use App\Modules\Gym\Support\HealthQuestions;
use App\Modules\Messaging\Services\WhatsAppAssistant;
use App\Modules\Payments\Services\OnlinePaymentService;
use App\Modules\Website\Content\SiteCatalogue;
use App\Modules\Website\Http\RendersSite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Online sign-up (choose a plan, register, pay) and member portal sign-in.
 * The new member and her pending membership appear in the club panel at once.
 *
 * A training or nutrition package is chosen there too, with no gym membership (owner's decisions, 2026-12-15 and
 * 2026-12-16): everyone may buy one, writing her details, her goal and her health answers. Paid online, the package is sold on its own invoice and paid on Paymob's page (PtService::sell, as the WhatsApp
 * assistant sells it); ActivatePaidItems activates it once paid, nothing before. Paying at the desk sells nothing yet.
 */
class PortalAuthController extends Controller
{
    use RendersSite;

    public function register(Request $request, TenantContext $tenants, OnlinePaymentService $online): Response
    {
        abort_unless($tenants->require()->setting('member_signup_enabled', true), 404);
        // The WhatsApp assistant's link: her number comes from the chat, shown and locked (owner's decision, 2026-12-05).
        $chat = WhatsAppAssistant::joinConversation($request->query('wa'));

        return $this->sitePage('join', 'Site/Join', [
            'plans' => MembershipPlan::public()->orderBy('sort')->get()->map(fn ($p) => GymPresenter::sitePlan($p)),
            'selected' => $request->integer('plan') ?: null,
            // The training and nutrition packages on sale on the website, bought with no gym membership.
            'packages' => self::sitePackages()->get()->map(fn (PtPackage $p) => app(SiteCatalogue::class)->package($p))->values(),
            'selectedPackage' => $request->integer('package') ?: null,
            'onlinePayments' => $online->available(),
            'payAtReception' => (bool) $tenants->require()->setting('allow_pay_at_reception', true),
            'whatsappPhone' => $chat?->phone,
            'wa' => $chat ? $request->query('wa') : null,
            // Every question answered, with her acknowledgment (owner's decision, 2026-12-10).
            'healthQuestions' => HealthQuestions::forFrontend(),
        ]);
    }

    public function storeRegistration(Request $request, MemberService $members, MembershipService $memberships, MembershipCheckouts $checkouts, OnlinePaymentService $online, TenantContext $tenants): HttpResponse
    {
        abort_unless($tenants->require()->setting('member_signup_enabled', true), 404);

        $this->lowerEmail($request);
        // From the WhatsApp assistant's link: the chat's number, never one typed in the form.
        $chat = WhatsAppAssistant::joinConversation(is_string($request->input('wa')) ? $request->input('wa') : null);
        if ($chat) {
            $request->merge(['phone' => $chat->phone]);
        }
        $data = $request->validate([
            'membership_plan_id' => ['required_without:pt_package_id', 'nullable', TenantRule::exists('gym_membership_plans')->where('is_public', true)->where('is_active', true)->whereNull('deleted_at')],
            // Or a training or nutrition package on its own, with no gym membership (2026-12-15, 2026-12-16).
            'pt_package_id' => ['nullable', TenantRule::exists('gym_pt_packages')->where('is_public', true)->where('is_active', true)->whereNull('deleted_at')],
            'full_name' => ['required', 'string', 'max:160'],
            'phone' => ['required', 'string', 'max:32', Phone::mobileRule(SiteLanguage::word(Phone::INVALID_MOBILE))],
            'email' => ['nullable', 'email', 'max:255', TenantRule::unique('gym_members', 'email')],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'password' => ['required', 'confirmed', Password::min(8)],
            'coupon_code' => ['nullable', 'string', 'max:40'],
            // Her goal, on her file for the trainer or the nutritionist; asked of a training package (2026-12-16).
            'goals' => ['nullable', 'string', 'max:1000'],
            'marketing_opt_in' => ['boolean'],
            'accept_terms' => ['accepted'],
            'pay_now' => ['boolean'],
            'wa' => ['nullable', 'string', 'max:40'],
            'website' => ['prohibited'], // honeypot
            // Her health answers and her acknowledgment that they are true (owner's decision, 2026-12-10).
            ...HealthQuestions::rules(required: true, acknowledged: true),
        ], ['accept_terms.accepted' => __('يجب الموافقة على الشروط والأحكام.')] + HealthQuestions::messages());

        if (Member::withTrashed()->where('phone', Phone::normalize($data['phone']))->exists()) {
            throw ValidationException::withMessages(['phone' => __('رقم الهاتف مسجّل مسبقًا. سجّل الدخول إلى بوابة الأعضاء أو تواصل مع الاستقبال.')]);
        }

        // The sale happens after the payment (owner's decision, 2026-11-24). Online, the plan is sold when Paymob
        // confirms the money (MembershipCheckouts): until then there is her account and nothing else — no membership,
        // no invoice, no message. Paying at the desk, the desk sells it when she pays: her choice is noted for it.
        $package = ! empty($data['pt_package_id']) ? PtPackage::findOrFail($data['pt_package_id']) : null;
        if ($package?->serviceKind() === 'training' && blank($data['goals'] ?? null)) {
            throw ValidationException::withMessages(['goals' => __('اكتبي هدفكِ من التدريب.')]);
        }
        $plan = $package ? null : MembershipPlan::findOrFail($data['membership_plan_id']);
        $chosen = $package?->name ?? $plan->name;
        $onlineWorks = $online->available();
        $payOnline = ($data['pay_now'] ?? true) && $onlineWorks;
        // «الدفع في الاستقبال» turned off in the club's settings is refused here too, as the sign-up page hides it (WEB-01);
        // while online payment does not work, the desk is the only way and stays open, as on that page.
        if (! $payOnline && $onlineWorks && ! $tenants->require()->setting('allow_pay_at_reception', true)) {
            throw ValidationException::withMessages(['pay_now' => __('الدفع في الاستقبال غير متاح للتسجيل من الموقع. اختاري الدفع الإلكتروني.')]);
        }

        [$member, $checkout] = DB::transaction(function () use ($data, $members, $memberships, $checkouts, $plan, $package, $chosen, $payOnline, $chat) {
            $member = $members->create([
                'full_name' => $data['full_name'],
                'phone' => $data['phone'],
                'email' => $data['email'] ?? null,
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'goals' => filled($data['goals'] ?? null) ? trim($data['goals']) : null,
                'source' => $chat ? 'whatsapp' : 'website',
                'marketing_opt_in' => (bool) ($data['marketing_opt_in'] ?? false),
                'whatsapp_opt_in' => true,
                // The language she signed up in (/en, /ur), kept on her file; Urdu messages go in English.
                'message_language' => SiteLanguage::current(),
            ], $data['password']);
            HealthQuestions::record($member, $data['health'], 'website', $data['health_notes'] ?? null);
            if ($chat) {
                $chat->forceFill(['member_id' => $member->id])->save();
                WhatsAppAssistant::forgetJoin($chat);
            }

            if (! $payOnline) {
                // Nothing sold, but the choice is checked as its sale will check it (the plan, the coupon), so a code
                // that would be refused at the desk is refused now.
                if ($plan) {
                    $memberships->checkoutLines($member, $plan, false, ['coupon_code' => $data['coupon_code'] ?? null]);
                }
                MemberNote::create([
                    'member_id' => $member->id, 'channel' => 'note', 'direction' => 'internal', 'follow_up_on' => today(),
                    'body' => 'سجّلت من الموقع واختارت باقة «'.$chosen.'»'.($plan && filled($data['coupon_code'] ?? null) ? ' بكود الخصم '.$data['coupon_code'] : '')
                        .'، وتدفع في الاستقبال. لم يُبَع شيء بعد: بِع لها '.($package ? 'الباقة' : 'الاشتراك').' عند الدفع.',
                ]);

                return [$member, null];
            }
            // A nutrition package: its own invoice now, the package pending on it until it is paid in full.
            if ($package) {
                return [$member, app(PtService::class)->sell($member, $package, null, $member->branch_id)->invoice];
            }

            // Every check of the sale (the plan, the coupon…) is made now: a refusal undoes the account too.
            // From the WhatsApp link: a WhatsApp checkout, with its own page the assistant can send her again.
            return [$member, $checkouts->open($member, $plan, Membership::KIND_NEW, $chat ? 'whatsapp' : 'website', $data['coupon_code'] ?? null)];
        });

        Auth::guard('member')->login($member);
        $request->session()->regenerate();

        // The package's invoice (an Invoice), or the plan's checkout and its draft.
        $invoice = $checkout instanceof MembershipCheckout ? $checkout->invoice : $checkout;
        if (($checkout instanceof MembershipCheckout && $checkout->status === MembershipCheckout::COMPLETED) || ($package && $invoice && ! $invoice->fresh()->isOpen())) {
            return redirect()->route('portal.dashboard')->with('success', __('تم التسجيل وتفعيل اشتراكك. أهلًا بك!'));
        }
        // Nothing sold until she pays at the desk: whoever sells memberships is told, and the reception screen lists her.
        if (! $payOnline) {
            rescue(fn () => app(StaffAlerts::class)->websiteSignup($member, $chosen, $plan ? ($data['coupon_code'] ?? null) : null));
        }
        if ($invoice) {
            try {
                return Inertia::location($online->start($invoice, 'website')->checkout_url);
            } catch (BusinessRuleException) {
                return redirect()->route('portal.dashboard')->with('success', __('تم إنشاء حسابك. تعذّر فتح صفحة الدفع الآن: أكملي الدفع من حسابك لتفعيل اشتراكك.'));
            }
        }

        return redirect()->route('portal.dashboard')->with('success', __('تم إنشاء حسابك. ادفعي في الاستقبال ليُفعَّل اشتراكك.'));
    }

    /**
     * The packages anyone may buy from the website (public and on sale): training first, then nutrition, each in the
     * price list's order.
     *
     * @return Builder<PtPackage>
     */
    private static function sitePackages(): Builder
    {
        return PtPackage::where('is_active', true)->where('is_public', true)
            ->orderByRaw("case when service = 'nutrition' then 1 else 0 end")->orderBy('sort')->orderBy('price')->orderBy('id');
    }

    public function login(): Response
    {
        return $this->page('Portal/Login', [], __('دخول الأعضاء'));
    }

    public function authenticate(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $field = str_contains($data['login'], '@') ? 'email' : 'phone';
        $value = $field === 'phone' ? Phone::normalize($data['login']) : strtolower($data['login']);

        // Member::where is tenant-scoped: a member can only sign in to her own club's portal.
        $member = $field === 'email' ? Member::whereRaw('lower(email) = ?', [$value])->first() : Member::where($field, $value)->first();

        if (! $member || ! $member->password || $member->status === Member::BLOCKED || DemoAccounts::blocked($member->email)
            || ! Auth::guard('member')->attempt(['id' => $member->id, 'password' => $data['password']], $request->boolean('remember'))) {
            throw ValidationException::withMessages(['login' => __('بيانات الدخول غير صحيحة. إن لم تُفعّل حسابك بعد، تواصل مع الاستقبال.')]);
        }

        $request->session()->regenerate();
        $member->forceFill(['last_login_at' => now()])->saveQuietly();

        return redirect()->intended(route('portal.dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('member')->logout();
        $request->session()->regenerateToken();
        Inertia::clearHistory();

        return redirect()->route('site.home');
    }

    /** Compared as stored: in lower case. */
    private function lowerEmail(Request $request): void
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower(trim($request->input('email')))]);
        }
    }
}
