<?php

namespace App\Modules\Gym\Setup;

/**
 * The club's real catalogue as the owner sent it (client requirements, 2026-12-02): staff, plans, opening offers,
 * the personal-training and nutrition packages, the weekly class timetable and the opening hours. Read by
 * ClientSetup (`php artisan gym:client-setup`); everything here is editable from the panel afterwards.
 *
 * Nothing the client did not say is filled in: no salaries, phones or emails; no class capacity (the timetable is
 * added paused until the owner enters it); no validity for the training package; Friday's hours are left out.
 * What had to be chosen to make a row sellable is listed in PENDING and printed by the command.
 */
final class ClientCatalogue
{
    /** Job titles reused by name when the club has them (JobTitle::DEFAULTS), else created. */
    public const JOB_TITLES = [
        'reception' => 'موظف استقبال',
        'trainer' => 'مدرب',
        'nutritionist' => 'أخصائية تغذية',
        'cleaning' => 'عامل نظافة',
    ];

    /** @var list<array{name: string, job: string, team?: array{role: string, title: string, title_en: string, name_en: string}}> */
    public const STAFF = [
        ['name' => 'رقية المياحي', 'job' => 'reception'],
        ['name' => 'أميمة الهطالي', 'job' => 'reception'],
        ['name' => 'حنين', 'job' => 'trainer', 'team' => ['role' => 'trainer', 'title' => 'مدربة', 'title_en' => 'Trainer', 'name_en' => 'Haneen']],
        ['name' => 'علا', 'job' => 'trainer', 'team' => ['role' => 'trainer', 'title' => 'مدربة', 'title_en' => 'Trainer', 'name_en' => 'Ola']],
        ['name' => 'مروة', 'job' => 'nutritionist', 'team' => ['role' => 'nutritionist', 'title' => 'أخصائية تغذية', 'title_en' => 'Nutritionist', 'name_en' => 'Marwa']],
        ['name' => 'ضحى', 'job' => 'nutritionist', 'team' => ['role' => 'nutritionist', 'title' => 'أخصائية تغذية', 'title_en' => 'Nutritionist', 'name_en' => 'Duha']],
        ['name' => 'كوفا', 'job' => 'cleaning'],
    ];

    private const ALL_IN = ['features' => ['جميع الحصص والأجهزة'], 'features_en' => ['All classes and equipment']];

    /**
     * Membership plans. Types: gym = the door, classes = class bookings, combo = both (MembershipPlan::ACCESS).
     *
     * @var list<array<string, mixed>>
     */
    public const PLANS = [
        ['name' => 'اشتراك الساعة', 'name_en' => 'Hourly Pass', 'duration_value' => 1, 'duration_unit' => 'hour', 'price' => '2.000', 'type' => 'gym', 'category' => 'regular', 'features' => [], 'features_en' => [], 'freeze_allowed' => false, 'sort' => 10],
        ['name' => 'اشتراك اليوم', 'name_en' => 'Daily Pass', 'duration_value' => 1, 'duration_unit' => 'day', 'price' => '5.000', 'type' => 'combo', 'category' => 'regular', ...self::ALL_IN, 'freeze_allowed' => false, 'sort' => 20],
        ['name' => 'اشتراك الأسبوع', 'name_en' => 'Weekly Pass', 'duration_value' => 1, 'duration_unit' => 'week', 'price' => '10.000', 'type' => 'combo', 'category' => 'regular', ...self::ALL_IN, 'freeze_allowed' => false, 'sort' => 30],
        ['name' => 'الاشتراك الشهري الشامل', 'name_en' => 'Monthly Full Access', 'duration_value' => 1, 'duration_unit' => 'month', 'price' => '25.000', 'type' => 'combo', 'category' => 'regular', ...self::ALL_IN, 'sort' => 40],
        ['name' => 'اشتراك الأجهزة الشهري', 'name_en' => 'Monthly Gym Access', 'duration_value' => 1, 'duration_unit' => 'month', 'price' => '15.000', 'type' => 'gym', 'category' => 'regular', 'features' => ['الأجهزة فقط دون حصص'], 'features_en' => ['Equipment only, without classes'], 'sort' => 50],
        ['name' => 'الفيروزية', 'name_en' => 'Turquoise Package', 'duration_value' => 3, 'duration_unit' => 'month', 'price' => '60.000', 'type' => 'combo', 'category' => 'offer', 'features' => [], 'features_en' => [], 'sort' => 60],
        ['name' => 'الزمردية', 'name_en' => 'Emerald Package', 'duration_value' => 6, 'duration_unit' => 'month', 'price' => '110.000', 'type' => 'combo', 'category' => 'offer', 'features' => [], 'features_en' => [], 'sort' => 70],
        ['name' => 'الماسية', 'name_en' => 'Diamond Package', 'duration_value' => 12, 'duration_unit' => 'month', 'price' => '180.000', 'type' => 'combo', 'category' => 'offer', 'features' => [], 'features_en' => [], 'sort' => 80],
    ];

