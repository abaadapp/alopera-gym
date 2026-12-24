<?php

namespace App\Modules\Messaging\Services;

use App\Core\Support\ArabicCount;
use App\Modules\Messaging\Models\MessageTemplate;

/**
 * The events the system can announce over WhatsApp, the values each one can
 * fill into a template, and Arabic starter text a club can submit to Meta for
 * approval. A template is only sent once its status is `approved`.
 */
final class TemplateCatalog
{
    /**
     * Each event's template: its name in WhatsApp Manager is alopera_<key> and its language Arabic unless `name` and
     * `language` say otherwise (one Meta name in two languages is two rows here, one per key).
     *
     * The texts were made ready for Meta on 2026-12-10 (owner's request): the Arabic written to a woman (members and staff
     * are women), «اشتراك» for a subscription, no text ending with a value (Meta refuses that), and a count of days sent
     * worded («3 أيام», countValue). Each changed text keeps the one before it in `previous_bodies`, so only a draft
     * still holding it takes the new one; a text the club edited, or one pending or approved at Meta, is never touched.
     *
     * @var array<string, array{label: string, category: string, variables: list<string>, body: string, name?: string, language?: string, refresh_draft?: bool, previous_bodies?: list<string>, header?: string}>
     */
    public const EVENTS = [
        'member_welcome' => [
            'label' => 'الترحيب بمشتركة جديدة',
            'category' => 'utility',
            'variables' => ['member_name', 'club_name', 'member_no'],
            // A notice of the account made, not a greeting: Meta refused the warmer text as marketing (2026-12-05).
            'body' => 'تم تسجيلكِ بنجاح يا {{1}} في {{2}}. رقمكِ في النادي {{3}}، ستحتاجينه عند الاستقبال وعند حجز الحصص.',
            'refresh_draft' => true,
            // Meta refuses a text ending with a value (MetaTemplates::check): the earlier default did.
            'previous_bodies' => ['أهلًا {{1}}، يسعدنا انضمامك إلى {{2}}. رقم عضويتك: {{3}}.', 'تم تسجيل عضويتك يا {{1}} في {{2}} بنجاح. رقم عضويتك هو {{3}}، يُطلب منك عند الاستقبال وعند حجز الحصص.'],
        ],
        'invoice_issued' => [
            'label' => 'إرسال الفاتورة ورابطها',
            'category' => 'utility',
            'variables' => ['member_name', 'invoice_number', 'amount', 'payment_link'],
            'body' => "مرحبًا {{1}}، تم إصدار الفاتورة رقم {{2}} بمبلغ {{3}}. تفاصيل الفاتورة والدفع: {{4}}\nشكرًا لكِ.",
            'refresh_draft' => true,
            'previous_bodies' => ['مرحبًا {{1}}، تم إصدار الفاتورة رقم {{2}} بمبلغ {{3}}. تفاصيل الفاتورة والدفع: {{4}}'],
        ],
        // The same message when the invoice carries a membership (alone, or with other lines: the invoice catalogue,
        // owner's decision 2026-11-21), saying it starts only once the invoice is paid in full. Sent in place of
        // invoice_issued only once Meta approved it; until then invoice_issued is, once per invoice either way.
        // One Meta template, alopera_invoice_issued_membership, in the two languages a member may prefer (Member::
        // message_language): Arabic here, English below, the same four values in the same order.
        'invoice_issued_membership' => [
            'label' => 'إرسال الفاتورة ورابطها (فيها اشتراك) — العربية',
            'category' => 'utility',
            'name' => 'alopera_invoice_issued_membership',
            'language' => 'ar',
            'variables' => ['member_name', 'invoice_number', 'amount', 'payment_link'],
            'body' => "مرحبًا {{1}}، تم إصدار الفاتورة رقم {{2}} بمبلغ {{3}}. الاشتراك فيها يتفعّل بعد سداد الفاتورة كاملة. تفاصيل الفاتورة والدفع: {{4}}\nشكرًا لكِ.",
            'refresh_draft' => true,
            'previous_bodies' => ['مرحبًا {{1}}، تم إصدار الفاتورة رقم {{2}} بمبلغ {{3}}. الاشتراك فيها يتفعّل بعد سداد الفاتورة كاملة. تفاصيل الفاتورة والدفع: {{4}}'],
        ],
        'invoice_issued_membership_en' => [
            'label' => 'إرسال الفاتورة ورابطها (فيها اشتراك) — الإنجليزية',
            'category' => 'utility',
            'name' => 'alopera_invoice_issued_membership',
            'language' => 'en',
            'variables' => ['member_name', 'invoice_number', 'amount', 'payment_link'],
            'body' => "Hello {{1}}, invoice {{2}} for {{3}} has been issued. The membership on it starts once the invoice is paid in full. Invoice details and payment: {{4}}\nThank you.",
            'refresh_draft' => true,
            'previous_bodies' => ['Hello {{1}}, invoice {{2}} for {{3}} has been issued. The membership on it starts once the invoice is paid in full. Invoice details and payment: {{4}}'],
        ],
        'payment_received' => [
            'label' => 'تأكيد استلام الدفعة والإيصال',
            'category' => 'utility',
            'variables' => ['member_name', 'amount', 'receipt_number', 'invoice_link'],
            'body' => "مرحبًا {{1}}، استلمنا دفعتكِ بمبلغ {{2}}، ورقم الإيصال {{3}}. الفاتورة والإيصال على الرابط: {{4}}\nشكرًا لكِ.",
            'refresh_draft' => true,
            'previous_bodies' => ['شكرًا {{1}}، استلمنا دفعتك بمبلغ {{2}}. رقم الإيصال: {{3}}. الفاتورة والإيصال: {{4}}'],
        ],
        // The paid invoice itself, as a PDF in the message's header (owner's decision, 2026-12-01): sent in place of
        // payment_received when a payment settles an invoice in full and Meta approved this template.
        'invoice_paid' => [
            'label' => 'الفاتورة بعد الدفع (مرفق PDF)',
            'category' => 'utility',
            'header' => 'document',
            'variables' => ['member_name', 'invoice_number', 'amount'],
            'body' => 'شكرًا لكِ يا {{1}}، تم استلام دفعتكِ بمبلغ {{3}} بنجاح. فاتورتكِ رقم {{2}} مرفقة بهذه الرسالة.',
            'refresh_draft' => true,
            'previous_bodies' => ['شكرًا {{1}}، تم استلام دفعتك بمبلغ {{3}} بنجاح. مرفق فاتورتك رقم {{2}} في هذه الرسالة.'],
        ],
        // A payment link made on the payment-links page, sent from the club's number (owner's decision, 2026-12-01).
        'payment_link' => [
            'label' => 'إرسال رابط دفع',
            'category' => 'utility',
            'variables' => ['member_name', 'item', 'amount', 'payment_link'],
            'body' => "مرحبًا {{1}}، هذا رابط الدفع لـ«{{2}}» بمبلغ {{3}}. للدفع الآمن: {{4}}\nشكرًا لكِ.",
            'refresh_draft' => true,
            'previous_bodies' => ['مرحبًا {{1}}، هذا رابط الدفع لـ«{{2}}» بمبلغ {{3}}. للدفع الآمن: {{4}} شكرًا لك.'],
        ],
        'transfer_received' => [
            'label' => 'استلام إشعار تحويل بنكي (بانتظار التأكيد)',
            'category' => 'utility',
            'variables' => ['member_name', 'amount'],
            'body' => 'مرحبًا {{1}}، استلمنا إشعار تحويلكِ بمبلغ {{2}}، وسنؤكده فور مطابقته ونرسل لكِ تأكيد الدفع.',
            'refresh_draft' => true,
            'previous_bodies' => ['مرحبًا {{1}}، استلمنا إشعار تحويلك بمبلغ {{2}}، وسيتم تأكيده وتفعيل اشتراكك فور مطابقته.'],
        ],
        'payment_failed' => [
            'label' => 'تعذّر الدفع الإلكتروني',
            'category' => 'utility',
            'variables' => ['member_name', 'amount', 'payment_link'],
            'body' => "مرحبًا {{1}}، لم تكتمل عملية الدفع بمبلغ {{2}}. يمكنكِ المحاولة مجددًا من الرابط: {{3}}\nشكرًا لكِ.",
            'refresh_draft' => true,
            // Meta refuses a text ending with a value (MetaTemplates::check): the earlier default did.
            'previous_bodies' => ['مرحبًا {{1}}، لم تكتمل عملية الدفع بمبلغ {{2}}. يمكنك المحاولة مجددًا من هنا: {{3}}', "مرحبًا {{1}}، لم تكتمل عملية الدفع بمبلغ {{2}}. يمكنك المحاولة مجددًا من الرابط: {{3}}\nشكرًا لك."],
        ],
        'membership_activated' => [
            'label' => 'تأكيد الاشتراك',
            'category' => 'utility',
            'variables' => ['member_name', 'plan_name', 'starts_on', 'ends_on'],
            'body' => 'تم تفعيل اشتراككِ يا {{1}} في باقة {{2}} من {{3}} حتى {{4}}. نراكِ قريبًا 💪',
            'refresh_draft' => true,
            'previous_bodies' => ['تم تفعيل اشتراكك يا {{1}} في باقة {{2}} من {{3}} حتى {{4}}. نراك قريبًا 💪'],
        ],
        'membership_paid_after_end' => [
            'label' => 'دفعة عن اشتراك انتهت مدته',
            'category' => 'utility',
            'variables' => ['member_name', 'plan_name', 'starts_on', 'ends_on'],
            'body' => 'شكرًا لكِ يا {{1}}، استلمنا دفعتكِ عن اشتراككِ السابق في باقة {{2}} للفترة من {{3}} حتى {{4}}. هذه الفترة انتهت، ولا يجعل الدفعُ الاشتراكَ نشطًا. لاشتراك جديد تواصلي مع النادي.',
            'refresh_draft' => true,
            'previous_bodies' => ['شكرًا {{1}}، استلمنا دفعتك عن اشتراكك السابق في باقة {{2}} للفترة من {{3}} حتى {{4}}. هذه الفترة انتهت، ولا يجعل الدفع الاشتراك نشطًا. لاشتراك جديد تواصل مع النادي.'],
        ],
        'membership_renewed' => [
            'label' => 'تأكيد التجديد',
            'category' => 'utility',
            'variables' => ['member_name', 'plan_name', 'ends_on'],
            'body' => 'تم تجديد اشتراككِ يا {{1}} في باقة {{2}} حتى {{3}}. شكرًا لثقتكِ بنا.',
            'refresh_draft' => true,
            'previous_bodies' => ['تم تجديد اشتراكك يا {{1}} في باقة {{2}} حتى {{3}}. شكرًا لثقتك بنا.'],
        ],
        'membership_expiring' => [
            'label' => 'تذكير قبل انتهاء الاشتراك',
            'category' => 'utility',
            'variables' => ['member_name', 'plan_name', 'ends_on', 'days_left', 'renew_link'],
            'body' => "تذكير يا {{1}}: اشتراككِ في {{2}} ينتهي بتاريخ {{3}} (بعد {{4}}). للتجديد: {{5}}\nشكرًا لكِ.",
            'refresh_draft' => true,
            'previous_bodies' => ['تذكير يا {{1}}: اشتراكك في {{2}} ينتهي بتاريخ {{3}} (بعد {{4}} يوم). للتجديد: {{5}}'],
        ],
        'membership_expires_today' => [
            'label' => 'تنبيه يوم انتهاء الاشتراك',
            'category' => 'utility',
            'variables' => ['member_name', 'plan_name', 'ends_on', 'renew_link'],
            'body' => "تذكير يا {{1}}: اليوم آخر يوم في اشتراككِ في {{2}} ({{3}}). لتجديد اشتراككِ: {{4}}\nشكرًا لكِ.",
            'refresh_draft' => true,
            // Meta refuses a text ending with a value (MetaTemplates::check): the earlier default did.
            'previous_bodies' => ['تذكير يا {{1}}: اليوم آخر يوم في اشتراكك في {{2}} ({{3}}). جدد اشتراكك من هنا: {{4}}', "تذكير يا {{1}}: اليوم آخر يوم في اشتراكك في {{2}} ({{3}}). لتجديد اشتراكك: {{4}}\nشكرًا لك."],
        ],
        'membership_expired' => [
            'label' => 'انتهاء الاشتراك',
            'category' => 'utility',
            'variables' => ['member_name', 'renew_link'],
            'body' => "نُعلمكِ يا {{1}} أن اشتراككِ قد انتهى. لتجديده: {{2}}\nشكرًا لكِ.",
            'refresh_draft' => true,
            // Meta refuses a text ending with a value (MetaTemplates::check): the earlier default did.
            'previous_bodies' => ['انتهى اشتراكك يا {{1}}. اشتقنا لك! جدد اشتراكك من هنا: {{2}}', "انتهى اشتراكك يا {{1}}، واشتقنا لك! يمكنك تجديد اشتراكك من الرابط: {{2}}\nنسعد بعودتك."],
        ],
        'membership_followup' => [
            'label' => 'متابعة بعد انتهاء الاشتراك',
            'category' => 'marketing',
            'variables' => ['member_name', 'club_name', 'renew_link'],
            'body' => "اشتقنا لكِ يا {{1}} في {{2}}. عودي إلى تمارينكِ وجدّدي اشتراككِ من هنا: {{3}}\nبانتظاركِ!",
            'refresh_draft' => true,
            // Meta refuses a text ending with a value (MetaTemplates::check): the earlier default did.
            'previous_bodies' => ['اشتقنا لك يا {{1}} في {{2}}. عُد إلى تمارينك وجدد اشتراكك من هنا: {{3}}', "اشتقنا لك يا {{1}} في {{2}}. عُد إلى تمارينك وجدد اشتراكك من هنا: {{3}}\nبانتظارك!"],
        ],
        // A new offer, announced on its first day to the members who agreed to marketing messages (OfferAnnouncer,
        // owner's request 2026-12-24).
        'offer_started' => [
            'label' => 'إعلان عرض جديد',
            'category' => 'marketing',
            'variables' => ['member_name', 'club_name', 'plan_name', 'amount', 'starts_on', 'ends_on', 'offer_link'],
            'body' => "مرحبًا {{1}}، عرض جديد في {{2}} ✨\n\n{{3}} بسعر {{4}}\nالعرض من {{5}} إلى {{6}} فقط.\n\nاشتركي من هنا: {{7}}\n\nبانتظاركِ!",
            'refresh_draft' => true,
        ],
        'membership_frozen' => [
            'label' => 'تأكيد التجميد',
            'category' => 'utility',
            'variables' => ['member_name', 'plan_name'],
            'body' => 'تم تجميد اشتراككِ يا {{1}} في {{2}}. سيُمدَّد تاريخ الانتهاء بعدد أيام التجميد.',
            'refresh_draft' => true,
            'previous_bodies' => ['تم تجميد اشتراكك يا {{1}} في {{2}}. سيُمدَّد تاريخ الانتهاء بعدد أيام التجميد.'],
        ],
        'membership_resumed' => [
            'label' => 'تأكيد الاستئناف',
            'category' => 'utility',
            'variables' => ['member_name', 'ends_on'],
            'body' => 'تم استئناف اشتراككِ يا {{1}}، وتاريخ انتهائه الجديد {{2}}. نتمنى لكِ تمرينًا ممتعًا.',
            'refresh_draft' => true,
            // Meta refuses a text ending with a value (MetaTemplates::check): the earlier default did.
            'previous_bodies' => ['تم استئناف اشتراكك يا {{1}}. تاريخ الانتهاء الجديد: {{2}}.', 'تم استئناف اشتراكك يا {{1}}، وتاريخ انتهائه الجديد {{2}}. نتمنى لك تمرينًا ممتعًا.'],
        ],
        'booking_confirmed' => [
            'label' => 'تأكيد الحجز',
            'category' => 'utility',
            'variables' => ['member_name', 'class_name', 'date', 'time'],
            'body' => 'تم تأكيد حجزكِ يا {{1}} في حصة {{2}} يوم {{3}} الساعة {{4}}. نراكِ في الموعد.',
            'refresh_draft' => true,
            'previous_bodies' => ['تم تأكيد حجزك يا {{1}} في حصة {{2}} يوم {{3}} الساعة {{4}}.'],
        ],
        'class_reminder' => [
            'label' => 'تذكير بموعد الحصة المحجوزة',
            'category' => 'utility',
            'variables' => ['member_name', 'class_name', 'date', 'time'],
            'body' => 'تذكير يا {{1}}: موعد حصة {{2}} يوم {{3}} الساعة {{4}}. نراكِ قريبًا.',
            'refresh_draft' => true,
            'previous_bodies' => ['تذكير يا {{1}}: موعد حصة {{2}} يوم {{3}} الساعة {{4}}. نراك قريبًا.'],
        ],
        'booking_cancelled' => [
            'label' => 'إلغاء/تعديل الحجز',
            'category' => 'utility',
            'variables' => ['member_name', 'class_name', 'date', 'time', 'reason'],
            'body' => "مرحبًا {{1}}، تم إلغاء حجزكِ في حصة {{2}} يوم {{3}} الساعة {{4}}. السبب: {{5}}\nللاستفسار تواصلي مع النادي.",
            'refresh_draft' => true,
            'previous_bodies' => ['تم إلغاء حجزك في حصة {{2}} يوم {{3}} الساعة {{4}}. السبب: {{5}}'],
        ],
        'class_changed' => [
            'label' => 'تعديل موعد/مدرب الحصة',
            'category' => 'utility',
            'variables' => ['member_name', 'class_name', 'date', 'time', 'change'],
            'body' => "تنبيه يا {{1}}: تم تعديل حصة {{2}} يوم {{3}} الساعة {{4}}. التعديل: {{5}}\nللاستفسار تواصلي مع النادي.",
            'refresh_draft' => true,
            'previous_bodies' => ['تنبيه يا {{1}}: تم تعديل حصة {{2}} يوم {{3}} الساعة {{4}}. التعديل: {{5}}'],
        ],
        // A personal-training or nutrition package, and its sessions with a coach or a nutritionist (owner's request,
        // 2026-12-10): one text for both services, the session's kind and the coach's name being values. A package
        // without sessions or an end date says so in its value, never an empty one (Meta refuses that).
        'pt_package_activated' => [
            'label' => 'تفعيل باقة التدريب الشخصي أو التغذية',
            'category' => 'utility',
            'variables' => ['member_name', 'package_name', 'sessions', 'valid_until'],
            'body' => 'تم تفعيل باقتكِ يا {{1}}: {{2}}. عدد الجلسات: {{3}}، والصلاحية: {{4}}. لحجز مواعيدكِ تواصلي مع النادي.',
        ],
        'pt_session_booked' => [
            'label' => 'تأكيد موعد جلسة التدريب أو التغذية',
            'category' => 'utility',
            'variables' => ['member_name', 'session_kind', 'coach_name', 'date', 'time'],
            'body' => 'مرحبًا {{1}}، تم تأكيد موعد {{2}} مع {{3}} يوم {{4}} الساعة {{5}}. نرجو الحضور قبل الموعد بدقائق، ولتغيير الموعد تواصلي مع النادي.',
        ],
        'pt_session_reminder' => [
            'label' => 'تذكير بموعد جلسة التدريب أو التغذية',
            'category' => 'utility',
            'variables' => ['member_name', 'session_kind', 'coach_name', 'date', 'time'],
            'body' => 'تذكير يا {{1}}: موعد {{2}} مع {{3}} يوم {{4}} الساعة {{5}}. نراكِ في الموعد، ولتغييره تواصلي مع النادي.',
        ],
        'pt_session_cancelled' => [
            'label' => 'إلغاء موعد جلسة التدريب أو التغذية',
            'category' => 'utility',
            'variables' => ['member_name', 'session_kind', 'coach_name', 'date', 'time'],
            'body' => 'مرحبًا {{1}}، تم إلغاء موعد {{2}} مع {{3}} يوم {{4}} الساعة {{5}}. لا تُخصم الجلسة من باقتكِ، ولحجز موعد بديل تواصلي مع النادي.',
        ],
        // A website order whose staff marked it ready to collect (OrderService::advance).
        'order_ready' => [
            'label' => 'طلب المتجر جاهز للاستلام',
            'category' => 'utility',
            'variables' => ['member_name', 'order_number', 'pickup_note'],
            'body' => 'مرحبًا {{1}}، طلبكِ رقم {{2}} جاهز للاستلام. مكان الاستلام: {{3}}. نرجو ذكر رقم الطلب عند الاستلام.',
        ],
        'invoice_due_soon' => [
            'label' => 'تذكير بفاتورة يقترب موعد استحقاقها',
            'category' => 'utility',
            'variables' => ['member_name', 'invoice_number', 'amount', 'due_date', 'days', 'payment_link'],
            'body' => "مرحبًا {{1}}، نذكّركِ بأن الفاتورة رقم {{2}} بمبلغ {{3}} تستحق بتاريخ {{4}} (بعد {{5}}). للاطلاع والدفع: {{6}}\nشكرًا لكِ.",
            'refresh_draft' => true,
            // Meta refuses a text ending with a value (MetaTemplates::check): the earlier default did.
            'previous_bodies' => ['مرحبًا {{1}}، تذكير بأن الفاتورة رقم {{2}} بمبلغ {{3}} تستحق بتاريخ {{4}} (بعد {{5}} يوم). للدفع أو الاطلاع: {{6}}', "مرحبًا {{1}}، نذكّرك بأن الفاتورة رقم {{2}} بمبلغ {{3}} تستحق بتاريخ {{4}} (بعد {{5}} يوم). للاطلاع والدفع: {{6}}\nشكرًا لك."],
        ],
        'invoice_overdue' => [
            'label' => 'تذكير بفاتورة متأخرة',
            'category' => 'utility',
            'variables' => ['member_name', 'invoice_number', 'amount', 'due_date', 'days', 'payment_link'],
            'body' => "مرحبًا {{1}}، الفاتورة رقم {{2}} بمبلغ {{3}} كان استحقاقها {{4}} (متأخرة منذ {{5}}). نرجو السداد من الرابط: {{6}}\nشكرًا لكِ.",
            'refresh_draft' => true,
            'previous_bodies' => ['مرحبًا {{1}}، الفاتورة رقم {{2}} بمبلغ {{3}} كان استحقاقها {{4}} (متأخرة {{5}} يوم). نرجو السداد من هنا: {{6}} وشكرًا لك.'],
        ],
        'document_expiry' => [
            'label' => 'تنبيه انتهاء مستند (للموظفة المسؤولة عنه)',
            'category' => 'utility',
            'variables' => ['user_name', 'document_name', 'expiry_date', 'days_left'],
            'body' => 'مرحبًا {{1}}، المستند «{{2}}» ينتهي بتاريخ {{3}} (بعد {{4}}). نرجو أن تتابعي تجديده.',
            'refresh_draft' => true,
            'previous_bodies' => ['مرحبًا {{1}}، المستند «{{2}}» ينتهي بتاريخ {{3}} (متبقٍ {{4}} يوم). يرجى متابعة تجديده.'],
        ],
        // What the system tells the staff, to the owner's own number (owner's decision, 2026-12-01; OwnerAlerts).
        'owner_alert' => [
            'label' => 'تنبيه لصاحبة العمل',
            'category' => 'utility',
            'variables' => ['alert_title', 'alert_detail'],
            'body' => 'تنبيه من نظام النادي بخصوص {{1}}. التفاصيل: {{2}}. راجعي لوحة التحكم للمزيد.',
            'refresh_draft' => true,
            // Meta refuses a text ending with a value (MetaTemplates::check): the earlier default did.
            'previous_bodies' => ['تنبيه من نظام النادي — {{1}}: {{2}} التفاصيل في لوحة التحكم.', 'تنبيه من نظام النادي بخصوص {{1}}. التفاصيل: {{2}}. راجع لوحة التحكم للمزيد.'],
        ],
        // A gift sent to its recipient once its invoice is paid in full (#192): a membership plan, a personal-training
        // or a nutrition package. To a number that is not a member's: confirmed by the recipient's own message from it
        // first, which is her consent to receive it. No price, invoice or payment detail, and no free text from the
        // giver. One Meta template, alopera_gift_received, in the two languages the giver picks from
        // (GiftMembership::message_language): Arabic here, English below, the same three values in the same order —
        // the giver's name, the plan or package, the link to the gift's card. The text is the client's (2026-12-02);
        // a draft still holding an earlier default (previous_bodies) or the four-value one takes it (refresh_draft);
        // one approved with four is not sent with (GiftWhatsApp). Meta refuses a body that ends with a value, so the
        // link sits before the closing line.
        'gift_received' => [
            'label' => 'إرسال هدية إلى المستلمة (العربية)',
            'category' => 'utility',
            'variables' => ['giver_name', 'plan_name', 'gift_link'],
            'body' => "لأنك تستحقين الاهتمام بنفسك، أهداكِ {{1}} باقة {{2}} من نادي الأوبرا.\n\nلاستلام هديتك: {{3}}\n\nنتطلع لاستقبالكِ.",
            'refresh_draft' => true,
            'previous_bodies' => ["🎁 هدية خاصة لك من Alopera Gym!\n\nأهداك {{1}} اشتراكًا في باقة {{2}}.\n\nاضغط على الرابط التالي لاستلام هديتك واختيار موعد بدء الاشتراك:\n\n{{3}}\n\nنتمنى لك تجربة رياضية رائعة!"],
        ],
        'gift_received_en' => [
            'label' => 'إرسال هدية إلى المستلمة (الإنجليزية)',
            'category' => 'utility',
            'name' => 'alopera_gift_received',
            'language' => 'en',
            'variables' => ['giver_name', 'plan_name', 'gift_link'],
            'body' => "Because you deserve to take care of yourself, {{1}} has gifted you the {{2}} package from Alopera Club.\n\nClaim your gift: {{3}}\n\nWe look forward to welcoming you.",
            'refresh_draft' => true,
            'previous_bodies' => ["🎁 A special gift for you from Alopera Gym!\n\n{{1}} has gifted you a membership in the {{2}} plan.\n\nTap the link below to claim your gift and choose your membership start date:\n\n{{3}}\n\nWe wish you a wonderful fitness experience!"],
        ],
        // The gift as a plain notice of an order in her name (2026-12-24): Meta holds alopera_gift_received as marketing,
        // whatever was asked, and withholds marketing from some numbers (130472, 131049). This one names the order, the
        // package, who paid and where to collect it, and promotes nothing; it is preferred once Meta approved it
        // (GiftWhatsApp::ORDER_TEMPLATES). A giver who hid their name goes in it by the anonymous wording.
        'gift_order_ready' => [
            'label' => 'إشعار هدية جاهزة للاستلام (العربية)',
            'category' => 'utility',
            'name' => 'alopera_gift_order_ready',
            'variables' => ['gift_number', 'plan_name', 'giver_name', 'gift_link'],
            'body' => "تم تسجيل باقة باسمكِ في نادي الأوبرا.\n\nرقم الطلب: {{1}}\nالباقة: {{2}}\nالدفع: مكتمل، بواسطة {{3}}\n\nتفاصيل الباقة واستلامها: {{4}}\n\nللاستفسار عن هذا الطلب، ردّي على هذه الرسالة.",
        ],
        'gift_order_ready_en' => [
            'label' => 'إشعار هدية جاهزة للاستلام (الإنجليزية)',
            'category' => 'utility',
            'name' => 'alopera_gift_order_ready',
            'language' => 'en',
            'variables' => ['gift_number', 'plan_name', 'giver_name', 'gift_link'],
            'body' => "A package has been registered in your name at Alopera Gym.\n\nOrder number: {{1}}\nPackage: {{2}}\nPayment: complete, by {{3}}\n\nPackage details and collection: {{4}}\n\nFor questions about this order, reply to this message.",
        ],
        // The same gift from a giver who hid their name (is_anonymous): the client's own wording, which names nobody, so
        // the giver is not even a value of it — two values, the plan or package and the link. One Meta template,
        // alopera_gift_received_anonymous, in Arabic and English. Until Meta approved the gift's language here, an
        // anonymous gift goes with alopera_gift_received and the anonymous wording as the giver (as before).
        'gift_received_anonymous' => [
            'label' => 'إرسال هدية إلى المستلمة دون اسم المُهدي (العربية)',
            'category' => 'utility',
            'name' => 'alopera_gift_received_anonymous',
            'language' => 'ar',
            'variables' => ['plan_name', 'gift_link'],
            'body' => "وصلتكِ هدية مميزة من شخص يتمنى لكِ الصحة والسعادة! تم إهداؤكِ باقة {{1}} من نادي الأوبرا.\n\nلاستلام هديتك: {{2}}\n\nنتطلع لاستقبالكِ.",
            'refresh_draft' => true,
        ],
        'gift_received_anonymous_en' => [
            'label' => 'إرسال هدية إلى المستلمة دون اسم المُهدي (الإنجليزية)',
            'category' => 'utility',
            'name' => 'alopera_gift_received_anonymous',
            'language' => 'en',
            'variables' => ['plan_name', 'gift_link'],
            'body' => "A special gift has arrived for you from someone who wishes you health and happiness! You have been gifted the {{1}} package from Alopera Club.\n\nClaim your gift: {{2}}\n\nWe look forward to welcoming you.",
            'refresh_draft' => true,
        ],
    ];

