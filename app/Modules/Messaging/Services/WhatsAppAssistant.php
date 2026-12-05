<?php

namespace App\Modules\Messaging\Services;

use App\Core\Support\BusinessRuleException;
use App\Core\Support\Money;
use App\Core\Support\SiteLanguage;
use App\Core\Tenancy\TenantContext;
use App\Models\Tenant;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipCheckout;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Services\MembershipCheckouts;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Payments\Services\OnlinePaymentService;
use App\Modules\Website\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The WhatsApp assistant (owner's decision, 2026-11-28): customer service and a membership bought from the chat, with
 * reply buttons (2026-12-02: buttons throughout; a list only for more than three plans) — in Arabic or English.
 *
 *   a message      → her language (once), then the menu's three buttons: plans and subscribing, the club's details
 *                    (three more: the timetable, location and hours, back), talk to the team
 *   subscribe      → the public plans, as the system has them now → a plan's details → «اشتركي الآن» → a member by her
 *                    number gets «ادفعي الآن», a link to the plan's payment page on the website; anyone else (owner's
 *                    decision, 2026-12-05) gets «أكملي التسجيل والدفع», a link to the website's sign-up page with the
 *                    plan chosen and her number taken from this chat (join_token, a day): she writes her details and a
 *                    discount code there and pays. Nobody is registered from the chat. Paid, it is sold and activated
 *                    (MembershipCheckouts), and the payment and activation messages follow. Nothing is sold before the money.
 *   talk to the team → the chat waits in the inbox for a person, and the assistant stays quiet for it.
 *
 * It answers only within the 24-hour window the customer opened, stays quiet while a person answers the chat
 * (assistant_paused_until: set by a reply from the panel or from the phone), and leaves a keyword auto-reply its word.
 * Off until the owner switches it on (whatsapp_assistant.enabled).
 */
final class WhatsAppAssistant
{
    /** A person answering keeps the assistant quiet this long. */
    public const QUIET_HOURS = 12;

    /** A step the customer was in (writing her name) is forgotten after this long. */
    private const STEP_MINUTES = 30;

