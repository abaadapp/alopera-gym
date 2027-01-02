import { Link, router, useForm } from '@inertiajs/react';
import { Fingerprint, Ticket, UserPlus, UserRound } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import ClubLayout from '@/Layouts/ClubLayout';
import { Badge, Button, Checkbox, DataTable, Modal, PageHeader, type Column, type PageMeta, type TableFilter } from '@/Components/ui';
import ExportMenu from '@/Components/Reports/ExportMenu';
import { useCan } from '@/hooks/useShared';
import { postJson } from '@/lib/http';
import { date, memberCount } from '@/lib/format';
import { label, memberStatus, membershipStatus, trainingStatus } from '@/lib/labels';
import type { Paginated } from '@/types';

export interface MemberRow {
    id: number;
    member_no: string;
    full_name: string;
    phone: string;
    phone_display: string;
    email: string | null;
    status: string;
    photo_url: string | null;
    joined_on: string | null;
    last_check_in_at: string | null;
    enrolled: boolean;
    device_suspended: boolean;
    membership: { status: string; plan: string; ends_on: string; days_left: number } | null;
    training: { plan: string; ends_on: string | null; sessions_left: number } | null;
}

/** The list's filters the file follows (search, membership, the member's status and the order), never its page: the file holds every page. */
export function exportFilters(filters: Record<string, string | undefined>): Record<string, string> {
    return Object.fromEntries(['q', 'membership', 'status', 'sort', 'dir'].flatMap((key) => (filters[key] ? [[key, String(filters[key])]] : [])));
}

/** The membership tabs, each with its badge's colour. */
const MEMBERSHIP_TABS = [
    { value: 'new', label: 'الجدد', dot: '#2563eb' },
    { value: 'active', label: 'نشطة', dot: '#059669' },
    { value: 'expiring', label: 'قريبة من الانتهاء', dot: '#d97706' },
    { value: 'frozen', label: 'مجمّدة', dot: '#7c3aed' },
    { value: 'expired', label: 'منتهية / بدون اشتراك', dot: '#9ca3af' },
];

/*
 * المشتركين on the panel's one list table: the search, the membership tabs, the member's own status, the order and the page
 * are in the address and read by the server. A row opens the member's file.
 */
