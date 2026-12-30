<?php

namespace App\Modules\Website\Http\Controllers;

use App\Core\Support\BusinessRuleException;
use App\Core\Support\Phone;
use App\Core\Support\SiteLanguage;
use App\Core\Tenancy\TenantContext;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Finance\Services\InvoiceService;
use App\Modules\Gym\Http\GymPresenter;
use App\Modules\Gym\Models\GiftMembership;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Services\GiftService;
use App\Modules\Gym\Services\GiftWhatsApp;
use App\Modules\Gym\Services\MemberService;
use App\Modules\Payments\Services\OnlinePaymentService;
use App\Modules\Website\Http\RendersSite;
use App\Modules\Website\Support\GiftLinks;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Gift memberships on the website (#192):
 *  - «إهداء هذه الباقة»: a published plan offered as a gift, bought without a member account and paid online through
 *    the existing Paymob path (OnlinePaymentService). The recipient's WhatsApp number is required and confirmed first,
 *    by a message she sends from it (GiftWhatsApp); only then can it be paid. The return from the gateway proves
 *    nothing: the gift is usable — and sent to her WhatsApp — only once the signed webhook pays its invoice
 *    (InvoicePaid → ActivatePaidItems).
 *  - The giver picks the language of the recipient's WhatsApp message (Arabic or English, the page's by default, kept
 *    on the gift for whoever sends it) and may hide their name from her: the recipient then reads the anonymous
 *    wording everywhere she can look (the message, the card, the share text); staff and the invoice keep the real name.
 *    No free text from the giver any more: an older gift's message still shows on its card.
 *  - The gift's card at its secret link: names, plan, duration, message and the redemption deadline — never the price,
 *    the invoice or anyone's phone.
 *  - «استلمي هديتك»: the recipient signs in or creates an account, picks a start date and redeems it (GiftService).
 */
class GiftSiteController extends Controller
{
    use RendersSite;

    /** Gifts this browser bought (session), so only the buyer sees «أكملي الدفع» on a gift still waiting. */
    private const BOUGHT = 'gifts.bought';

    private const CONSENT = 'أكّد أن الرقم صحيح وأن المستلمة موافقة على استلام رسالة من النادي.';

    public function __construct(private readonly GiftService $gifts, private readonly GiftLinks $links) {}

    /** Only a plan the site shows (active and public) and the club offers as a gift; anything else is not found. */
    private function giftablePlan(int $plan): MembershipPlan
    {
        return MembershipPlan::public()->where('giftable', true)->findOrFail($plan);
    }

    /** Only a training or nutrition package the site shows (active and public) and the club offers as a gift. */
    private function giftablePackage(int $package): PtPackage
    {
        return PtPackage::where('is_active', true)->where('is_public', true)->where('giftable', true)->findOrFail($package);
    }

    /** A package as the gift form shows it, in the page's language. @return array<string, mixed> */
    private function sitePackage(PtPackage $package): array
    {
        $kind = $package->serviceKind();

        return [
            'id' => $package->id,
            'kind' => $kind,
            'kind_label' => SiteLanguage::label(GiftMembership::KIND_LABELS[$kind], GiftMembership::KIND_LABELS_EN[$kind]),
            'name' => SiteLanguage::pick($package->name, $package->name_en, $package->name_ur),
            'description' => SiteLanguage::pick($package->description, $package->description_en, $package->description_ur),
            'price' => (string) $package->price,
            'sessions_count' => (int) $package->sessions_count,
            'session_minutes' => (int) $package->session_minutes,
            'validity_days' => $package->validity_days !== null ? (int) $package->validity_days : null,
        ];
    }

    private function gift(string $token): GiftMembership
    {
        return GiftMembership::findByToken($token) ?? abort(404);
    }

    public function create(int $plan, OnlinePaymentService $online): Response
    {
        return $this->buyPage($this->giftablePlan($plan), $online);
    }

    /** «إهداء هذه الباقة» on a training or nutrition package: the same form, payment and confirmation as a plan's. */
    public function createPackage(int $package, OnlinePaymentService $online): Response
    {
        return $this->buyPage($this->giftablePackage($package), $online);
    }

    public function storePackage(Request $request, int $package, OnlinePaymentService $online): HttpResponse|RedirectResponse
    {
        return $this->buy($request, $this->giftablePackage($package), $online);
    }

