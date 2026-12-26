import { usePage } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import { Apple, BarChart3, Blocks, Boxes, Briefcase, CalendarCheck, CalendarDays, ClipboardList, Clock, DoorOpen, Dumbbell, FolderOpen, Globe, LayoutGrid, MessageCircle, MonitorSmartphone, Package, ScanLine, Settings, ShoppingBag, StickyNote, Store, Ticket, UserRound, Users, Wallet } from 'lucide-react';
import { useCan, useShared } from '@/hooks/useShared';

/**
 * The club panel's navigation, in one place. The sidebar shows one link per section (no dropdowns); a
 * section's pages appear as tabs under the page header (SectionTabs). A section with one page has no tab bar.
 */

/** A page of a section. `permission` may list several (any one is enough); `match` lists the route patterns
 *  of its detail pages, which keep the section lit; `params` marks a tab that is a view of a shared route;
 *  `multiBranch` shows a tab only in a club with more than one open branch; `clubWide` (the whole club's money) hides
 *  it from a user tied to a branch unless they hold accounting.all_branches; `menuOnly` is where the menu leads
 *  whoever lacks the section's other pages, never a tab of its own. */
export type NavTab = { label: string; route: string; params?: Record<string, string>; permission?: string | string[]; match?: string | string[]; roleKey?: string; multiBranch?: boolean; clubWide?: boolean; menuOnly?: boolean; employeeOnly?: boolean };
export type NavSection = { label: string; icon: LucideIcon; tabs: NavTab[]; match?: string[] };
/** A run of sections between two thin separators; the `footer` group sits at the bottom of the menu. */
export type NavGroup = { sections: NavSection[]; footer?: boolean };

/** Each report's own permission (ReportCatalog::PERMISSIONS): holding any one of them shows the reports page. */
const REPORT_PERMISSIONS = ['reports.view', 'reports.financial', 'accounting.view', 'dues.view', 'sales.view', 'memberships.view', 'checkin.view', 'staff_attendance.view', 'staff_shifts.view', 'payroll.reports', 'documents.view'];

/** Settings screens live behind the settings hub; none of them appears in the main menu. */
const SETTINGS_PERMISSIONS = ['settings.manage', 'branches.manage', 'users.manage', 'roles.manage', 'audit.view', 'backups.manage', 'accounting.manage', 'documents.manage', 'pos_devices.manage', 'papers.manage', 'whatsapp.manage_templates'];

/*
 * The groups follow the reference panel's rhythm, split by thin rules: the day (dashboard, reception); the members
 * and what they hold; selling (products, sales, customer invoices, purchases); money and people (finance, payroll,
 * business documents); stock; reports; WhatsApp; the website; and, at the foot, integrations and settings.
 */
