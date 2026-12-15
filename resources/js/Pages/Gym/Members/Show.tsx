import { Link, router, useForm, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useState, type FormEvent, type ReactNode } from 'react';
import QRCode from 'react-qr-code';
import {
    AlertTriangle, CalendarPlus, CreditCard, Download, FileText, HeartPulse, KeyRound, MessageCircle, MoreVertical, Pencil, Phone, Plus, QrCode, RefreshCw,
    Send, ShieldCheck, Snowflake, Trash2, UserRound, Wallet, Repeat, Play, Ban, Fingerprint, Copy, Link2, Dumbbell,
} from 'lucide-react';
import PaymentPicker, { paymentNote, type SaleMethod } from '@/Components/Gym/PaymentPicker';
import { QuoteBox, useQuote } from '@/Components/Gym/Quote';
import ClubLayout from '@/Layouts/ClubLayout';
import { clientKey } from '@/Components/Inventory/parts';
import { BackLink, Badge, Button, Card, CardHeader, ChoiceCard, ConfirmAction, EmptyState, Field, FlatCards, Input, Modal, Notice, PageHeader, Select, StatCard, StatGrid, Tabs, Textarea, FileInput } from '@/Components/ui';
import SendInvoiceWhatsApp from '@/Components/Messaging/SendInvoiceWhatsApp';
import { Dropdown, DropdownItem, DropdownSeparator } from '@/Components/ui/Dropdown';
import { useCan, useCurrency } from '@/hooks/useShared';
import { bookingCount, date, money, whatsappUrl, dayCount, isoDate, time, timesCount } from '@/lib/format';
import { bookingStatus, checkinReason, invoiceStatus, invoiceType, label, memberStatus, membershipKind, membershipStatus, messageStatus, paymentMethod, paymentStatus } from '@/lib/labels';
import type { Option } from '@/types';
import { roleForService, teamFor, type TeamOption } from '@/lib/team';
import { SOURCES } from './Form';
import { postJson } from '@/lib/http';
import { PrintLink } from '@/Components/Printing/PrintButton';
import useDialogRequest from '@/hooks/useDialogRequest';
import DeviceReset, { type DeviceResetStep } from '@/Components/Devices/DeviceReset';
import DeviceRemove, { removalRunning } from '@/Components/Devices/DeviceRemove';
import DeviceAccessStatus, { accessSending } from '@/Components/Devices/DeviceAccessStatus';
import { requestSummary, type MembershipRequestRow } from '@/Pages/Gym/MembershipRequests/Index';
import { pendingTransferWarning, type PendingTransfer } from '@/lib/invoice-words';

/* ───────────────────────── types ───────────────────────── */

interface MembershipItem {
    id: number;
    plan: string;
    plan_id: number;
    kind: string;
    status: string;
    starts_on: string;
    ends_on: string;
    days_left: number;
    sessions_total: number | null;
    sessions_used: number;
    sessions_left: number | null;
    /** The price, discount, credit and invoice: only to whoever sells memberships or sees the invoices (seesMoney). */
    total?: string;
    discount?: string;
    credit_applied?: string;
    freeze_days_used: number;
    freezes_count: number;
    freeze_allowed: boolean;
    max_freeze_days: number;
    max_freezes?: number;
    /** Why no other freeze is allowed (the plan's freezes or days all used), else null. */
    freeze_refusal?: string | null;
    freezes?: FreezeItem[];
    invoice_id?: number | null;
    /** False when the invoice is another branch's and this user is tied to a branch. */
    invoice_reachable: boolean;
    cancel_reason: string | null;
    activated_at: string | null;
    created_at: string | null;
    /** Waiting for her first day (2026-12-10): starts on her enrolment or first entry. */
    waiting?: boolean;
    /** Not used yet, not frozen: its start date may change (directly, or by a request). */
    can_change_start?: boolean;
    /** The plans above this one («الانتقال لباقة أعلى»). */
    upgrade_plan_ids?: number[];
}

interface FreezeItem {
    id: number;
    starts_on: string;
    planned_end_on: string | null;
    ended_on: string | null;
    days: number | null;
    reason: string | null;
    by: string | null;
    state: 'scheduled' | 'running' | 'ended';
}

interface PlanItem {
    id: number;
    name: string;
    type: string;
    type_label: string;
    duration_label: string;
    price: string;
    signup_fee: string;
    sessions_limit: number | null;
    is_active: boolean;
}

interface MemberDetail {
    id: number;
    member_no: string;
    full_name: string;
    phone: string;
    phone_display: string;
    email: string | null;
    status: string;
    photo_url: string | null;
    photo_download_url?: string | null;
    photo_has_original?: boolean;
    joined_on: string | null;
    last_check_in_at: string | null;
    membership: MembershipItem | null;
    gender: string | null;
    national_id: string | null;
    nationality: string | null;
    address: string | null;
    emergency_contact_name: string | null;
    emergency_contact_phone: string | null;
    goals: string | null;
    source: string | null;
    notes: string | null;
    whatsapp_opt_in: boolean;
    marketing_opt_in: boolean;
    phone_alt: string | null;
    branch_id: number | null;
    date_of_birth: string | null;
    health_notes: string | null;
    /** Her health answers (HealthQuestions::present), to whom her health notes are shown. */
    health: MemberHealth | null;
    branch: string | null;
    has_portal_access: boolean;
    qr_token: string | null;
    /** What she owes: only with invoices.view. */
    balance?: string;
}

type LoyaltyData = { enabled: false } | {
    enabled: boolean; balance: number; worth: string; min_redeem: number; value_per_100: string; expiring: number;
    entries: { id: number; kind: string; label: string; points: number; note: string | null; expires_on: string | null; invoice_id: number | null; by: string | null; at: string }[];
    codes: { code: string; value: string; valid_until: string | null; used: boolean }[];
};

interface Props {
    /** Whether what members paid reaches this user (selling memberships or the invoices): not a view-only trainer. */
    seesMoney: boolean;
    member: MemberDetail;
    memberships: MembershipItem[];
    /** Approval requests still open on her memberships (2026-12-10). */
    membershipRequests: MembershipRequestRow[];
    events: { type: string; data: Record<string, unknown> | null; user: string | null; at: string; membership_id: number }[];
    /** `reachable` is false for another branch's invoice or payment, seen by a user tied to a branch: shown, not opened. */
    invoices: { id: number; number: string; type: string; status: string; total: string; paid_total: string; issue_date: string; balance: string; reachable: boolean; pending_transfer: PendingTransfer | null }[];
    loyalty: LoyaltyData;
    payments: { id: number; receipt_number: string | null; kind: string; method: string; status: string; amount: string; reference: string | null; paid_at: string | null; invoice_id: number | null; reachable: boolean }[];
    bookings: { id: number; status: string; source: string; program: string | null; starts_at: string | null; session_id: number }[];
    checkins: { id: number; method: string; result: string; reason: string | null; at: string }[];
    documents: { id: number; type: string; title: string; original_name: string | null; size: number; uploaded_by: string | null; created_at: string; expires_on: string | null }[];
    notes: { id: number; channel: string; direction: string; body: string; user: string | null; at: string; follow_up_on: string | null }[];
    messages: { id: number; direction: string; type: string; template_key: string | null; body: string | null; status: string; error_code: string | null; at: string }[];
    credentials: { id: number; type: string; identifier: string; label: string | null; is_active: boolean }[];
    pt: { id: number; status: string; sessions_total: number; sessions_used: number; price: string | null; package: string | null; trainer: string | null; expires_on: string | null; starts_on?: string | null; service?: 'training' | 'nutrition'; whatsapp_group?: boolean }[];
    plans: PlanItem[];
    ptPackages: { id: number; name: string; sessions_count: number; price: string; service?: string; trainer_id?: number | null }[];
    trainers: TeamOption[];
    templates: { key: string; name: string; body: string }[];
    onlinePayments: boolean;
    /** «ملف التدريب»: her trainer (a trainee of hers) or whoever sees every training file opens it. */
    trainingFile: boolean;
    /** A membership sent to pay from afar and not paid yet: nothing is sold or owed until she pays. */
    paymentLink: { id: number; channel: string; plan: string | null; amount: string; url: string | null; created_at: string } | null;
}

type TabKey = 'memberships' | 'finance' | 'attendance' | 'pt' | 'loyalty' | 'documents' | 'crm' | 'whatsapp' | 'access';

/* ───────────────────────── helpers ───────────────────────── */

const EVENT_LABELS: Record<string, string> = {
    created: 'إنشاء الطلب وإصدار الفاتورة',
    activated: 'تفعيل بعد تأكيد الدفع',
    started: 'بدء الفترة',
    frozen: 'تجميد',
    freeze_scheduled: 'جدولة تجميد',
    freeze_cancelled: 'إلغاء تجميد مجدول',
    resumed: 'استئناف',
    cancelled: 'إلغاء',
    expired: 'انتهاء',
    upgraded: 'الانتقال لباقة أعلى',
    started_on_activation: 'بدأت بأول حضور',
    start_changed: 'تعديل تاريخ البداية',
};

const DOC_TYPES: Record<string, string> = { contract: 'عقد', id: 'هوية', medical: 'تقرير طبي', waiver: 'إقرار وإخلاء مسؤولية', other: 'أخرى' };
const CHANNELS: Record<string, string> = { call: 'مكالمة', whatsapp: 'واتساب', sms: 'رسالة نصية', email: 'بريد', visit: 'زيارة', note: 'ملاحظة' };
const DIRECTIONS: Record<string, string> = { outbound: 'صادر', inbound: 'وارد', internal: 'داخلي' };
const CREDENTIAL_TYPES: Record<string, string> = { card: 'بطاقة RFID', fingerprint: 'بصمة (رقم المستخدم بالجهاز)', pin: 'رمز سري', barcode: 'باركود' };
const PT_STATUS: Record<string, [string, 'amber' | 'green' | 'gray' | 'red' | 'blue']> = {
    pending: ['بانتظار الدفع', 'amber'],
    active: ['نشطة', 'green'],
    completed: ['مكتملة', 'blue'],
    expired: ['منتهية', 'gray'],
    cancelled: ['ملغاة', 'red'],
};

function kb(size: number): string {
    return size > 1024 * 1024 ? `${(size / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(size / 1024))} KB`;
}

/* ───────────────────────── page ───────────────────────── */