    private const TEXT = [
        'welcome' => ['ar' => "أهلًا بكِ في :club 👋\nاختاري اللغة المفضلة\nChoose your preferred language", 'en' => "Welcome to :club 👋\nاختاري اللغة المفضلة\nChoose your preferred language"],
        'menu' => ['ar' => 'كيف نقدر نساعدك اليوم؟ اختاري من القائمة 👇', 'en' => 'How can we help you today? Choose from the menu 👇'],
        'subscribe' => ['ar' => 'الاشتراك والباقات', 'en' => 'Plans & subscribe'],
        'info' => ['ar' => 'معلومات النادي', 'en' => 'Club info'],
        'info_q' => ['ar' => 'ماذا تريدين أن تعرفي؟ 👇', 'en' => 'What would you like to know? 👇'],
        'subscribe_d' => ['ar' => 'اختاري باقتك وادفعي أونلاين', 'en' => 'Pick a plan and pay online'],
        'schedule' => ['ar' => 'جدول الحصص', 'en' => 'Class timetable'],
        'contact' => ['ar' => 'الموقع وأوقات العمل', 'en' => 'Location and hours'],
        'human' => ['ar' => 'التحدث مع موظفة', 'en' => 'Talk to our team'],
        'choose_plan' => ['ar' => 'اختاري الباقة التي تناسبك 👇', 'en' => 'Choose the plan that suits you 👇'],
        'plans_button' => ['ar' => 'الباقات', 'en' => 'Plans'],
        'no_plans' => ['ar' => 'لا توجد باقات متاحة للاشتراك الآن. تواصلي معنا وسنساعدك.', 'en' => 'No plans are available right now. Contact us and we will help.'],
        'buy' => ['ar' => 'اشتركي الآن', 'en' => 'Subscribe now'],
        'other_plan' => ['ar' => 'باقة أخرى', 'en' => 'Another plan'],
        'back' => ['ar' => 'القائمة الرئيسية', 'en' => 'Main menu'],
        'join' => ['ar' => "تمام ✅\nباقة :plan — :amount\nاضغطي «أكملي التسجيل والدفع» واكتبي بياناتك وكود الخصم إن وُجد، ثم ادفعي بأمان. يتفعّل اشتراكك فور الدفع، وتصلك الفاتورة هنا.", 'en' => "Great ✅\n:plan plan — :amount\nTap «Sign up & pay», fill in your details and a discount code if you have one, then pay securely. Your membership starts as soon as you pay, and the invoice reaches you here."],
        'join_button' => ['ar' => 'أكملي التسجيل والدفع', 'en' => 'Sign up & pay'],
        'pay' => ['ar' => "تمام :name ✅\nباقة :plan — :amount\nاضغطي «ادفعي الآن» لإتمام الدفع بأمان. يتفعّل اشتراكك فور الدفع، وتصلك الفاتورة هنا.", 'en' => "All set :name ✅\n:plan plan — :amount\nTap «Pay now» to pay securely. Your membership starts as soon as you pay, and the invoice reaches you here."],
        'pay_button' => ['ar' => 'ادفعي الآن', 'en' => 'Pay now'],
        'renews' => ['ar' => 'يبدأ التجديد بعد نهاية اشتراكك الحالي، فلا تخسرين أي يوم.', 'en' => 'The renewal starts after your current membership ends, so you lose no day.'],
        'cannot' => ['ar' => "تعذّر إكمال الاشتراك من هنا: :why\nسيتواصل معكِ فريقنا.", 'en' => "We could not complete the subscription here: :why\nOur team will contact you."],
        'offline' => ['ar' => 'الدفع الإلكتروني غير متاح الآن. سيتواصل معكِ فريقنا لإكمال الاشتراك.', 'en' => 'Online payment is not available right now. Our team will contact you to complete it.'],
        'human_ok' => ['ar' => 'تم ✅ ستردّ عليكِ موظفة قريبًا هنا في المحادثة.', 'en' => 'Done ✅ A member of our team will reply here shortly.'],
        'schedule_title' => ['ar' => 'حصص الأيام القادمة:', 'en' => 'Classes in the coming days:'],
        'no_classes' => ['ar' => 'لا توجد حصص مجدولة في الأيام القادمة.', 'en' => 'No classes are scheduled in the coming days.'],
        'full_schedule' => ['ar' => 'الجدول الكامل', 'en' => 'Full timetable'],
        'map' => ['ar' => 'الموقع على الخريطة', 'en' => 'Open the map'],
        'contact_title' => ['ar' => 'تجديننا هنا:', 'en' => 'Find us here:'],
        'hours' => ['ar' => 'أوقات العمل:', 'en' => 'Opening hours:'],
        'phone' => ['ar' => 'الهاتف:', 'en' => 'Phone:'],
        'signup_fee' => ['ar' => 'رسوم تسجيل لمرة واحدة:', 'en' => 'One-time joining fee:'],
    ];

    public function __construct(
        private readonly WhatsAppService $whatsapp,
        private readonly Conversations $conversations,
        private readonly TenantContext $tenants,
    ) {}

    public static function enabled(Tenant $tenant): bool
    {
        return (bool) $tenant->setting('whatsapp_assistant.enabled', false);
    }

    /** A person answered the chat (the panel, or the phone): the assistant stays quiet for it a while. */
    public static function pause(Conversation $conversation, int $hours = self::QUIET_HOURS): void
    {
        $conversation->forceFill(['assistant_paused_until' => now()->addHours($hours)])->save();
    }