    private function buyPage(MembershipPlan|PtPackage $item, OnlinePaymentService $online): Response
    {
        $package = $item instanceof PtPackage ? $item : null;
        // The total as the gift's invoice will be issued (InvoiceService computes the tax the same way): no other fees.
        $preview = app(InvoiceService::class)->preview(null, [['description' => $item->name, 'unit_price' => $item->price]], ['type' => 'gift']);

        return $this->page('Site/GiftBuy', [
            'plan' => $package ? null : GymPresenter::sitePlan($item),
            'package' => $package ? $this->sitePackage($package) : null,
            'summary' => ['price' => $preview->subtotal, 'tax' => $preview->tax_total, 'tax_rate' => (float) $preview->tax_rate, 'total' => $preview->total],
            'onlinePayments' => $online->available(),
            // The gift is sent to her WhatsApp; said up front when that cannot be done.
            'whatsapp' => $this->whatsappState(),
            'terms' => $this->terms(),
            // The message's language starts as the page's; the giver may pick the other one.
            'message_language' => SiteLanguage::messageLanguage(),
        ], __('إهداء باقة :name', ['name' => SiteLanguage::pick($item->name, $item->name_en, $item->name_ur)]));
    }

    public function store(Request $request, int $plan, OnlinePaymentService $online): HttpResponse|RedirectResponse
    {
        return $this->buy($request, $this->giftablePlan($plan), $online);
    }

    private function buy(Request $request, MembershipPlan|PtPackage $item, OnlinePaymentService $online): HttpResponse|RedirectResponse
    {
        $data = $request->validate([
            'giver_name' => ['required', 'string', 'max:120'],
            'giver_phone' => ['required', 'string', 'max:32', Phone::rule(SiteLanguage::word(Phone::INVALID))],
            'giver_email' => ['nullable', 'email', 'max:190'],
            'recipient_name' => ['required', 'string', 'max:120'],
            'recipient_phone' => ['required', 'string', Phone::mobileRule(SiteLanguage::word('أدخل رقم واتساب صحيحًا للمستلمة، مثل 9XXXXXXX أو ‎+968 9XXX XXXX.'))],
            // The recipient's WhatsApp language, the giver's own choice (the page's when a form says none), and whether to
            // hide the giver from her.
            'message_language' => ['nullable', 'in:'.implode(',', array_keys(GiftMembership::LANGUAGES))],
            'is_anonymous' => ['boolean'],
            // The giver checked the number and says its owner agrees to a message from the club: sent once paid.
            'recipient_consent' => ['accepted'],
            'accept_terms' => ['accepted'],
            'website' => ['prohibited'], // honeypot
        ], ['recipient_consent.accepted' => SiteLanguage::word(self::CONSENT)]);
        if (! $online->available()) {
            throw ValidationException::withMessages(['error' => SiteLanguage::word('الدفع الإلكتروني غير متاح حاليًا. يمكن شراء الهدية من استقبال النادي.')]);
        }
        // The gift goes to her WhatsApp: without the club's own it cannot, so no gift.
        if ($refusal = app(GiftWhatsApp::class)->verificationRefusal()) {
            throw ValidationException::withMessages(['error' => SiteLanguage::word('تأكيد رقم واتساب المستلمة غير متاح حاليًا، فلا يمكن شراء الهدية من الموقع الآن. يمكن شراؤها من استقبال النادي.')]);
        }

        $gift = DB::transaction(fn () => $this->gifts->issue($item, [
            'giver_name' => $data['giver_name'],
            'giver_phone' => Phone::normalize($data['giver_phone']),
            'giver_email' => $data['giver_email'] ?? null,
            'recipient_name' => $data['recipient_name'],
            'recipient_phone' => $data['recipient_phone'],
            'message_language' => $data['message_language'] ?? (SiteLanguage::messageLanguage()),
            'is_anonymous' => (bool) ($data['is_anonymous'] ?? false),
            'recipient_consent' => true,
        ], 'site'));
        $request->session()->push(self::BOUGHT, $gift->id);

        // Next: the number shown back to check it, and the payment.
        return redirect()->route('site.gift.verify', ['token' => $gift->linkToken()]);
    }

