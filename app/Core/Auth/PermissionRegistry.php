<?php

namespace App\Core\Auth;

/**
 * Every permission a club role can hold, grouped for the role editor.
 *
 * Keys are checked server-side through the Gate (`can:members.view` route
 * middleware, `$this->authorize()` and policies). Hiding a button in the UI is
 * never the only protection.
 */
final class PermissionRegistry
{
    /** @var array<string, array{label: string, permissions: array<string, string>}> */
    public const GROUPS = [
        'dashboard' => ['label' => 'لوحة التحكم', 'permissions' => [
            'dashboard.view' => 'عرض لوحة التحكم والمؤشرات',
        ]],
        'members' => ['label' => 'المشتركين', 'permissions' => [
            'members.view' => 'عرض المشتركين',
            'members.manage' => 'إضافة وتعديل المشتركين',
            'members.delete' => 'حذف المشتركين',
            'members.documents' => 'مستندات المشتركين وعقودهم',
            'members.export' => 'تصدير بيانات المشتركين',
        ]],
        'memberships' => ['label' => 'الاشتراكات', 'permissions' => [
            'memberships.view' => 'عرض الاشتراكات',
            'memberships.sell' => 'بيع وتجديد الاشتراكات',
            'memberships.freeze' => 'تجميد واستئناف الاشتراكات',
            'memberships.cancel' => 'إلغاء الاشتراكات',
            'memberships.upgrade' => 'الانتقال لباقة أعلى',
            'memberships.start_date' => 'تعديل تاريخ بداية الاشتراك',
            'plans.view' => 'عرض الباقات وأسعارها',
            'plans.manage' => 'إدارة الباقات والأسعار والخصومات',
        ]],
        'gifts' => ['label' => 'هدايا الاشتراكات', 'permissions' => [
            'gifts.view' => 'عرض هدايا الاشتراكات وسجلها وروابطها',
            'gifts.create' => 'إصدار هدايا الاشتراكات وبيعها',
            'gifts.redeem' => 'تفعيل الهدايا للمشتركين',
            'gifts.manage' => 'إلغاء الهدايا وتصحيح رقم المستلمة وإعادة الإرسال',
        ]],
        'training' => ['label' => 'التدريب والحصص', 'permissions' => [
            'classes.view' => 'عرض الجداول والحصص',
            'classes.manage' => 'إدارة البرامج والجداول والحصص',
            'trainers.manage' => 'إدارة فريق التدريب ومواعيدهم',
            'bookings.manage' => 'حجز الحصص للمشتركين وإلغاؤها',
            'attendance.mark' => 'تسجيل الحضور والغياب في الحصص',
            'pt.view' => 'عرض التدريب الشخصي: الباقات والاشتراكات والجلسات',
            'pt.sessions' => 'جدولة جلسات التدريب الشخصي والتغذية ومتابعتها',
            'pt.manage' => 'إدارة الجلسات الفردية',
            'pt.sell' => 'بيع باقات التدريب الشخصي',
            'pt.close_early' => 'إغلاق الجلسات الفردية قبل موعدها',
        ]],
        'nutrition' => ['label' => 'التغذية', 'permissions' => [
            'nutrition.view' => 'مشتركات باقات التغذية المسندة إليها',
            'nutrition.view_all' => 'كل مشتركات باقات التغذية',
        ]],
        'training_files' => ['label' => 'ملفات التدريب', 'permissions' => [
            'training.files' => 'ملفات التدريب لمتدرباتها',
            'training.view_all' => 'كل ملفات التدريب',
        ]],
        'access' => ['label' => 'الدخول والحضور', 'permissions' => [
            'checkin.perform' => 'تسجيل دخول المشتركين',
            'checkin.view' => 'عرض سجل الدخول',
            'devices.manage' => 'أجهزة البصمة والبوابات',
        ]],
        'finance' => ['label' => 'المالية', 'permissions' => [
            'invoices.view' => 'عرض الفواتير',
            'invoices.manage' => 'إصدار الفواتير',
            'invoices.void' => 'إلغاء الفواتير',
            'invoices.credit' => 'إصدار الإشعارات الدائنة',
            'payments.record' => 'تسجيل الدفعات',
            'payments.confirm' => 'تأكيد التحويلات البنكية',
            'payments.review' => 'مراجعة دفعات Paymob غير المطابقة',
            'payments.refund' => 'رد المبالغ',
            'payments.cancel' => 'إلغاء الدفعات المسجّلة بالخطأ',
            'payments.links' => 'روابط الدفع',
            'cash_shifts.manage' => 'فتح ورديات الصندوق وإقفالها ونقل النقد من الدرج وإليه',
            'cash_shifts.view' => 'عرض ورديات الصندوق وتقارير إقفالها',
            'cash_shifts.own' => 'فتح ورديتها في الصندوق وإقفالها ورؤية ملخصها',
            'expenses.manage' => 'المصروفات',
            'dues.view' => 'المستحقات والمتأخرات',
            'revenue_devices.check' => 'مطابقة مبالغ الأجهزة',
            'revenue_devices.manage' => 'رفع كشف البنك وإدارة الأجهزة وإيراداتها',
            'assets.view' => 'عرض الأصول الثابتة',
            'assets.manage' => 'إدارة الأصول الثابتة وصيانتها',
        ]],
        'accounting' => ['label' => 'المحاسبة', 'permissions' => [
            'accounting.view' => 'الملخص المالي والحسابات والقيود والتقارير المالية',
            'accounting.manage' => 'الحسابات البنكية والقيود اليدوية والإعدادات المالية',
            'accounting.close' => 'إقفال الفترات المحاسبية',
            'accounting.reopen' => 'إعادة فتح الفترات المقفلة',
            'accounting.all_branches' => 'مالية النادي كله لحساب مرتبط بفرع: الملخص والحسابات البنكية والقيود والفترات ومسيرات الرواتب',
        ]],
        'payroll' => ['label' => 'الرواتب والموظفون', 'permissions' => [
            'employees.view' => 'عرض ملفات الموظفين (دون الرواتب)',
            'employees.create' => 'إضافة الموظفين',
            'employees.manage' => 'تعديل بيانات الموظفين الأساسية والمسميات الوظيفية',
            'employees.access' => 'حسابات دخول الموظفين وأدوارهم وصلاحياتهم',
            'payroll.salaries' => 'عرض الرواتب والبيانات البنكية (سري)',
            'payroll.compensation' => 'تعديل الرواتب والبدلات والبيانات البنكية',
            'payroll.prepare' => 'إعداد مسيرات الرواتب',
            'payroll.edit' => 'تعديل المسيرات غير المعتمدة',
            'payroll.approve' => 'اعتماد مسيرات الرواتب',
            'payroll.pay' => 'صرف الرواتب',
            'payroll.payslips' => 'عرض كشوف الرواتب وسندات الصرف وطباعتها',
            'payroll.reports' => 'تقارير الرواتب وتصديرها',
            'staff_attendance.view' => 'عرض حضور وانصراف الموظفين',
            'staff_attendance.manage' => 'تسجيل الحضور يدويًا وتصحيحه',
            'staff_shifts.view' => 'عرض جدول الدوام وحالة الحضور والكشوف',
            'staff_shifts.manage' => 'إدارة الفترات وجدول الدوام واعتماد طلبات الموظفات',
        ]],
        'sales' => ['label' => 'المبيعات والمتجر', 'permissions' => [
            'sales.view' => 'صفحة المبيعات وعملياتها وتقاريرها',
            'pos.sell' => 'البيع من نقطة البيع',
            'sales.discount' => 'تطبيق الخصومات عند البيع',
            'sales.refund' => 'إلغاء عمليات البيع ورد المبالغ',
            'products.manage' => 'المنتجات والتصنيفات والإضافات والأسعار والمخزون',
            'orders.manage' => 'طلبات الموقع: المراجعة والتجهيز والتسليم',
            'pos_devices.manage' => 'أجهزة نقاط البيع وملحقاتها وتفعيلها',
        ]],
        'inventory' => ['label' => 'المخزون والمشتريات', 'permissions' => [
            'inventory.view' => 'عرض المخزون والأرصدة وسجل الحركة',
            'inventory.adjust' => 'الجرد وتسجيل التالف والفاقد والتسويات',
            'inventory.transfer' => 'طلب نقل المخزون وصرفه واستلامه وطلبات تزويد الفروع',
            'inventory.approve' => 'اعتماد الجرد ونقل المخزون وطلبات التزويد',
            'purchases.view' => 'عرض المشتريات وأوامر الشراء وسندات الموردين',
            'purchases.manage' => 'إنشاء أوامر الشراء وسندات الموردين',
            'purchases.approve' => 'اعتماد أوامر الشراء وسندات الاستلام وسندات الموردين',
            'purchases.receive' => 'استلام البضاعة',
            'purchases.pay' => 'سداد الموردين',
            'suppliers.view' => 'عرض الموردين وملفاتهم',
            'suppliers.create' => 'إضافة الموردين',
            'suppliers.manage' => 'تعديل الموردين وإيقافهم وحذفهم',
        ]],
        'documents' => ['label' => 'مستندات النشاط', 'permissions' => [
            'documents.view' => 'عرض المستندات (العامة، والسرية المسندة إليه)',
            'documents.create' => 'إضافة المستندات',
            'documents.renew' => 'تجديد المستندات',
            'documents.manage' => 'تعديل المستندات وحذفها، وأنواعها وتنبيهاتها',
            'documents.confidential' => 'الاطلاع على كل المستندات السرية',
        ]],
        'reports' => ['label' => 'التقارير', 'permissions' => [
            'reports.view' => 'عرض التقارير',
            'reports.financial' => 'عرض البيانات المالية: إيرادات لوحة التحكم والتقارير المالية',
            'reports.export' => 'تصدير التقارير',
        ]],
        'printing' => ['label' => 'الطباعة', 'permissions' => [
            'papers.print' => 'طباعة المستندات وتنزيلها PDF: الفواتير والإيصالات والسندات والكشوف',
        ]],
        'messaging' => ['label' => 'واتساب', 'permissions' => [
            'whatsapp.view_assigned' => 'عرض المحادثات المخصصة له',
            'whatsapp.view_all' => 'عرض جميع المحادثات',
            'whatsapp.reply' => 'الرد على المحادثات',
            'whatsapp.send_media' => 'إرسال المرفقات',
            'whatsapp.assign' => 'تعيين المحادثات وتحويلها وربطها بالمشتركين',
            'whatsapp.send' => 'إرسال قالب لمشترك من ملفه أو من فاتورته',
            'whatsapp.manage_templates' => 'إدارة قوالب الرسائل',
            'whatsapp.manage_automation' => 'إدارة الرسائل التلقائية والردود الآلية',
            'whatsapp.view_reports' => 'تقارير واتساب وسجل الرسائل',
            'whatsapp.manage_settings' => 'اتصال واتساب وإعداداته',
            'campaigns.manage' => 'الحملات التسويقية',
        ]],
        'website' => ['label' => 'الموقع الإلكتروني', 'permissions' => [
            'website.manage' => 'إدارة الموقع الإلكتروني: المحتوى والأقسام والهوية والأخبار والرسائل',
            'website.messages' => 'رسائل نموذج التواصل في الموقع',
        ]],
        // «ملاحظات الفريق» at /note (owner's request, 2026-12-12): every staff role adds, edits and changes a status (2026-12-13); the owner and the manager also delete.
        'notes' => ['label' => 'ملاحظات الفريق', 'permissions' => [
            'notes.view' => 'عرض ملاحظات الفريق وإضافة مشكلة وتعديلها وتغيير حالتها',
            'notes.manage' => 'إدارة ملاحظات الفريق: الحذف ومعرفة من أضاف ومن عدّل',
        ]],
        'settings' => ['label' => 'الإعدادات والإدارة', 'permissions' => [
            'settings.manage' => 'إعدادات النادي والهوية',
            'papers.manage' => 'قوالب الأوراق (الفواتير والسندات والكشوف المطبوعة)',
            'branches.manage' => 'الفروع',
            'users.manage' => 'المستخدمون',
            'roles.manage' => 'الأدوار والصلاحيات',
            'integrations.manage' => 'التطبيقات التكاملية: مفاتيح Paymob وواتساب',
            'audit.view' => 'سجل التدقيق',
            'backups.manage' => 'النسخ الاحتياطي والاستعادة',
        ]],
    ];