export const NAV: NavGroup[] = [
    {
        sections: [
            { label: 'لوحة التحكم', icon: LayoutGrid, tabs: [{ label: 'لوحة التحكم', route: 'club.dashboard', permission: 'dashboard.view' }] },
            { label: 'الاستقبال', icon: ScanLine, tabs: [{ label: 'الاستقبال', route: 'club.reception', permission: 'checkin.perform' }] },
            // Her own shifts and requests (2026-12-09): any account linked to an employee file.
            { label: 'دوامي', icon: Clock, tabs: [{ label: 'دوامي', route: 'club.my-shifts', employeeOnly: true }] },
            // «ملاحظات الفريق» at /note (2026-12-12): every staff role adds problems; the owner and the manager decide them.
            { label: 'الملاحظات', icon: StickyNote, tabs: [{ label: 'ملاحظات الفريق', route: 'club.team-notes.index', permission: 'notes.view' }] },
        ],
    },
    {
        sections: [
            { label: 'المشتركين', icon: Users, tabs: [{ label: 'المشتركين', route: 'club.members.index', permission: 'members.view', match: ['club.members.*', 'club.subscriptions.*'] }] },
            {
                label: 'الاشتراكات والباقات',
                icon: Ticket,
                tabs: [
                    { label: 'الاشتراكات', route: 'club.memberships.index', permission: 'memberships.view', match: 'club.memberships.*' },
                    { label: 'هدايا الاشتراكات', route: 'club.gifts.index', permission: 'gifts.view', match: 'club.gifts.*' },
                    { label: 'الباقات والأسعار', route: 'club.plans.index', permission: ['plans.view', 'plans.manage'], match: 'club.plans.*' },
                    { label: 'الخصومات والعروض', route: 'club.coupons.index', permission: 'plans.manage', match: 'club.coupons.*' },
                    // Approval requests on memberships (2026-12-10): who decides them, and who sends them (her own).
                    { label: 'طلبات الموافقة', route: 'club.membership-requests.index', permission: ['memberships.upgrade', 'memberships.start_date', 'memberships.sell'] },
                ],
            },
            {
                label: 'الحصص والتدريب',
                icon: Dumbbell,
                tabs: [
                    { label: 'لوحة المدرب', route: 'club.trainer', permission: 'classes.view', roleKey: 'trainer', match: 'club.trainer.*' },
                    { label: 'الجدول الأسبوعي', route: 'club.schedule.index', permission: 'classes.view', match: 'club.schedule.*' },
                    { label: 'الحصص والحجوزات', route: 'club.sessions.index', permission: 'classes.view', match: ['club.sessions.*', 'club.bookings.*'] },
                    { label: 'البرامج', route: 'club.programs.index', permission: 'classes.manage', match: 'club.programs.*' },
                    { label: 'فريق التدريب', route: 'club.trainers.index', permission: 'trainers.manage', match: 'club.trainers.*' },
                    { label: 'التدريب الشخصي', route: 'club.pt.index', permission: ['pt.view', 'pt.sessions', 'pt.manage'], match: 'club.pt.*' },
                    { label: 'باقات التدريب الشخصي', route: 'club.pt-packages.index', permission: ['pt.view', 'pt.sessions', 'pt.manage'], match: 'club.pt-packages.*' },
                    // The trainer's trainees and their training files (her own, or every one with training.view_all).
                    { label: 'ملفات التدريب', route: 'club.training.index', permission: ['training.files', 'training.view_all'], match: 'club.training.*' },
                ],
            },
            {
                // The nutritionist's own page: the nutrition packages' subscribers assigned to her (or all, view_all).
                label: 'التغذية',
                icon: Apple,
                tabs: [{ label: 'مشتركات التغذية', route: 'club.nutrition.index', permission: ['nutrition.view', 'nutrition.view_all'], match: 'club.nutrition.*' }],
            },
            {
                label: 'دخول المشتركين والحضور',
                icon: DoorOpen,
                tabs: [
                    { label: 'سجل الدخول', route: 'club.checkins.index', permission: 'checkin.view', match: 'club.checkins.*' },
                ],
            },
        ],
    },
    {
        sections: [
            {
                label: 'المنتجات',
                icon: Package,
                // The one place products are created and changed, with their categories and add-ons. The point of sale,
                // the website shop, orders, invoices and reports use them but do not manage them.
                tabs: [
                    { label: 'المنتجات', route: 'club.products.index', permission: 'products.manage', match: 'club.products.*' },
                    { label: 'التصنيفات', route: 'club.product-categories.index', permission: 'products.manage', match: 'club.product-categories.*' },
                    { label: 'الإضافات', route: 'club.product-addons.index', permission: 'products.manage', match: 'club.product-addons.*' },
                ],
            },
            {
                // One section for every sale (owner's decision, 2026-11-25): each sale is an invoice — memberships,
                // personal training, programs, products, gifts — chosen by what was sold and where. The till's sales
                // and the website's orders keep their own pages (a receipt, an order's steps), and the orders to prepare
                // and hand over their own tab. The point of sale opens from the page — or straight from the menu for
                // whoever only sells.
                label: 'المبيعات',
                icon: ShoppingBag,
                tabs: [
                    { label: 'كل المبيعات', route: 'club.invoices.index', permission: 'invoices.view', match: ['club.invoices.*', 'club.credit-notes.*'] },
                    { label: 'عمليات نقطة البيع والطلبات', route: 'club.sales.index', permission: ['sales.view', 'orders.manage'], match: 'club.sales.*' },
                    { label: 'نقطة البيع', route: 'club.pos.index', permission: 'pos.sell', menuOnly: true },
                ],
            },
            {
                label: 'المشتريات',
                icon: ClipboardList,
                tabs: [
                    { label: 'قائمة المشتريات', route: 'club.purchases.register', permission: 'purchases.view' },
                    { label: 'سندات الموردين', route: 'club.purchases.bills', permission: 'purchases.view', match: 'club.purchases.bills.*' },
                    { label: 'أوامر الشراء', route: 'club.purchases.index', permission: 'purchases.view', match: ['club.purchases.show', 'club.purchases.create', 'club.purchases.edit', 'club.purchases.print'] },
                    { label: 'الموردون', route: 'club.purchases.suppliers', permission: 'suppliers.view', match: 'club.purchases.suppliers.*' },
                ],
            },
        ],
    },
    {
        sections: [
            {
                label: 'المالية',
                icon: Wallet,
                tabs: [
                    { label: 'الملخص المالي', route: 'club.finance.summary', permission: 'accounting.view', clubWide: true },
                    { label: 'الإيرادات', route: 'club.finance.revenue', permission: 'accounting.view', clubWide: true },
                    { label: 'المدفوعات والتحصيل', route: 'club.payments.index', permission: 'invoices.view', match: 'club.payments.*' },
                    { label: 'روابط الدفع', route: 'club.payment-links.index', permission: 'payments.links', match: 'club.payment-links.*' },
                    { label: 'المستحقات', route: 'club.dues', permission: 'dues.view' },
                    { label: 'المصروفات', route: 'club.expenses.index', permission: 'expenses.manage', match: 'club.expenses.*' },
                    // The bills paid on a schedule (2026-12-11): an alert before each and «دُفع», never recorded by itself.
                    { label: 'المصاريف الثابتة', route: 'club.recurring-expenses.index', permission: 'expenses.manage', match: 'club.recurring-expenses.*' },
                    // The cash drawer's shifts have no tab (owner, 2026-12-26: the club keeps no drawer and takes no cash);
                    // their pages and records remain.
                    // The fixed assets register (2026-12-11).
                    { label: 'الأصول الثابتة', route: 'club.fixed-assets.index', permission: 'assets.view', match: 'club.fixed-assets.*' },
                    { label: 'الحسابات البنكية', route: 'club.finance.banks', permission: 'accounting.view', clubWide: true },
                    { label: 'القيود اليومية', route: 'club.finance.journal', permission: 'accounting.view', clubWide: true },
                    { label: 'شجرة الحسابات', route: 'club.finance.accounts', permission: 'accounting.view', clubWide: true },
                    { label: 'الفترات المحاسبية', route: 'club.finance.periods', permission: 'accounting.view', clubWide: true },
                ],
            },
            {
                // Staff shifts (2026-12-09): today's board, the roster, the staff's requests, and the punch log.
                label: 'الحضور والموظفات',
                icon: Clock,
                tabs: [
                    { label: 'اليوم', route: 'club.shifts.today', permission: 'staff_shifts.view' },
                    { label: 'الجدول', route: 'club.shifts.roster', permission: 'staff_shifts.view' },
                    { label: 'الطلبات', route: 'club.shifts.requests', permission: ['staff_shifts.view', 'staff_attendance.manage'] },
                    { label: 'السجل والكشوف', route: 'club.staff-attendance.index', permission: 'staff_attendance.view', match: 'club.staff-attendance.*' },
                ],
            },
            {
                label: 'الرواتب والموظفون',
                icon: Briefcase,
                tabs: [
                    { label: 'الموظفون', route: 'club.employees.index', permission: 'employees.view', match: 'club.employees.*' },
                    { label: 'مسيرات الرواتب', route: 'club.payroll.index', permission: ['payroll.prepare', 'payroll.edit', 'payroll.approve', 'payroll.pay', 'payroll.payslips', 'payroll.reports'], match: 'club.payroll.print', clubWide: true },
                    { label: 'صرف الرواتب', route: 'club.payroll.payouts', permission: ['payroll.pay', 'payroll.payslips', 'payroll.reports'], clubWide: true },
                    { label: 'المسميات الوظيفية', route: 'club.job-titles.index', permission: 'employees.view', match: 'club.job-titles.*' },
                ],
            },
            {
                label: 'المستندات',
                icon: FolderOpen,
                // One list page with views (the `view` query parameter), the renewal log and the document types.
                tabs: [
                    { label: 'جميع المستندات', route: 'club.business-documents.index', params: { view: 'all' }, permission: 'documents.view' },
                    { label: 'قريبة الانتهاء', route: 'club.business-documents.index', params: { view: 'expiring' }, permission: 'documents.view' },
                    { label: 'منتهية', route: 'club.business-documents.index', params: { view: 'expired' }, permission: 'documents.view' },
                    { label: 'سجل التجديدات', route: 'club.business-documents.renewals', permission: 'documents.view' },
                    { label: 'أنواع المستندات', route: 'club.document-types.index', permission: 'documents.manage' },
                ],
                match: ['club.business-documents.*', 'club.document-types.*'],
            },
        ],
    },
    {
        sections: [
            {
                label: 'المخزون',
                icon: Boxes,
                // Stock per branch and its documents; exports and stock reports are on the reports page.
                tabs: [
                    { label: 'المخزون', route: 'club.inventory.index', permission: 'inventory.view' },
                    { label: 'الجرد الفعلي', route: 'club.inventory.counts', permission: 'inventory.view', match: 'club.inventory.counts.*' },
                    { label: 'سجل المخزون', route: 'club.inventory.movements', permission: 'inventory.view' },
                    { label: 'إشعارات استلام البضاعة', route: 'club.inventory.receipts', permission: 'purchases.view', match: 'club.inventory.receipts.*' },
                    { label: 'نقل المخزون بين الفروع', route: 'club.inventory.transfers', permission: 'inventory.view', match: 'club.inventory.transfers.*', multiBranch: true },
                    { label: 'طلبات تزويد الفروع', route: 'club.inventory.supply', permission: 'inventory.view', match: 'club.inventory.supply.*', multiBranch: true },
                ],
            },
        ],
    },
    {
        sections: [
            {
                // The card terminal, the fridge, the coffee machine: what the bank paid in for each (2026-12-26).
                label: 'الأجهزة',
                icon: MonitorSmartphone,
                tabs: [{ label: 'الأجهزة', route: 'club.revenue-devices.index', permission: 'revenue_devices.check' }],
            },
        ],
    },
    {
        sections: [
            {
                label: 'التقارير',
                icon: BarChart3,
                // The one place for reports: every report in categories; each card opens its page (club.reports.show) or
                // exports it. The sections keep their working screens and have no report tabs of their own.
                // Any one report's permission opens the page (App\Modules\Reports\Services\ReportCatalog::PERMISSIONS).
                tabs: [{ label: 'التقارير', route: 'club.reports.index', permission: REPORT_PERMISSIONS, match: 'club.reports.*' }],
            },
        ],
    },
    {
        sections: [
            {
                // Hidden altogether from whoever holds none of these (the server refuses the pages as well).
                label: 'واتساب',
                icon: MessageCircle,
                tabs: [
                    { label: 'المحادثات', route: 'club.whatsapp.index', permission: ['whatsapp.view_all', 'whatsapp.view_assigned'], match: ['club.whatsapp.index', 'club.inbox.*'] },
                    { label: 'القوالب', route: 'club.templates.index', permission: 'whatsapp.manage_templates', match: 'club.templates.*' },
                    { label: 'الرسائل التلقائية', route: 'club.automation.index', permission: 'whatsapp.manage_automation' },
                    { label: 'الحملات', route: 'club.campaigns.index', permission: 'campaigns.manage', match: 'club.campaigns.*' },
                    { label: 'التقارير', route: 'club.whatsapp.reports', permission: 'whatsapp.view_reports' },
                    { label: 'سجل الإرسال', route: 'club.messages.index', permission: 'whatsapp.view_reports' },
                    { label: 'الإعدادات', route: 'club.integrations.whatsapp', permission: ['whatsapp.manage_settings', 'integrations.manage'] },
                ],
            },
        ],
    },
    {
        sections: [
            {
                label: 'الموقع الإلكتروني',
                icon: Globe,
                // The owner's, or whoever the owner grants website.manage to by name (no role holds it by default). The
                // contact messages are the desk's too (website.messages: reception and the manager, 2026-12-09).
                tabs: [
                    { label: 'إدارة الموقع', route: 'club.website.edit', permission: 'website.manage' },
                    { label: 'الهوية والألوان', route: 'club.website.branding', permission: 'website.manage' },
                    { label: 'الأخبار والعروض', route: 'club.website.posts.index', permission: 'website.manage', match: 'club.website.posts.*' },
                    { label: 'رسائل التواصل', route: 'club.website.messages', permission: ['website.messages', 'website.manage'] },
                ],
            },
        ],
    },
    {
        footer: true,
        sections: [
            {
                // One page of three cards (Paymob, access devices, WhatsApp Business); each card opens its own settings.
                label: 'التطبيقات التكاملية',
                icon: Blocks,
                tabs: [{ label: 'التطبيقات التكاملية', route: 'club.integrations.index', permission: ['integrations.manage', 'devices.manage'] }],
                match: ['club.integrations.*', 'club.devices.*'],
            },
            {
                label: 'الإعدادات',
                icon: Settings,
                tabs: [{ label: 'الإعدادات', route: 'club.settings.index', permission: SETTINGS_PERMISSIONS }],
                match: ['club.settings.*', 'club.branches.*', 'club.users.*', 'club.roles.*', 'club.audit.*', 'club.backups.*'],
            },
        ],
    },
];