    /**
     * Training and nutrition packages (PtPackage). sessions_count is the follow-up sessions; 0 = none.
     * validity_months null and validity_days null = no end date until the owner sets one.
     *
     * @var list<array<string, mixed>>
     */
    public const PACKAGES = [
        [
            'name' => 'باقة التدريب الشخصي', 'name_en' => 'Private Training Package', 'service' => 'training',
            'sessions_count' => 12, 'price' => '100.000', 'validity_days' => null, 'validity_months' => null, 'whatsapp_group' => false, 'sort' => 10,
            'features' => [], 'features_en' => [],
        ],
        [
            'name' => 'الباقة العامة', 'name_en' => 'General Package', 'service' => 'nutrition',
            'sessions_count' => 0, 'price' => '2.000', 'validity_days' => null, 'validity_months' => null, 'whatsapp_group' => false, 'sort' => 20,
            'features' => ['مناقشة هدف المشتركة', 'الوزن والقياسات', 'تحديد احتياج السعرات الحرارية', 'نصائح للوصول إلى الهدف'],
            'features_en' => ["Discussing the member's goal", 'Weight and measurements', 'Calculating calorie needs', 'Tips to reach the goal'],
        ],
        [
            'name' => 'الباقة البرونزية', 'name_en' => 'Bronze Package', 'service' => 'nutrition',
            'sessions_count' => 3, 'price' => '10.000', 'validity_days' => null, 'validity_months' => 1, 'whatsapp_group' => true, 'sort' => 30,
            'features' => [
                'استمارة الوزن والقياسات وتسجيلها',
                'تحليل قياسات الجسم بالجهاز مرة واحدة',
                '3 جلسات متابعة للتغيرات ومناقشتها عبر الواتساب',
                'تصميم جدول غذائي جاهز حسب الهدف',
                'استمارة تسجيل ومتابعة الوجبات لمدة شهر',
            ],
            'features_en' => [
                'Weight and measurements form, recorded',
                'One body composition analysis on the device',
                '3 follow-up sessions on your progress over WhatsApp',
                'A ready meal plan designed for your goal',
                'A meal log and tracking form for one month',
            ],
        ],
        [
            'name' => 'الباقة الفضية', 'name_en' => 'Silver Package', 'service' => 'nutrition',
            'sessions_count' => 6, 'price' => '18.000', 'validity_days' => null, 'validity_months' => 2, 'whatsapp_group' => true, 'sort' => 40,
            'features' => [
                'استمارة الوزن والقياسات وتسجيلها نهاية كل شهر',
                'تحليل قياسات الجسم بالجهاز مرتين',
                '6 جلسات متابعة للتغيرات ومناقشتها مباشرة وعبر الواتساب',
                'تصميم جداول غذائية حسب الهدف',
                'استمارات تسجيل ومتابعة الوجبات لمدة شهرين',
                'دليل التسوق',
            ],
            'features_en' => [
                'Weight and measurements form, recorded at the end of each month',
                'Two body composition analyses on the device',
                '6 follow-up sessions on your progress, in person and over WhatsApp',
                'Meal plans designed for your goal',
                'Meal log and tracking forms for two months',
                'Shopping guide',
            ],
        ],
        [
            'name' => 'الباقة الذهبية', 'name_en' => 'Gold Package', 'service' => 'nutrition',
            'sessions_count' => 9, 'price' => '25.000', 'validity_days' => null, 'validity_months' => 3, 'whatsapp_group' => true, 'sort' => 50,
            'features' => [
                'استمارة الوزن والقياسات وتسجيلها نهاية كل شهر',
                'تحليل قياسات الجسم بالجهاز ثلاث مرات',
                '9 جلسات متابعة للتغيرات ومناقشتها مباشرة وعبر الواتساب',
                'تصميم جداول غذائية حسب الهدف',
                'استمارات تسجيل ومتابعة الوجبات لمدة ثلاثة أشهر',
                'دليل التسوق',
                'وصفات وجبات وبدائل محسوبة السعرات',
            ],
            'features_en' => [
                'Weight and measurements form, recorded at the end of each month',
                'Three body composition analyses on the device',
                '9 follow-up sessions on your progress, in person and over WhatsApp',
                'Meal plans designed for your goal',
                'Meal log and tracking forms for three months',
                'Shopping guide',
                'Calorie-counted recipes and alternatives',
            ],
        ],
        [
            'name' => 'الباقة الشاملة بدون متابعة', 'name_en' => 'Comprehensive Package Without Follow-up', 'service' => 'nutrition',
            'sessions_count' => 0, 'price' => '15.000', 'validity_days' => null, 'validity_months' => null, 'whatsapp_group' => false, 'sort' => 60,
            'features' => [
                'جداول جاهزة محسوبة السعرات',
                'دليل التسوق',
                'جدول لعشرة أيام لتسجيل الوجبات',
                'جداول لتسجيل ومتابعة الوزن ومقاسات الجسم',
                'ملف كيفية تصميم الجدول الغذائي',
                'وصفات وجبات محسوبة السعرات',
                'جلسة واحدة لشرح طريقة استخدام الملفات',
            ],
            'features_en' => [
                'Ready calorie-counted meal plans',
                'Shopping guide',
                'A ten-day meal log',
                'Weight and body measurement tracking sheets',
                'A guide to designing your own meal plan',
                'Calorie-counted recipes',
                'One session explaining how to use the files',
            ],
        ],
    ];

