<?php

namespace App\Modules\Messaging\Services;

use App\Core\Support\BusinessRuleException;
use App\Core\Support\Money;
use App\Core\Support\SiteLanguage;
use App\Core\Tenancy\TenantContext;
use App\Models\Tenant;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\MemberNote;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipCheckout;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Services\MemberService;
use App\Modules\Gym\Services\MembershipCheckouts;
use App\Modules\Gym\Services\PtService;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Payments\Services\OnlinePaymentService;
use App\Modules\Website\Content\SiteCatalogue;
use App\Modules\Website\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The WhatsApp assistant (owner's decision, 2026-11-28): customer service and a subscription bought from the chat, with
 * reply buttons and lists — in Arabic, English or Urdu (2026-12-15; Urdu reads her messages in English, Member::messageLanguage).
 *
 *   a message      → her language first, every time (owner's decision, 2026-12-15), then the menu's three buttons: plans and subscribing, the club's details
 *                    (three more: the timetable, location and hours, back), talk to the team
 *   subscribe      → the website's catalogue (SiteCatalogue::sellable, 2026-12-11): its groups that have something on
 *                    sale — fitness memberships, opening offers (inside their window), personal training, nutrition —
 *                    then the group's items (a list of ten rows at most, «المزيد» for the next ones), then the item's
 *                    card → «اشتركي الآن»:
 *                      - a member by her number goes straight to «ادفعي الآن», the payment page of the club's website;
 *                      - anyone else writes her full name here (checked, then confirmed with a button), is registered
 *                        from the chat (source whatsapp, a note for the reception), and gets «ادفعي الآن» the same way.
 *                    A plan is a MembershipCheckout (nothing sold before the money; its own page, reused while unpaid); a
 *                    training or nutrition package is an invoice with the package pending on it (PtService::sell, reused
 *                    while unpaid). Paid, ActivatePaidItems activates it and the payment message follows — never before.
 *   gifting       → «🎁 إهداء» on a giftable item's card, and a row of its own under the sections (the giftable items
 *                    as a list): the item's gift page on the club's website in her language, where she writes the
 *                    recipient and pays (GiftSiteController; nothing is sold from the chat).
 *   talk to the team → the chat waits in the inbox for a person, and the assistant stays quiet for it.
 *
 * It answers only within the 24-hour window the customer opened and stays quiet while a person answers the chat
 * (assistant_paused_until: set by a reply from the panel or from the phone). Keyword auto-replies: see takesFirst().
 * Off until the owner switches it on (whatsapp_assistant.enabled).
 */
final class WhatsAppAssistant
{
    /** A person answering keeps the assistant quiet this long. */
    public const QUIET_HOURS = 12;

    /** A step the customer was in (writing her name) is forgotten after this long. */
    private const STEP_MINUTES = 30;

    /** The chat's languages: one button each on the first message. */
    private const LANGUAGES = ['ar', 'en', 'ur'];

    /** A list holds ten rows: nine items and «المزيد» when a group has more. */
    private const LIST_ROWS = 10;

    /** An unpaid WhatsApp checkout of the same plan is sent again rather than replaced, while it is this recent. */
    private const REUSE_HOURS = 24;

    /**
     * What opens the menu even where a keyword auto-reply has the same word (normalized by self::normalize: lower case,
     * no diacritics, «أإآ» → «ا», «ة» → «ه», «ى» → «ي», punctuation and emoji dropped).
     */
    private const MENU_WORDS = [
        'مرحبا', 'مرحبتين', 'مرحب', 'هلا', 'هلا والله', 'هلو', 'اهلا', 'اهلين', 'اهلا وسهلا', 'هاي',
        'السلام عليكم', 'السلام عليكم ورحمه الله', 'السلام عليكم ورحمه الله وبركاته', 'سلام', 'سلام عليكم',
        'صباح الخير', 'مساء الخير', 'قائمه', 'القائمه', 'القائمه الرئيسيه', 'المنيو', 'منيو', 'ابدا', 'البدايه',
        'hi', 'hello', 'hey', 'hii', 'salam', 'marhaba', 'menu', 'start', 'aoa', 'assalam o alaikum', 'assalamualaikum', 'salaam',
    ];

    /** What asks for the language buttons again, in a chat that chose one before (normalized as MENU_WORDS). */
    private const LANGUAGE_WORDS = ['اللغه', 'لغه', 'تغيير اللغه', 'language', 'lang', 'زبان', 'اردو', 'urdu'];

    private const TEXT = [
        'welcome' => ['ar' => "أهلًا بكِ في :club 👋\nاختاري اللغة المفضلة\nChoose your preferred language\nاپنی پسندیدہ زبان منتخب کریں", 'en' => "Welcome to :club 👋\nاختاري اللغة المفضلة\nChoose your preferred language\nاپنی پسندیدہ زبان منتخب کریں", 'ur' => "خوش آمدید :club 👋\nاختاري اللغة المفضلة\nChoose your preferred language\nاپنی پسندیدہ زبان منتخب کریں"],
        'menu' => ['ar' => 'كيف نقدر نساعدك اليوم؟ اختاري من القائمة 👇', 'en' => 'How can we help you today? Choose from the menu 👇', 'ur' => 'آج ہم آپ کی کیا مدد کر سکتے ہیں؟ مینو سے منتخب کریں 👇'],
        'subscribe' => ['ar' => 'الباقات والإهداء', 'en' => 'Plans & gifts', 'ur' => 'پیکجز اور تحائف'],
        'info' => ['ar' => 'معلومات النادي', 'en' => 'Club info', 'ur' => 'کلب کی معلومات'],
        'info_q' => ['ar' => 'ماذا تريدين أن تعرفي؟ 👇', 'en' => 'What would you like to know? 👇', 'ur' => 'آپ کیا جاننا چاہتی ہیں؟ 👇'],
        'schedule' => ['ar' => 'جدول الحصص', 'en' => 'Class timetable', 'ur' => 'کلاسوں کا شیڈول'],
        'contact' => ['ar' => 'الموقع وأوقات العمل', 'en' => 'Location and hours', 'ur' => 'مقام اور اوقات'],
        'human' => ['ar' => 'التحدث مع موظفة', 'en' => 'Talk to our team', 'ur' => 'عملے سے بات کریں'],
        'choose_group' => ['ar' => 'ماذا تبحثين عنه؟ اختاري القسم 👇', 'en' => 'What are you looking for? Choose a section 👇', 'ur' => 'آپ کیا تلاش کر رہی ہیں؟ سیکشن منتخب کریں 👇'],
        'groups_button' => ['ar' => 'الأقسام', 'en' => 'Sections', 'ur' => 'سیکشنز'],
        'choose_plan' => ['ar' => 'اختاري الباقة التي تناسبك 👇', 'en' => 'Choose the plan that suits you 👇', 'ur' => 'اپنے لیے موزوں پیکج منتخب کریں 👇'],
        'plans_button' => ['ar' => 'الباقات', 'en' => 'Plans', 'ur' => 'پیکجز'],
        'more' => ['ar' => 'المزيد', 'en' => 'More', 'ur' => 'مزید'],
        'more_d' => ['ar' => 'باقات أخرى في هذا القسم', 'en' => 'More in this section', 'ur' => 'اس سیکشن میں مزید پیکجز'],
        'from' => ['ar' => 'من :amount', 'en' => 'From :amount', 'ur' => ':amount سے'],
        'no_plans' => ['ar' => 'لا توجد باقات متاحة للاشتراك الآن. تواصلي معنا وسنساعدك.', 'en' => 'No plans are available right now. Contact us and we will help.', 'ur' => 'اس وقت رکنیت کے لیے کوئی پیکج دستیاب نہیں۔ ہم سے رابطہ کریں، ہم مدد کریں گے۔'],
        'buy' => ['ar' => 'اشتركي الآن', 'en' => 'Subscribe now', 'ur' => 'ابھی رکنیت لیں'],
        'other_plan' => ['ar' => 'باقة أخرى', 'en' => 'Another plan', 'ur' => 'دوسرا پیکج'],
        'back' => ['ar' => 'القائمة الرئيسية', 'en' => 'Main menu', 'ur' => 'مین مینو'],
        'offer_until' => ['ar' => '⏳ العرض حتى :date', 'en' => '⏳ Offer ends :date', 'ur' => '⏳ پیشکش :date تک'],
        'offer_between' => ['ar' => '⏳ العرض من :from إلى :to', 'en' => '⏳ Offer from :from to :to', 'ur' => '⏳ پیشکش :from سے :to تک'],
        'signup_fee' => ['ar' => 'رسوم تسجيل لمرة واحدة:', 'en' => 'One-time joining fee:', 'ur' => 'ایک بار رجسٹریشن فیس:'],
        'follow_ups' => ['ar' => 'جلسات المتابعة:', 'en' => 'Follow-up sessions:', 'ur' => 'فالو اپ سیشنز:'],
        'no_sessions' => ['ar' => 'بلا جلسات متابعة', 'en' => 'No follow-up sessions', 'ur' => 'کوئی فالو اپ سیشن نہیں'],
        'minutes' => ['ar' => ':count دقيقة للجلسة', 'en' => ':count min per session', 'ur' => 'فی سیشن :count منٹ'],
        'follow_length' => ['ar' => 'مدة المتابعة:', 'en' => 'Follow-up length:', 'ur' => 'فالو اپ کی مدت:'],
        'validity' => ['ar' => 'الصلاحية:', 'en' => 'Valid for:', 'ur' => 'میعاد:'],
        'wa_group' => ['ar' => '💬 تُضاف المشتركة إلى مجموعة واتساب تفاعلية مع أخصائيات التغذية طوال فترة الاشتراك', 'en' => '💬 You join an interactive WhatsApp group with our nutritionists for the whole subscription', 'ur' => '💬 رکنیت کے پورے عرصے میں آپ غذائی ماہرین کے ساتھ ایک انٹرایکٹو واٹس ایپ گروپ میں شامل ہوں گی'],
        'ask_name' => ['ar' => "رائع ✅ اخترتِ :item\nلإكمال اشتراكك اكتبي اسمك الكامل هنا (بالعربية أو الإنجليزية) 👇", 'en' => "Great ✅ You chose :item\nTo complete your subscription, type your full name here (Arabic or English) 👇", 'ur' => "بہت خوب ✅ آپ نے :item منتخب کیا\nرکنیت مکمل کرنے کے لیے یہاں اپنا پورا نام لکھیں (عربی، انگریزی یا اردو میں) 👇"],
        'bad_name' => ['ar' => 'اكتبي الاسم بالحروف فقط، عربية أو إنجليزية، من حرفين إلى 80 حرفًا. مثال: سارة أحمد البلوشي 👇', 'en' => 'Please type your name in letters only, Arabic or English, 2 to 80 characters. Example: Sara Ahmed 👇', 'ur' => 'براہ کرم نام صرف حروف میں لکھیں، 2 سے 80 حروف تک۔ مثال: Sara Ahmed 👇'],
        'confirm_name' => ['ar' => "اسمك: *:name*\nهل الاسم صحيح؟", 'en' => "Your name: *:name*\nIs this correct?", 'ur' => "آپ کا نام: *:name*\nکیا نام درست ہے؟"],
        'confirm' => ['ar' => 'تأكيد', 'en' => 'Confirm', 'ur' => 'تصدیق'],
        'rename' => ['ar' => 'تعديل الاسم', 'en' => 'Edit name', 'ur' => 'نام میں ترمیم'],
        'pay' => ['ar' => "تمام :name ✅\n:plan — :amount\nاضغطي «ادفعي الآن» لإتمام الدفع بأمان. يتفعّل اشتراكك فور الدفع، وتصلك الفاتورة هنا.", 'en' => "All set :name ✅\n:plan — :amount\nTap «Pay now» to pay securely. Your subscription starts as soon as you pay, and the invoice reaches you here.", 'ur' => "ٹھیک ہے :name ✅\n:plan — :amount\nمحفوظ ادائیگی کے لیے «ابھی ادائیگی کریں» دبائیں۔ ادائیگی ہوتے ہی آپ کی رکنیت شروع ہو جائے گی، اور انوائس آپ کو یہیں ملے گی۔"],
        'pay_button' => ['ar' => 'ادفعي الآن', 'en' => 'Pay now', 'ur' => 'ابھی ادائیگی کریں'],
        'renews' => ['ar' => 'يبدأ التجديد بعد نهاية اشتراكك الحالي، فلا تخسرين أي يوم.', 'en' => 'The renewal starts after your current membership ends, so you lose no day.', 'ur' => 'تجدید آپ کی موجودہ رکنیت ختم ہونے کے بعد شروع ہوگی، اس لیے آپ کا کوئی دن ضائع نہیں ہوگا۔'],
        'cannot' => ['ar' => "تعذّر إكمال الاشتراك من هنا: :why\nسيتواصل معكِ فريقنا.", 'en' => "We could not complete the subscription here: :why\nOur team will contact you.", 'ur' => "یہاں سے رکنیت مکمل نہیں ہو سکی: :why\nہماری ٹیم آپ سے رابطہ کرے گی۔"],
        'known' => ['ar' => 'رقمك مسجّل لدينا، وسيتواصل معكِ فريقنا هنا لإكمال الاشتراك.', 'en' => 'Your number is already registered with us. Our team will contact you here to complete it.', 'ur' => 'آپ کا نمبر ہمارے پاس پہلے سے رجسٹرڈ ہے۔ ہماری ٹیم رکنیت مکمل کرنے کے لیے یہیں آپ سے رابطہ کرے گی۔'],
        'offline' => ['ar' => 'الدفع الإلكتروني غير متاح الآن. سيتواصل معكِ فريقنا لإكمال الاشتراك.', 'en' => 'Online payment is not available right now. Our team will contact you to complete it.', 'ur' => 'آن لائن ادائیگی اس وقت دستیاب نہیں۔ ہماری ٹیم رکنیت مکمل کرنے کے لیے آپ سے رابطہ کرے گی۔'],
        'human_ok' => ['ar' => 'تم ✅ ستردّ عليكِ موظفة قريبًا هنا في المحادثة.', 'en' => 'Done ✅ A member of our team will reply here shortly.', 'ur' => 'ہو گیا ✅ ہماری ٹیم کی ایک رکن جلد ہی یہیں جواب دے گی۔'],
        'schedule_title' => ['ar' => 'حصص الأيام القادمة:', 'en' => 'Classes in the coming days:', 'ur' => 'آنے والے دنوں کی کلاسیں:'],
        'no_classes' => ['ar' => 'لا توجد حصص مجدولة في الأيام القادمة.', 'en' => 'No classes are scheduled in the coming days.', 'ur' => 'آنے والے دنوں میں کوئی کلاس شیڈول نہیں۔'],
        'full_schedule' => ['ar' => 'الجدول الكامل', 'en' => 'Full timetable', 'ur' => 'مکمل شیڈول'],
        'map' => ['ar' => 'الموقع على الخريطة', 'en' => 'Open the map', 'ur' => 'نقشے پر مقام'],
        'contact_title' => ['ar' => 'تجديننا هنا:', 'en' => 'Find us here:', 'ur' => 'ہمیں یہاں تلاش کریں:'],
        'hours' => ['ar' => 'أوقات العمل:', 'en' => 'Opening hours:', 'ur' => 'اوقاتِ کار:'],
        'gift' => ['ar' => '🎁 إهداء', 'en' => '🎁 Gift it', 'ur' => '🎁 تحفہ دیں'],
        'gift_row' => ['ar' => '🎁 إهداء اشتراك أو باقة', 'en' => '🎁 Gift a plan or package', 'ur' => '🎁 پیکج تحفے میں دیں'],
        'gift_row_d' => ['ar' => 'هدية لمن تحبين تصلها على واتساب', 'en' => 'A gift for someone you love, sent on WhatsApp', 'ur' => 'اپنے پیاروں کے لیے تحفہ، واٹس ایپ پر'],
        'choose_gift' => ['ar' => 'ماذا تريدين أن تهدي؟ اختاري 👇', 'en' => 'What would you like to gift? Choose 👇', 'ur' => 'آپ کیا تحفے میں دینا چاہتی ہیں؟ منتخب کریں 👇'],
        'gifts_button' => ['ar' => 'الهدايا', 'en' => 'Gifts', 'ur' => 'تحائف'],
        'no_gifts' => ['ar' => 'لا توجد باقات متاحة للإهداء الآن. تواصلي معنا وسنساعدك.', 'en' => 'Nothing is available to gift right now. Contact us and we will help.', 'ur' => 'اس وقت تحفے کے لیے کچھ دستیاب نہیں۔ ہم سے رابطہ کریں، ہم مدد کریں گے۔'],
        'gift_link' => ['ar' => "🎁 إهداء *:item*\n:amount\nاضغطي «إهداء الآن» واكتبي اسم المستلمة ورقم واتسابها، ثم ادفعي. تصلها هديتها على واتساب.", 'en' => "🎁 Gift *:item*\n:amount\nTap «Gift now», enter her name and WhatsApp number, then pay. She receives her gift on WhatsApp.", 'ur' => "🎁 *:item* تحفے میں دیں\n:amount\n«ابھی تحفہ دیں» دبائیں، وصول کنندہ کا نام اور واٹس ایپ نمبر لکھیں، پھر ادائیگی کریں۔ تحفہ اسے واٹس ایپ پر ملے گا۔"],
        'gift_now' => ['ar' => 'إهداء الآن', 'en' => 'Gift now', 'ur' => 'ابھی تحفہ دیں'],
        'phone' => ['ar' => 'الهاتف:', 'en' => 'Phone:', 'ur' => 'فون:'],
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
     * Whether a typed message is the assistant's before any keyword auto-reply (owner's request, 2026-12-11). The
     * clubs' auto-replies were written for a time without the assistant: «مرحبا», «السلام عليكم», «قائمة» and the digits of
     * a text menu answered with a static text, so the assistant's menu never showed. With the assistant on and no person
     * answering the chat, these go to the assistant:
     *   - a greeting or a menu word (MENU_WORDS) and a single digit: the assistant's menu;
     *   - anything typed while the assistant waits for her answer (her name): that answer.
     * Every other keyword keeps its auto-reply, and with the assistant off or paused, every keyword does. Nothing of the
     * club's auto-replies is changed or removed.
     */
    public function takesFirst(Conversation $conversation, string $text): bool
    {
        if (! self::enabled($this->tenants->require()) || $conversation->assistant_paused_until?->isFuture()) {
            return false;
        }

        return self::isMenuWord($text) || self::waiting((array) ($conversation->assistant ?? [])) !== null;
    }

    /** A greeting, a menu word or a single digit (Latin, Arabic-Indic or Persian). */
    public static function isMenuWord(string $text): bool
    {
        $word = self::normalize($text);

        return preg_match('/^[0-9٠-٩۰-۹]$/u', $word) === 1 || in_array($word, self::MENU_WORDS, true) || self::isLanguageWord($text);
    }

    /** «اللغة», «language», «زبان»: the language buttons again. */
    public static function isLanguageWord(string $text): bool
    {
        return in_array(self::normalize($text), self::LANGUAGE_WORDS, true);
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
        $lang = in_array($state['lang'] ?? null, self::LANGUAGES, true) ? $state['lang'] : null;

        if ($ours) {
            return $this->choose($conversation, $state, $lang ?? 'ar', substr($choice, 2));
        }
        if ($choice !== null) {
            return false; // a template's quick reply: not the assistant's to answer
        }

        // Her name, while the assistant asked for it — unless she wrote a greeting or «القائمة»: then the languages again.
        $step = self::waiting($state);
        if ($step !== null && ! self::isMenuWord($text)) {
            $this->takeName($conversation, $lang ?? 'ar', $text);

            return true;
        }

        // Every message she types starts with the language (owner's decision, 2026-12-15): the buttons «القائمة الرئيسية»
        // inside the chat go to the menu in the language she chose.
        $this->languages($conversation, $tenant);

        return true;
    }

    /** @param array<string, mixed> $state */
    private function choose(Conversation $conversation, array $state, string $lang, string $id): bool
    {
        [$what, $arg] = array_pad(explode(':', $id, 2), 2, null);
        // Any other tap ends the wait for her name: what she types next is not taken for it.
        if (! in_array($what, ['confirm', 'rename'], true) && ($state['step'] ?? null) !== null) {
            $this->remember($conversation, ['step' => null]);
        }

        match ($what) {
            'lang' => $this->remember($conversation, ['lang' => $picked = in_array($arg, self::LANGUAGES, true) ? $arg : 'ar'], fn () => $this->menu($conversation, $picked)),
            'menu' => $this->menu($conversation, $lang),
            'subscribe', 'plans' => $this->groups($conversation, $lang), // 'plans': a menu sent before 2026-12-02
            'cat' => $this->group($conversation, $lang, ...self::page((string) $arg)),
            'plan' => $this->card($conversation, $lang, 'plan', (int) $arg),
            'pkg' => $this->card($conversation, $lang, 'pkg', (int) $arg),
            'buy' => $this->buy($conversation, $lang, 'plan', (int) $arg),
            'buypkg' => $this->buy($conversation, $lang, 'pkg', (int) $arg),
            'gifts' => $this->gifts($conversation, $lang, max(1, (int) $arg)),
            'gift' => $this->giftLink($conversation, $lang, ...self::ref((string) $arg)),
            'confirm' => $this->confirmName($conversation, $state, $lang),
            'rename' => $this->askName($conversation, $lang, self::itemRef($state)),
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
        $this->remember($conversation, ['step' => null]); // as the menu: the wait for her name is over
        $this->buttons($conversation, self::t('welcome', 'ar', ['club' => $tenant->name]), [['a:lang:ar', 'عربي'], ['a:lang:en', 'English'], ['a:lang:ur', 'اردو']]);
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

    /* ---------- the catalogue: the website's groups, then a group's items, then an item ---------- */

    /** The website's groups that have something on sale; with only one, its items straight away. */
    private function groups(Conversation $conversation, string $lang): void
    {
        $groups = SiteCatalogue::sellable();
        if ($groups === []) {
            $this->text($conversation, self::t('no_plans', $lang));

            return;
        }
        if (count($groups) === 1 && self::giftable() === []) {
            $this->group($conversation, $lang, $groups[0]['key'], 1);

            return;
        }
        $rows = SiteLanguage::in($lang, fn () => array_map(function (array $g) use ($lang) {
            $lowest = $g['items']->reduce(fn (?string $min, $item) => $min === null || Money::cmp($item->price, $min) < 0 ? Money::normalize($item->price) : $min);

            return ['a:cat:'.$g['key'], SiteLanguage::word($g['title']), self::t('from', $lang, ['amount' => $lowest.' '.self::currency($lang)])];
        }, $groups));
        // Gifting (owner's request, 2026-12-15): the website's gift page for what the club offers as a gift.
        if (self::giftable() !== [] && count($rows) < self::LIST_ROWS) {
            $rows[] = ['a:gifts', self::t('gift_row', $lang), self::t('gift_row_d', $lang)];
        }
        $this->list($conversation, self::t('choose_group', $lang), self::t('groups_button', $lang), $rows);
    }

    /** A group's items: up to three as buttons, more as a list of ten rows (nine and «المزيد» while more remain). */
    private function group(Conversation $conversation, string $lang, string $key, int $page): void
    {
        $group = collect(SiteCatalogue::sellable())->firstWhere('key', $key);
        if (! $group) {
            $this->groups($conversation, $lang);

            return;
        }
        /** @var Collection<int, MembershipPlan|PtPackage> $items */
        $items = $group['items'];
        $rows = SiteLanguage::in($lang, fn () => $items->map(fn ($item) => $item instanceof MembershipPlan
            ? ['a:plan:'.$item->id, SiteLanguage::pick($item->name, $item->name_en), self::amount($item->price, $lang).' · '.$item->siteDurationLabel()]
            : ['a:pkg:'.$item->id, SiteLanguage::pick($item->name, $item->name_en), self::amount($item->price, $lang).' · '.self::packageSummary($item, $lang)])->values()->all());
        $title = SiteLanguage::in($lang, fn () => '*'.SiteLanguage::word($group['title']).'*');

        // Three items or fewer: buttons, with each one's price in the message; more only fit a list.
        if (count($rows) <= 3) {
            $lines = array_map(fn ($r) => '• '.$r[1].' — '.$r[2], $rows);
            $this->buttons($conversation, $title."\n".self::t('choose_plan', $lang)."\n\n".implode("\n", $lines), array_map(fn ($r) => [$r[0], $r[1]], $rows));

            return;
        }
        $per = self::LIST_ROWS - 1;
        $page = max(1, min($page, (int) ceil(max(1, count($rows) - 1) / $per)));
        $rest = array_slice($rows, ($page - 1) * $per);
        $shown = count($rest) <= self::LIST_ROWS ? $rest : [...array_slice($rest, 0, $per), ['a:cat:'.$key.':'.($page + 1), self::t('more', $lang), self::t('more_d', $lang)]];
        $this->list($conversation, $title."\n".self::t('choose_plan', $lang), self::t('plans_button', $lang), $shown);
    }

    /** An item's card: name, price, length or sessions, what it includes; «اشتركي الآن», another one, the menu. */
    private function card(Conversation $conversation, string $lang, string $kind, int $id): void
    {
        $item = $this->item($kind, $id);
        if (! $item) {
            $this->groups($conversation, $lang);

            return;
        }
        $body = SiteLanguage::in($lang, function () use ($item, $lang) {
            $lines = ['*'.SiteLanguage::pick($item->name, $item->name_en).'*'];
            if ($item instanceof MembershipPlan) {
                $lines[] = self::amount($item->price, $lang).' · '.$item->siteDurationLabel();
            } else {
                $lines[] = self::amount($item->price, $lang);
                foreach (self::packageFacts($item, $lang) as $fact) {
                    $lines[] = '• '.$fact;
                }
            }
            if (filled($description = SiteLanguage::pick($item->description, $item->description_en))) {
                $lines[] = $description;
            }
            foreach ((array) (SiteLanguage::pickList($item->features, $item->features_en) ?? []) as $feature) {
                if (filled($feature)) {
                    $lines[] = '✓ '.$feature;
                }
            }
            if ($item instanceof MembershipPlan) {
                if (! Money::isZero((string) $item->signup_fee)) {
                    $lines[] = self::t('signup_fee', $lang).' '.self::amount($item->signup_fee, $lang);
                }
                if ($item->offer_starts_on && $item->offer_ends_on) {
                    $lines[] = self::t('offer_between', $lang, ['from' => $item->offer_starts_on->format('Y-m-d'), 'to' => $item->offer_ends_on->format('Y-m-d')]);
                } elseif ($item->offer_ends_on) {
                    $lines[] = self::t('offer_until', $lang, ['date' => $item->offer_ends_on->format('Y-m-d')]);
                }
            } elseif ($item->whatsapp_group) {
                $lines[] = self::t('wa_group', $lang);
            }

            return implode("\n", $lines);
        });
        // «إهداء» in place of «باقة أخرى» on what the club offers as a gift (three buttons at most): the list she chose
        // from stays in the chat to tap again.
        $this->buttons($conversation, $body, [
            [($kind === 'plan' ? 'a:buy:' : 'a:buypkg:').$item->id, self::t('buy', $lang)],
            $item->giftable ? ['a:gift:'.$kind.':'.$item->id, self::t('gift', $lang)] : ['a:cat:'.self::groupOf($item), self::t('other_plan', $lang)],
            ['a:menu', self::t('back', $lang)],
        ]);
    }

    /* ---------- gifting: the website's gift page (GiftSiteController), in her language ---------- */

    /**
     * What the club offers as a gift, as the website lists it (SiteCatalogue::sellable, giftable only).
     *
     * @return list<MembershipPlan|PtPackage>
     */
    private static function giftable(): array
    {
        return collect(SiteCatalogue::sellable())->flatMap(fn (array $g) => $g['items']->filter(fn ($item) => (bool) $item->giftable)->all())->values()->all();
    }

    /** The giftable items: a list of ten rows (nine and «المزيد» while more remain). */
    private function gifts(Conversation $conversation, string $lang, int $page): void
    {
        $items = self::giftable();
        if ($items === []) {
            $this->text($conversation, self::t('no_gifts', $lang));

            return;
        }
        $rows = SiteLanguage::in($lang, fn () => array_map(fn ($item) => $item instanceof MembershipPlan
            ? ['a:gift:plan:'.$item->id, SiteLanguage::pick($item->name, $item->name_en), self::amount($item->price, $lang).' · '.$item->siteDurationLabel()]
            : ['a:gift:pkg:'.$item->id, SiteLanguage::pick($item->name, $item->name_en), self::amount($item->price, $lang).' · '.self::packageSummary($item, $lang)], $items));
        $per = self::LIST_ROWS - 1;
        $page = max(1, min($page, (int) ceil(max(1, count($rows) - 1) / $per)));
        $rest = array_slice($rows, ($page - 1) * $per);
        $shown = count($rest) <= self::LIST_ROWS ? $rest : [...array_slice($rest, 0, $per), ['a:gifts:'.($page + 1), self::t('more', $lang), self::t('more_d', $lang)]];
        $this->list($conversation, self::t('choose_gift', $lang), self::t('gifts_button', $lang), $shown);
    }

    /** «إهداء»: the item's gift page on the club's website, where she writes the recipient and pays. */
    private function giftLink(Conversation $conversation, string $lang, string $kind, int $id): void
    {
        $item = $this->item($kind, $id);
        if (! $item || ! $item->giftable) {
            $this->gifts($conversation, $lang, 1);

            return;
        }
        $slug = $this->tenants->require()->slug;
        $url = $item instanceof MembershipPlan
            ? route('site.gift.create', ['club' => $slug, 'plan' => $item->id])
            : route('site.gift.package.create', ['club' => $slug, 'package' => $item->id]);
        $body = self::t('gift_link', $lang, [
            'item' => SiteLanguage::in($lang, fn () => SiteLanguage::pick($item->name, $item->name_en)),
            'amount' => self::amount($item->price, $lang),
        ]);
        $this->link($conversation, $body, self::t('gift_now', $lang), self::inLanguage($url, $lang));
    }

    /* ---------- subscribing: her name (if she is new), then the payment page ---------- */

    /** «اشتركي الآن»: a member by her number goes to the payment page; anyone else is asked for her name first. */
    private function buy(Conversation $conversation, string $lang, string $kind, int $id): void
    {
        $item = $this->item($kind, $id);
        if (! $item) {
            $this->groups($conversation, $lang);

            return;
        }
        $member = $conversation->member ?? $this->conversations->matchMember($conversation->phone);
        if ($member) {
            $this->remember($conversation, ['step' => null, 'item' => $kind.':'.$item->id]);
            $this->sell($conversation, $lang, $member, $item);

            return;
        }
        if (! $this->signupOpen($conversation, $lang) || $this->numberKnown($conversation, $lang)) {
            return;
        }
        $this->askName($conversation, $lang, $kind.':'.$item->id);
    }

    private function askName(Conversation $conversation, string $lang, ?string $ref): void
    {
        $item = $ref ? $this->item(...self::ref($ref)) : null;
        if (! $item) {
            $this->groups($conversation, $lang);

            return;
        }
        $this->remember($conversation, ['step' => 'name', 'item' => $ref, 'name' => null, 'at' => now()->toIso8601String()]);
        $this->text($conversation, self::t('ask_name', $lang, ['item' => SiteLanguage::in($lang, fn () => SiteLanguage::pick($item->name, $item->name_en))]));
    }

    /** What she typed while asked for her name (or, at the confirmation, a corrected name). */
    private function takeName(Conversation $conversation, string $lang, string $text): void
    {
        $name = self::cleanName($text);
        if ($name === null) {
            $this->remember($conversation, ['step' => 'name', 'at' => now()->toIso8601String()]);
            $this->text($conversation, self::t('bad_name', $lang));

            return;
        }
        $this->remember($conversation, ['step' => 'confirm', 'name' => $name, 'at' => now()->toIso8601String()]);
        $this->buttons($conversation, self::t('confirm_name', $lang, ['name' => $name]), [
            ['a:confirm', self::t('confirm', $lang)],
            ['a:rename', self::t('rename', $lang)],
        ]);
    }

    /**
     * «تأكيد»: she is registered from the chat — her number is this chat's, source whatsapp, WhatsApp service messages
     * yes, marketing no (MemberService::create and its duplicate-number rule) — with a note the reception sees, then
     * sent the payment page. A second tap (she is a member by then) sends the same page again.
     *
     * @param  array<string, mixed>  $state
     */
    private function confirmName(Conversation $conversation, array $state, string $lang): void
    {
        $ref = self::itemRef($state);
        $item = $ref ? $this->item(...self::ref($ref)) : null;
        $member = $conversation->member ?? $this->conversations->matchMember($conversation->phone);
        if (! $item) {
            $this->groups($conversation, $lang);

            return;
        }
        if ($member) {
            $this->remember($conversation, ['step' => null]);
            $this->sell($conversation, $lang, $member, $item);

            return;
        }
        $name = self::waiting($state) === 'confirm' ? self::cleanName((string) ($state['name'] ?? '')) : null;
        if ($name === null) {
            $this->askName($conversation, $lang, $ref);

            return;
        }
        $this->remember($conversation, ['step' => null]);
        if (! $this->signupOpen($conversation, $lang) || $this->numberKnown($conversation, $lang)) {
            return;
        }

        $itemName = $item->name;
        try {
            $member = DB::transaction(function () use ($conversation, $name, $lang, $itemName) {
                $member = app(MemberService::class)->create([
                    'full_name' => $name,
                    'phone' => $conversation->phone,
                    'source' => 'whatsapp',
                    'whatsapp_opt_in' => true,
                    'marketing_opt_in' => false,
                    'message_language' => $lang,
                ]);
                $conversation->forceFill(['member_id' => $member->id])->save();
                // The reception sees who she is and that nothing is paid yet (as a website sign-up paying at the desk).
                MemberNote::create([
                    'member_id' => $member->id, 'channel' => 'note', 'direction' => 'internal', 'follow_up_on' => today(),
                    'body' => 'سجّلت عبر واتساب — بانتظار الدفع. اختارت «'.$itemName.'» وأُرسل لها رابط الدفع من المحادثة؛ يتفعّل تلقائيًا عند الدفع.',
                ]);

                return $member;
            });
        } catch (BusinessRuleException $e) {
            $this->cannot($conversation, $lang, $e->getMessage());

            return;
        }
        $conversation->setRelation('member', $member);
        $this->sell($conversation, $lang, $member, $item);
    }

    private function sell(Conversation $conversation, string $lang, Member $member, MembershipPlan|PtPackage $item): void
    {
        if (! app(OnlinePaymentService::class)->available()) {
            $this->offline($conversation, $lang);

            return;
        }
        $item instanceof MembershipPlan ? $this->checkout($conversation, $lang, $member, $item) : $this->packageCheckout($conversation, $lang, $member, $item);
    }

    /**
     * A plan's payment page (MembershipCheckouts): nothing is sold until it is paid. Her open page for the same plan is
     * sent again rather than replaced — one Paymob may still take money on, or this chat's own from the last day — so a
     * second tap makes no second invoice.
     */
    private function checkout(Conversation $conversation, string $lang, Member $member, MembershipPlan $plan): void
    {
        $renewal = Membership::where('member_id', $member->id)->whereNot('status', Membership::CANCELLED)->exists();
        $kind = $renewal ? Membership::KIND_RENEWAL : Membership::KIND_NEW;
        $open = MembershipCheckouts::openFor($member);
        $reuse = $open && $open->membership_plan_id === $plan->id && $open->token && $open->invoice
            && (MembershipCheckouts::mayTakeMoney($open)
                || ($open->channel === 'whatsapp' && $open->kind === $kind && $open->created_at?->gt(now()->subHours(self::REUSE_HOURS))));
        if ($reuse) {
            $checkout = $open;
        } else {
            try {
                $checkout = app(MembershipCheckouts::class)->open($member, $plan, $kind, 'whatsapp');
            } catch (BusinessRuleException $e) {
                $this->cannot($conversation, $lang, $e->getMessage());

                return;
            }
        }
        if ($checkout->status !== MembershipCheckout::OPEN || ! $checkout->token || ! $checkout->invoice) {
            $this->menu($conversation, $lang);

            return;
        }
        $url = route('site.checkout.show', ['club' => $this->tenants->require()->slug, 'token' => $checkout->token]);
        $this->payLink($conversation, $lang, $member, $plan, $checkout->invoice->total, $url, $renewal);
    }

    /**
     * A training or nutrition package: an invoice with the package pending on it (PtService::sell), paid on the club
     * website's payment page; ActivatePaidItems activates it once paid in full, nothing before. Her unpaid invoice for
     * the same package is sent again, never a second one.
     */
    private function packageCheckout(Conversation $conversation, string $lang, Member $member, PtPackage $package): void
    {
        $waiting = PtSubscription::with('invoice')->where('member_id', $member->id)->where('pt_package_id', $package->id)
            ->where('status', PtSubscription::PENDING)->whereNotNull('invoice_id')->latest('id')->first();
        $invoice = $waiting?->invoice?->isOpen() ? $waiting->invoice : null;
        if (! $invoice) {
            try {
                $invoice = Invoice::findOrFail(app(PtService::class)->sell($member, $package, null, $member->branch_id)->invoice_id);
            } catch (BusinessRuleException $e) {
                $this->cannot($conversation, $lang, $e->getMessage());

                return;
            }
        }
        if (! $invoice->isOpen() || Money::isZero($invoice->balance())) {
            $this->menu($conversation, $lang);

            return;
        }
        $url = route('site.pay.show', ['club' => $this->tenants->require()->slug, 'token' => $invoice->public_token]);
        $this->payLink($conversation, $lang, $member, $package, $invoice->balance(), $url, false);
    }

    private function payLink(Conversation $conversation, string $lang, Member $member, MembershipPlan|PtPackage $item, string $amount, string $url, bool $renewal): void
    {
        $body = self::t('pay', $lang, [
            'name' => explode(' ', trim((string) $member->full_name))[0],
            'plan' => SiteLanguage::in($lang, fn () => SiteLanguage::pick($item->name, $item->name_en)),
            'amount' => self::amount($amount, $lang),
        ]).($renewal ? "\n".self::t('renews', $lang) : '');
        $this->link($conversation, $body, self::t('pay_button', $lang), self::inLanguage($url, $lang));
    }

    /** Sign-up from the chat needs the club's sign-up open and online payment working; else the team takes the chat. */
    private function signupOpen(Conversation $conversation, string $lang): bool
    {
        if ($this->tenants->require()->setting('member_signup_enabled', true) && app(OnlinePaymentService::class)->available()) {
            return true;
        }
        $this->offline($conversation, $lang);

        return false;
    }

    /**
     * A number that is not one member's (several share it, or a deleted member's file has it) is not registered again
     * (MemberService's duplicate-number rule): the team sorts it out.
     */
    private function numberKnown(Conversation $conversation, string $lang): bool
    {
        if (! Member::withTrashed()->whereIn('phone', Conversations::variants($conversation->phone))->exists()) {
            return false;
        }
        $this->remember($conversation, ['step' => null]);
        $this->text($conversation, self::t('known', $lang));
        $this->waitForTeam($conversation);

        return true;
    }

    private function offline(Conversation $conversation, string $lang): void
    {
        $this->remember($conversation, ['step' => null]);
        $this->text($conversation, self::t('offline', $lang));
        $this->waitForTeam($conversation);
    }

    private function cannot(Conversation $conversation, string $lang, string $why): void
    {
        $this->remember($conversation, ['step' => null]);
        $this->text($conversation, self::t('cannot', $lang, ['why' => $why]));
        $this->waitForTeam($conversation);
    }

    /** The chat a sign-up link was sent from (before 2026-12-11), while its token lasts (the current club's chats only). */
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

    /* ---------- the club's details and the team ---------- */

    private function schedule(Conversation $conversation, string $lang): void
    {
        $sessions = ClassSession::with(['program:id,name,name_en'])->where('status', ClassSession::SCHEDULED)
            ->whereHas('program', fn ($q) => $q->where('is_public', true)->where('is_active', true))
            ->whereBetween('starts_at', [now(), now()->addDays(3)->endOfDay()])->orderBy('starts_at')->limit(12)->get();
        $lines = $sessions->isEmpty() ? [self::t('no_classes', $lang)] : [self::t('schedule_title', $lang), ...$sessions->map(fn (ClassSession $s) => '• '
            .SiteLanguage::in($lang, fn () => $s->starts_at->locale($lang)->translatedFormat('l')).' '.$s->starts_at->format('H:i').' — '
            .SiteLanguage::in($lang, fn () => SiteLanguage::pick($s->program?->name, $s->program?->name_en)))->all()];
        $url = self::inLanguage(route('site.schedule', ['club' => $this->tenants->require()->slug]), $lang);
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
        $this->waitForTeam($conversation);
    }

    /** The assistant steps back and the chat waits in the inbox, unread again so it is seen. */
    private function waitForTeam(Conversation $conversation): void
    {
        self::pause($conversation);
        $conversation->forceFill(['unread_count' => max(1, (int) $conversation->unread_count), 'status' => Conversation::OPEN])->save();
    }

    /* ---------- helpers ---------- */

    /** A website address in her language: /en/…, /ur/… (SiteLanguage::path); Arabic as it is. */
    private static function inLanguage(string $url, string $lang): string
    {
        $parts = parse_url($url);
        $path = SiteLanguage::path($parts['path'] ?? '/', $lang);

        return (isset($parts['scheme'], $parts['host']) ? $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '') : '')
            .$path.(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    /** A plan or package still on sale (as the website lists it), by kind ('plan' | 'pkg') and id. */
    private function item(string $kind, int $id): MembershipPlan|PtPackage|null
    {
        return match ($kind) {
            'plan' => MembershipPlan::public()->find($id),
            'pkg' => PtPackage::where('is_active', true)->where('is_public', true)->find($id),
            default => null,
        };
    }

    /** @return array{0: string, 1: int} kind and id from «plan:5» / «pkg:3» */
    private static function ref(string $ref): array
    {
        [$kind, $id] = array_pad(explode(':', $ref, 2), 2, '0');

        return [$kind, (int) $id];
    }

    /** @return array{0: string, 1: int} a group's key and page from «regular» / «training:2» */
    private static function page(string $arg): array
    {
        [$key, $page] = array_pad(explode(':', $arg, 2), 2, '1');

        return [$key, max(1, (int) $page)];
    }

    private static function groupOf(MembershipPlan|PtPackage $item): string
    {
        return $item instanceof PtPackage
            ? SiteCatalogue::packageGroup($item)
            : (isset(MembershipPlan::CATEGORIES[$item->category]) ? $item->category : 'regular');
    }

    /**
     * The step the assistant waits in ('name' or 'confirm'), while it is fresh, or null.
     *
     * @param  array<string, mixed>  $state
     */
    private static function waiting(array $state): ?string
    {
        $step = $state['step'] ?? null;
        if (! in_array($step, ['name', 'confirm'], true) || ! isset($state['at'])) {
            return null;
        }
        if (self::itemRef($state) === null) {
            return null;
        }

        return CarbonImmutable::parse($state['at'])->gt(now()->subMinutes(self::STEP_MINUTES)) ? $step : null;
    }

    /**
     * What she is buying («plan:5» / «pkg:3»): a chat asked for her name before 2026-12-11 kept only the plan's id.
     *
     * @param  array<string, mixed>  $state
     */
    private static function itemRef(array $state): ?string
    {
        if (filled($state['item'] ?? null)) {
            return (string) $state['item'];
        }

        return filled($state['plan'] ?? null) ? 'plan:'.(int) $state['plan'] : null;
    }

    /**
     * A full name as she typed it, spaces tidied: 2 to 80 characters, Arabic or Latin letters and single spaces only
     * (Arabic diacritics allowed). Null when it is not one.
     */
    public static function cleanName(string $text): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $text));
        $length = mb_strlen($name);
        if ($length < 2 || $length > 80) {
            return null;
        }
        $letter = '[\x{0620}-\x{064A}\x{064B}-\x{065F}\x{0670}\x{0671}-\x{06D3}\x{06FA}-\x{06FC}A-Za-z]';

        return preg_match('/^'.$letter.'+(?: '.$letter.'+)*$/u', $name) === 1 && preg_match('/[\x{0620}-\x{064A}\x{0671}-\x{06D3}A-Za-z].*[\x{0620}-\x{064A}\x{0671}-\x{06D3}A-Za-z]/u', $name) === 1
            ? $name : null;
    }

    private static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text); // diacritics, tatweel
        // Urdu letters as their Arabic ones: «السلام علیکم» is «السلام عليكم».
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ی' => 'ي', 'ک' => 'ك', 'ہ' => 'ه', 'ۃ' => 'ه', 'ے' => 'ي']);
        $text = (string) preg_replace('/[\p{P}\p{S}\x{200B}-\x{200F}\x{FE0F}]+/u', ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** A package's facts, as its website card has them: sessions, minutes, length. @return list<string> */
    private static function packageFacts(PtPackage $p, string $lang): array
    {
        $nutrition = SiteCatalogue::packageGroup($p) === 'nutrition';
        $sessions = (int) $p->sessions_count;
        $duration = SiteCatalogue::packageDuration($p);

        return array_values(array_filter([
            $sessions > 0 ? ($nutrition ? self::t('follow_ups', $lang).' ' : '').self::sessions($sessions, $lang) : self::t('no_sessions', $lang),
            ! $nutrition && $sessions > 0 && (int) $p->session_minutes > 0 ? self::t('minutes', $lang, ['count' => (string) (int) $p->session_minutes]) : null,
            $duration ? ($nutrition ? self::t('follow_length', $lang) : self::t('validity', $lang)).' '.$duration : null,
        ]));
    }

    /** A package's row under its name: its sessions and length, in short. */
    private static function packageSummary(PtPackage $p, string $lang): string
    {
        $sessions = (int) $p->sessions_count;

        return implode(' · ', array_filter([$sessions > 0 ? self::sessions($sessions, $lang) : null, SiteCatalogue::packageDuration($p)])) ?: self::t('no_sessions', $lang);
    }

    /** «جلسة واحدة»، «جلستان»، «3 جلسات»، «12 جلسة» — "1 session", "8 sessions" (as the website's cards). */
    private static function sessions(int $n, string $lang): string
    {
        if ($lang === 'en') {
            return $n === 1 ? '1 session' : $n.' sessions';
        }
        if ($lang === 'ur') {
            return $n.' سیشن';
        }

        return match (true) {
            $n === 1 => 'جلسة واحدة',
            $n === 2 => 'جلستان',
            $n <= 10 => $n.' جلسات',
            default => $n.' جلسة',
        };
    }

    /** An amount as the system writes it: three decimals and the currency. */
    private static function amount(string|int|float|null $value, string $lang): string
    {
        return Money::normalize($value ?? 0).' '.self::currency($lang);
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
            'action' => ['buttons' => array_map(fn ($b) => ['type' => 'reply', 'reply' => ['id' => $b[0], 'title' => self::fit($b[1], 20)]], array_slice($buttons, 0, 3))],
        ], $body."\n".implode(' | ', array_column($buttons, 1)));
    }

    /** @param list<array{0: string, 1: string, 2: ?string}> $rows id, title, description (up to 10) */
    private function list(Conversation $conversation, string $body, string $button, array $rows): void
    {
        $this->whatsapp->replyInteractive($conversation, [
            'type' => 'list',
            'body' => ['text' => Str::limit($body, 1024, '')],
            'action' => ['button' => self::fit($button, 20), 'sections' => [['title' => self::fit($button, 24), 'rows' => array_map(fn ($r) => array_filter([
                // A title cut to fit keeps all of it in the row's description.
                'id' => $r[0], 'title' => self::fit($r[1], 24),
                'description' => ($d = implode(' — ', array_filter([mb_strlen($r[1]) > 24 ? $r[1] : null, $r[2] ?? null], fn ($v) => filled($v)))) !== '' ? Str::limit($d, 72, '') : null,
            ], fn ($v) => $v !== null), array_slice($rows, 0, self::LIST_ROWS))]]],
        ], $body."\n".implode("\n", array_map(fn ($r) => '• '.$r[1], $rows)));
    }

    private function link(Conversation $conversation, string $body, string $label, string $url): void
    {
        $this->whatsapp->replyInteractive($conversation, [
            'type' => 'cta_url',
            'body' => ['text' => Str::limit($body, 1024, '')],
            'action' => ['name' => 'cta_url', 'parameters' => ['display_text' => self::fit($label, 20), 'url' => $url]],
        ], $body."\n🔗 ".$label.': '.$url);
    }

    /** A title within WhatsApp's limit, cut at a word where it can be («اشتراكات اللياقة والأجهزة» → «اشتراكات اللياقة»). */
    private static function fit(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space >= (int) ($max / 2) ? mb_substr($cut, 0, $space) : $cut);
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
        return $lang === 'ar' ? 'ر.ع' : 'OMR';
    }
}