    /**
     * Permissions that open nothing without another. Every payroll step shows salaries, so each takes
     * payroll.salaries: a list holding one without it is read, and stored, without it.
     */
    public const REQUIRES = [
        'payroll.compensation' => 'payroll.salaries',
        'payroll.prepare' => 'payroll.salaries',
        'payroll.edit' => 'payroll.salaries',
        'payroll.approve' => 'payroll.salaries',
        'payroll.pay' => 'payroll.salaries',
        'payroll.payslips' => 'payroll.salaries',
        'payroll.reports' => 'payroll.salaries',
        // Managing the fixed assets is done on their page.
        'assets.manage' => 'assets.view',
        'revenue_devices.manage' => 'revenue_devices.check',
    ];

    /** Permission groups that belong to an optional module (config gym.modules.<module>). */
    /**
     * Sensitive: salaries and bank data, preparing, approving and paying salaries (and undoing a payout), the books and
     * the bank accounts, undoing money, closed months, stock approvals, supplier purchases, exports, accounts and roles,
     * branches, integrations, backups, and the plans (what each plan gives, the door and the classes, and its price).
     * Whoever holds one uses it; only the owner gives or takes it (Grants::decides).
     */
    public const SENSITIVE = [
        'payroll.salaries', 'payroll.compensation', 'payroll.prepare', 'payroll.edit', 'payroll.approve', 'payroll.pay', 'payroll.reports',
        'accounting.manage', 'accounting.close', 'accounting.reopen', 'accounting.all_branches',
        'invoices.void', 'invoices.credit', 'payments.refund', 'payments.cancel', 'payments.review', 'sales.refund',
        'revenue_devices.manage',
        'inventory.adjust', 'inventory.approve', 'purchases.manage', 'purchases.approve', 'purchases.pay',
        'members.export', 'reports.export',
        'users.manage', 'roles.manage', 'employees.access', 'branches.manage', 'integrations.manage', 'backups.manage',
        'whatsapp.manage_settings',
        // «صلاحيات الباقة»: the owner's, or whoever the owner grants it to by name; a holder cannot pass it on.
        'plans.manage',
    ];