export default function MembersIndex({ members, filters }: { members: Paginated<MemberRow>; filters: Record<string, string | undefined> }) {
    const can = useCan();
    const [enrolling, setEnrolling] = useState<MemberRow | null>(null);
    const showNew = filters.membership === 'new';

    const Who = ({ m }: { m: MemberRow }) => (
        <div className="flex items-center gap-3">
            {m.photo_url ? <img src={m.photo_url} alt="" loading="lazy" decoding="async" className="size-9 rounded-full object-cover" /> : <span className="grid size-9 shrink-0 place-items-center rounded-full bg-[#f3f4f6] text-[#4b4b4b]"><UserRound className="size-4" /></span>}
            <div className="min-w-0">
                <Link href={route('club.members.show', m.id)} className="font-medium hover:underline">{m.full_name}</Link>
                <p className="text-xs text-muted num">{m.member_no}</p>
            </div>
        </div>
    );
    const Membership = ({ m }: { m: MemberRow }) => {
        const [text, tone] = m.membership ? label(membershipStatus, m.membership.status) : m.training ? trainingStatus : ['بدون اشتراك', 'gray' as const];
        return (
            <div className="flex flex-wrap items-center gap-2">
                <Badge tone={tone}>{text}</Badge>
                {(m.membership ?? m.training) && <span className="text-xs text-muted">{(m.membership ?? m.training)?.plan}</span>}
                {!m.enrolled && <Badge tone="blue">جديد</Badge>}
                {m.device_suspended && <Badge tone="red">موقوف على الجهاز</Badge>}
                {m.status !== 'active' && <Badge tone={label(memberStatus, m.status)[1]}>{label(memberStatus, m.status)[0]}</Badge>}
            </div>
        );
    };

    const columns: Column<MemberRow>[] = [
        { key: 'name', header: 'المشترك', cell: (m) => <Who m={m} /> },
        { key: 'phone', header: 'الهاتف', cell: (m) => <span className="num" dir="ltr">{m.phone_display}</span> },
        { key: 'membership', header: 'الاشتراك الحالي', cell: (m) => <Membership m={m} /> },
        { key: 'ends_on', header: 'تنتهي', cell: (m) => date((m.membership ?? m.training)?.ends_on) },
        { key: 'joined', header: 'الانضمام', cell: (m) => (m.joined_on ? date(m.joined_on) : '—') },
        { key: 'last_check_in', header: 'آخر دخول', cell: (m) => <span className="text-xs text-muted num">{m.last_check_in_at ?? '—'}</span> },
        ...(showNew && can('members.manage')
            ? [{ key: 'enroll', header: '', cell: (m: MemberRow) => (!m.enrolled ? <Button size="sm" icon={<Fingerprint className="size-4" />} onClick={() => setEnrolling(m)}>تفعيل المشترك</Button> : null) }]
            : []),
    ];

    const tableFilters: TableFilter[] = [
        { param: 'membership', label: 'الاشتراك', tabs: true, options: MEMBERSHIP_TABS },
        { param: 'status', label: 'حالة المشترك', options: Object.entries(memberStatus).map(([value, [text]]) => ({ value, label: text })) },
        { param: 'per_page', label: 'عدد الصفوف', options: ['25', '50', '100'].map((n) => ({ value: n, label: n })) },
    ];

    return (
        <ClubLayout title="المشتركين">
            <PageHeader
                title="المشتركين"
                subtitle={memberCount(members.total)}
                actions={
                    <>
                        <ExportMenu href={can('members.export') ? route('club.members.export') : null} params={exportFilters(filters)} title="المشتركين" formats={['xlsx', 'csv']} />
                        {can('members.manage') && <Button variant="outline" href={route('club.members.create')} icon={<UserPlus className="size-4" />}>مشترك جديد</Button>}
                        {/* The subscriber, the plan and the payment in one guided page (club.subscriptions.create). */}
                        {can('memberships.sell') && <Button href={route('club.subscriptions.create')} icon={<Ticket className="size-4" />}>اشتراك جديد</Button>}
                    </>
                }
            />

            <DataTable
                rows={members.data}
                columns={columns}
                rowKey={(m) => m.id}
                params={filters}
                pagination={members as unknown as PageMeta}
                search={{ placeholder: 'الاسم أو الهاتف أو رقم المشترك' }}
                filters={tableFilters}
                sorts={[{ key: 'name', label: 'الاسم' }, { key: 'joined', label: 'تاريخ الانضمام' }, { key: 'ends_on', label: 'تاريخ انتهاء الاشتراك' }]}
                empty={showNew ? 'لا مشتركين جدد بانتظار البصمة' : 'لا مشتركين بعد'}
                card={(m) => (
                    <button type="button" onClick={() => router.visit(route('club.members.show', m.id))} className="block w-full space-y-2 px-4 py-3 text-start">
                        <div className="flex items-center justify-between gap-3"><Who m={m} /><span className="text-xs text-muted num" dir="ltr">{m.phone_display}</span></div>
                        <div className="flex flex-wrap items-center justify-between gap-2 text-[13px]"><Membership m={m} />{m.membership && <span className="text-muted">تنتهي {date(m.membership.ends_on)}</span>}</div>
                        {showNew && !m.enrolled && can('members.manage') && (
                            // A span, not a button: the card is already one.
                            <span role="button" tabIndex={0} onClick={(e) => { e.stopPropagation(); setEnrolling(m); }} onKeyDown={(e) => { if (e.key === 'Enter') { e.stopPropagation(); setEnrolling(m); } }} className="inline-flex items-center gap-1.5 rounded-lg bg-[var(--brand)] px-3 py-1.5 text-xs font-medium text-white">
                                <Fingerprint className="size-4" />تفعيل المشترك
                            </span>
                        )}
                    </button>
                )}
            />

            {enrolling && <EnrollModal member={enrolling} onClose={() => setEnrolling(null)} />}
        </ClubLayout>
    );
}

interface DeviceStep { id: number; kind: string; label: string; status: string; status_label: string; return_code: number | null }
interface DeviceState { enrolled: boolean; eligible: boolean; ineligible_reason: string | null; pin: string; devices: { id: number; name: string; online: boolean }[]; steps: DeviceStep[] }

const STEP_TONE: Record<string, 'gray' | 'blue' | 'green' | 'red' | 'amber'> = { queued: 'gray', sent: 'blue', done: 'green', failed: 'red', expired: 'amber', cancelled: 'gray' };

/**
 * تفعيل المشترك. With a door device that takes commands: reception presses «ابدأ على الجهاز», the device adds the member
 * and opens its screen for the face, then for a finger, and the member is activated by itself when both are taken.
 * Below, the manual way: reception ticks that both prints were taken on the device.
 */