export default function MemberShow(props: Props) {
    const { member, memberships } = props;
    const can = useCan();
    const currency = useCurrency();
    // «الملفات» from the nutrition file opens her documents (?tab=documents); a tab she cannot see falls back to the first (shown).
    const [tab, setTab] = useState<TabKey>(() => (new URLSearchParams(typeof window === 'undefined' ? '' : window.location.search).get('tab') as TabKey | null) ?? 'memberships');
    const [deleting, setDeleting] = useState(false);
    const [sellOpen, setSellOpen] = useState(false);
    const [qrOpen, setQrOpen] = useState(false);
    const [portalOpen, setPortalOpen] = useState(false);

    // The controller may not eager-load currentMembership; derive it from the list as a fallback.
    // A membership waiting for her first day (2026-12-10) is what she holds until she comes.
    const current = member.membership ?? memberships.find((m) => m.status === 'active' || m.status === 'frozen') ?? memberships.find((m) => m.waiting) ?? null;
    const [statusLabel, statusTone] = current ? (memberships.find((m) => m.id === current.id)?.waiting ? ['تنتظر أول حضور', 'violet' as const] : label(membershipStatus, current.status)) : ['بدون اشتراك ساري', 'gray' as const];
    const [personLabel, personTone] = label(memberStatus, member.status);
    const hasPending = memberships.some((m) => m.status === 'pending');

    const tabs = useMemo(() => {
        const list: { key: TabKey; label: string; count?: number | null }[] = [
            { key: 'memberships', label: 'الاشتراكات', count: memberships.length },
        ];
        if (can('invoices.view')) list.push({ key: 'finance', label: 'الفواتير والدفعات', count: props.invoices.length });
        list.push({ key: 'attendance', label: 'الحضور والحجوزات', count: props.bookings.length });
        if ('balance' in props.loyalty) list.push({ key: 'loyalty', label: 'نقاط الولاء', count: props.loyalty.balance });
        if (can('pt.sell') || props.pt.length > 0) list.push({ key: 'pt', label: 'التدريب الشخصي', count: props.pt.length });
        if (can('members.documents')) list.push({ key: 'documents', label: 'المستندات', count: props.documents.length });
        list.push({ key: 'crm', label: 'سجل التواصل', count: props.notes.length });
        if (can('whatsapp.view_all') || can('whatsapp.view_reports') || can('whatsapp.send')) list.push({ key: 'whatsapp', label: 'واتساب', count: props.messages.length });
        if (can('members.manage')) list.push({ key: 'access', label: 'وسائل الدخول', count: props.credentials.length });
        return list;
    }, [can, memberships.length, props]);
    const shown: TabKey = tabs.some((t) => t.key === tab) ? tab : 'memberships';

    const removal = useDialogRequest();
    const deleteMember = () => removal.send('delete', route('club.members.destroy', member.id), () => setDeleting(false));
    const contact: [string, ReactNode][] = [
        ['الهاتف', <a href={`tel:+${member.phone}`} className="num hover:underline">{member.phone_display}</a>],
        ['هاتف إضافي', member.phone_alt ? <span className="num">{member.phone_alt}</span> : '—'],
        ['البريد', member.email ? <span dir="ltr">{member.email}</span> : '—'],
        ['العنوان', member.address ?? '—'],
        ['الفرع', member.branch ?? '—'],
        ['تاريخ الميلاد', date(member.date_of_birth)],
        ['الرقم المدني', member.national_id ? <span className="num">{member.national_id}</span> : '—'],
        ['الجنسية', member.nationality ?? '—'],
        ['مصدر التسجيل', member.source ? (SOURCES[member.source] ?? member.source) : '—'],
    ];

    return (
        <ClubLayout title={member.full_name}>
            <PageHeader
                back={<BackLink href={route('club.members.index')}>المشتركين</BackLink>}
                title="ملف المشترك"
                subtitle={<><span className="num">{member.member_no}</span> · <span className="num">{member.phone_display}</span>{member.joined_on && <> · مشترك منذ {date(member.joined_on)}</>}</>}
                actions={
                    <>
                        <Button variant="outline" href={whatsappUrl(member.phone)} external icon={<MessageCircle />}>واتساب</Button>
                        {props.trainingFile && <Button variant="outline" href={route('club.training.show', member.id)} icon={<Dumbbell />}>ملف التدريب</Button>}
                        {can('invoices.view') && <Button variant="outline" href={route('club.reports.show', { report: 'member-statement', member_id: member.id, range: 'year' })} icon={<FileText />}>كشف الحساب</Button>}
                        {can('memberships.sell') && member.status !== 'blocked' && (
                            <Button icon={<CalendarPlus />} onClick={() => setSellOpen(true)}>{memberships.length > 0 ? 'تجديد / بيع اشتراك' : 'بيع اشتراك'}</Button>
                        )}
                        {(member.qr_token || can('members.manage') || can('members.delete')) && (
                            <Dropdown label="المزيد" panelClassName="w-52" trigger={() => <span className="grid size-10 touch:size-11 place-items-center rounded-[10px] border border-[#dcdcdc] bg-white text-[#111] hover:bg-[#fafafa]"><MoreVertical className="size-[18px]" /></span>}>
                                {(close) => (
                                    <>
                                        {member.qr_token && <DropdownItem onClick={() => { close(); setQrOpen(true); }}><QrCode className="text-[#6b7280]" /> رمز الدخول QR</DropdownItem>}
                                        {can('members.manage') && (
                                            <>
                                                <DropdownItem onClick={() => { close(); setPortalOpen(true); }}><KeyRound className="text-[#6b7280]" /> {member.has_portal_access ? 'كلمة مرور البوابة' : 'تفعيل بوابة المشترك'}</DropdownItem>
                                                <DropdownItem href={route('club.members.edit', member.id)}><Pencil className="text-[#6b7280]" /> تعديل البيانات</DropdownItem>
                                            </>
                                        )}
                                        {can('members.delete') && (
                                            <>
                                                <DropdownSeparator />
                                                <DropdownItem destructive onClick={() => { close(); removal.clear(); setDeleting(true); }}><Trash2 /> حذف المشترك</DropdownItem>
                                            </>
                                        )}
                                    </>
                                )}
                            </Dropdown>
                        )}
                    </>
                }
            />

            {props.paymentLink && <PaymentLinkCard link={props.paymentLink} member={member} />}

            <StatGrid className="mb-6">
                <StatCard label="الاشتراك الحالي" value={current ? dayCount(current.days_left) : '—'} hint={current ? `${current.plan} · حتى ${date(current.ends_on)}` : hasPending ? 'طلب بانتظار الدفع' : 'لا اشتراك ساري'} icon={<CalendarPlus />} tone={current ? 'green' : 'gray'} />
                {member.balance !== undefined ? (
                    <StatCard label="الرصيد المستحق" value={money(member.balance, currency)} icon={<Wallet />} tone={Number(member.balance) > 0 ? 'red' : 'green'} />
                ) : (
                    <StatCard label="الحالة" value={personLabel} icon={<UserRound />} tone={personTone === 'green' ? 'green' : 'gray'} />
                )}
                <StatCard label="الحصص المتبقية" value={current?.sessions_left ?? (current ? 'غير محدودة' : '—')} icon={<Repeat />} tone="blue" />
                <StatCard label="آخر دخول" value={member.last_check_in_at ?? '—'} icon={<Fingerprint />} tone="violet" />
            </StatGrid>

            <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <div className="min-w-0 space-y-6">
                    <Card padded={false} className="p-6 text-center">
                        {member.photo_url ? (
                            <img src={member.photo_url} alt="" loading="lazy" decoding="async" className="mx-auto size-24 rounded-full object-cover ring-4 ring-[#f5f3ff]" />
                        ) : (
                            <span className="mx-auto grid size-24 place-items-center rounded-full bg-[#f5f3ff] text-[28px] font-bold text-[#6d28d9]">{member.full_name.trim()[0]}</span>
                        )}
                        {member.photo_download_url && (
                            <a href={member.photo_download_url} className="mt-2 inline-block text-[12px] text-[#6b7280] underline-offset-2 hover:text-[#111] hover:underline">
                                {member.photo_has_original ? 'تنزيل الصورة الأصلية' : 'تنزيل الصورة'}
                            </a>
                        )}
                        <p className="mt-4 text-[17px] font-bold text-[#111]">{member.full_name}</p>
                        <p className="mt-1 font-mono text-[12px] text-[#9ca3af]">{member.member_no}</p>
                        <div className="mt-2 flex flex-wrap justify-center gap-2">
                            <Badge tone={statusTone}>{statusLabel}</Badge>
                            {member.status !== 'active' && <Badge tone={personTone}>{personLabel}</Badge>}
                            {hasPending && <Badge tone="amber">طلب بانتظار الدفع</Badge>}
                            {member.health?.any_yes && <Badge tone="amber"><HeartPulse />تنبيه صحي</Badge>}
                        </div>
                    </Card>
                    <FactCard icon={<Phone />} title="بيانات الاتصال" rows={contact} />
                    <FactCard icon={<HeartPulse />} title="الطوارئ والصحة" rows={[
                        ['جهة الطوارئ', member.emergency_contact_name ?? '—'],
                        ['هاتف الطوارئ', member.emergency_contact_phone ? <span className="num">{member.emergency_contact_phone}</span> : '—'],
                        ['ملاحظات صحية', member.health_notes ? <span className="whitespace-pre-line text-[#b91c1c]">{member.health_notes}</span> : '—'],
                    ]}>
                        <HealthAnswersBlock health={member.health} />
                    </FactCard>
                    <FactCard icon={<ShieldCheck />} title="الموافقات والبوابة" rows={[
                        ['رسائل الخدمة (واتساب)', <Badge tone={member.whatsapp_opt_in ? 'green' : 'gray'}>{member.whatsapp_opt_in ? 'موافق' : 'غير موافق'}</Badge>],
                        ['الرسائل التسويقية', <Badge tone={member.marketing_opt_in ? 'green' : 'gray'}>{member.marketing_opt_in ? 'موافق' : 'غير موافق'}</Badge>],
                        ['بوابة المشترك', <Badge tone={member.has_portal_access ? 'green' : 'amber'}>{member.has_portal_access ? 'مفعّلة' : 'غير مفعّلة'}</Badge>],
                    ]} />
                    {(member.goals || member.notes) && (
                        <Card padded={false} className="space-y-3 p-6">
                            {member.goals && <Note title="الأهداف">{member.goals}</Note>}
                            {member.notes && <Note title="ملاحظات داخلية">{member.notes}</Note>}
                        </Card>
                    )}
                </div>

                <Card padded={false} className="min-w-0 overflow-hidden lg:col-span-2">
                    <div className="px-5"><Tabs tabs={tabs} value={shown} onChange={setTab} /></div>
                    <div className="p-5">
                        <FlatCards>
                            {shown === 'memberships' && <MembershipsTab {...props} onSell={() => setSellOpen(true)} />}
                            {shown === 'finance' && <FinanceTab {...props} />}
                            {shown === 'attendance' && <AttendanceTab {...props} />}
                            {shown === 'pt' && <PtTab {...props} />}
                            {shown === 'loyalty' && 'balance' in props.loyalty && <LoyaltyTab memberId={member.id} loyalty={props.loyalty} />}
                            {shown === 'documents' && <DocumentsTab {...props} />}
                            {shown === 'crm' && <CrmTab {...props} />}
                            {shown === 'whatsapp' && <WhatsAppTab {...props} />}
                            {shown === 'access' && <AccessTab {...props} />}
                        </FlatCards>
                    </div>
                </Card>
            </div>

            <SellModal open={sellOpen} onClose={() => setSellOpen(false)} member={member} current={current} plans={props.plans} hasMemberships={memberships.length > 0} onlinePayments={props.onlinePayments} />

            <Modal open={qrOpen} onClose={() => setQrOpen(false)} title="رمز الدخول QR" size="compact">
                {member.qr_token && (
                    <div className="flex flex-col items-center gap-4 py-2">
                        <div className="card p-4">
                            <QRCode value={member.qr_token} size={200} />
                        </div>
                        <p className="text-center text-sm text-muted">تظهر هذه الشيفرة أيضًا في بوابة المشترك، وتُقرأ عند البوابة أو في الاستقبال.</p>
                        <ConfirmAction
                            url={route('club.members.rotate-qr', member.id)}
                            title="إصدار رمز جديد"
                            message="سيتوقف الرمز الحالي عن العمل فورًا (مثلًا عند مشاركته أو فقدان الجوال)."
                            confirmLabel="إصدار رمز جديد"
                            icon={<RefreshCw className="size-4" />}
                        >
                            إصدار رمز جديد
                        </ConfirmAction>
                    </div>
                )}
            </Modal>

            <Modal open={deleting} onClose={() => setDeleting(false)} size="confirm" title="حذف المشترك" footer={<><Button variant="outline" onClick={() => setDeleting(false)} disabled={removal.busy}>إلغاء</Button><Button variant="danger" loading={removal.busy} onClick={deleteMember}>حذف</Button></>}>
                <p className="text-sm text-[#4b4b4b]">سيُحذف ملف {member.full_name}. لا يمكن حذف مشترك لديه اشتراك ساري.</p>
                {removal.error && <p className="mt-2 text-sm text-red-600" role="alert">{removal.error}</p>}
            </Modal>

            <PortalPasswordModal open={portalOpen} onClose={() => setPortalOpen(false)} memberId={member.id} hasAccess={member.has_portal_access} />
        </ClubLayout>
    );
}