    /** What each permission lets its holder do, in a line under its name in the editors. */
    public const DESCRIPTIONS = [
        'dashboard.view' => 'يفتح لوحة التحكم ومؤشرات المشتركين والحضور اليومية.',
        'members.view' => 'يبحث في المشتركين ويفتح ملفاتهم وبيانات التواصل.',
        'gifts.view' => 'يفتح سجل هدايا الاشتراكات وحالاتها، وينسخ رابط الهدية ليشاركه.',
        'gifts.create' => 'يصدر هدية لباقة قائمة بفاتورتها، وتصبح صالحة بعد اكتمال دفعها.',
        'gifts.redeem' => 'يفعّل هدية مدفوعة لمشترك موجود أو جديد بتاريخ بداية يختاره.',
        'gifts.manage' => 'يلغي هدية لم تُستخدم (المبلغ المدفوع يُردّ من المالية)، ويصحّح رقم واتساب المستلمة، ويعيد إرسال الهدية بعد فشلها.',
        'members.manage' => 'يضيف مشتركًا جديدًا ويعدّل بياناته وصورته.',
        'members.delete' => 'يحذف ملف مشترك لا سجلات مالية عليه.',
        'members.documents' => 'يرفع مستندات المشترك وعقوده ويطّلع عليها.',
        'memberships.view' => 'يرى اشتراكات المشتركين وتواريخها وحالتها.',
        'memberships.sell' => 'يبيع اشتراكًا جديدًا أو يجدّد اشتراكًا قائمًا بفاتورة.',
        'memberships.freeze' => 'يجمّد الاشتراك مدةً ثم يستأنفه فتمتد نهايته.',
        'memberships.cancel' => 'يلغي اشتراكًا قائمًا قبل نهايته.',
        'memberships.upgrade' => 'ينقل المشترك إلى باقة أعلى بدفع فرق السعر، ويعتمد طلبات الانتقال.',
        'memberships.start_date' => 'يعدّل تاريخ بداية اشتراك لم يُستخدم بعد، ويعتمد طلبات تعديله.',
        'plans.view' => 'يرى الباقات ومددها وأسعارها وما تشمله، دون تعديلها.',
        'plans.manage' => 'ينشئ الباقات ويحدد صلاحياتها (دخول النادي وحجز الحصص) وأسعارها ومددها والخصومات عليها. يمنحها صاحب النشاط بالاسم.',
        'classes.view' => 'يرى جدول الحصص والبرامج ومواعيدها.',
        'classes.manage' => 'ينشئ البرامج والحصص ويعدّل مواعيدها وسعتها.',
        'trainers.manage' => 'يضيف المدربين ويحدد مواعيد عملهم.',
        'bookings.manage' => 'يحجز مقعدًا للمشترك في حصة أو يلغي حجزه.',
        'attendance.mark' => 'يسجّل حضور المشتركين وغيابهم في الحصة.',
        'pt.view' => 'يرى باقات التدريب الشخصي واشتراكاتها وجلساتها دون تعديل؛ المدرب المرتبط بملف مدرب يرى اشتراكاته وجلساته فقط.',
        'pt.sessions' => 'يجدول جلسات التدريب الشخصي والتغذية للمشتركين ويسجّل إتمامها أو الغياب، دون تعديل الباقات وأسعارها.',
        'pt.manage' => 'ينظّم جلسات التدريب الشخصي ومواعيدها ومدربيها.',
        'pt.sell' => 'يبيع باقة جلسات تدريب شخصي بفاتورة.',
        'pt.close_early' => 'يغلق باقة الجلسات الفردية قبل انتهاء موعدها.',
        'nutrition.view' => 'يرى صفحة «مشتركات التغذية»: المشتركات في باقات التغذية المسندة إليه فقط (الاسم والهاتف والباقة والتواريخ والحالة وجلسات المتابعة المتبقية)، دون بقية المشتركين أو أي بيانات مالية. ويحفظ ملف التغذية لكل منهن (التشخيص والقياسات والخطة والزيارات) ويحجز مواعيد متابعتهن: كتابةً ما دامت باقتها معه قائمة، وقراءةً فقط بعد انتهائها.',
        'nutrition.view_all' => 'يرى كل المشتركات في باقات التغذية وملفاتهن ويكتبها، لا المسندة إليه وحده.',
        'training.files' => 'يرى صفحة «ملفات التدريب»: المتدربات في باقات التدريب الشخصي المسندة إليه فقط، ويفتح ملف التدريب لكل منهن ويكتبه (البيانات والملف الصحي، القياسات واختبارات اللياقة، البرنامج التدريبي ونسخه، سجل الجلسات)، ويسجّل جلساته معهن فتُغلق مكتملة. دون بقية المشتركين أو أي بيانات مالية.',
        'training.view_all' => 'يرى ملفات التدريب لكل المشتركين ويكتبها، لا لمتدرباته وحدهن.',
        'checkin.perform' => 'يسجّل دخول المشترك إلى النادي بالبحث أو الرمز.',
        'checkin.view' => 'يرى سجل دخول المشتركين وأوقاته.',
        'devices.manage' => 'يضيف أجهزة البصمة والبوابات ويربط بطاقات الدخول.',
        'invoices.view' => 'يرى الفواتير ومبالغها وحالة سدادها.',
        'invoices.manage' => 'يصدر فاتورة جديدة لمشترك أو بيع.',
        'payments.record' => 'يسجّل دفعة نقدية أو بالبطاقة أو تحويلًا على فاتورة.',
        'payments.confirm' => 'يؤكد وصول تحويل بنكي فتُحتسب الدفعة.',
        'payments.links' => 'ينشئ رابط دفع بمبلغ ووصف ويرسله للعميل بواتساب، ويتابع حالته، ويلغي رابطًا لم يُدفع عليه.',
        'cash_shifts.manage' => 'يفتح وردية الصندوق ويقفلها وينقل النقد من الدرج وإليه.',
        'cash_shifts.view' => 'يرى ورديات الصندوق وتقارير إقفالها.',
        'cash_shifts.own' => 'لمن تمسك درج النقد: تفتح ورديتها على صندوق بالنقد المعدود، وترى ملخصها، وتقفلها بالعدّ. لا ترى ورديات غيرها ولا تقفلها ولا تنقل النقد إلى البنك أو الخزنة.',
        'expenses.manage' => 'يسجّل المصروفات ويعدّلها ويرفق إيصالاتها.',
        'dues.view' => 'يرى المبالغ المستحقة على المشتركين والمتأخرة منها.',
        'revenue_devices.check' => 'يرى المبالغ التي نزلت من كل جهاز (الفيزا والثلاجة وغيرهما) ويؤكد صحتها أو يسجّل فرقًا، دون رصيد الحساب ولا بقية حركاته.',
        'revenue_devices.manage' => 'يرفع كشف البنك، ويضيف الأجهزة، ويرى المبالغ غير المعروفة ومجموع كل جهاز، ويتراجع عن تأكيد.',
        'assets.view' => 'يرى سجل الأصول الثابتة: الأجهزة والأثاث وتكلفتها وضمانها وسجل صيانتها.',
        'assets.manage' => 'يضيف الأصول ويعدّلها ويستبعدها ويسجّل صيانتها، وتصله تنبيهات انتهاء الضمان واستحقاق الصيانة.',
        'accounting.view' => 'يرى الملخص المالي والحسابات والقيود والتقارير المالية.',
        'employees.view' => 'يفتح ملفات الموظفين دون رواتبهم.',
        'employees.create' => 'يضيف موظفًا جديدًا إلى الفريق.',
        'employees.manage' => 'يعدّل بيانات الموظف الأساسية ومسمّاه الوظيفي.',
        'payroll.payslips' => 'يعرض كشوف الرواتب وسندات الصرف ويطبعها.',
        'staff_attendance.view' => 'يرى حضور الموظفين وانصرافهم.',
        'staff_attendance.manage' => 'يسجّل حضور موظف يدويًا أو يصحّحه مع ذكر السبب، ويعتمد طلبات تصحيح البصمة.',
        'staff_shifts.view' => 'يرى فترات الدوام وجدوله وحالة حضور كل موظفة والكشف الشهري.',
        'staff_shifts.manage' => 'يعرّف الفترات والجدول الأسبوعي، ويغيّر أيام الدوام ويبدّل بين الموظفات، ويعتمد طلباتهن أو يرفضها.',
        'sales.view' => 'يفتح صفحة المبيعات وعملياتها وتقاريرها.',
        'pos.sell' => 'يبيع المنتجات والخدمات من نقطة البيع.',
        'sales.discount' => 'يطبّق خصمًا على عملية البيع.',
        'products.manage' => 'يضيف المنتجات وتصنيفاتها ويحدد أسعارها ومخزونها.',
        'orders.manage' => 'يراجع طلبات الموقع ويجهّزها ويسلّمها.',
        'pos_devices.manage' => 'يضيف أجهزة نقاط البيع وملحقاتها ويفعّلها.',
        'inventory.view' => 'يرى أرصدة المخزون وسجل حركته.',
        'inventory.transfer' => 'يطلب نقل مخزون بين الفروع ويصرفه ويستلمه.',
        'purchases.view' => 'يرى أوامر الشراء وسندات الموردين.',
        'purchases.receive' => 'يستلم البضاعة الواردة ويسجّل كمياتها.',
        'suppliers.view' => 'يرى الموردين وملفاتهم ومستحقاتهم.',
        'suppliers.create' => 'يضيف موردًا جديدًا.',
        'suppliers.manage' => 'يعدّل بيانات الموردين ويوقفهم أو يحذفهم.',
        'documents.view' => 'يرى المستندات العامة والسرية المسندة إليه.',
        'documents.create' => 'يضيف مستندًا جديدًا ويرفق ملفه.',
        'documents.renew' => 'يجدّد المستند ويحدّث تاريخ انتهائه.',
        'documents.manage' => 'يعدّل المستندات ويحذفها ويدير أنواعها وتنبيهاتها.',
        'documents.confidential' => 'يطّلع على كل المستندات السرية في النادي.',
        'reports.view' => 'يفتح التقارير التشغيلية دون أرقامها المالية.',
        'reports.financial' => 'يرى الإيرادات في لوحة التحكم والتقارير المالية.',
        'papers.print' => 'يطبع الفواتير والإيصالات والسندات والكشوف أو ينزّلها PDF.',
        'whatsapp.view_assigned' => 'يرى المحادثات التي عُيّن لها فقط.',
        'whatsapp.view_all' => 'يرى كل محادثات واتساب، المخصصة لغيره وغير المخصصة.',
        'whatsapp.reply' => 'يرد في المحادثات التي يراها، ويغيّر حالتها ويضيف ملاحظات داخلية.',
        'whatsapp.send_media' => 'يرسل صورًا ومستندات وملفات صوت وفيديو في المحادثات التي يراها.',
        'whatsapp.assign' => 'يعيّن المحادثات ويحوّلها بين الموظفين، ويربطها بمشترك (مع عرض المشتركين).',
        'whatsapp.send' => 'يرسل قالبًا معتمدًا لمشترك من ملفه أو فاتورته.',
        'whatsapp.manage_templates' => 'يضيف قوالب الرسائل ويعدّلها ويسجّل اعتمادها.',
        'whatsapp.manage_automation' => 'يفعّل الرسائل التلقائية ويوقفها ويضبط توقيتها، ويدير الردود الآلية.',
        'whatsapp.view_reports' => 'يرى إحصائيات المحادثات والرسائل وسجل الإرسال.',
        'whatsapp.manage_settings' => 'يغيّر مفاتيح اتصال واتساب ويختبره ويطلب مزامنة رسائل الهاتف.',
        'campaigns.manage' => 'ينشئ الحملات التسويقية ويرسلها لشرائح المشتركين.',
        'website.manage' => 'يعدّل محتوى الموقع وأقسامه وهويته وأخباره ويرد على رسائله.',
        'website.messages' => 'يرى رسائل نموذج «تواصل معنا» ويعلّمها مقروءة، ويصله تنبيه بكل رسالة جديدة، دون تعديل الموقع.',
        'notes.view' => 'يفتح «ملاحظات الفريق» (/note) ويرى مشكلات الأقسام الأربعة وحالاتها، ويضيف مشكلة، ويعدّل نصها ويغيّر حالتها (جديدة، قيد العمل، تم الحل، مؤجلة).',
        'notes.manage' => 'يحذف المشكلة نهائيًا، ويرى من أضافها ومن عدّلها آخر مرة (أو أنها من الرابط العام).',
        'settings.manage' => 'يغيّر إعدادات النادي وهويته وشعاره.',
        'papers.manage' => 'يعدّل قوالب الفواتير والسندات والكشوف المطبوعة.',
        'audit.view' => 'يرى سجل التدقيق: من غيّر ماذا ومتى.',
        // Sensitive
        'payroll.salaries' => 'يرى رواتب الموظفين وبدلاتهم وأرقام حساباتهم البنكية.',
        'payroll.compensation' => 'يغيّر الراتب الأساسي والبدلات والحساب البنكي في ملف الموظف.',
        'payroll.prepare' => 'يفتح مسيّر رواتب الشهر ويحسب بنوده.',
        'payroll.edit' => 'يعدّل بنود المسيّر قبل اعتماده: الإضافي والخصومات والملاحظات.',
        'payroll.approve' => 'يعتمد المسيّر فيُقفل للتعديل ويصبح جاهزًا للصرف.',
        'payroll.pay' => 'يصرف الرواتب من حساب النقد أو البنك بقيد، ويلغي الصرف بقيد عكسي.',
        'payroll.reports' => 'يفتح تقارير الرواتب ويصدّرها، وفيها أرقام الرواتب.',
        'accounting.manage' => 'ينشئ الحسابات البنكية والقيود اليدوية ويغيّر الإعدادات المالية.',
        'accounting.close' => 'يقفل شهرًا محاسبيًا فلا يُسجَّل فيه شيء بعده.',
        'accounting.reopen' => 'يعيد فتح شهر مقفل للتسجيل فيه من جديد.',
        'accounting.all_branches' => 'يرى مالية النادي كله وهو مرتبط بفرع واحد.',
        'invoices.void' => 'يلغي فاتورة صادرة ويعكس قيدها.',
        'invoices.credit' => 'يصدر إشعارًا دائنًا يُنقص مبلغ فاتورة.',
        'payments.refund' => 'يرد مبلغًا للمشترك نقدًا أو تحويلًا.',
        'payments.review' => 'يُنبَّه إلى دفعات Paymob المؤكدة التي لم تطابق فاتورتها، ويرى تفاصيلها ويغلق مراجعتها بعد معالجتها، دون أي حركة مالية.',
        'payments.cancel' => 'يلغي دفعة سُجّلت بالخطأ ويعيد الفاتورة مستحقة.',
        'sales.refund' => 'يلغي عملية بيع من نقطة البيع ويرد مبلغها.',
        'inventory.adjust' => 'يسجّل الجرد والتالف والفاقد ويعدّل الكميات.',
        'inventory.approve' => 'يعتمد الجرد ونقل المخزون وطلبات تزويد الفروع فتتغير الأرصدة.',
        'purchases.manage' => 'ينشئ أوامر الشراء وسندات الموردين.',
        'purchases.approve' => 'يعتمد أوامر الشراء وسندات الاستلام وسندات الموردين.',
        'purchases.pay' => 'يسدّد مستحقات الموردين من النقد أو البنك.',
        'members.export' => 'ينزّل بيانات المشتركين وأرقام هواتفهم في ملف.',
        'reports.export' => 'ينزّل التقارير في ملفات PDF وExcel وCSV.',
        'users.manage' => 'ينشئ حسابات الدخول ويوقفها ويغيّر كلمات مرورها.',
        'roles.manage' => 'ينشئ الأدوار ويعدّل صلاحياتها.',
        'employees.access' => 'يغيّر دور الموظف وفرعه وصلاحياته ويوقف حسابه.',
        'branches.manage' => 'ينشئ الفروع ويعدّلها ويوقفها.',
        'integrations.manage' => 'يغيّر مفاتيح Paymob وواتساب التي يستخدمها النادي.',
        'backups.manage' => 'ينزّل نسخة من بيانات النادي ويستعيد نسخة سابقة.',
    ];