function EnrollModal({ member, onClose }: { member: MemberRow; onClose: () => void }) {
    const form = useForm({ face: false, fingerprint: false });
    const submit = () => form.post(route('club.members.enroll', member.id), { preserveScroll: true, onSuccess: onClose });
    const [state, setState] = useState<DeviceState | null>(null);
    const [deviceId, setDeviceId] = useState<number | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const load = useCallback(async () => {
        const res = await fetch(route('club.members.device-enrollment', member.id), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (res.ok) setState((await res.json()) as DeviceState);
    }, [member.id]);

    useEffect(() => { void load(); }, [load]);
    useEffect(() => {
        if (state && !deviceId && state.devices.length) setDeviceId(state.devices[0].id);
    }, [state, deviceId]);

    const running = !!state?.steps.some((s) => s.status === 'queued' || s.status === 'sent');
    useEffect(() => {
        if (!running) return;
        const timer = window.setInterval(() => void load(), 2000);
        return () => window.clearInterval(timer);
    }, [running, load]);

    useEffect(() => {
        if (state?.enrolled) router.reload({ only: ['members'] });
    }, [state?.enrolled]);

    const start = async () => {
        if (!deviceId) return;
        setBusy(true);
        setError(null);
        const res = await postJson(route('club.members.device-enrollment.store', member.id), { device_id: deviceId });
        const body = await res.json().catch(() => null);
        if (res.ok) setState(body as DeviceState);
        else setError(body?.message ?? 'تعذّر بدء التسجيل على الجهاز.');
        setBusy(false);
    };

    return (
        <Modal
            open
            onClose={onClose}
            title="تفعيل المشترك"
            footer={
                state?.enrolled ? (
                    <Button onClick={onClose}>تم</Button>
                ) : (
                    <>
                        <Button variant="outline" onClick={onClose} disabled={form.processing}>إغلاق</Button>
                        <Button variant="outline" loading={form.processing} disabled={!form.data.face || !form.data.fingerprint || state?.eligible === false} onClick={submit}>تفعيل يدويًا</Button>
                    </>
                )
            }
        >
            <div className="space-y-5 text-sm">
                <p>
                    <strong>{member.full_name}</strong> <span className="num text-muted">({member.member_no})</span>
                    {state && <> — رقمه في الجهاز <span className="num font-medium">{state.pin}</span></>}
                </p>

                {state?.enrolled && <p className="rounded-lg bg-emerald-50 px-3 py-2 text-emerald-800">تم تسجيل الوجه والإصبع، وتفعّل المشترك.</p>}
                {state && !state.enrolled && !state.eligible && (
                    <p className="rounded-lg bg-amber-50 px-3 py-2 text-amber-800">{state.ineligible_reason}</p>
                )}

                {state && state.devices.length > 0 && !state.enrolled && (
                    <section className="space-y-3 rounded-xl border border-[#e5e7eb] p-4">
                        <h3 className="font-semibold">على جهاز البوابة</h3>
                        <p className="text-muted">اضغط «ابدأ» واطلب من المشترك الوقوف أمام الجهاز: تُفتح شاشة الوجه ثم الإصبع خلال ثوانٍ.</p>
                        {state.devices.length > 1 && (
                            <select className="w-full rounded-lg border border-[#d1d5db] px-3 py-2" value={deviceId ?? ''} onChange={(e) => setDeviceId(Number(e.target.value))} disabled={running}>
                                {state.devices.map((d) => <option key={d.id} value={d.id}>{d.name}{d.online ? '' : ' (غير متصل)'}</option>)}
                            </select>
                        )}
                        {state.devices.length === 1 && !state.devices[0].online && <p className="text-amber-700">الجهاز غير متصل الآن: يُرسل الأمر عند اتصاله.</p>}
                        {state.steps.length > 0 && (
                            <ol className="space-y-1.5">
                                {state.steps.map((s) => (
                                    <li key={s.id} className="flex items-center justify-between gap-3">
                                        <span>{s.label}</span>
                                        <Badge tone={STEP_TONE[s.status] ?? 'gray'}>{s.status_label}{s.status === 'failed' && s.return_code !== null ? ` (${s.return_code})` : ''}</Badge>
                                    </li>
                                ))}
                            </ol>
                        )}
                        {error && <p className="text-xs text-red-600">{error}</p>}
                        <Button icon={<Fingerprint className="size-4" />} loading={busy || running} disabled={!deviceId || running || !state.eligible} onClick={start}>
                            {state.steps.length ? 'إعادة المحاولة' : 'ابدأ على الجهاز'}
                        </Button>
                    </section>
                )}

                {!state?.enrolled && (
                    <section className="space-y-2">
                        <h3 className="font-semibold">أو يدويًا</h3>
                        <p className="text-muted">إذا سجّلت البصمة من قائمة الجهاز نفسه، أكّد هنا. التفعيل مرة واحدة فقط.</p>
                        <div className="flex flex-col gap-2">
                            <Checkbox label="تم تسجيل بصمة الوجه" checked={form.data.face} onChange={(e) => form.setData('face', e.target.checked)} />
                            {form.errors.face && <p className="text-xs text-red-600">{form.errors.face}</p>}
                            <Checkbox label="تم تسجيل بصمة الإصبع" checked={form.data.fingerprint} onChange={(e) => form.setData('fingerprint', e.target.checked)} />
                            {form.errors.fingerprint && <p className="text-xs text-red-600">{form.errors.fingerprint}</p>}
                        </div>
                    </section>
                )}
            </div>
        </Modal>
    );
}