    /**
     * «مراجعة الهدية»: the buyer's own page between the form and the payment. The number as typed (to check it, and
     * correct it) and the payment. Only where the recipient's own message is still needed (GiftWhatsApp::recipientRefusal:
     * she stopped the club's messages, or nobody said she agrees) it shows that message and waits for it. Only for the browser that bought it; anyone else sees the card.
     */
    public function verify(Request $request, string $token, OnlinePaymentService $online): Response|RedirectResponse
    {
        $gift = $this->gift($token);
        if (! $this->isBuyer($request, $gift) || $gift->status !== GiftMembership::PENDING) {
            return redirect()->route('site.gift.show', ['token' => $token]);
        }
        $whatsapp = app(GiftWhatsApp::class);

        return $this->page('Site/GiftVerify', [
            'gift' => $this->card($gift),
            'token' => $token,
            'recipient_phone' => $gift->recipient_phone,
            'verification' => (fn (array $v) => ['refusal_text' => $v['refusal_text'] !== null ? SiteLanguage::word($v['refusal_text']) : null] + $v)($whatsapp->verification($gift, SiteLanguage::messageLanguage() === 'en')),
            'total' => $gift->invoice?->balance(),
            'can_pay' => $whatsapp->recipientRefusal($gift) === null && $online->available() && (bool) $gift->invoice?->isOpen(),
            'online_payments' => $online->available(),
            'terms' => $this->terms(),
        ], __('مراجعة الهدية والدفع'));
    }

    /** A new code (the old one stops), while the number waits for its confirmation. */
    public function newCode(Request $request, string $token): RedirectResponse
    {
        $gift = $this->buyersPendingGift($request, $token);
        if (! $gift->phoneVerified()) {
            app(GiftWhatsApp::class)->newCode($gift);
        }

        return redirect()->route('site.gift.verify', ['token' => $token]);
    }

    /** The buyer corrects the number before it is confirmed and before paying: a new code for the new number. */
    public function changePhone(Request $request, string $token): RedirectResponse
    {
        $gift = $this->buyersPendingGift($request, $token);
        $data = $request->validate([
            'recipient_phone' => ['required', 'string', Phone::mobileRule(SiteLanguage::word('أدخل رقم واتساب صحيحًا للمستلمة، مثل 9XXXXXXX أو ‎+968 9XXX XXXX.'))],
            'recipient_consent' => ['accepted'],
        ], ['recipient_consent.accepted' => SiteLanguage::word(self::CONSENT)]);
        if ($gift->phoneVerified()) {
            throw ValidationException::withMessages(['recipient_phone' => SiteLanguage::word('تم تأكيد الرقم ولا يُغيَّر من هنا. تواصل مع النادي لتغييره.')]);
        }
        try {
            $gift = app(GiftWhatsApp::class)->changeRecipient($gift, $data['recipient_phone'], consent: true);
        } catch (BusinessRuleException $e) {
            throw ValidationException::withMessages(['recipient_phone' => SiteLanguage::word($e->getMessage())]);
        }

        return redirect()->route('site.gift.verify', ['token' => $gift->linkToken()]);
    }

    /** Pay for the gift, once it can be sent to its recipient (OnlinePaymentService refuses it before, whatever the page). */
    public function pay(Request $request, string $token, OnlinePaymentService $online): HttpResponse|RedirectResponse
    {
        $gift = $this->buyersPendingGift($request, $token);
        try {
            return Inertia::location($online->start($gift->invoice, 'website')->checkout_url);
        } catch (BusinessRuleException $e) {
            return redirect()->route('site.gift.verify', ['token' => $token])->with('error', SiteLanguage::word($e->getMessage()));
        }
    }

    /**
     * Where the gift's message is, as its buyer reads it: the state in the page's language and, when it did not go or
     * waits, what to do. No provider error and no number: those stay with staff.
     *
     * @return array{state: string, label: string, note: string|null}
     */
    private function buyerDelivery(GiftMembership $gift): array
    {
        $state = app(GiftWhatsApp::class)->delivery($gift)['state'];
        $note = match ($state) {
            'not_due' => app(GiftWhatsApp::class)->recipientRefusal($gift) === null ? null : 'تؤكد المستلمة رقمها برسالة منها، ثم يتم الدفع، فتُرسل الهدية.',
            'waiting' => 'لم تُرسل بعد؛ يمكنك مشاركة رابط الهدية بنفسك.',
            'failed' => 'تعذّر إرسال الهدية إلى واتساب المستلمة. شارك رابط الهدية بنفسك أو تواصل مع النادي.',
            'uncertain' => 'لم يصل ما يؤكد وصول رسالة الهدية أو عدمه. اسأل المستلمة، أو شارك رابط الهدية بنفسك.',
            default => null,
        };

        return ['state' => $state, 'label' => SiteLanguage::word(GiftMembership::DELIVERY_LABELS[$state] ?? $state), 'note' => $note !== null ? SiteLanguage::word($note) : null];
    }

    private function isBuyer(Request $request, GiftMembership $gift): bool
    {
        return in_array($gift->id, (array) $request->session()->get(self::BOUGHT, []), true);
    }

    private function buyersPendingGift(Request $request, string $token): GiftMembership
    {
        $gift = $this->gift($token);
        abort_unless($this->isBuyer($request, $gift) && $gift->status === GiftMembership::PENDING, 404);

        return $gift;
    }