    /** The programs shown in the site's programs section; every other program is left out of it. */
    public const LISTED_PROGRAMS = [
        'اللياقة والأجهزة' => 'Fitness & Equipment',
        'التدريب الشخصي' => 'Personal Training',
        'التغذية' => 'Nutrition',
    ];

    /** The timetable's classes: Arabic => [English, colour on the panel's calendar]. */
    public const CLASSES = [
        'ستيب' => ['Step', '#0d9488'],
        'زومبا' => ['Zumba', '#db2777'],
        'ملاكمة' => ['Boxing', '#b91c1c'],
        'أيروبيك' => ['Aerobic', '#ea580c'],
        'رقص شرقي' => ['Belly Dance', '#7c3aed'],
        'كارديو' => ['Cardio', '#2563eb'],
    ];

    public const CLASS_MINUTES = 45;

    /** weekday (0 = Sunday … 6 = Saturday) => [time, class]. 25 classes a week. */
    public const TIMETABLE = [
        0 => [['09:00', 'ستيب'], ['10:00', 'زومبا'], ['11:00', 'ملاكمة'], ['16:15', 'ستيب'], ['18:00', 'زومبا']],
        2 => [['09:00', 'ستيب'], ['10:00', 'زومبا'], ['11:00', 'ملاكمة'], ['16:15', 'ستيب'], ['18:00', 'زومبا']],
        1 => [['09:00', 'أيروبيك'], ['10:00', 'رقص شرقي'], ['11:00', 'كارديو'], ['16:15', 'رقص شرقي'], ['18:00', 'كارديو']],
        3 => [['09:00', 'أيروبيك'], ['10:00', 'رقص شرقي'], ['11:00', 'كارديو'], ['16:15', 'رقص شرقي'], ['18:00', 'كارديو']],
        4 => [['09:00', 'ملاكمة'], ['10:00', 'أيروبيك'], ['11:00', 'زومبا'], ['16:15', 'أيروبيك'], ['18:00', 'ملاكمة']],
    ];

    /** Opening hours on the site (contact section and footer). Friday is not listed: the client has not said. */
    public const HOURS = [
        ['days' => 'الأحد – الخميس', 'hours' => '8:00 ص – 8:00 م', 'days_en' => 'Sunday – Thursday', 'hours_en' => '8:00 AM – 8:00 PM'],
        ['days' => 'السبت', 'hours' => '10:00 ص – 6:00 م', 'days_en' => 'Saturday', 'hours_en' => '10:00 AM – 6:00 PM'],
    ];

    public const SERVICES_TITLE = ['كل ما تحتاجينه في مكان واحد', 'Everything You Need in One Place'];

    public const TEAM_TITLE = ['فريق التدريب والتغذية', 'Training & Nutrition Team'];

    /** What was chosen without the client's word, printed after every run for her to confirm. */
    public const PENDING = [
        'ساعات يوم الجمعة: غير مذكورة، فلم تُضف إلى الموقع.',
        'اشتراك الساعة: لم تُحدَّد خدماته، فأُدخل بأقل صلاحية (دخول النادي دون الحصص)، والساعة تبدأ من أول دخول في يومها؛ تغيّره الإدارة من «الباقات».',
        'عروض الافتتاح (الفيروزية والزمردية والماسية): أُدخلت «شاملة» (الحصص والأجهزة) دون قائمة خدمات، ودون تاريخ بداية أو نهاية للعرض.',
        'السعة الاستيعابية للحصص: غير محددة، فأُضيف الجدول متوقفًا (25 حصة) ولا تُنشأ حصص حتى تُدخل السعة ويُفعَّل من «الجدول».',
        'المدربة لكل حصة: غير محددة، فالحصص بلا مدربة.',
        'باقة التدريب الشخصي: بلا مدة صلاحية حتى تحددها الإدارة، ومدة الجلسة 60 دقيقة (الافتراضي) حتى تُؤكَّد.',
        'الباقة العامة والباقة الشاملة: أُدخلتا بلا جلسات متابعة وبلا مدة.',
        'التجميد: متوقف لاشتراكات الساعة واليوم والأسبوع، والباقي بإعداد الباقة الافتراضي.',
        'الموظفات: بلا رواتب ولا هواتف ولا حسابات دخول؛ تُنشأ الحسابات من «الموظفون» عند توفر البريد.',
        'نصوص الموقع وساعات العمل حُفظت مسودة في «إدارة الموقع»، وتظهر للزوار بعد النشر.',
    ];
}