    /**
     * Answer what the customer sent: a choice from the assistant's buttons or lists ($choice, its id), or a message.
     * Returns whether it answered (false: it leaves the message to the inbox).
     */
    public function handle(Conversation $conversation, string $text, ?string $choice): bool
    {
        $tenant = $this->tenants->require();
        if (! self::enabled($tenant)) {
            return false;
        }
        $ours = $choice !== null && str_starts_with($choice, 'a:');
        // Quiet while a person answers — unless she taps one of the assistant's own buttons.
        if (! $ours && $conversation->assistant_paused_until?->isFuture()) {
            return false;
        }

        $state = (array) ($conversation->assistant ?? []);
        $lang = in_array($state['lang'] ?? null, ['ar', 'en'], true) ? $state['lang'] : null;

        if ($ours) {
            return $this->choose($conversation, $state, $lang ?? 'ar', substr($choice, 2));
        }
        if ($choice !== null) {
            return false; // a template's quick reply: not the assistant's to answer
        }

        // A chat asked for her name before 2026-12-05 (sign-up moved to the website): it gets the sign-up link.
        if (($state['step'] ?? null) === 'name' && isset($state['at']) && CarbonImmutable::parse($state['at'])->gt(now()->subMinutes(self::STEP_MINUTES))) {
            $plan = MembershipPlan::public()->find((int) ($state['plan'] ?? 0));
            $plan ? $this->joinLink($conversation, $lang ?? 'ar', $plan) : $this->plans($conversation, $lang ?? 'ar');

            return true;
        }

        if ($lang === null) {
            $this->languages($conversation, $tenant);
        } else {
            $this->menu($conversation, $lang);
        }

        return true;
    }

    /** @param array<string, mixed> $state */
    private function choose(Conversation $conversation, array $state, string $lang, string $id): bool
    {
        [$what, $arg] = array_pad(explode(':', $id, 2), 2, null);

        match ($what) {
            'lang' => $this->remember($conversation, ['lang' => $arg === 'en' ? 'en' : 'ar'], fn () => $this->menu($conversation, $arg === 'en' ? 'en' : 'ar')),
            'menu' => $this->menu($conversation, $lang),
            'subscribe', 'plans' => $this->plans($conversation, $lang), // 'plans': a menu sent before 2026-12-02
            'plan' => $this->plan($conversation, $lang, (int) $arg),
            'buy' => $this->buy($conversation, $lang, (int) $arg),
            'info' => $this->info($conversation, $lang),
            'schedule' => $this->schedule($conversation, $lang),
            'contact' => $this->contact($conversation, $lang),
            'human' => $this->human($conversation, $lang),
            default => $this->menu($conversation, $lang),
        };

        return true;
    }

    private function languages(Conversation $conversation, Tenant $tenant): void
    {
        $this->buttons($conversation, self::t('welcome', 'ar', ['club' => $tenant->name]), [['a:lang:ar', 'عربي'], ['a:lang:en', 'English']]);
    }

    /** The main menu: three reply buttons (WhatsApp's most); the club's details are one more tap away. */
    private function menu(Conversation $conversation, string $lang): void
    {
        $this->remember($conversation, ['step' => null]);
        $this->buttons($conversation, self::t('menu', $lang), [
            ['a:subscribe', self::t('subscribe', $lang)],
            ['a:info', self::t('info', $lang)],
            ['a:human', self::t('human', $lang)],
        ]);
    }

    private function info(Conversation $conversation, string $lang): void
    {
        $this->buttons($conversation, self::t('info_q', $lang), [
            ['a:schedule', self::t('schedule', $lang)],
            ['a:contact', self::t('contact', $lang)],
            ['a:menu', self::t('back', $lang)],
        ]);
    }

    private function plans(Conversation $conversation, string $lang): void
    {
        $plans = SiteLanguage::in($lang, fn () => MembershipPlan::public()->orderByDesc('is_featured')->orderBy('sort')->limit(10)->get()
            ->map(fn (MembershipPlan $p) => ['a:plan:'.$p->id, SiteLanguage::pick($p->name, $p->name_en), Money::normalize($p->price).' '.self::currency($lang).' · '.$p->siteDurationLabel()])->all());
        if ($plans === []) {
            $this->text($conversation, self::t('no_plans', $lang));

            return;
        }
        // Three plans or fewer: buttons, with each one's price in the message; more than three only fit a list.
        if (count($plans) <= 3) {
            $lines = array_map(fn ($p) => '• '.$p[1].' — '.$p[2], $plans);
            $this->buttons($conversation, self::t('choose_plan', $lang)."\n\n".implode("\n", $lines), array_map(fn ($p) => [$p[0], $p[1]], $plans));

            return;
        }
        $this->list($conversation, self::t('choose_plan', $lang), self::t('plans_button', $lang), $plans);
    }