    /** @return array{available: bool, refusal: string|null} */
    private function whatsappState(): array
    {
        $refusal = app(GiftWhatsApp::class)->verificationRefusal();

        return ['available' => $refusal === null, 'refusal' => $refusal !== null ? SiteLanguage::word('تأكيد رقم واتساب المستلمة غير متاح حاليًا، فلا يمكن شراء الهدية من الموقع الآن. يمكن شراؤها من استقبال النادي.') : null];
    }

    public function show(Request $request, string $token, OnlinePaymentService $online): Response
    {
        $gift = $this->gift($token);
        $buyer = $this->isBuyer($request, $gift);
        $redeemable = $gift->isRedeemable();

        return $this->page('Site/GiftCard', [
            'gift' => $this->card($gift),
            'token' => $token,
            'link' => $gift->paid_at ? $this->links->card($gift) : null,
            'whatsapp' => $redeemable ? $this->links->whatsapp($gift, SiteLanguage::messageLanguage() === 'en') : null,
            'claim_url' => $redeemable ? route('site.gift.claim', ['token' => $token]) : null,
            // The buyer, back before the webhook or after leaving the checkout: finish paying on the invoice's pay page,
            // or first the page of the recipient's number, when her own message is needed.
            'pay_url' => $buyer && $gift->status === GiftMembership::PENDING && $gift->invoice?->isOpen() && $online->available()
                ? (app(GiftWhatsApp::class)->recipientRefusal($gift) === null ? route('site.pay.show', ['token' => $gift->invoice->public_token]) : route('site.gift.verify', ['token' => $token])) : null,
            'is_buyer' => $buyer,
            // The buyer's own view of where the gift's WhatsApp message is; nobody else holding the link sees it.
            'delivery' => $buyer ? $this->buyerDelivery($gift) : null,
            'terms' => $this->terms(),
        ], __('هدية لـ :name', ['name' => $gift->recipient_name]));
    }

    /** «استلمي هديتك»: a member signed in goes on to redeem; anyone else signs in or creates an account first. */
    public function claim(Request $request, string $token): Response|RedirectResponse
    {
        $gift = $this->gift($token);
        if (! $gift->isRedeemable()) {
            return redirect()->route('site.gift.show', ['token' => $token]);
        }
        if (Auth::guard('member')->check()) {
            return redirect()->route('portal.gift.redeem', ['token' => $token]);
        }
        // Signing in from here comes back to the redemption (PortalAuthController::authenticate → intended).
        $request->session()->put('url.intended', route('portal.gift.redeem', ['token' => $token]));

        return $this->page('Site/GiftClaim', [
            'gift' => $this->card($gift),
            'token' => $token,
            'login_url' => route('portal.login'),
        ], __('استلام الهدية'));
    }