/* ───────────────────────── profile column ───────────────────────── */

/** A card of facts in the profile column: a titled list of label and value rows. */
function FactCard({ icon, title, rows, children }: { icon: ReactNode; title: string; rows: [string, ReactNode][]; children?: ReactNode }) {
    return (
        <Card padded={false} className="p-6">
            <h3 className="mb-4 flex items-center gap-2 text-sm font-bold text-[#111] [&_svg]:size-4 [&_svg]:text-[#6d28d9]">{icon}{title}</h3>
            {children}
            <ul className="space-y-3 text-sm">
                {rows.map(([label, value]) => (
                    <li key={label} className="flex items-center justify-between gap-3">
                        <span className="shrink-0 text-[#6b7280]">{label}</span>
                        <span className="min-w-0 truncate text-end text-[#111]">{value}</span>
                    </li>
                ))}
            </ul>
        </Card>
    );
}

interface MemberHealth {
    answers: { key: string; label: string; answer: 'yes' | 'no' | null; detail: string | null }[];
    any_yes: boolean;
    answered_at: string | null;
    source: string | null;
    source_label: string | null;
}

/**
 * Her answers to the health questionnaire, above her health notes: a clear warning when any is «نعم» (each with its
 * detail first), when and where she answered; «لم تُجب بعد» when she never did.
 */
function HealthAnswersBlock({ health }: { health: MemberHealth | null }) {
    if (!health) {
        return <div className="mb-4"><Badge tone="gray">الأسئلة الصحية: لم تُجب بعد</Badge></div>;
    }
    const yes = health.answers.filter((a) => a.answer === 'yes');
    return (
        <div className="mb-4 space-y-2 border-b border-line pb-4">
            {health.any_yes ? (
                <div className="rounded-[10px] border border-amber-300 bg-amber-50 p-3">
                    <p className="flex items-center gap-1.5 text-[13px] font-bold text-amber-800"><AlertTriangle className="size-4 shrink-0" />تنبيه صحي: انتبهي قبل التمرين</p>
                    <ul className="mt-1.5 space-y-1 text-[13px] text-[#78350f]">
                        {yes.map((a) => <li key={a.key}><b>{a.label}</b>{a.detail ? `: ${a.detail}` : ''}</li>)}
                    </ul>
                </div>
            ) : (
                <Badge tone="green">الأسئلة الصحية: لا شيء يُذكر</Badge>
            )}
            <ul className="space-y-1.5 text-[13px]">
                {health.answers.filter((a) => a.answer !== 'yes').map((a) => (
                    <li key={a.key} className="flex items-center justify-between gap-3">
                        <span className="min-w-0 text-[#6b7280]">{a.label}</span>
                        <span className="shrink-0 text-[#111]">{a.answer === 'no' ? 'لا' : '—'}</span>
                    </li>
                ))}
            </ul>
            {health.answered_at && (
                <p className="text-[12px] text-[#9ca3af]">أُجيبت <span className="num">{health.answered_at}</span>{health.source_label ? ` · ${health.source_label}` : ''}</p>
            )}
        </div>
    );
}

function Note({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="rounded-[10px] bg-[#fafafa] p-3 text-start text-[13px]">
            <p className="mb-1 text-[12px] font-semibold text-[#6b7280]">{title}</p>
            <p className="whitespace-pre-line text-[#111]">{children}</p>
        </div>
    );
}

/* ───────────────────────── memberships ───────────────────────── */

function MembershipsTab({ memberships, events, plans, member, onSell, membershipRequests }: Props & { onSell: () => void }) {
    const can = useCan();
    const currency = useCurrency();
    const [freezeFor, setFreezeFor] = useState<MembershipItem | null>(null);
    const [changeFor, setChangeFor] = useState<MembershipItem | null>(null);
    const [startFor, setStartFor] = useState<MembershipItem | null>(null);
    const [collecting, setCollecting] = useState<MembershipRequestRow | null>(null);
    // A refused approval or withdrawal comes back under «request».
    const requestError = (usePage().props.errors as Record<string, string> | undefined)?.request;
    // One open request per membership: while it is open, no new one is offered on it.
    const openOn = (m: MembershipItem) => membershipRequests.some((r) => r.membership_id === m.id);

    if (memberships.length === 0) {
        return (
            <Card>
                <EmptyState icon={<CalendarPlus className="size-6" />} title="لا توجد اشتراكات بعد" description="بيع أول اشتراك للمشترك؛ يُفعَّل بعد تأكيد الدفع." action={can('memberships.sell') ? <Button onClick={onSell}>بيع اشتراك</Button> : undefined} />
            </Card>
        );
    }

    return (
        <div className="grid gap-6 lg:grid-cols-3">
            <div className="space-y-4 lg:col-span-2">
                {membershipRequests.length > 0 && (
                    <Card>
                        <CardHeader title="طلبات الموافقة المفتوحة" />
                        {requestError && <p className="mb-2 text-sm text-red-600">{requestError}</p>}
                        <ul className="divide-y divide-line">
                            {membershipRequests.map((r) => (
                                <li key={r.id} className="flex flex-wrap items-center gap-2 py-2.5">
                                    <div className="min-w-0 flex-1">
                                        <div className="flex flex-wrap items-center gap-2"><Badge tone="gray">{r.type_label}</Badge><Badge tone={r.status === 'approved' ? 'blue' : 'amber'}>{r.status_label}</Badge></div>
                                        <p className="mt-1 text-sm">{requestSummary(r)}</p>
                                        <p className="text-xs text-muted">السبب: {r.reason} · من {r.requested_by}</p>
                                    </div>
                                    {r.can_collect && <Button size="sm" icon={<Wallet className="size-4" />} onClick={() => setCollecting(r)}>تحصيل {r.due ?? r.difference}</Button>}
                                    {r.can_decide && <Button size="sm" onClick={() => router.post(route('club.membership-requests.approve', r.id), {}, { preserveScroll: true })}>اعتماد</Button>}
                                    {r.can_withdraw && <Button size="sm" variant="ghost" onClick={() => router.post(route('club.membership-requests.withdraw', r.id), {}, { preserveScroll: true })}>سحب</Button>}
                                </li>
                            ))}
                        </ul>
                    </Card>
                )}
                {memberships.map((m) => {
                    const [l, tone] = label(membershipStatus, m.status);
                    const used = m.sessions_total ? Math.min(100, (m.sessions_used / m.sessions_total) * 100) : 0;
                    return (
                        <Card key={m.id}>
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <h3 className="font-semibold">{m.plan}</h3>
                                        <Badge tone={tone}>{l}</Badge>
                                        <Badge tone="gray">{membershipKind[m.kind] ?? m.kind}</Badge>
                                        {m.waiting && <Badge tone="violet">ينتظر أول حضور</Badge>}
                                    </div>
                                    <p className="mt-1 text-sm text-muted">
                                        {date(m.starts_on)} ← {date(m.ends_on)}
                                        {['active', 'frozen'].includes(m.status) && <> · متبقٍ <span className="num">{dayCount(m.days_left)}</span></>}
                                    </p>
                                </div>
                                {m.total !== undefined && (
                                    <div className="text-end">
                                        <p className="font-semibold num">{money(m.total, currency)}</p>
                                        {Number(m.discount) > 0 && <p className="text-xs text-muted">خصم <span className="num">{money(m.discount ?? 0, currency)}</span></p>}
                                        {Number(m.credit_applied) > 0 && <p className="text-xs text-muted">رصيد مستخدم <span className="num">{money(m.credit_applied ?? 0, currency)}</span></p>}
                                    </div>
                                )}
                            </div>

                            {m.sessions_total !== null && (
                                <div className="mt-4">
                                    <div className="mb-1 flex justify-between text-xs text-muted">
                                        <span>الحصص المستخدمة</span>
                                        <span className="num">{m.sessions_used} / {m.sessions_total}</span>
                                    </div>
                                    <div className="h-2 overflow-hidden rounded-full bg-brand-50"><div className="h-full rounded-full bg-brand" style={{ width: `${used}%` }} /></div>
                                </div>
                            )}

                            <div className="mt-4 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted">
                                {m.freezes_count > 0 && <span>تجميد: <span className="num">{timesCount(m.freezes_count)}</span> / <span className="num">{dayCount(m.freeze_days_used)}</span></span>}
                                {m.freeze_allowed && (m.max_freeze_days > 0 || (m.max_freezes ?? 0) > 0) && (
                                    <span>المسموح: {(m.max_freezes ?? 0) > 0 ? <span className="num">{timesCount(m.max_freezes)}</span> : 'مرات غير محدودة'}{m.max_freeze_days > 0 && <> · <span className="num">{dayCount(m.max_freeze_days)}</span></>}</span>
                                )}
                                {m.activated_at && <span>فُعّلت {m.activated_at}</span>}
                                {m.cancel_reason && <span className="text-red-600">سبب الإلغاء: {m.cancel_reason === 'upgraded' ? 'الانتقال لباقة أعلى' : m.cancel_reason === 'invoice_voided' ? 'إلغاء الفاتورة' : m.cancel_reason}</span>}
                            </div>

                            {(m.freezes?.length ?? 0) > 0 && <FreezeHistory membership={m} />}

                            <div className="mt-4 flex flex-wrap gap-2 border-t border-line pt-4">
                                {m.invoice_id && m.invoice_reachable && can('invoices.view') && (
                                    <Button size="sm" variant={m.status === 'pending' ? 'primary' : 'outline'} href={route('club.invoices.show', m.invoice_id)} icon={m.status === 'pending' ? <Wallet className="size-4" /> : <FileText className="size-4" />}>
                                        {m.status === 'pending' ? 'تحصيل الدفعة' : 'الفاتورة'}
                                    </Button>
                                )}
                                {m.status === 'active' && m.freeze_allowed && can('memberships.freeze') && !m.freezes?.some((f) => f.state === 'scheduled') && (
                                    // The plan's freezes or days all used: the reason instead of a button the server would refuse (RCP-13).
                                    m.freeze_refusal ? (
                                        <span className="inline-flex items-center gap-1.5 text-xs text-muted"><Snowflake className="size-3.5" />{m.freeze_refusal}</span>
                                    ) : (
                                        <Button size="sm" variant="outline" icon={<Snowflake className="size-4" />} onClick={() => setFreezeFor(m)}>تجميد</Button>
                                    )
                                )}
                                {m.status === 'frozen' && can('memberships.freeze') && (
                                    <ConfirmAction url={route('club.memberships.resume', m.id)} title="استئناف الاشتراك" message="سيُمدَّد تاريخ الانتهاء بعدد أيام التجميد." confirmLabel="استئناف" tone="primary" icon={<Play className="size-4" />}>
                                        استئناف
                                    </ConfirmAction>
                                )}
                                {(m.upgrade_plan_ids?.length ?? 0) > 0 && (can('memberships.upgrade') || can('memberships.sell')) && !openOn(m) && (
                                    <Button size="sm" variant="outline" icon={<Repeat className="size-4" />} onClick={() => setChangeFor(m)}>{can('memberships.upgrade') ? 'الانتقال لباقة أعلى' : 'طلب انتقال لباقة أعلى'}</Button>
                                )}
                                {m.can_change_start && (can('memberships.start_date') || can('memberships.sell')) && !openOn(m) && (
                                    <Button size="sm" variant="outline" icon={<CalendarPlus className="size-4" />} onClick={() => setStartFor(m)}>{can('memberships.start_date') ? 'تعديل تاريخ البداية' : 'طلب تعديل تاريخ البداية'}</Button>
                                )}
                                {['pending', 'scheduled', 'active', 'frozen'].includes(m.status) && can('memberships.cancel') && (
                                    <ConfirmAction
                                        url={route('club.memberships.cancel', m.id)}
                                        title="إلغاء الاشتراك"
                                        message={m.status === 'pending' ? 'سيتم سحب الطلب وإلغاء فاتورته غير المدفوعة.' : 'يُلغى الاشتراك وحجوزاته القادمة. رد المبلغ (إن وجد) يتم من المالية.'}
                                        reason="سبب الإلغاء"
                                        confirmLabel="إلغاء الاشتراك"
                                        icon={<Ban className="size-4" />}
                                    >
                                        إلغاء
                                    </ConfirmAction>
                                )}
                            </div>
                        </Card>
                    );
                })}
            </div>

            <Card>
                <CardHeader title="سجل الاشتراكات" subtitle="كل تغيير في الحالة" />
                {events.length === 0 ? (
                    <p className="text-sm text-muted">لا أحداث بعد.</p>
                ) : (
                    <ol className="relative space-y-4 border-s border-line ps-5">
                        {events.map((e, i) => (
                            <li key={i} className="relative">
                                <span className="absolute -start-[25px] top-1 size-2.5 rounded-full bg-brand ring-4 ring-white" />
                                <p className="text-sm font-medium">{EVENT_LABELS[e.type] ?? e.type}</p>
                                <p className="text-xs text-muted">{e.at}{e.user ? ` · ${e.user}` : ''}</p>
                                {e.data && typeof e.data.reason === 'string' && <p className="mt-0.5 text-xs text-ink/70">{e.data.reason as string}</p>}
                                {e.data && e.data.days !== undefined && e.data.days !== null && <p className="mt-0.5 text-xs text-ink/70">الأيام: <span className="num">{String(e.data.days)}</span></p>}
                            </li>
                        ))}
                    </ol>
                )}
            </Card>

            <FreezeModal membership={freezeFor} onClose={() => setFreezeFor(null)} />
            <ChangePlanModal membership={changeFor} onClose={() => setChangeFor(null)} plans={plans} memberId={member.id} />
            <StartDateModal membership={startFor} onClose={() => setStartFor(null)} />
            <CollectModal request={collecting} onClose={() => setCollecting(null)} />
        </div>
    );
}