    private function plan(Conversation $conversation, string $lang, int $id): void
    {
        $plan = MembershipPlan::public()->find($id);
        if (! $plan) {
            $this->plans($conversation, $lang);

            return;
        }
        $body = SiteLanguage::in($lang, function () use ($plan, $lang) {
            $lines = ['*'.SiteLanguage::pick($plan->name, $plan->name_en).'*', Money::normalize($plan->price).' '.self::currency($lang).' · '.$plan->siteDurationLabel()];
            if (filled($description = SiteLanguage::pick($plan->description, $plan->description_en))) {
                $lines[] = $description;
            }
            foreach ((array) (SiteLanguage::pickList($plan->features, $plan->features_en) ?? []) as $feature) {
                $lines[] = '✓ '.$feature;
            }
            if (! Money::isZero((string) $plan->signup_fee)) {
                $lines[] = self::t('signup_fee', $lang).' '.Money::normalize($plan->signup_fee).' '.self::currency($lang);
            }

            return implode("\n", $lines);
        });
        $this->buttons($conversation, $body, [['a:buy:'.$plan->id, self::t('buy', $lang)], ['a:subscribe', self::t('other_plan', $lang)], ['a:menu', self::t('back', $lang)]]);
    }

    /** «اشتركي الآن»: a member by her number gets the payment page; anyone else the website's sign-up page. */
    private function buy(Conversation $conversation, string $lang, int $planId): void
    {
        $plan = MembershipPlan::public()->find($planId);
        if (! $plan) {
            $this->plans($conversation, $lang);

            return;
        }
        $member = $conversation->member ?? $this->conversations->matchMember($conversation->phone);
        if (! $member) {
            $this->joinLink($conversation, $lang, $plan);

            return;
        }
        $this->checkout($conversation, $lang, $member, $plan);
    }

    /**
     * The website's sign-up page with this plan chosen and this chat's number (owner's decision, 2026-12-05): she writes
     * her details and a discount code there and pays. The link carries a random token kept on the chat for a day, never
     * the number; the same link again while it lasts. Sign-up closed or no online payment: the team takes the chat.
     */
    private function joinLink(Conversation $conversation, string $lang, MembershipPlan $plan): void
    {
        $tenant = $this->tenants->require();
        if (! $tenant->setting('member_signup_enabled', true) || ! app(OnlinePaymentService::class)->available()) {
            $this->remember($conversation, ['step' => null]);
            $this->text($conversation, self::t('offline', $lang));
            self::pause($conversation);

            return;
        }
        $state = (array) ($conversation->assistant ?? []);
        $live = isset($state['join_token'], $state['join_until']) && CarbonImmutable::parse($state['join_until'])->isFuture();
        $token = $live ? (string) $state['join_token'] : Str::random(40);
        $this->remember($conversation, ['step' => null, 'join_token' => $token,
            'join_until' => $live ? $state['join_until'] : now()->addDay()->toIso8601String()]);

        $url = SiteLanguage::in($lang, fn () => route('site.join', ['club' => $tenant->slug, 'plan' => $plan->id, 'wa' => $token]));
        $body = self::t('join', $lang, [
            'plan' => SiteLanguage::in($lang, fn () => SiteLanguage::pick($plan->name, $plan->name_en)),
            'amount' => Money::normalize(Money::add($plan->price, $plan->signup_fee)).' '.self::currency($lang),
        ]);
        $this->link($conversation, $body, self::t('join_button', $lang), $url);
    }

