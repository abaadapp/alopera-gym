<?php

namespace App\Core\Auth;

/**
 * The gym's starting roles: the business owner, the manager (of the gym or a branch), reception, finance and
 * accounting, the sales and point-of-sale clerk, the trainer and the nutritionist. The owner adds custom roles; only
 * the owner role is locked. A club that already exists gets a changed definition through SystemRoleSync (a migration
 * runs it once; `php artisan gym:sync-roles` again), never by itself.
 */
final class SystemRoles
{
    public const OWNER = 'owner';

    public const MANAGER = 'manager';

    public const RECEPTION = 'reception';

    public const FINANCE = 'finance';

    public const TRAINER = 'trainer';

    public const CASHIER = 'cashier';

    public const NUTRITIONIST = 'nutritionist';

    /** @return array<string, array{name: string, description: string, permissions: list<string>, home: string}> */
    public static function definitions(): array
    {
        return [
            self::OWNER => [
                'name' => 'صاحب النشاط',
                'description' => 'كل الصلاحيات، ولا يمكن تعديل هذا الدور.',
                'permissions' => ['*'],
                'home' => 'club.dashboard',
            ],
            self::MANAGER => [
                'name' => 'مدير النشاط أو الفرع',
                'description' => 'إدارة النادي اليومية دون النسخ الاحتياطي والأدوار والرواتب السرية والموقع الإلكتروني والباقات.',
                'permissions' => array_values(array_diff(PermissionRegistry::all(), [
                    'roles.manage', 'backups.manage', 'integrations.manage', 'members.delete',
                    // The WhatsApp connection's keys go with the integrations: the owner's unless granted by name.
                    'whatsapp.manage_settings',
                    // The website is the owner's, or whoever the owner grants it to by name.
                    'website.manage',
                    // So are the plans: what each gives (the door, the classes), its price and its discounts.
                    'plans.manage',
                    // Salaries stay confidential: every payroll step shows them, so none is the manager's until the owner
                    // grants salaries by name. Suppliers are paid by finance.
                    'payroll.salaries', 'payroll.compensation', 'payroll.prepare', 'payroll.edit', 'payroll.approve', 'payroll.pay',
                    'payroll.payslips', 'payroll.reports', 'accounting.manage', 'purchases.pay',
                    // A manager tied to a branch sees their branch's figures (the reports), not the club's books and banks.
                    'accounting.all_branches',
                    // Sensitive business documents are the owner's unless shared one by one.
                    'documents.confidential',
                    // Undoing money, the books' closed months and the drawer's shifts stay the owner's until granted by name
                    // (a shift of her own at the drawer, cash_shifts.own, she has, as the desk does: 2026-12-09).
                    'payments.cancel', 'accounting.close', 'accounting.reopen', 'cash_shifts.manage', 'cash_shifts.view',
                    // Paymob money that did not match its invoice: the owner's to review, or whom the owner names.
                    'payments.review',
                    // The bank statement and the machines' revenue: the owner's, or whom the owner names (2026-12-26).
                    'revenue_devices.manage',
                ])),
                'home' => 'club.dashboard',
            ],
            self::RECEPTION => [
                'name' => 'الاستقبال',
                'description' => 'العمل اليومي: المشتركين والاشتراكات والحجوزات والدخول، بيع التدريب الشخصي والتغذية والمنتجات والهدايا، الفواتير والتحصيل والطباعة. دون لوحة التحكم والأرقام المالية والرواتب والإعدادات.',
                // Never: dashboard.view, reports.financial, accounting.*, expenses, payroll.*, users/roles, settings, and
                // undoing money (void, credit, refund, cancel) — SystemRoleSync::NEVER keeps them off the stored role.
                'permissions' => [
                    'members.view', 'members.manage', 'members.documents',
                    'memberships.view', 'memberships.sell', 'memberships.freeze', 'plans.view',
                    'gifts.view', 'gifts.create', 'gifts.redeem',
                    'classes.view', 'bookings.manage', 'attendance.mark',
                    'pt.view', 'pt.sell', 'pt.sessions',
                    'checkin.perform', 'checkin.view',
                    'invoices.view', 'invoices.manage', 'payments.record',
                    'pos.sell', 'orders.manage', 'papers.print',
                    // Whoever holds the drawer opens and closes her own cash shift and sees its summary (owner's decision,
                    // 2026-12-09); every shift and the cash closing report stay cash_shifts.view / .manage.
                    'cash_shifts.own',
                    // What each machine brought in, checked without seeing the bank account (owner's request, 2026-12-26).
                    'revenue_devices.check',
                    // The chats assigned to reception, answered; templates to a member from the profile.
                    'whatsapp.view_assigned', 'whatsapp.reply', 'whatsapp.send',
                    // The website's contact messages reach the desk (owner's decision, 2026-12-09); the site stays the owner's.
                    'website.messages',
                    // «ملاحظات الفريق» (2026-12-12): every staff role sees the board and adds a problem.
                    'notes.view',
                ],
                'home' => 'club.reception',
            ],
            self::FINANCE => [
                'name' => 'المالية والمحاسبة',
                'description' => 'الفواتير والتحصيل والمصروفات والحسابات والتقارير المالية، والاطلاع على الرواتب وإعداد مسيراتها. اعتماد المسيرات وصرفها للمالك أو لمن يفوّضه بالاسم.',
                // Approving and paying salaries are the owner's until granted, each on its own (payroll.approve, payroll.pay).
                'permissions' => [
                    'dashboard.view', 'members.view', 'memberships.view',
                    'invoices.view', 'invoices.manage', 'invoices.void', 'invoices.credit',
                    'payments.record', 'payments.confirm', 'payments.refund',
                    'cash_shifts.view', 'expenses.manage', 'dues.view', 'assets.view', 'assets.manage',
                    'accounting.view', 'accounting.manage', 'accounting.all_branches',
                    'employees.view', 'payroll.salaries', 'payroll.prepare', 'payroll.edit', 'payroll.payslips', 'payroll.reports',
                    'sales.view', 'sales.refund', 'products.manage', 'suppliers.view', 'suppliers.create', 'suppliers.manage', 'purchases.manage', 'pos.sell',
                    'inventory.view', 'purchases.view', 'purchases.pay',
                    'reports.view', 'reports.financial', 'reports.export', 'papers.print',
                    'notes.view',
                ],
                'home' => 'club.dashboard',
            ],
            self::TRAINER => [
                'name' => 'المدرب',
                'description' => 'عرض فقط: المشتركين والاشتراكات والباقات والحصص وجداولها، وجلساته واشتراكاته في التدريب الشخصي، وتسجيل حضور مشتركيه.',
                // Her trainees' training files (2026-12-10): their questionnaire, measurements, program and session log.
                'permissions' => ['members.view', 'memberships.view', 'plans.view', 'classes.view', 'pt.view', 'attendance.mark', 'training.files', 'notes.view'],
                'home' => 'club.trainer',
            ],
            self::NUTRITIONIST => [
                'name' => 'أخصائية التغذية',
                'description' => 'مشتركاتها في باقات التغذية وملف كل منهن (التشخيص والقياسات والخطة الغذائية)، وتسجيل مشتركة جديدة، ورفع ملفات المشتركة في مستنداتها. البيع والتحصيل للاستقبال.',
                // Her clients (owner's request, 2026-12-15): she registers a new one (members.manage; her profile opens
                // after it: members.view, as the trainer's) and keeps her files in the member's documents
                // (members.documents). Selling the package and taking its money stay with the desk.
                'permissions' => ['nutrition.view', 'notes.view', 'members.view', 'members.manage', 'members.documents'],
                'home' => 'club.nutrition.index',
            ],
            self::CASHIER => [
                'name' => 'موظف المبيعات ونقطة البيع',
                'description' => 'البيع من نقطة البيع: المنتجات والاشتراكات وتجديدها والتدريب الشخصي، وطباعة الإيصالات.',
                // Her own cash shift at the till (cash_shifts.own, 2026-12-09), not the others'.
                'permissions' => ['pos.sell', 'members.view', 'memberships.sell', 'pt.sell', 'papers.print', 'cash_shifts.own', 'notes.view'],
                'home' => 'club.pos.index',
            ],
        ];
    }
}