/** Pages that are not sections of the menu but sit side by side as tabs (inside settings). */
export const PAGE_GROUPS: NavTab[][] = [
    [
        { label: 'المستخدمون', route: 'club.users.index', permission: 'users.manage' },
        { label: 'الأدوار والصلاحيات', route: 'club.roles.index', permission: 'roles.manage' },
    ],
];

const list = (value?: string | string[]) => (value === undefined ? [] : Array.isArray(value) ? value : [value]);

/** The query string of the current page (tabs that are views of one route are told apart by it). */
function useQuery(): URLSearchParams {
    const { url } = usePage();
    return new URLSearchParams(url.split('?')[1] ?? '');
}

/**
 * The menu as this user may see it: tabs they lack the permission for are dropped, and a section or group with
 * nothing left disappears (with its separator). Each section links to its landing tab and knows if it is current.
 */
export function useNavigation() {
    const { auth } = useShared();
    const can = useCan();
    const query = useQuery();
    const roleKey = auth?.user.role_key;

    const allowed = (permission?: string | string[]) => !permission || list(permission).some(can);
    // The trainer screen is for trainers (and whoever manages classes); a trainer lands on it.
    const visible = (tab: NavTab) => allowed(tab.permission) && (!tab.roleKey || roleKey === tab.roleKey || can('classes.manage')) && (!tab.multiBranch || Boolean(auth?.branch?.multi))
        && (!tab.clubWide || !auth?.branch?.locked || can('accounting.all_branches'))
        && (!tab.employeeOnly || Boolean(auth?.user.employee_id));
    const onTab = (tab: NavTab) => route().current(tab.route) && Object.entries(tab.params ?? {}).every(([key, value]) => query.get(key) === value);

    const groups = NAV.map((group) => ({
        ...group,
        sections: group.sections.flatMap((section) => {
            const tabs = section.tabs.filter(visible);
            if (tabs.length === 0) return [];
            const landing = tabs.find((tab) => !tab.roleKey || tab.roleKey === roleKey) ?? tabs[0];
            const patterns = [...tabs.flatMap((tab) => [tab.route, ...list(tab.match)]), ...(section.match ?? [])];
            return [{ ...section, tabs, href: route(landing.route, landing.params), active: patterns.some((p) => route().current(p)) }];
        }),
    })).filter((group) => group.sections.length > 0);

    return { groups, query, onTab, visible };
}