    private const MODULE_GROUPS = ['sales' => 'sales', 'inventory' => 'inventory'];

    /** @return list<array{key: string, label: string, permissions: list<array{key: string, label: string, hint: ?string}>}> the editors' sections */
    public static function editorPayload(): array
    {
        return collect(self::editorGroups())->map(fn ($g, $key) => ['key' => $key, 'label' => $g['label'], 'permissions' => collect($g['permissions'])
            ->map(fn ($label, $perm) => ['key' => $perm, 'label' => $label, 'hint' => self::DESCRIPTIONS[$perm] ?? null])->values()->all()])->values()->all();
    }

    /** @return list<string> the sensitive permissions this club can be given now */
    public static function sensitive(): array
    {
        return array_values(array_intersect(self::SENSITIVE, self::all()));
    }

    public static function moduleEnabled(string $module): bool
    {
        return (bool) config("gym.modules.{$module}", false);
    }

    /**
     * The groups of the modules that are switched on. A switched-off module's permissions are not
     * granted to anyone (the owner's "*" included) and do not appear in the role editor.
     *
     * @return array<string, array{label: string, permissions: array<string, string>}>
     */
    public static function groups(): array
    {
        return array_filter(
            self::GROUPS,
            fn (string $key) => ! isset(self::MODULE_GROUPS[$key]) || self::moduleEnabled(self::MODULE_GROUPS[$key]),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /** @return list<string> */
    public static function all(): array
    {
        $keys = [];

        foreach (self::groups() as $group) {
            array_push($keys, ...array_keys($group['permissions']));
        }

        return $keys;
    }

    /**
     * Permissions of switched-off modules found in a stored list: kept when a role is edited, so they come
     * back if the module is switched on again.
     *
     * @param  array<int, mixed>  $stored
     * @return list<string>
     */
    public static function dormant(array $stored): array
    {
        $dormant = [];

        foreach (array_diff_key(self::GROUPS, self::groups()) as $group) {
            array_push($dormant, ...array_keys($group['permissions']));
        }

        return array_values(array_intersect($dormant, $stored));
    }

    public static function exists(string $permission): bool
    {
        return in_array($permission, self::all(), true);
    }

    /**
     * Drop unknown keys so a crafted request cannot store a permission the
     * system does not define, and any permission whose prerequisite is missing (REQUIRES).
     *
     * @param  array<int, mixed>  $permissions
     * @return list<string>
     */
    public static function sanitize(array $permissions): array
    {
        $known = array_values(array_intersect(self::all(), $permissions));

        return array_values(array_filter($known, fn (string $p) => ! isset(self::REQUIRES[$p]) || in_array(self::REQUIRES[$p], $known, true)));
    }

    /**
     * The groups as the role editor shows them.
     *
     * @return array<string, array{label: string, permissions: array<string, string>}>
     */
    public static function editorGroups(): array
    {
        return self::groups();
    }
}