    /** A new account for the recipient (no plan is sold here: the gift is the plan), then on to redeem it. */
    public function register(Request $request, string $token, MemberService $members): RedirectResponse
    {
        $gift = $this->gift($token);
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:160'],
            'phone' => ['required', 'string', 'max:32', Phone::mobileRule(SiteLanguage::word(Phone::INVALID_MOBILE))],
            'email' => ['nullable', 'email', 'max:255', TenantRule::unique('gym_members', 'email')],
            'accept_terms' => ['accepted'],
            'website' => ['prohibited'], // honeypot
        ]);
        if (! $gift->isRedeemable()) {
            return redirect()->route('site.gift.show', ['token' => $token]);
        }
        // A gift tied to the recipient's number makes an account only with that number (the link may reach others).
        if ($gift->recipient_phone !== null && Phone::normalize($data['phone']) !== $gift->recipient_phone) {
            throw ValidationException::withMessages(['phone' => SiteLanguage::word('هذه الهدية مرتبطة برقم جوال المستلمة. أنشئي الحساب بذلك الرقم.')]);
        }
        // One account per number (and per e-mail, above), whatever the gift: a duplicate is never made from a link.
        if (Member::withTrashed()->where('phone', Phone::normalize($data['phone']))->exists()) {
            throw ValidationException::withMessages(['phone' => SiteLanguage::word('هذا الرقم مسجّل لدينا. سجّلي الدخول لاستلام الهدية.')]);
        }

        $member = $members->create([
            'full_name' => $data['full_name'], 'phone' => $data['phone'], 'email' => $data['email'] ?? null,
            'branch_id' => $gift->branch_id, 'source' => 'website',
        ]);
        Auth::guard('member')->login($member);
        $request->session()->regenerate();

        return redirect()->route('portal.gift.redeem', ['token' => $token]);
    }

    /** Portal: the recipient picks the first day and confirms. */
    public function redeemForm(Request $request, string $token): Response|RedirectResponse
    {
        $gift = $this->gift($token);
        if (! $gift->isRedeemable()) {
            return redirect()->route('site.gift.show', ['token' => $token]);
        }
        $member = $request->user('member');
        $today = CarbonImmutable::today();
        // The day after the last paid period, when that falls inside the window: no overlap to be refused for.
        $last = Membership::where('member_id', $member->id)->whereIn('status', [Membership::ACTIVE, Membership::SCHEDULED, Membership::FROZEN])->max('ends_on');
        $suggested = $last ? CarbonImmutable::parse($last)->addDay() : $today;
        $max = $today->addDays(GiftService::MAX_START_DAYS);

        return $this->page('Portal/GiftRedeem', [
            'gift' => $this->card($gift),
            'token' => $token,
            // A package starts the day it is taken: no start date to choose.
            'choose_start' => ! $gift->isPackage(),
            'min' => $today->toDateString(),
            'max' => $max->toDateString(),
            'suggested' => ($suggested->lt($today) ? $today : ($suggested->gt($max) ? $max : $suggested))->toDateString(),
            'covered_until' => $last ? CarbonImmutable::parse($last)->toDateString() : null,
            'member_name' => $member->full_name,
            // Tied to another number: said before anything is chosen (the redemption refuses it anyway).
            'not_recipient' => $gift->recipient_phone !== null && Phone::normalize((string) $member->phone) !== $gift->recipient_phone,
        ], __('استلام الهدية'));
    }

    public function redeem(Request $request, string $token): RedirectResponse
    {
        $gift = $this->gift($token);
        $data = $request->validate(['starts_on' => [$gift->isPackage() ? 'nullable' : 'required', 'date_format:Y-m-d']]);

        $this->gifts->redeem($gift, $request->user('member'), $data['starts_on'] ?? null, 'link');

        return redirect()->route('portal.dashboard')->with('success', SiteLanguage::word($gift->isPackage()
            ? 'استلمتِ هديتكِ. أُضيفت الباقة إلى حسابكِ وبدأت اليوم.'
            : 'استلمتِ هديتكِ. أُضيف الاشتراك إلى حسابكِ ويبدأ في التاريخ الذي اخترتِه.'));
    }

    /** What the card shows, in the page's language. @return array<string, mixed> */
    private function card(GiftMembership $gift): array
    {
        $snapshot = $gift->plan_snapshot ?? [];
        // The gift keeps its item's Arabic and English words: the Urdu page shows the English.
        $language = SiteLanguage::messageLanguage();

        return [
            'status' => $gift->displayStatus(),
            'recipient_name' => $gift->recipient_name,
            // Whoever holds the link reads the giver as the recipient may: the anonymous wording when it is hidden.
            'giver_name' => $gift->publicGiverName($language),
            'message' => $gift->message,
            // What is given: a club membership, or a training / nutrition package with its sessions and validity.
            'kind' => $gift->kind(),
            'kind_label' => SiteLanguage::label(GiftMembership::KIND_LABELS[$gift->kind()], GiftMembership::KIND_LABELS_EN[$gift->kind()]),
            'plan_name' => $gift->itemName($language),
            'duration_label' => $gift->itemDuration($language),
            'package' => $gift->isPackage() ? [
                'sessions_count' => (int) ($snapshot['sessions_count'] ?? 0),
                'session_minutes' => (int) ($snapshot['session_minutes'] ?? 0),
                'validity_days' => isset($snapshot['validity_days']) ? (int) $snapshot['validity_days'] : null,
            ] : null,
            'expires_on' => $gift->paid_at ? $gift->expires_on?->toDateString() : null,
            'club' => app(TenantContext::class)->require()->name,
            // Whether only the recipient's number can take it; the number itself is never shown on the card.
            'for_recipient_number' => $gift->recipient_phone !== null,
        ];
    }

    /**
     * The gift's conditions, as every gift page states them, before payment too: the window (and the last day if paid
     * today), when the period starts, used once, no part refunded, and no refund once expired or used.
     *
     * @return array{redeem_days: int, max_start_days: int, expires_if_paid_today: string}
     */
    private function terms(): array
    {
        $days = $this->gifts->redeemDays();

        return ['redeem_days' => $days, 'max_start_days' => GiftService::MAX_START_DAYS, 'expires_if_paid_today' => today()->addDays($days)->toDateString()];
    }
}