/** A button of the phone's bottom bar: one screen, shown to whoever holds its permission. */
export type PhoneTab = { label: string; icon: LucideIcon; route: string; permission?: string | string[]; match?: string | string[]; roleKey?: string; module?: 'sales'; employeeOnly?: boolean };

const PHONE_TABS = {
    dashboard: { label: 'الرئيسية', icon: LayoutGrid, route: 'club.dashboard', permission: 'dashboard.view' },
    reception: { label: 'الاستقبال', icon: ScanLine, route: 'club.reception', permission: 'checkin.perform' },
    members: { label: 'المشتركين', icon: Users, route: 'club.members.index', permission: 'members.view', match: ['club.members.*', 'club.subscriptions.*'] },
    pos: { label: 'نقطة البيع', icon: Store, route: 'club.pos.index', permission: 'pos.sell', match: 'club.pos.*', module: 'sales' },
    checkins: { label: 'سجل الدخول', icon: DoorOpen, route: 'club.checkins.index', permission: 'checkin.view', match: 'club.checkins.*' },
    trainer: { label: 'حصصي', icon: CalendarCheck, route: 'club.trainer', permission: 'classes.view', match: 'club.trainer.*', roleKey: 'trainer' },
    schedule: { label: 'جدول النادي', icon: CalendarDays, route: 'club.schedule.index', permission: 'classes.view', match: ['club.schedule.*', 'club.sessions.*'] },
    pt: { label: 'تدريب شخصي', icon: UserRound, route: 'club.pt.index', permission: ['pt.view', 'pt.sessions', 'pt.manage'], match: 'club.pt.*' },
    nutrition: { label: 'مشتركاتي', icon: Apple, route: 'club.nutrition.index', permission: ['nutrition.view', 'nutrition.view_all'], match: 'club.nutrition.*' },
    training: { label: 'متدرباتي', icon: Dumbbell, route: 'club.training.index', permission: ['training.files', 'training.view_all'], match: 'club.training.*' },
    memberships: { label: 'الاشتراكات', icon: Ticket, route: 'club.memberships.index', permission: 'memberships.view', match: 'club.memberships.*' },
    sales: { label: 'المبيعات', icon: ShoppingBag, route: 'club.invoices.index', permission: 'invoices.view', match: ['club.invoices.*', 'club.credit-notes.*'] },
    // Her shifts (2026-12-09): shown to an account linked to an employee file, whatever its permissions.
    mine: { label: 'دوامي', icon: Clock, route: 'club.my-shifts', employeeOnly: true },
} satisfies Record<string, PhoneTab>;
type PhoneTabKey = keyof typeof PHONE_TABS;