    /** The chat a sign-up link was sent from, while its token lasts (the current club's chats only). */
    public static function joinConversation(?string $token): ?Conversation
    {
        if ($token === null || preg_match('/^[A-Za-z0-9]{40}$/', $token) !== 1) {
            return null;
        }
        $chat = Conversation::where('assistant->join_token', $token)->first();
        $until = $chat?->assistant['join_until'] ?? null;

        return $until && CarbonImmutable::parse($until)->isFuture() ? $chat : null;
    }

    /** The sign-up link was used: it opens a plain sign-up page from now on. */
    public static function forgetJoin(Conversation $conversation): void
    {
        $conversation->forceFill(['assistant' => array_merge((array) ($conversation->assistant ?? []), ['join_token' => null, 'join_until' => null])])->save();
    }

    /** The plan's payment link: nothing is sold until it is paid (MembershipCheckouts). */
    private function checkout(Conversation $conversation, string $lang, Member $member, MembershipPlan $plan): void
    {
        $this->remember($conversation, ['step' => null]);
        if (! app(OnlinePaymentService::class)->available()) {
            $this->text($conversation, self::t('offline', $lang));
            self::pause($conversation);

            return;
        }
        $renewal = Membership::where('member_id', $member->id)->whereNot('status', Membership::CANCELLED)->exists();
        // Her page for this plan may still take money (back from Paymob, or with a discount code applied there): that
        // page again, not a refusal for opening another.
        $open = MembershipCheckouts::openFor($member);
        if ($open && $open->membership_plan_id === $plan->id && $open->token && MembershipCheckouts::mayTakeMoney($open)) {
            $checkout = $open;
        } else {
            try {
                $checkout = app(MembershipCheckouts::class)->open($member, $plan, $renewal ? Membership::KIND_RENEWAL : Membership::KIND_NEW, 'whatsapp');
            } catch (BusinessRuleException $e) {
                $this->text($conversation, self::t('cannot', $lang, ['why' => $e->getMessage()]));
                self::pause($conversation);

                return;
            }
        }
        if ($checkout->status !== MembershipCheckout::OPEN || ! $checkout->token || ! $checkout->invoice) {
            $this->menu($conversation, $lang);

            return;
        }
        $url = route('site.checkout.show', ['club' => $this->tenants->require()->slug, 'token' => $checkout->token]);
        $body = self::t('pay', $lang, [
            'name' => explode(' ', trim((string) $member->full_name))[0],
            'plan' => SiteLanguage::in($lang, fn () => SiteLanguage::pick($plan->name, $plan->name_en)),
            'amount' => Money::normalize($checkout->invoice->total).' '.self::currency($lang),
        ]).($renewal ? "\n".self::t('renews', $lang) : '');
        $this->link($conversation, $body, self::t('pay_button', $lang), $url);
    }

    private function schedule(Conversation $conversation, string $lang): void
    {
        $sessions = ClassSession::with(['program:id,name,name_en'])->where('status', ClassSession::SCHEDULED)
            ->whereHas('program', fn ($q) => $q->where('is_public', true)->where('is_active', true))
            ->whereBetween('starts_at', [now(), now()->addDays(3)->endOfDay()])->orderBy('starts_at')->limit(12)->get();
        $lines = $sessions->isEmpty() ? [self::t('no_classes', $lang)] : [self::t('schedule_title', $lang), ...$sessions->map(fn (ClassSession $s) => '• '
            .SiteLanguage::in($lang, fn () => $s->starts_at->locale($lang)->translatedFormat('l')).' '.$s->starts_at->format('H:i').' — '
            .SiteLanguage::in($lang, fn () => SiteLanguage::pick($s->program?->name, $s->program?->name_en)))->all()];
        $url = SiteLanguage::in($lang, fn () => route('site.schedule', ['club' => $this->tenants->require()->slug]));
        $this->link($conversation, implode("\n", $lines), self::t('full_schedule', $lang), $url);
    }