function FreezeHistory({ membership }: { membership: MembershipItem }) {
    const can = useCan();
    const stateLabel: Record<FreezeItem['state'], [string, 'blue' | 'amber' | 'gray']> = { scheduled: ['مجدول', 'blue'], running: ['جارٍ الآن', 'amber'], ended: ['انتهى', 'gray'] };
    return (
        <div className="mt-4 rounded-xl border border-line">
            <p className="border-b border-line px-3 py-2 text-[13px] font-semibold">سجل التجميد</p>
            <ul className="divide-y divide-line">
                {membership.freezes!.map((f) => {
                    const [text, tone] = stateLabel[f.state];
                    const end = f.ended_on ?? f.planned_end_on;
                    return (
                        <li key={f.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2.5 text-[13px]">
                            <div className="min-w-0">
                                <p className="font-medium">
                                    من <span className="num">{date(f.starts_on)}</span>{end ? <> إلى <span className="num">{date(end)}</span></> : ' حتى الاستئناف'}
                                    {f.days !== null && f.state === 'ended' && <span className="text-muted"> · <span className="num">{dayCount(f.days)}</span> أُضيفت للاشتراك</span>}
                                </p>
                                <p className="text-[12px] text-muted">{[f.reason, f.by && `بواسطة ${f.by}`].filter(Boolean).join(' · ') || '—'}</p>
                            </div>
                            <div className="flex items-center gap-2">
                                <Badge tone={tone}>{text}</Badge>
                                {f.state === 'scheduled' && can('memberships.freeze') && (
                                    <ConfirmAction url={route('club.memberships.freeze.cancel', membership.id)} title="إلغاء التجميد المجدول" message="لن يبدأ هذا التجميد، ولا يُحسب من مرات التجميد." confirmLabel="إلغاء التجميد" variant="ghost" size="sm">إلغاء</ConfirmAction>
                                )}
                            </div>
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}

function FreezeModal({ membership, onClose }: { membership: MembershipItem | null; onClose: () => void }) {
    const today = isoDate();
    const form = useForm({ starts_on: today, ends_on: '', reason: '' });
    const left = membership && membership.max_freeze_days > 0 ? membership.max_freeze_days - membership.freeze_days_used : null;
    const days = form.data.ends_on && form.data.starts_on ? Math.round((Date.parse(form.data.ends_on) - Date.parse(form.data.starts_on)) / 86400000) : null;
    const newEnd = membership && days && days > 0 ? new Date(Date.parse(membership.ends_on) + days * 86400000).toISOString().slice(0, 10) : null;
    const errors = form.errors as Record<string, string>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!membership) return;
        form.post(route('club.memberships.freeze', membership.id), { preserveScroll: true, onSuccess: () => { form.reset(); onClose(); } });
    };

    return (
        <Modal
            open={membership !== null}
            onClose={onClose}
            title="تجميد الاشتراك" size="compact"
            footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button onClick={submit} loading={form.processing}>{form.data.starts_on > today ? 'جدولة التجميد' : 'تجميد'}</Button></>}
        >
            <form onSubmit={submit} className="space-y-4">
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label="من تاريخ" error={errors.starts_on} hint={form.data.starts_on > today ? 'تبقى نشطة حتى هذا اليوم' : 'يبدأ اليوم'}>
                        <Input type="date" min={today} max={membership?.ends_on} value={form.data.starts_on} onChange={(e) => form.setData('starts_on', e.target.value)} />
                    </Field>
                    <Field label="تعود في تاريخ" error={errors.ends_on ?? errors.days} hint={left !== null ? `المتاح: ${dayCount(left)} — إن تُرك فارغًا جُمّدت كلها وتُستأنف تلقائيًا بعدها` : 'اتركه فارغًا ليبقى حتى الاستئناف'}>
                        <Input type="date" min={form.data.starts_on || today} value={form.data.ends_on} onChange={(e) => form.setData('ends_on', e.target.value)} />
                    </Field>
                </div>
                {days !== null && days > 0 && (
                    <div className="rounded-xl bg-[#f2f2f0] p-3 text-[13px]">
                        تجميد <b className="num">{dayCount(days)}</b>{newEnd && <> · ينتهي الاشتراك في <b className="num">{date(newEnd)}</b> بدل <span className="num">{date(membership!.ends_on)}</span></>}
                        {left !== null && days > left && <p className="mt-1 text-red-600">أكثر من المتاح ({dayCount(left)}).</p>}
                    </div>
                )}
                <Field label="السبب" error={errors.reason}>
                    <Input value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} placeholder="سفر، ظرف صحي…" />
                </Field>
                <p className="text-[12px] text-muted">تُلغى الحجوزات خلال التجميد وتُستعاد حصصها. يُمدَّد تاريخ الانتهاء تلقائيًا بعدد أيام التجميد الفعلية، ويمكن الاستئناف مبكرًا في أي وقت.</p>
            </form>
        </Modal>
    );
}

/** The payment link she was sent (or a sign-up she has not paid): copy it, send it on WhatsApp, or withdraw it. */
function PaymentLinkCard({ link, member }: { link: NonNullable<Props['paymentLink']>; member: MemberDetail }) {
    const currency = useCurrency();
    const can = useCan();
    const [copied, setCopied] = useState(false);
    const text = link.url ? `مرحبًا ${member.full_name.split(' ')[0]}، رابط دفع اشتراكك${link.plan ? ` في باقة ${link.plan}` : ''} بمبلغ ${money(link.amount, currency)}: ${link.url} — يتفعّل اشتراكك فور الدفع.` : '';
    return (
        <Card className="mb-6 border-[#bfdbfe] bg-[#eff6ff]">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                    <p className="flex items-center gap-2 text-[15px] font-bold text-ink"><Link2 className="size-4" />{({ link: 'رابط دفع أُرسل للمشتركة', whatsapp: 'اشتراك من واتساب لم يُدفع بعد' } as Record<string, string>)[link.channel] ?? 'اشتراك من الموقع لم يُدفع بعد'}</p>
                    <p className="mt-1 text-[13px] text-[#374151]">
                        {link.plan} · <span className="num">{money(link.amount, currency)}</span> · {date(link.created_at)}. لم يُبَع شيء بعد: تُصدر الفاتورة ويُفعَّل الاشتراك تلقائيًا عند الدفع.
                    </p>
                    {link.url && <p dir="ltr" className="mt-2 truncate rounded-lg bg-white px-3 py-1.5 text-[12px] text-[#1d4ed8]">{link.url}</p>}
                </div>
                {link.url && (
                    <div className="flex flex-wrap gap-2">
                        <Button size="sm" variant="outline" icon={<Copy />} onClick={() => { void navigator.clipboard?.writeText(link.url!); setCopied(true); }}>{copied ? 'تم النسخ' : 'نسخ الرابط'}</Button>
                        <Button size="sm" href={whatsappUrl(member.phone, text)} external icon={<MessageCircle />}>إرسال عبر واتساب</Button>
                        {can('memberships.sell') && (
                            <ConfirmAction url={route('club.memberships.link.cancel', link.id)} title="إلغاء رابط الدفع؟" message="لن يفتح الرابط صفحة دفع بعد الآن." confirmLabel="إلغاء الرابط" variant="ghost">
                                إلغاء الرابط
                            </ConfirmAction>
                        )}
                    </div>
                )}
            </div>
        </Card>
    );
}

function SellModal({ open, onClose, member, current, plans, hasMemberships, onlinePayments }: { open: boolean; onClose: () => void; member: MemberDetail; current: MembershipItem | null; plans: PlanItem[]; hasMemberships: boolean; onlinePayments: boolean }) {
    const can = useCan();
    const currency = useCurrency();
    const form = useForm({
        membership_plan_id: current ? String(current.plan_id) : '',
        mode: hasMemberships ? 'renewal' : 'new',
        starts_on: '',
        coupon_code: '',
        discount: '',
        notes: '',
        payment_method: '' as SaleMethod | '',
        payment_reference: '',
        client_key: clientKey(),
    });
    // The manual discount is in the price shown, as the sale takes it (only from who may give one).
    const { quote, loading } = useQuote({ member_id: member.id, membership_plan_id: form.data.membership_plan_id, coupon_code: form.data.coupon_code, discount: can('plans.manage') ? form.data.discount : '' }, open);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        // A new key for the next sale: the one sent is spent (SubmittedOnce).
        form.post(route('club.memberships.store', member.id), { onSuccess: () => { form.reset(); form.setData('client_key', clientKey()); onClose(); } });
    };

    return (
        <Modal
            open={open}
            onClose={onClose}
            title="بيع / تجديد اشتراك" size="large"
            footer={
                <>
                    <Button variant="outline" onClick={onClose}>إلغاء</Button>
                    <Button onClick={submit} loading={form.processing} disabled={!form.data.membership_plan_id || !form.data.payment_method}>{form.data.payment_method === 'link' ? 'إنشاء رابط الدفع' : 'تسجيل الدفع والتفعيل'}</Button>
                </>
            }
        >
            <form onSubmit={submit} className="grid gap-5 md:grid-cols-5">
                <div className="space-y-4 md:col-span-3">
                    {hasMemberships && (
                        <div className="grid grid-cols-2 gap-2">
                            {(['renewal', 'new'] as const).map((m) => (
                                <ChoiceCard key={m} selected={form.data.mode === m} onClick={() => form.setData('mode', m)} className="py-2.5 text-center text-sm">
                                    {m === 'renewal' ? 'تجديد (يبدأ بعد الحالي)' : 'اشتراك بتاريخ محدد'}
                                </ChoiceCard>
                            ))}
                        </div>
                    )}
                    <Field label="الباقة" error={form.errors.membership_plan_id} required>
                        <div className="grid gap-2 sm:grid-cols-2">
                            {plans.map((p) => (
                                <ChoiceCard key={p.id} selected={form.data.membership_plan_id === String(p.id)} onClick={() => form.setData('membership_plan_id', String(p.id))}>
                                    <span className="block text-sm font-medium">{p.name}</span>
                                    <span className="block text-xs text-muted">{p.type_label} · {p.duration_label}{p.sessions_limit ? ` · ${p.sessions_limit} حصة` : ''}</span>
                                    <span className="mt-1 block text-sm font-semibold num">{money(p.price, currency)}</span>
                                </ChoiceCard>
                            ))}
                        </div>
                    </Field>
                    {form.data.mode === 'new' && (
                        <Field label="تاريخ البدء" error={form.errors.starts_on} hint="اتركه فارغًا ليبدأ اليوم. يمكن اختيار يوم سابق حتى 7 أيام. تبقى الفترة كما بيعت ولو تأخر الدفع.">
                            <Input type="date" value={form.data.starts_on} onChange={(e) => form.setData('starts_on', e.target.value)} />
                        </Field>
                    )}
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="كود الخصم" error={form.errors.coupon_code}>
                            <Input dir="ltr" value={form.data.coupon_code} onChange={(e) => form.setData('coupon_code', e.target.value.toUpperCase())} />
                        </Field>
                        {can('plans.manage') && (
                            <Field label="خصم يدوي" error={form.errors.discount}>
                                <Input type="number" step="0.001" min={0} value={form.data.discount} onChange={(e) => form.setData('discount', e.target.value)} />
                            </Field>
                        )}
                    </div>
                    <Field label="ملاحظات" error={form.errors.notes}>
                        <Input value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                    </Field>
                    <PaymentPicker
                        method={form.data.payment_method}
                        reference={form.data.payment_reference}
                        onMethod={(m) => form.setData('payment_method', m)}
                        onReference={(v) => form.setData('payment_reference', v)}
                        errors={form.errors}
                        allowLink={onlinePayments}
                    />
                </div>
                <div className="space-y-3 md:col-span-2">
                    <QuoteBox quote={quote} loading={loading} />
                    <p className="text-xs leading-6 text-muted">{paymentNote(form.data.payment_method)}</p>
                </div>
            </form>
        </Modal>
    );
}

function ChangePlanModal({ membership, onClose, plans, memberId }: { membership: MembershipItem | null; onClose: () => void; plans: PlanItem[]; memberId: number }) {
    const can = useCan();
    // Who may move her up does it now, paid; who may not sends the same thing as a request (2026-12-10).
    const direct = can('memberships.upgrade');
    const form = useForm({ membership_plan_id: '', coupon_code: '', payment_method: '' as SaleMethod | '', payment_reference: '', client_key: clientKey(), type: 'upgrade', reason: '' });
    const { quote, loading } = useQuote(
        { member_id: memberId, membership_plan_id: form.data.membership_plan_id, coupon_code: form.data.coupon_code, upgrade_from: membership?.id ?? null },
        membership !== null,
    );
    const higher = plans.filter((p) => membership?.upgrade_plan_ids?.includes(p.id));
    const upgradeError = (quote as { upgrade_error?: string | null } | null)?.upgrade_error;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!membership) return;
        const done = { preserveScroll: true, onSuccess: () => { form.reset(); form.setData('client_key', clientKey()); onClose(); } };
        if (direct) form.post(route('club.memberships.upgrade', membership.id), done);
        else form.post(route('club.membership-requests.store', membership.id), done);
    };
    const ready = !!form.data.membership_plan_id && !upgradeError && (direct ? !!form.data.payment_method : form.data.reason.trim() !== '');

    return (
        <Modal
            open={membership !== null}
            onClose={onClose}
            title={direct ? 'الانتقال لباقة أعلى' : 'طلب انتقال لباقة أعلى'}
            footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button onClick={submit} loading={form.processing} disabled={!ready}>{direct ? 'تسجيل الدفع وتطبيق الانتقال' : 'إرسال الطلب للإدارة'}</Button></>}
        >
            <form onSubmit={submit} className="space-y-4">
                <p className="text-sm text-muted">تدفع المشتركة سعر الباقة الأعلى ناقص ما دفعته في «{membership?.plan}»، وتُحسب الباقة الأعلى من تاريخ بداية اشتراكها. لا نزول لباقة أقل.</p>
                <Field label="الباقة الأعلى" error={form.errors.membership_plan_id} required>
                    <Select value={form.data.membership_plan_id} onChange={(e) => form.setData('membership_plan_id', e.target.value)} placeholder="اختاري الباقة">
                        {higher.map((p) => <option key={p.id} value={p.id}>{p.name} — {p.duration_label}</option>)}
                    </Select>
                </Field>
                <Field label="كود الخصم" error={form.errors.coupon_code}>
                    <Input dir="ltr" value={form.data.coupon_code} onChange={(e) => form.setData('coupon_code', e.target.value.toUpperCase())} />
                </Field>
                {upgradeError ? <p className="text-sm text-red-600">{upgradeError}</p> : <QuoteBox quote={quote} loading={loading} />}
                {direct ? (
                    <PaymentPicker
                        method={form.data.payment_method}
                        reference={form.data.payment_reference}
                        onMethod={(m) => form.setData('payment_method', m)}
                        onReference={(v) => form.setData('payment_reference', v)}
                        errors={form.errors}
                    />
                ) : (
                    <Field label="السبب" required error={form.errors.reason}><Textarea rows={2} maxLength={255} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} /></Field>
                )}
                {(form.errors as Record<string, string>).request && <p className="text-sm text-red-600">{(form.errors as Record<string, string>).request}</p>}
            </form>
        </Modal>
    );
}