/** Each role's own day first; a custom role, the owner and the manager get the first screens they hold. */
const PHONE_TABS_BY_ROLE: Record<string, PhoneTabKey[]> = {
    // «دوامي» takes the fourth place for an account with an employee file (2026-12-09); without one, the screen it
    // displaced comes back; either way what is not on the bar stays one tap away in «المزيد».
    reception: ['reception', 'members', 'pos', 'mine', 'checkins'],
    trainer: ['trainer', 'training', 'pt', 'mine', 'schedule', 'members'],
    nutritionist: ['nutrition', 'mine'],
    cashier: ['pos', 'members', 'memberships', 'mine'],
};
const PHONE_TABS_FALLBACK: PhoneTabKey[] = ['dashboard', 'reception', 'members', 'pos', 'trainer', 'nutrition', 'schedule', 'memberships', 'sales', 'checkins', 'pt'];

/** At most four screens: «المزيد» (the full menu) takes the fifth place. */
const PHONE_TAB_COUNT = 4;

/**
 * The phone's bottom bar (under lg): the screens this user works in all day, by role and then by what they hold, and
 * which one is open. Hiding a screen here changes nothing on the server: each page keeps its own permission.
 */
export function usePhoneTabs(): { tabs: (PhoneTab & { href: string; active: boolean })[] } {
    const { auth, modules } = useShared();
    const can = useCan();
    const roleKey = auth?.user.role_key ?? '';

    const visible = (tab: PhoneTab) => (tab.employeeOnly ? Boolean(auth?.user.employee_id) : list(tab.permission).some(can))
        && (!tab.roleKey || tab.roleKey === roleKey || can('classes.manage'))
        && (!tab.module || modules[tab.module]);

    const keys = [...(PHONE_TABS_BY_ROLE[roleKey] ?? []), ...PHONE_TABS_FALLBACK];
    const tabs = [...new Set(keys)].map((key) => PHONE_TABS[key] as PhoneTab).filter(visible).slice(0, PHONE_TAB_COUNT);

    return {
        tabs: tabs.map((tab) => ({ ...tab, href: route(tab.route), active: [tab.route, ...list(tab.match)].some((p) => route().current(p)) })),
    };
}

/**
 * The tab bar of the current page: the visible tabs of the section one of whose tabs this page is, and the
 * active one. Detail pages (an invoice, a session) are not tabs and get no bar. A view-tab route opened without
 * its parameter shows its first visible view.
 */
export function useSectionTabs(): { tabs: NavTab[]; active: NavTab | undefined; query: URLSearchParams } {
    const { groups, query, onTab, visible } = useNavigation();
    const section = groups.flatMap((group) => group.sections).find((s) => s.tabs.some((tab) => route().current(tab.route)));
    const tabs = section?.tabs.filter((tab) => !tab.menuOnly) ?? PAGE_GROUPS.map((g) => g.filter(visible)).find((g) => g.some((tab) => route().current(tab.route))) ?? [];
    return { tabs, active: tabs.find(onTab) ?? tabs.find((tab) => route().current(tab.route)), query };
}