    private function contact(Conversation $conversation, string $lang): void
    {
        $site = SiteSetting::query()->first();
        $tenant = $this->tenants->require();
        $lines = [self::t('contact_title', $lang)];
        if ($address = $site?->address ?: $tenant->address) {
            $lines[] = '📍 '.$address;
        }
        if ($phone = $site?->contact_phone ?: $tenant->phone) {
            $lines[] = self::t('phone', $lang).' '.$phone;
        }
        $hours = collect($site?->working_hours ?? [])->filter(fn ($h) => filled($h['days'] ?? null));
        if ($hours->isNotEmpty()) {
            $lines[] = self::t('hours', $lang);
            foreach ($hours as $h) {
                $lines[] = '• '.$h['days'].': '.($h['hours'] ?? '');
            }
        }
        $map = $site?->map_url ?: ($tenant->latitude !== null && $tenant->longitude !== null ? 'https://www.google.com/maps?q='.(float) $tenant->latitude.','.(float) $tenant->longitude : null);
        $map ? $this->link($conversation, implode("\n", $lines), self::t('map', $lang), $map) : $this->text($conversation, implode("\n", $lines));
    }

    private function human(Conversation $conversation, string $lang): void
    {
        $this->text($conversation, self::t('human_ok', $lang));
        self::pause($conversation);
        // Waiting for a person in the inbox: unread again, so it is seen.
        $conversation->forceFill(['unread_count' => max(1, (int) $conversation->unread_count), 'status' => Conversation::OPEN])->save();
    }

    /* ---------- messages ---------- */

    private function text(Conversation $conversation, string $body): void
    {
        $this->whatsapp->reply($conversation, $body);
    }

    /** @param list<array{0: string, 1: string}> $buttons id, title (up to 3) */
    private function buttons(Conversation $conversation, string $body, array $buttons): void
    {
        $this->whatsapp->replyInteractive($conversation, [
            'type' => 'button',
            'body' => ['text' => Str::limit($body, 1024, '')],
            'action' => ['buttons' => array_map(fn ($b) => ['type' => 'reply', 'reply' => ['id' => $b[0], 'title' => Str::limit($b[1], 20, '')]], array_slice($buttons, 0, 3))],
        ], $body."\n".implode(' | ', array_column($buttons, 1)));
    }

    /** @param list<array{0: string, 1: string, 2: ?string}> $rows id, title, description (up to 10) */
    private function list(Conversation $conversation, string $body, string $button, array $rows): void
    {
        $this->whatsapp->replyInteractive($conversation, [
            'type' => 'list',
            'body' => ['text' => Str::limit($body, 1024, '')],
            'action' => ['button' => Str::limit($button, 20, ''), 'sections' => [['title' => Str::limit($button, 24, ''), 'rows' => array_map(fn ($r) => array_filter([
                'id' => $r[0], 'title' => Str::limit($r[1], 24, ''), 'description' => $r[2] !== null ? Str::limit($r[2], 72, '') : null,
            ], fn ($v) => $v !== null), array_slice($rows, 0, 10))]]],
        ], $body."\n".implode("\n", array_map(fn ($r) => '• '.$r[1], $rows)));
    }

    private function link(Conversation $conversation, string $body, string $label, string $url): void
    {
        $this->whatsapp->replyInteractive($conversation, [
            'type' => 'cta_url',
            'body' => ['text' => Str::limit($body, 1024, '')],
            'action' => ['name' => 'cta_url', 'parameters' => ['display_text' => Str::limit($label, 20, ''), 'url' => $url]],
        ], $body."\n🔗 ".$label.': '.$url);
    }

    /** @param array<string, mixed> $values */
    private function remember(Conversation $conversation, array $values, ?callable $then = null): void
    {
        $conversation->forceFill(['assistant' => array_merge((array) ($conversation->assistant ?? []), $values)])->save();
        if ($then) {
            $then();
        }
    }

    /** @param array<string, string> $vars */
    private static function t(string $key, string $lang, array $vars = []): string
    {
        $text = self::TEXT[$key][$lang] ?? self::TEXT[$key]['ar'];
        foreach ($vars as $name => $value) {
            $text = str_replace(':'.$name, $value, $text);
        }

        return $text;
    }

    private static function currency(string $lang): string
    {
        return $lang === 'en' ? 'OMR' : 'ر.ع';
    }
}