/** A new start date for a membership she has not used yet: now, or as a request (2026-12-10). */
function StartDateModal({ membership, onClose }: { membership: MembershipItem | null; onClose: () => void }) {
    const can = useCan();
    const direct = can('memberships.start_date');
    const form = useForm({ type: 'start_date', starts_on: isoDate(), reason: '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!membership) return;
        const done = { preserveScroll: true, onSuccess: () => { form.reset(); onClose(); } };
        if (direct) form.post(route('club.memberships.start-date', membership.id), done);
        else form.post(route('club.membership-requests.store', membership.id), done);
    };
    const errors = form.errors as Record<string, string>;

    return (
        <Modal open={membership !== null} onClose={onClose} size="compact" title={direct ? 'تعديل تاريخ البداية' : 'طلب تعديل تاريخ البداية'}
            description="لاشتراك لم تدخل به المشتركة بعد. تبقى المدة كما هي."
            footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button onClick={submit} loading={form.processing} disabled={!form.data.reason.trim()}>{direct ? 'حفظ' : 'إرسال الطلب للإدارة'}</Button></>}>
            <form onSubmit={submit} className="space-y-4">
                <Field label="تاريخ البداية الجديد" required error={errors.starts_on}><Input type="date" dir="ltr" min={isoDate()} value={form.data.starts_on} onChange={(e) => form.setData('starts_on', e.target.value)} /></Field>
                <Field label="السبب" required error={errors.reason}><Textarea rows={2} maxLength={255} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} /></Field>
                {errors.request && <p className="text-sm text-red-600">{errors.request}</p>}
            </form>
        </Modal>
    );
}

/** The desk takes the approved difference: the move up is then made exactly as approved. */
function CollectModal({ request, onClose }: { request: MembershipRequestRow | null; onClose: () => void }) {
    const form = useForm({ payment_method: '' as SaleMethod | '', payment_reference: '', client_key: clientKey() });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!request) return;
        form.post(route('club.membership-requests.collect', request.id), { onSuccess: () => { form.reset(); form.setData('client_key', clientKey()); onClose(); } });
    };
    const errors = form.errors as Record<string, string>;

    return (
        <Modal open={request !== null} onClose={onClose} title="تحصيل فرق الانتقال" description={request ? requestSummary(request) : undefined}
            footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button onClick={submit} loading={form.processing} disabled={!form.data.payment_method}>تحصيل {request?.due ?? request?.difference} وتنفيذ الانتقال</Button></>}>
            <form onSubmit={submit} className="space-y-4">
                <PaymentPicker
                    method={form.data.payment_method}
                    reference={form.data.payment_reference}
                    onMethod={(m) => form.setData('payment_method', m)}
                    onReference={(v) => form.setData('payment_reference', v)}
                    errors={form.errors}
                />
                {errors.request && <p className="text-sm text-red-600">{errors.request}</p>}
            </form>
        </Modal>
    );
}

function PortalPasswordModal({ open, onClose, memberId, hasAccess }: { open: boolean; onClose: () => void; memberId: number; hasAccess: boolean }) {
    const form = useForm({ password: '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('club.members.portal-password', memberId), { preserveScroll: true, onSuccess: () => { form.reset(); onClose(); } });
    };
    return (
        <Modal
            open={open}
            onClose={onClose}
            title={hasAccess ? 'تغيير كلمة مرور البوابة' : 'تفعيل بوابة المشترك'} size="compact"
            footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button onClick={submit} loading={form.processing}>حفظ</Button></>}
        >
            <form onSubmit={submit} className="space-y-3">
                <p className="text-sm text-muted">يدخل المشترك إلى البوابة برقم هاتفه وكلمة المرور هذه، ويمكنه تغييرها لاحقًا من ملفه.</p>
                <Field label="كلمة المرور (8 أحرف على الأقل)" error={form.errors.password}>
                    <Input type="text" dir="ltr" autoComplete="new-password" value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} />
                </Field>
            </form>
        </Modal>
    );
}

/* ───────────────────────── finance ───────────────────────── */