    /** What the message is for, as staff read it («الترحيب بمشترك جديد»), or null for one not in the catalogue. */
    public static function label(?string $key): ?string
    {
        return $key !== null ? (self::EVENTS[$key]['label'] ?? null) : null;
    }

    /** The kind of header the event's template carries (document: the invoice's PDF), or null. */
    public static function header(?string $key): ?string
    {
        return $key !== null ? (self::EVENTS[$key]['header'] ?? null) : null;
    }

    /** Values campaigns can use. */
    public const CAMPAIGN_VARIABLES = ['member_name', 'club_name', 'plan_name', 'ends_on'];

    /** Create a draft template for every event the club does not have yet. */
    public static function seedDefaults(bool $approved = false): void
    {
        foreach (self::EVENTS as $key => $event) {
            $template = MessageTemplate::firstOrCreate(['key' => $key], [
                'name' => $event['name'] ?? 'alopera_'.$key,
                'language' => $event['language'] ?? 'ar',
                'category' => $event['category'],
                'body' => $event['body'],
                'variables' => $event['variables'],
                'status' => $approved ? MessageTemplate::APPROVED : 'draft',
                'is_active' => true,
            ]);
            // A draft from before the event's values changed, or still holding an earlier default text untouched, takes
            // the new text; a draft the club rewrote, and anything approved or pending, is not touched.
            $stale = ! self::isCurrent($template) || in_array($template->body, $event['previous_bodies'] ?? [], true);
            if (($event['refresh_draft'] ?? false) && $template->status === 'draft' && $stale) {
                $template->forceFill(['body' => $event['body'], 'variables' => $event['variables']])->save();
            }
        }
    }

    /**
     * A count of days as the event's stored text takes it: worded («3 أيام», «يومين») for the current texts, which say
     * «(بعد {{4}})»; the bare number for a text still saying «{{4}} يوم» after it (approved at Meta before 2026-12-10, or
     * kept by the club), which would otherwise read «3 أيام يوم».
     */
    public static function countValue(string $key, string $variable, int $days): string
    {
        $template = MessageTemplate::where('key', $key)->first(['body', 'variables']);
        $n = $template ? array_search($variable, array_values((array) $template->variables), true) : false;
        if ($n !== false && preg_match('/\{\{\s*'.($n + 1).'\s*\}\}\s*يوم/u', (string) $template->body)) {
            return (string) max(0, $days);
        }

        return ArabicCount::days($days);
    }

    /**
     * Whether a system template carries the values its event sends, in the same order. One saved with another list (an
     * older text, approved in Meta with other variables) would fill the wrong {{n}}: it is not sent with.
     */
    public static function isCurrent(MessageTemplate $template): bool
    {
        $event = self::EVENTS[$template->key] ?? null;

        return $event === null || array_values((array) $template->variables) === $event['variables'];
    }
}