function FinanceTab({ invoices, payments }: Props) {
    const can = useCan();
    const currency = useCurrency();
    const [payFor, setPayFor] = useState<Props['invoices'][number] | null>(null);

    return (
        <div className="space-y-6">
            <Card padded={false}>
                <div className="p-5 pb-0"><CardHeader title="الفواتير" /></div>
                {invoices.length === 0 ? <EmptyState title="لا فواتير" /> : (
                    <div className="overflow-x-auto">
                        <table className="table-base">
                            <thead><tr><th>الرقم</th><th>النوع</th><th>التاريخ</th><th>الإجمالي</th><th>المتبقي</th><th>الحالة</th><th /></tr></thead>
                            <tbody>
                                {invoices.map((i) => {
                                    const [l, tone] = label(invoiceStatus, i.status);
                                    const open = ['issued', 'partially_paid'].includes(i.status);
                                    return (
                                        <tr key={i.id}>
                                            <td>
                                                {i.reachable
                                                    ? <Link href={route('club.invoices.show', i.id)} className="font-medium hover:text-brand num">{i.number}</Link>
                                                    : <span className="num">{i.number}<span className="block text-xs text-muted">فرع آخر</span></span>}
                                            </td>
                                            <td>{invoiceType[i.type] ?? i.type}</td>
                                            <td>{date(i.issue_date)}</td>
                                            <td className="num">{money(i.total, currency)}</td>
                                            <td className={`num ${Number(i.balance) > 0 ? 'text-red-600' : ''}`}>{money(i.balance, currency)}</td>
                                            <td><Badge tone={tone}>{l}</Badge></td>
                                            <td className="text-end">
                                                {open && i.reachable && can('payments.record') && <Button size="sm" variant="secondary" icon={<CreditCard className="size-3.5" />} onClick={() => setPayFor(i)}>تحصيل</Button>}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </Card>

            <Card padded={false}>
                <div className="p-5 pb-0"><CardHeader title="الدفعات والإيصالات" /></div>
                {payments.length === 0 ? <EmptyState title="لا دفعات" /> : (
                    <div className="overflow-x-auto">
                        <table className="table-base">
                            <thead><tr><th>الإيصال</th><th>التاريخ</th><th>الطريقة</th><th>المبلغ</th><th>الحالة</th><th /></tr></thead>
                            <tbody>
                                {payments.map((p) => {
                                    const [l, tone] = label(paymentStatus, p.status);
                                    return (
                                        <tr key={p.id}>
                                            <td className="num">{p.receipt_number ?? '—'}</td>
                                            <td className="text-xs">{p.paid_at ?? '—'}</td>
                                            <td>{paymentMethod[p.method] ?? p.method}{p.reference && <span className="block text-xs text-muted num">{p.reference}</span>}</td>
                                            <td className={`num ${p.kind === 'refund' ? 'text-red-600' : ''}`}>{p.kind === 'refund' ? '− ' : ''}{money(p.amount, currency)}</td>
                                            <td><Badge tone={tone}>{p.kind === 'refund' ? (p.status === 'completed' ? 'رد مبلغ' : `رد مبلغ — ${l}`) : l}</Badge></td>
                                            <td className="text-end">
                                                {p.status === 'completed' && p.reachable && can('papers.print') && <PrintLink url={route('club.payments.receipt', p.id)} title={`receipt-${p.id}`} className="text-sm text-brand">الإيصال</PrintLink>}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </Card>

            <RecordPaymentModal invoice={payFor} onClose={() => setPayFor(null)} />
        </div>
    );
}

function RecordPaymentModal({ invoice, onClose }: { invoice: { id: number; number: string; balance: string | null; pending_transfer?: PendingTransfer | null } | null; onClose: () => void }) {
    const currency = useCurrency();
    const form = useForm({ amount: '', method: 'cash', reference: '', notes: '', proof: null as File | null, client_key: '' });
    const warning = pendingTransferWarning(invoice?.pending_transfer, form.data.method, currency);

    // A new key each time it opens: the same form sent twice records one payment (SubmittedOnce).
    useEffect(() => {
        if (invoice) form.setData((d) => ({ ...d, amount: invoice.balance ?? '', client_key: clientKey() }));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [invoice?.id]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!invoice) return;
        form.post(route('club.payments.store', invoice.id), { forceFormData: true, preserveScroll: true, onSuccess: () => { form.reset(); onClose(); } });
    };

    return (
        <Modal
            open={invoice !== null}
            onClose={onClose}
            title={`تحصيل دفعة — ${invoice?.number ?? ''}`} size="compact"
            footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button onClick={submit} loading={form.processing}>تسجيل الدفعة</Button></>}
        >
            <form onSubmit={submit} className="space-y-4">
                <p className="text-sm text-muted">المتبقي: <span className="font-semibold text-ink num">{money(invoice?.balance ?? 0, currency)}</span></p>
                <Field label="المبلغ" error={form.errors.amount} required>
                    <Input type="number" step="0.001" min="0.001" value={form.data.amount} onChange={(e) => form.setData('amount', e.target.value)} />
                </Field>
                <Field label="طريقة الدفع" error={form.errors.method}>
                    <Select value={form.data.method} onChange={(e) => form.setData('method', e.target.value)}>
                        <option value="cash">نقدًا</option>
                        <option value="card">بطاقة (جهاز الشبكة)</option>
                        <option value="bank_transfer">تحويل بنكي</option>
                        <option value="other">أخرى</option>
                    </Select>
                </Field>
                {warning && <Notice tone="amber" icon={<AlertTriangle />}>{warning}</Notice>}
                {form.data.method !== 'cash' && (
                    <Field label={form.data.method === 'card' ? 'رقم العملية من جهاز الشبكة' : 'المرجع'} error={form.errors.reference} required={form.data.method === 'card'}>
                        <Input dir="ltr" value={form.data.reference} onChange={(e) => form.setData('reference', e.target.value)} />
                    </Field>
                )}
                {form.data.method === 'bank_transfer' && (
                    <>
                        <Field label="إثبات التحويل" error={form.errors.proof} hint="يُسجَّل التحويل «بانتظار التأكيد» ولا يُفعَّل الاشتراك حتى تؤكده المالية.">
                            <FileInput accept="image/*,application/pdf" file={form.data.proof} onChange={(f) => form.setData('proof', f)} />
                        </Field>
                    </>
                )}
                <Field label="ملاحظات" error={form.errors.notes}>
                    <Input value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                </Field>
            </form>
        </Modal>
    );
}

/* ───────────────────────── attendance ───────────────────────── */

function AttendanceTab({ bookings, checkins }: Props) {
    const attended = bookings.filter((b) => b.status === 'attended').length;
    const noShow = bookings.filter((b) => b.status === 'no_show').length;
    const rate = attended + noShow > 0 ? Math.round((attended / (attended + noShow)) * 100) : null;

    return (
        <div className="grid gap-6 lg:grid-cols-2">
            <Card padded={false}>
                <div className="p-5 pb-0">
                    <CardHeader title="الحجوزات" subtitle={rate !== null ? `نسبة الحضور ${rate}% (آخر ${bookingCount(bookings.length)})` : undefined} />
                </div>
                {bookings.length === 0 ? <EmptyState title="لا حجوزات" /> : (
                    <div className="overflow-x-auto">
                        <table className="table-base">
                            <thead><tr><th>الحصة</th><th>الموعد</th><th>المصدر</th><th>الحالة</th></tr></thead>
                            <tbody>
                                {bookings.map((b) => {
                                    const [l, tone] = label(bookingStatus, b.status);
                                    return (
                                        <tr key={b.id}>
                                            <td><Link href={route('club.sessions.show', b.session_id)} className="hover:text-brand">{b.program ?? '—'}</Link></td>
                                            <td className="text-xs num">{b.starts_at}</td>
                                            <td className="text-xs text-muted">{{ reception: 'الاستقبال', portal: 'البوابة', website: 'الموقع', trainer: 'المدرب' }[b.source] ?? b.source}</td>
                                            <td><Badge tone={tone}>{l}</Badge></td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </Card>
            <Card padded={false}>
                <div className="p-5 pb-0"><CardHeader title="سجل الدخول" /></div>
                {checkins.length === 0 ? <EmptyState title="لا تسجيلات دخول" /> : (
                    <div className="overflow-x-auto">
                        <table className="table-base">
                            <thead><tr><th>الوقت</th><th>الطريقة</th><th>النتيجة</th></tr></thead>
                            <tbody>
                                {checkins.map((c) => (
                                    <tr key={c.id}>
                                        <td className="text-xs num">{c.at}</td>
                                        <td className="text-xs">{{ manual: 'يدوي', qr: 'QR', card: 'بطاقة', fingerprint: 'بصمة', face: 'الوجه', palm: 'كف اليد', device: 'جهاز البوابة', barcode: 'باركود', pin: 'رمز' }[c.method] ?? c.method}</td>
                                        <td>
                                            <Badge tone={c.result === 'allowed' ? 'green' : 'red'}>{c.result === 'allowed' ? 'مسموح' : checkinReason[c.reason ?? ''] ?? 'مرفوض'}</Badge>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </Card>
        </div>
    );
}

/* ───────────────────────── PT ───────────────────────── */

function PtTab({ pt, ptPackages, trainers, member }: Props) {
    const can = useCan();
    const currency = useCurrency();
    const form = useForm({ pt_package_id: '', trainer_id: '', payment_method: '' as SaleMethod | '', payment_reference: '', client_key: clientKey() });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('club.pt.store', member.id));
    };
    // A nutrition package is sold with a nutritionist, a training one with a trainer.
    const chosen = ptPackages.find((p) => String(p.id) === String(form.data.pt_package_id));
    const service = chosen?.service;
    // Left empty: the package's own coach when it has one, else the coach with the fewest packages (FairAssignment).
    const unchosen = chosen?.trainer_id ? (service === 'nutrition' ? 'أخصائية الباقة' : 'مدرب الباقة') : 'توزيع تلقائي (للأقل مشتركات)';
    const team = teamFor(trainers, roleForService(service), form.data.trainer_id);

    return (
        <div className="grid gap-6 lg:grid-cols-3">
            <Card padded={false} className="lg:col-span-2">
                <div className="p-5 pb-0"><CardHeader title="باقات التدريب الشخصي" actions={can('pt.sessions') || can('pt.manage') ? <Link href={route('club.pt.index')} className="text-sm text-brand">جدولة الجلسات</Link> : undefined} /></div>
                {pt.length === 0 ? <EmptyState title="لا توجد باقات تدريب شخصي" /> : (
                    <div className="overflow-x-auto">
                        <table className="table-base">
                            <thead><tr><th>الباقة</th><th>المدرب / الأخصائية</th><th>الجلسات</th><th>تنتهي</th><th>الحالة</th></tr></thead>
                            <tbody>
                                {pt.map((s) => {
                                    const [l, tone] = PT_STATUS[s.status] ?? [s.status, 'gray'];
                                    return (
                                        <tr key={s.id}>
                                            <td>
                                                {s.package}
                                                <span className="block text-xs text-muted">{s.price !== null && <><span className="num">{money(s.price, currency)}</span> · </>}{s.service === 'nutrition' ? 'متابعة غذائية' : 'تدريب شخصي'}</span>
                                                {s.whatsapp_group && <span className="mt-1 block text-xs text-emerald-700">تُضاف المشتركة إلى مجموعة واتساب تفاعلية مع أخصائيات التغذية طوال فترة الاشتراك</span>}
                                            </td>
                                            <td>{s.trainer ?? '—'}</td>
                                            <td>
                                                {s.sessions_total === 0 ? <span className="text-xs text-muted">بلا جلسات متابعة</span> : (
                                                    <>
                                                        {s.service === 'nutrition' && <span className="block text-[11px] text-muted">جلسات المتابعة</span>}
                                                        <span className="num">{s.sessions_used} / {s.sessions_total}</span>
                                                        <span className="block text-[11px] text-muted">متبقي <span className="num">{Math.max(0, s.sessions_total - s.sessions_used)}</span></span>
                                                    </>
                                                )}
                                            </td>
                                            <td>{s.expires_on ? date(s.expires_on) : s.status === 'pending' ? '—' : 'بلا انتهاء'}</td>
                                            <td><Badge tone={tone}>{l}</Badge></td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </Card>
            {can('pt.sell') && (
                <Card>
                    <CardHeader title="بيع باقة تدريب شخصي أو تغذية" subtitle="تُدفع كاملة الآن وتُفعَّل مباشرة" />
                    <form onSubmit={submit} className="space-y-4">
                        <Field label="الباقة" error={form.errors.pt_package_id} required>
                            <Select value={form.data.pt_package_id} onChange={(e) => {
                                const next = ptPackages.find((p) => String(p.id) === e.target.value)?.service;
                                // The person picked for the other kind of package is not carried over.
                                form.setData((d) => ({ ...d, pt_package_id: e.target.value, trainer_id: roleForService(next) === roleForService(service) ? d.trainer_id : '' }));
                            }} placeholder="اختر الباقة">
                                {ptPackages.map((p) => <option key={p.id} value={p.id}>{p.name} — {p.sessions_count > 0 ? `${p.sessions_count} جلسات` : 'بلا جلسات متابعة'} — {money(p.price, currency)}</option>)}
                            </Select>
                        </Field>
                        <Field label={service === 'nutrition' ? 'الأخصائية' : 'المدرب'} error={form.errors.trainer_id}>
                            <Select value={form.data.trainer_id} onChange={(e) => form.setData('trainer_id', e.target.value)} placeholder={unchosen}>
                                {team.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
                            </Select>
                        </Field>
                        <PaymentPicker
                            method={form.data.payment_method}
                            reference={form.data.payment_reference}
                            onMethod={(m) => form.setData('payment_method', m)}
                            onReference={(v) => form.setData('payment_reference', v)}
                            errors={form.errors}
                        />
                        <Button type="submit" className="w-full" loading={form.processing} disabled={!form.data.pt_package_id || !form.data.payment_method}>تسجيل الدفع والتفعيل</Button>
                    </form>
                </Card>
            )}
        </div>
    );
}

/* ───────────────────────── documents ───────────────────────── */

function DocumentsTab({ documents, member }: Props) {
    const form = useForm({ type: 'contract', title: '', expires_on: '', file: null as File | null });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('club.members.documents.store', member.id), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    return (
        <div className="grid gap-6 lg:grid-cols-3">
            <Card padded={false} className="lg:col-span-2">
                <div className="p-5 pb-0"><CardHeader title="المستندات والعقود" subtitle="محفوظة بشكل خاص ولا تُعرض إلا لمن لديه الصلاحية" /></div>
                {documents.length === 0 ? <EmptyState icon={<FileText className="size-6" />} title="لا مستندات" /> : (
                    <ul className="divide-y divide-line">
                        {documents.map((d) => (
                            <li key={d.id} className="flex items-center gap-3 px-5 py-3">
                                <span className="grid size-10 shrink-0 place-items-center rounded-[12px] bg-[#f2f2f0] text-ink"><FileText className="size-5" /></span>
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-sm font-medium">{d.title}</p>
                                    <p className="text-xs text-muted">
                                        {DOC_TYPES[d.type] ?? d.type} · {kb(d.size)} · {date(d.created_at)}{d.uploaded_by ? ` · ${d.uploaded_by}` : ''}
                                        {d.expires_on && <> · ينتهي {date(d.expires_on)}</>}
                                    </p>
                                </div>
                                <a href={route('club.documents.download', d.id)} className="grid size-9 place-items-center rounded-lg text-muted hover:bg-brand-50 hover:text-brand" title="تنزيل"><Download className="size-4" /></a>
                                <ConfirmAction url={route('club.documents.destroy', d.id)} method="delete" title="حذف المستند" message={`حذف «${d.title}» نهائيًا؟`} confirmLabel="حذف" variant="ghost" icon={<Trash2 className="size-4" />}>{''}</ConfirmAction>
                            </li>
                        ))}
                    </ul>
                )}
            </Card>
            <Card>
                <CardHeader title="رفع مستند" />
                <form onSubmit={submit} className="space-y-4">
                    <Field label="النوع" error={form.errors.type}>
                        <Select value={form.data.type} onChange={(e) => form.setData('type', e.target.value)}>
                            {Object.entries(DOC_TYPES).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                        </Select>
                    </Field>
                    <Field label="العنوان" error={form.errors.title} required>
                        <Input value={form.data.title} onChange={(e) => form.setData('title', e.target.value)} placeholder="عقد اشتراك 2026" />
                    </Field>
                    <Field label="تاريخ الانتهاء (اختياري)" error={form.errors.expires_on}>
                        <Input type="date" value={form.data.expires_on} onChange={(e) => form.setData('expires_on', e.target.value)} />
                    </Field>
                    <Field label="الملف" error={form.errors.file} hint="PDF أو صورة أو Word — حتى 10MB" required>
                        <FileInput accept=".pdf,.jpg,.jpeg,.png,.webp,.heic,.doc,.docx" file={form.data.file} onChange={(f) => form.setData('file', f)} />
                    </Field>
                    {form.progress && <div className="h-1.5 overflow-hidden rounded-full bg-brand-50"><div className="h-full bg-brand" style={{ width: `${form.progress.percentage ?? 0}%` }} /></div>}
                    <Button type="submit" className="w-full" loading={form.processing} disabled={!form.data.file || !form.data.title}>رفع</Button>
                </form>
            </Card>
        </div>
    );
}

/* ───────────────────────── CRM ───────────────────────── */

function CrmTab({ notes, member }: Props) {
    const can = useCan();
    const form = useForm({ channel: 'call', direction: 'outbound', body: '', follow_up_on: '' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('club.members.notes.store', member.id), { preserveScroll: true, onSuccess: () => form.reset('body', 'follow_up_on') });
    };

    return (
        <div className="grid gap-6 lg:grid-cols-3">
            <Card className="lg:col-span-2">
                <CardHeader title="سجل التواصل" subtitle="المكالمات والزيارات والمتابعات" />
                {notes.length === 0 ? <EmptyState title="لا يوجد تواصل مسجل" /> : (
                    <ul className="space-y-3">
                        {notes.map((n) => (
                            <li key={n.id} className="rounded-[12px] border border-line p-4">
                                <div className="mb-2 flex flex-wrap items-center gap-2 text-xs">
                                    <Badge tone="brand">{CHANNELS[n.channel] ?? n.channel}</Badge>
                                    <Badge tone="gray">{DIRECTIONS[n.direction] ?? n.direction}</Badge>
                                    <span className="text-muted">{n.at}{n.user ? ` · ${n.user}` : ''}</span>
                                    {n.follow_up_on && <Badge tone="amber">متابعة {date(n.follow_up_on)}</Badge>}
                                    {can('members.manage') && (
                                        <span className="ms-auto">
                                            <ConfirmAction url={route('club.notes.destroy', n.id)} method="delete" title="حذف الملاحظة" confirmLabel="حذف" variant="ghost" icon={<Trash2 className="size-3.5" />}>{''}</ConfirmAction>
                                        </span>
                                    )}
                                </div>
                                <p className="whitespace-pre-line text-sm">{n.body}</p>
                            </li>
                        ))}
                    </ul>
                )}
            </Card>
            {can('members.manage') && (
                <Card>
                    <CardHeader title="تسجيل تواصل" />
                    <form onSubmit={submit} className="space-y-4">
                        <div className="grid grid-cols-2 gap-3">
                            <Field label="القناة" error={form.errors.channel}>
                                <Select value={form.data.channel} onChange={(e) => form.setData('channel', e.target.value)}>
                                    {Object.entries(CHANNELS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                                </Select>
                            </Field>
                            <Field label="الاتجاه" error={form.errors.direction}>
                                <Select value={form.data.direction} onChange={(e) => form.setData('direction', e.target.value)}>
                                    {Object.entries(DIRECTIONS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                                </Select>
                            </Field>
                        </div>
                        <Field label="التفاصيل" error={form.errors.body} required>
                            <Textarea rows={4} value={form.data.body} onChange={(e) => form.setData('body', e.target.value)} placeholder="اتصلتُ به بخصوص التجديد…" />
                        </Field>
                        <Field label="موعد المتابعة" error={form.errors.follow_up_on}>
                            <Input type="date" value={form.data.follow_up_on} onChange={(e) => form.setData('follow_up_on', e.target.value)} />
                        </Field>
                        <Button type="submit" className="w-full" loading={form.processing} icon={<Plus className="size-4" />}>تسجيل</Button>
                    </form>
                </Card>
            )}
        </div>
    );
}

/* ───────────────────────── WhatsApp ───────────────────────── */

function WhatsAppTab({ messages, templates, member }: Props) {
    const can = useCan();
    const form = useForm({ template_key: '' });
    // «إرسال فاتورة»: one of her open invoices, in the language chosen, read before it leaves (its own values).
    const [sendingInvoice, setSendingInvoice] = useState(false);
    const selected = templates.find((t) => t.key === form.data.template_key);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('club.members.whatsapp', member.id), { preserveScroll: true, onSuccess: () => form.reset() });
    };

    return (
        <div className="grid gap-6 lg:grid-cols-3">
            <Card className="lg:col-span-2">
                <CardHeader title="رسائل واتساب" subtitle="الرسائل الآلية واليدوية والواردة" actions={can('whatsapp.view_all') || can('whatsapp.view_assigned') ? <Link href={route('club.whatsapp.index', { q: member.phone })} className="text-sm text-brand">فتح في محادثات واتساب</Link> : undefined} />
                {messages.length === 0 ? <EmptyState icon={<MessageCircle className="size-6" />} title="لا رسائل بعد" /> : (
                    <ul className="space-y-3">
                        {messages.map((m) => {
                            const [l, tone] = label(messageStatus, m.status);
                            const inbound = m.direction === 'inbound';
                            return (
                                <li key={m.id} className={`flex ${inbound ? 'justify-start' : 'justify-end'}`}>
                                    <div className={`max-w-[85%] rounded-2xl px-4 py-3 text-sm ${inbound ? 'rounded-ss-sm bg-canvas' : 'rounded-se-sm bg-brand-50'}`}>
                                        <p className="whitespace-pre-line">{m.body ?? `[${m.template_key ?? m.type}]`}</p>
                                        <div className="mt-1.5 flex flex-wrap items-center gap-2 text-[11px] text-muted">
                                            <span className="num">{m.at}</span>
                                            {!inbound && <Badge tone={tone} className="px-1.5 py-0 text-[10px]">{l}</Badge>}
                                            {m.error_code && <span className="text-red-600">{m.error_code}</span>}
                                        </div>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </Card>
            {can('whatsapp.send') && (
                <Card>
                    <CardHeader title="إرسال قالب معتمد" subtitle="القوالب المعتمدة من واتساب فقط" />
                    {templates.length === 0 ? (
                        <p className="text-sm text-muted">لا توجد قوالب معتمدة. أضفها من «واتساب ← القوالب».</p>
                    ) : (
                        <form onSubmit={submit} className="space-y-4">
                            <Field label="القالب" error={form.errors.template_key}>
                                <Select value={form.data.template_key} onChange={(e) => form.setData('template_key', e.target.value)} placeholder="اختر القالب">
                                    {templates.map((t) => <option key={t.key} value={t.key}>{t.name}</option>)}
                                </Select>
                            </Field>
                            {selected && <p className="whitespace-pre-line rounded-xl bg-canvas p-3 text-xs leading-6 text-ink/80">{selected.body}</p>}
                            <Button type="submit" className="w-full" loading={form.processing} disabled={!form.data.template_key} icon={<Send className="size-4" />}>إرسال</Button>
                        </form>
                    )}
                    {!member.whatsapp_opt_in && <p className="mt-3 text-xs text-amber-700">المشترك غير موافق على رسائل واتساب؛ لن تُرسل الرسائل.</p>}
                    {can('invoices.view') && (
                        <div className="mt-4 border-t border-line pt-4">
                            <p className="mb-2 text-xs text-muted">الفاتورة تُرسل بقيمها هي (الرقم والمتبقي ورابط الدفع): اختر الفاتورة واللغة وراجع الرسالة.</p>
                            <Button variant="outline" className="w-full" icon={<Send className="size-4" />} onClick={() => setSendingInvoice(true)}>إرسال فاتورة</Button>
                            <SendInvoiceWhatsApp open={sendingInvoice} onClose={() => setSendingInvoice(false)} member={{ id: member.id, label: `${member.full_name} · ${member.member_no}` }} />
                        </div>
                    )}
                </Card>
            )}
        </div>
    );
}

/* ───────────────────────── door device: suspend / resume ───────────────────────── */

interface DeviceStepRow { id: number; kind: string; label: string; status: string; status_label: string; return_code: number | null; device: string | null }
interface DeviceAccessState { on_device: boolean; suspended: boolean; pin: string; devices: { id: number; name: string; online: boolean }[]; access: DeviceStepRow[]; steps: DeviceResetStep[]; removal: DeviceResetStep[] }

const DEVICE_STEP_TONE: Record<string, 'gray' | 'blue' | 'green' | 'red' | 'amber'> = { queued: 'gray', sent: 'blue', done: 'green', failed: 'red', expired: 'amber', cancelled: 'gray' };

/**
 * The member on the door device: «إيقاف مؤقت» keeps them on it with their face and finger and refuses them at the door;
 * «إعادة التفعيل» lets them in again. Neither deletes anything from the device; «حذف من الجهاز» does (DeviceRemove).
 */
function DeviceAccessCard({ memberId, name }: { memberId: number; name: string }) {
    const [state, setState] = useState<DeviceAccessState | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const load = useCallback(async () => {
        const res = await fetch(route('club.members.device-enrollment', memberId), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (res.ok) setState((await res.json()) as DeviceAccessState);
    }, [memberId]);

    useEffect(() => { void load(); }, [load]);
    const running = !!state?.access.some((s) => s.status === 'queued' || s.status === 'sent');
    const sending = !!state && accessSending(state.access);
    const resetting = !!state?.steps.some((s) => s.reset && (s.status === 'queued' || s.status === 'sent'));
    const removing = removalRunning(state?.removal);
    useEffect(() => {
        if (!running && !resetting && !removing) return;
        const timer = window.setInterval(() => void load(), 2000);
        return () => window.clearInterval(timer);
    }, [running, resetting, removing, load]);

    if (!state || state.devices.length === 0) return null;

    const act = async (action: 'suspend' | 'resume') => {
        setBusy(true);
        setError(null);
        const res = await postJson(route('club.members.device-access', memberId), { action });
        const body = await res.json().catch(() => null);
        if (res.ok) setState(body as DeviceAccessState);
        else setError(body?.message ?? 'تعذّر إرسال الأمر إلى الجهاز.');
        setBusy(false);
    };

    return (
        <Card className="lg:col-span-3">
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="space-y-1">
                    <h3 className="flex items-center gap-2 font-semibold"><Fingerprint className="size-4" />جهاز البوابة</h3>
                    {!state.on_device ? (
                        <p className="text-sm text-muted">المشترك غير مسجّل على الجهاز بعد: سجّله من «المشتركين ← الجدد ← تفعيل المشترك».</p>
                    ) : (
                        <DeviceAccessStatus suspended={state.suspended} pin={state.pin} access={state.access} devices={state.devices} />
                    )}
                </div>
                {/* A command still waiting for the device is replaced by the next press (RCP-04): only one on the device now waits. */}
                {state.on_device && (state.suspended ? (
                    <Button icon={<Play className="size-4" />} loading={busy} disabled={sending} onClick={() => void act('resume')}>إعادة التفعيل</Button>
                ) : (
                    <Button variant="danger" icon={<Ban className="size-4" />} loading={busy} disabled={sending} onClick={() => void act('suspend')}>إيقاف مؤقت</Button>
                ))}
            </div>
            {state.access.length > 0 && (
                <ul className="mt-3 space-y-1.5 text-sm">
                    {state.access.map((s) => (
                        <li key={s.id} className="flex items-center justify-between gap-3">
                            <span>{s.label}{state.devices.length > 1 && s.device ? ` — ${s.device}` : ''}</span>
                            <Badge tone={DEVICE_STEP_TONE[s.status] ?? 'gray'}>{s.status_label}{s.status === 'failed' && s.return_code !== null ? ` (${s.return_code})` : ''}</Badge>
                        </li>
                    ))}
                </ul>
            )}
            {error && <p className="mt-2 text-xs text-red-600">{error}</p>}
            {state.on_device && <DeviceReset<DeviceAccessState> url={route('club.members.device-reenroll', memberId)} devices={state.devices} steps={state.steps} onState={setState} />}
            <DeviceRemove<DeviceAccessState> url={route('club.members.device-remove', memberId)} cancelUrl={route('club.members.device-remove-cancel', memberId)} name={name} onDevice={state.on_device} removal={state.removal} showDevice={state.devices.length > 1} onState={setState} />
        </Card>
    );
}

/* ───────────────────────── access credentials ───────────────────────── */

function AccessTab({ credentials, member }: Props) {
    const form = useForm({ type: 'card', identifier: '', label: '' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('club.members.credentials.store', member.id), { preserveScroll: true, onSuccess: () => form.reset('identifier', 'label') });
    };

    return (
        <div className="grid gap-6 lg:grid-cols-3">
            <DeviceAccessCard memberId={member.id} name={member.full_name} />
            <Card padded={false} className="lg:col-span-2">
                <div className="p-5 pb-0">
                    <CardHeader title="وسائل الدخول" subtitle="ما تقرؤه أجهزة البوابة: بطاقة، بصمة (رقم المستخدم المسجل في الجهاز)، رمز. رمز QR يُدار من زر QR أعلى الصفحة." />
                </div>
                {credentials.length === 0 ? <EmptyState icon={<Fingerprint className="size-6" />} title="لا توجد وسائل دخول مرتبطة" description="الدخول بالـ QR يعمل دون أي ربط إضافي." /> : (
                    <div className="overflow-x-auto">
                        <table className="table-base">
                            <thead><tr><th>النوع</th><th>المعرّف</th><th>الوصف</th><th>الحالة</th><th /></tr></thead>
                            <tbody>
                                {credentials.map((c) => (
                                    <tr key={c.id}>
                                        <td>{CREDENTIAL_TYPES[c.type] ?? c.type}</td>
                                        <td className="num">{c.identifier}</td>
                                        <td>{c.label ?? '—'}</td>
                                        <td><Badge tone={c.is_active ? 'green' : 'gray'}>{c.is_active ? 'فعّالة' : 'موقوفة'}</Badge></td>
                                        <td className="text-end">
                                            <ConfirmAction url={route('club.credentials.destroy', c.id)} method="delete" title="حذف وسيلة الدخول" confirmLabel="حذف" variant="ghost" icon={<Trash2 className="size-4" />}>{''}</ConfirmAction>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </Card>
            <Card>
                <CardHeader title="ربط وسيلة دخول" />
                <form onSubmit={submit} className="space-y-4">
                    <Field label="النوع" error={form.errors.type}>
                        <Select value={form.data.type} onChange={(e) => form.setData('type', e.target.value)}>
                            {Object.entries(CREDENTIAL_TYPES).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                        </Select>
                    </Field>
                    <Field label="المعرّف" error={form.errors.identifier} required hint="رقم البطاقة أو رقم المستخدم في جهاز البصمة">
                        <Input dir="ltr" value={form.data.identifier} onChange={(e) => form.setData('identifier', e.target.value)} />
                    </Field>
                    <Field label="وصف (اختياري)" error={form.errors.label}>
                        <Input value={form.data.label} onChange={(e) => form.setData('label', e.target.value)} placeholder="بطاقة رقم 2" />
                    </Field>
                    <Button type="submit" className="w-full" loading={form.processing} disabled={!form.data.identifier}>ربط</Button>
                </form>
                <p className="mt-4 text-xs text-muted">الدخول يُسمح تلقائيًا ما دام الاشتراك ساريًا ومدفوعًا، ويُمنع عند انتهائه أو تجميده — دون الحاجة لتعديل الجهاز.</p>
            </Card>
        </div>
    );
}

function LoyaltyTab({ memberId, loyalty }: { memberId: number; loyalty: Extract<LoyaltyData, { balance: number }> }) {
    const can = useCan();
    const currency = useCurrency();
    const [mode, setMode] = useState<'redeem' | 'adjust' | null>(null);
    const form = useForm({ points: '', note: '' });
    const pts = Number(form.data.points) || 0;
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route(mode === 'redeem' ? 'club.members.loyalty.redeem' : 'club.members.loyalty.adjust', memberId), { preserveScroll: true, onSuccess: () => { form.reset(); setMode(null); } });
    };
    return (
        <div className="space-y-4">
            <div className="grid gap-4 sm:grid-cols-3">
                <StatCard label="رصيد النقاط" value={<span className="num">{loyalty.balance}</span>} hint={`تساوي ${money(loyalty.worth, currency)}`} tone="violet" />
                <StatCard label="تنتهي خلال 30 يومًا" value={<span className="num">{loyalty.expiring}</span>} tone={loyalty.expiring ? 'amber' : 'gray'} />
                <StatCard label="قيمة 100 نقطة" value={money(loyalty.value_per_100, currency)} hint={`أقل استبدال ${loyalty.min_redeem} نقطة`} tone="gray" />
            </div>
            {can('members.manage') && (
                <div className="flex flex-wrap gap-2">
                    {loyalty.enabled && <Button disabled={loyalty.balance < loyalty.min_redeem} onClick={() => { form.setData('points', String(loyalty.balance)); setMode('redeem'); }}>استبدال بكود خصم</Button>}
                    <Button variant="outline" onClick={() => setMode('adjust')}>تعديل يدوي</Button>
                </div>
            )}
            {loyalty.codes.length > 0 && (
                <Card padded={false}>
                    <p className="border-b border-line px-4 py-2.5 text-[13px] font-semibold">أكواد الخصم من النقاط</p>
                    <ul className="divide-y divide-line">
                        {loyalty.codes.map((c) => (
                            <li key={c.code} className="flex items-center justify-between px-4 py-2.5 text-[13px]">
                                <span className="font-mono font-semibold" dir="ltr">{c.code}</span>
                                <span className="num">{money(c.value, currency)}</span>
                                <span className="text-muted">{c.used ? 'مستخدم' : c.valid_until ? `حتى ${date(c.valid_until)}` : ''}</span>
                            </li>
                        ))}
                    </ul>
                </Card>
            )}
            <Card padded={false}>
                <p className="border-b border-line px-4 py-2.5 text-[13px] font-semibold">سجل النقاط</p>
                {loyalty.entries.length === 0 ? <p className="p-4 text-[13px] text-muted">لا حركات بعد.</p> : (
                    <ul className="divide-y divide-line">
                        {loyalty.entries.map((e) => (
                            <li key={e.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 text-[13px]">
                                <div className="min-w-0">
                                    <p className="font-medium">{e.label}{e.note && <span className="text-muted"> · {e.note}</span>}</p>
                                    <p className="text-[12px] text-muted"><span className="num">{date(e.at)} · {time(e.at)}</span>{e.by && ` · ${e.by}`}{e.expires_on && <> · تنتهي <span className="num">{date(e.expires_on)}</span></>}</p>
                                </div>
                                <span className={`num font-semibold ${e.points > 0 ? 'text-green-700' : 'text-red-600'}`} dir="ltr">{e.points > 0 ? '+' : ''}{e.points}</span>
                            </li>
                        ))}
                    </ul>
                )}
            </Card>
            <Modal open={mode !== null} onClose={() => setMode(null)} size="compact" title={mode === 'redeem' ? 'استبدال النقاط بكود خصم' : 'تعديل رصيد النقاط'}
                footer={<><Button variant="outline" onClick={() => setMode(null)}>إلغاء</Button><Button onClick={submit} loading={form.processing}>{mode === 'redeem' ? 'استبدال' : 'حفظ'}</Button></>}>
                <form onSubmit={submit} className="space-y-4">
                    <Field label={mode === 'redeem' ? 'عدد النقاط' : 'النقاط (موجب للإضافة، سالب للخصم)'} error={form.errors.points}>
                        <Input type="number" dir="ltr" value={form.data.points} onChange={(e) => form.setData('points', e.target.value)} />
                    </Field>
                    {mode === 'redeem' && pts > 0 && <p className="rounded-xl bg-[#f2f2f0] p-3 text-[13px]">كود خصم بقيمة <b className="num">{money((pts * Number(loyalty.value_per_100)) / 100, currency)}</b>، خاص بهذه المشتركة، يُستخدم مرة واحدة عند الاشتراك أو التجديد.</p>}
                    {mode === 'adjust' && <Field label="السبب" error={form.errors.note}><Input value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} placeholder="هدية، تصحيح…" /></Field>}
                </form>
            </Modal>
        </div>
    );
}
