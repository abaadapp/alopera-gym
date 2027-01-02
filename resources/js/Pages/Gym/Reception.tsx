import { Link, router, useForm } from '@inertiajs/react';
import PaymentPicker, { paymentNote, type SaleMethod } from '@/Components/Gym/PaymentPicker';
import { PackageChoices, PackageSaleFields, PackageTotal, usePackageSale, type SalePackage } from '@/Components/Gym/PackageSale';
import { QuoteBox, useQuote } from '@/Components/Gym/Quote';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import {
    AlertTriangle, Ban, CalendarPlus, CheckCircle2, CreditCard, DoorOpen, FileText, LogIn, MessageCircle, QrCode, ScanLine, ShoppingBag, UserPlus, UserRound, Wallet, XCircle, CalendarCheck,
} from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import { cn } from '@/lib/cn';
import { clientKey } from '@/Components/Inventory/parts';
import { Badge, Button, Card, CardHeader, ChoiceCard, choiceClass, EmptyState, Field, Input, ItemCard, MemberPicker, Modal, Notice, PageHeader, Select, StatCard, StatGrid, type MemberHit } from '@/Components/ui';
import { useCan, useCurrency, useTakesCash } from '@/hooks/useShared';
import { useLiveReload } from '@/hooks/useLiveReload';
import { date, money, number, time, whatsappUrl, dayCount } from '@/lib/format';
import { typesOnGlass } from '@/lib/touch';
import type { TeamOption } from '@/lib/team';
import { checkinReason, label, membershipStatus, trainingStatus } from '@/lib/labels';
import { pendingTransferWarning, type PendingTransfer } from '@/lib/invoice-words';

interface SessionItem {
    id: number;
    program: string | null;
    color: string | null;
    trainer: string | null;
    time: string;
    end_time: string;
    capacity: number;
    booked: number;
    seats_left: number;
    is_full: boolean;
    starts_at: string;
    status: string;
}

interface PlanItem {
    id: number;
    name: string;
    type_label: string;
    duration_label: string;
    price: string;
    sessions_limit: number | null;
}

interface Props {
    onlinePayments: boolean;
    todaySessions: SessionItem[];
    recentCheckins: { id: number; member: string | null; member_id: number | null; result: string; reason: string | null; at: string }[];
    expiringToday: { member_id: number; member: string | null; ends_on: string; plan: string }[];
    pendingPayments: { member_id: number; member: string | null; invoice_id: number | null; number: string | null; balance: string | null; pending_transfer: PendingTransfer | null }[];
    /** Website sign-ups of the last 30 days that chose to pay here and were sold nothing yet (WEB-01). */
    websiteSignups: { member_id: number; member: string; phone: string; at: string }[];
    plans: PlanItem[];
    /** The nutrition and training packages, and who follows them: empty for whoever lacks pt.sell. */
    ptPackages: SalePackage[];
    trainers: TeamOption[];
    /** collected: null for whoever lacks reports.financial (the server leaves it out). */
    stats: { checkins: number; denied: number; collected: number | null };
}

interface Decision {
    allowed: boolean;
    reason: string;
    message: string;
    member: { id: number; name: string; member_no: string; photo_url: string | null } | null;
    membership: { plan: string | null; ends_on: string | null; days_left: number | null; sessions_left: number | null } | null;
}

function xsrf(): string {
    const match = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='));
    return match ? decodeURIComponent(match.split('=')[1]) : '';
}

async function checkIn(body: { member_id?: number; qr?: string }): Promise<Decision | { error: string }> {
    const res = await fetch(route('club.checkins.store'), {
        method: 'POST',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf() },
        credentials: 'same-origin',
        body: JSON.stringify(body),
    });
    if (res.ok) return res.json();
    const data = await res.json().catch(() => ({}));
    return { error: (data && (data.message as string)) || 'تعذّر تسجيل الدخول' };
}

export default function Reception({ todaySessions, recentCheckins, expiringToday, pendingPayments, websiteSignups, plans, ptPackages, trainers, stats, onlinePayments }: Props) {
    // Entries from the gate device and other desks appear by themselves, with today's counts.
    useLiveReload(['recentCheckins', 'stats'], 5000);
    const can = useCan();
    const currency = useCurrency();
    const [selected, setSelected] = useState<MemberHit | null>(null);
    const [decision, setDecision] = useState<Decision | null>(null);
    const [scanError, setScanError] = useState<string | null>(null);
    const [qr, setQr] = useState('');
    const [busy, setBusy] = useState(false);
    const [sellOpen, setSellOpen] = useState(false);
    const [bookOpen, setBookOpen] = useState(false);
    const [payFor, setPayFor] = useState<{ id: number; number: string; balance: string | null; pending_transfer: PendingTransfer | null } | null>(null);
    const scanRef = useRef<HTMLInputElement>(null);

    // Keep the scanner field focused so USB/Bluetooth QR readers (keyboard wedge) work without clicking. Not on a phone
    // or a tablet: there the focus opens the on-screen keyboard over the page.
    const focusScanner = () => {
        if (!typesOnGlass()) scanRef.current?.focus();
    };
    useEffect(focusScanner, []);

    const run = async (body: { member_id?: number; qr?: string }) => {
        setBusy(true);
        setScanError(null);
        const result = await checkIn(body);
        setBusy(false);
        if ('error' in result) {
            setDecision(null);
            setScanError(result.error);
        } else {
            setDecision(result);
            router.reload({ only: ['recentCheckins', 'stats'] });
        }
        setQr('');
        focusScanner();
    };

    const onScan = (e: FormEvent) => {
        e.preventDefault();
        if (qr.trim()) run({ qr: qr.trim() });
    };

    const ms = selected?.membership ?? null;
    const [msLabel, msTone] = ms ? label(membershipStatus, ms.status) : selected?.training ? trainingStatus : ['بدون اشتراك ساري', 'gray' as const];
    const selectedPending = selected ? pendingPayments.find((p) => p.member_id === selected.id) : undefined;

    return (
        <ClubLayout title="الاستقبال">
            <PageHeader
                title="الاستقبال"
                subtitle="بحث، تسجيل دخول، بيع وتجديد، تحصيل، حجز، وتواصل — من شاشة واحدة"
                actions={
                    <>
                        {can('members.manage') && <Button href={route('club.members.create')} icon={<UserPlus className="size-4" />}>مشترك جديد</Button>}
                        {can('pos.sell') && <Button variant="outline" href={route('club.pos.index')} icon={<ShoppingBag className="size-4" />}>نقطة البيع</Button>}
                    </>
                }
            />

            <StatGrid cols={3} className="mb-6">
                <StatCard label="دخول اليوم" value={number(stats.checkins)} icon={<DoorOpen />} tone="green" />
                <StatCard label="مرفوض اليوم" value={number(stats.denied)} icon={<Ban />} tone="red" />
                {stats.collected !== null && <StatCard label="حصّلتُ اليوم" value={money(stats.collected, currency)} icon={<Wallet />} tone="brand" />}
            </StatGrid>

            <div className="grid gap-6 lg:grid-cols-5">
                {/* Search, scan and the selected member */}
                <div className="space-y-6 lg:col-span-3">
                    <Card>
                        <div className="grid gap-4 md:grid-cols-2">
                            <div>
                                <p className="label">البحث عن مشترك</p>
                                <MemberPicker onSelect={(m) => { setSelected(m); setDecision(null); setScanError(null); }} autoFocus={false} />
                            </div>
                            {can('checkin.perform') && (
                                <form onSubmit={onScan} data-enter-submits>
                                    <p className="label">مسح رمز QR</p>
                                    <div className="relative">
                                        <QrCode className="pointer-events-none absolute top-1/2 start-3 size-4 -translate-y-1/2 text-muted" />
                                        <input ref={scanRef} className="input ps-9" value={qr} onChange={(e) => setQr(e.target.value)} placeholder="وجّه القارئ إلى الرمز…" dir="ltr" autoComplete="off" />
                                    </div>
                                </form>
                            )}
                        </div>
                    </Card>

                    {(decision || scanError) && (
                        <div className={`card flex items-center gap-4 border-2 p-5 ${decision?.allowed ? 'border-emerald-300 bg-emerald-50' : 'border-red-300 bg-red-50'}`} role="status" aria-live="polite">
                            {decision?.allowed ? <CheckCircle2 className="size-12 shrink-0 text-emerald-600" /> : <XCircle className="size-12 shrink-0 text-red-600" />}
                            {decision?.member?.photo_url && <img src={decision.member.photo_url} alt="" loading="lazy" decoding="async" className="size-14 rounded-xl object-cover" />}
                            <div className="min-w-0 flex-1">
                                <p className={`text-lg font-semibold ${decision?.allowed ? 'text-emerald-800' : 'text-red-800'}`}>
                                    {decision ? (decision.allowed ? (decision.reason === 'duplicate_scan' ? 'دخول مسموح (مسجّل قبل قليل — لم يُحتسب مرة أخرى)' : 'دخول مسموح') : `مرفوض: ${decision.message}`) : scanError}
                                </p>
                                {decision?.member && (
                                    <p className="text-sm text-ink/80">
                                        {decision.member.name} · <span className="num">{decision.member.member_no}</span>
                                    </p>
                                )}
                                {decision?.membership && (
                                    <p className="text-xs text-muted">
                                        {decision.membership.plan}{decision.membership.ends_on && <> · حتى {date(decision.membership.ends_on)}</>}{decision.membership.days_left !== null && <> (<span className="num">{dayCount(decision.membership.days_left)}</span>)</>}
                                        {decision.membership.sessions_left !== null && <> · <span className="num">{decision.membership.sessions_left}</span> حصة</>}
                                    </p>
                                )}
                            </div>
                            {decision?.member && (
                                <Button size="sm" variant="outline" href={route('club.members.show', decision.member.id)}>الملف</Button>
                            )}
                        </div>
                    )}

                    {selected ? (
                        <Card>
                            <div className="flex flex-wrap items-center gap-4">
                                {selected.photo_url ? <img src={selected.photo_url} alt="" loading="lazy" decoding="async" className="size-16 rounded-2xl object-cover" /> : <span className="grid size-16 place-items-center rounded-2xl bg-brand-50 text-brand"><UserRound className="size-7" /></span>}
                                <div className="min-w-0 flex-1">
                                    <p className="text-lg font-semibold">{selected.full_name}</p>
                                    <p className="text-sm text-muted"><span className="num">{selected.member_no}</span> · <span className="num">{selected.phone_display}</span></p>
                                    <div className="mt-1.5 flex flex-wrap items-center gap-2">
                                        <Badge tone={msTone}>{msLabel}</Badge>
                                        {ms && <span className="text-sm">{ms.plan} · حتى {date(ms.ends_on)} (<span className="num">{dayCount(ms.days_left)}</span>)</span>}
                                        {!ms && selected.training && <span className="text-sm">{selected.training.plan} · متبقي <span className="num">{selected.training.sessions_left}</span> جلسة</span>}
                                        {selected.status === 'blocked' && <Badge tone="red">الحساب موقوف</Badge>}
                                    </div>
                                </div>
                            </div>

                            <div className="mt-5 grid grid-cols-2 gap-2 sm:grid-cols-3">
                                {can('checkin.perform') && (
                                    <Button variant="success" icon={<LogIn className="size-4" />} loading={busy} onClick={() => run({ member_id: selected.id })}>تسجيل دخول</Button>
                                )}
                                {can('memberships.sell') && (
                                    <Button icon={<CalendarPlus className="size-4" />} onClick={() => setSellOpen(true)}>{ms ? 'تجديد' : 'بيع اشتراك'}</Button>
                                )}
                                {can('bookings.manage') && (
                                    <Button variant="secondary" icon={<CalendarCheck className="size-4" />} onClick={() => setBookOpen(true)}>حجز حصة</Button>
                                )}
                                {selectedPending?.invoice_id && can('payments.record') && (
                                    <Button variant="secondary" icon={<Wallet className="size-4" />} onClick={() => setPayFor({ id: selectedPending.invoice_id as number, number: selectedPending.number ?? '', balance: selectedPending.balance, pending_transfer: selectedPending.pending_transfer })}>
                                        تحصيل <span className="num">{money(selectedPending.balance, currency)}</span>
                                    </Button>
                                )}
                                <Button variant="outline" href={whatsappUrl(selected.phone)} external icon={<MessageCircle className="size-4" />}>واتساب</Button>
                                <Button variant="outline" href={route('club.members.show', selected.id)} icon={<FileText className="size-4" />}>الملف الكامل</Button>
                            </div>
                        </Card>
                    ) : (
                        <Card>
                            <EmptyState icon={<ScanLine className="size-6" />} title="ابحث عن مشترك أو امسح رمزه" description="تظهر حالة الاشتراك فورًا مع الإجراءات المتاحة." />
                        </Card>
                    )}

                    <Card>
                        <CardHeader title="حصص اليوم" actions={can('classes.view') ? <Link href={route('club.sessions.index')} className="text-sm text-brand">الجدول</Link> : undefined} />
                        {todaySessions.length === 0 ? <p className="text-sm text-muted">لا حصص اليوم.</p> : (
                            <ul className="grid gap-2 sm:grid-cols-2">
                                {todaySessions.map((s) => (
                                    <li key={s.id}>
                                        <ItemCard
                                            href={route('club.sessions.show', s.id)}
                                            accent={s.color}
                                            title={s.program}
                                            meta={`${time(s.time)} · ${s.trainer ?? '—'}`}
                                            trailing={s.status === 'cancelled' ? <Badge tone="red">ملغاة</Badge> : s.is_full ? <Badge tone="red">مكتملة</Badge> : <Badge tone="green">متاح <span className="num">{s.seats_left}</span></Badge>}
                                        />
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Card>
                </div>

                {/* Side lists */}
                <div className="space-y-6 lg:col-span-2">
                    <Card>
                        <CardHeader title="آخر عمليات الدخول" actions={can('checkin.view') ? <Link href={route('club.checkins.index')} className="text-sm text-brand">السجل</Link> : undefined} />
                        {recentCheckins.length === 0 ? <p className="text-sm text-muted">لا شيء بعد.</p> : (
                            <ul className="divide-y divide-line">
                                {recentCheckins.map((c) => (
                                    <li key={c.id} className="flex items-center justify-between gap-2 py-2 text-sm">
                                        <span className="flex min-w-0 items-center gap-2">
                                            {c.result === 'allowed' ? <CheckCircle2 className="size-4 shrink-0 text-emerald-600" /> : c.result === 'duplicate' ? <CheckCircle2 className="size-4 shrink-0 text-amber-500" /> : <XCircle className="size-4 shrink-0 text-red-600" />}
                                            {c.member_id ? <Link href={route('club.members.show', c.member_id)} className="truncate hover:text-brand">{c.member}</Link> : <span className="text-muted">غير معروف</span>}
                                        </span>
                                        <span className="shrink-0 text-xs text-muted">
                                            {c.result === 'denied' && <span className="me-2 text-red-600">{checkinReason[c.reason ?? ''] ?? c.reason}</span>}
                                            {c.result === 'duplicate' && <span className="me-2 text-amber-600">مكرر</span>}
                                            <span className="num">{c.at}</span>
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Card>

                    <Card>
                        <CardHeader title="بانتظار الدفع" subtitle="يُفعَّل الاشتراك فور اكتمال الدفع" />
                        {pendingPayments.length === 0 ? <p className="text-sm text-muted">لا توجد طلبات معلّقة.</p> : (
                            <ul className="divide-y divide-line">
                                {pendingPayments.map((p, i) => (
                                    <li key={i} className="flex items-center justify-between gap-2 py-2 text-sm">
                                        <Link href={route('club.members.show', p.member_id)} className="truncate hover:text-brand">{p.member}</Link>
                                        <span className="flex shrink-0 items-center gap-2">
                                            <span className="num text-red-600">{money(p.balance, currency)}</span>
                                            {p.invoice_id && can('payments.record') && (
                                                <button onClick={() => setPayFor({ id: p.invoice_id as number, number: p.number ?? '', balance: p.balance, pending_transfer: p.pending_transfer })} className="grid size-8 place-items-center rounded-lg text-brand hover:bg-brand-50" title="تحصيل">
                                                    <CreditCard className="size-4" />
                                                </button>
                                            )}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Card>

                    {websiteSignups.length > 0 && (
                        <Card>
                            <CardHeader title="تسجيلات من الموقع بانتظار الدفع" subtitle="اختارت الدفع في الاستقبال: بِع لها الاشتراك حين تدفع" />
                            <ul className="divide-y divide-line">
                                {websiteSignups.map((s) => (
                                    <li key={s.member_id} className="flex items-center justify-between gap-2 py-2 text-sm">
                                        <span className="min-w-0">
                                            <Link href={route('club.members.show', s.member_id)} className="block truncate hover:text-brand">{s.member}</Link>
                                            <span className="num text-xs text-muted" dir="ltr">{s.phone}</span>
                                        </span>
                                        <Badge tone="blue">{date(s.at)}</Badge>
                                    </li>
                                ))}
                            </ul>
                        </Card>
                    )}

                    <Card>
                        <CardHeader title="تنتهي خلال 3 أيام" />
                        {expiringToday.length === 0 ? <p className="text-sm text-muted">لا شيء.</p> : (
                            <ul className="divide-y divide-line">
                                {expiringToday.map((m, i) => (
                                    <li key={i} className="flex items-center justify-between gap-2 py-2 text-sm">
                                        <span className="min-w-0">
                                            <Link href={route('club.members.show', m.member_id)} className="block truncate hover:text-brand">{m.member}</Link>
                                            <span className="text-xs text-muted">{m.plan}</span>
                                        </span>
                                        <Badge tone="amber">{date(m.ends_on)}</Badge>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Card>
                </div>
            </div>

            {selected && <QuickSellModal open={sellOpen} onClose={() => setSellOpen(false)} member={selected} plans={plans} packages={ptPackages} trainers={trainers} onlinePayments={onlinePayments} />}
            {selected && <QuickBookModal open={bookOpen} onClose={() => setBookOpen(false)} memberId={selected.id} sessions={todaySessions} />}
            <QuickPayModal invoice={payFor} onClose={() => setPayFor(null)} />
        </ClubLayout>
    );
}

function QuickSellModal({ open, onClose, member, plans, packages, trainers, onlinePayments }: { open: boolean; onClose: () => void; member: MemberHit; plans: PlanItem[]; packages: SalePackage[]; trainers: TeamOption[]; onlinePayments: boolean }) {
    const currency = useCurrency();
    const form = useForm({ membership_plan_id: '', mode: member.membership ? 'renewal' : 'new', coupon_code: '', payment_method: '' as SaleMethod | '', payment_reference: '', client_key: clientKey() });
    // What the sale will record — signup fee, coupon, VAT — before the money is taken, as on the subscriber's file.
    const { quote, loading } = useQuote({ member_id: member.id, membership_plan_id: form.data.membership_plan_id, coupon_code: form.data.coupon_code }, open);

    // A nutrition or training package chosen instead of a plan: sold by its own form.
    const sale = usePackageSale(member.id, packages);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (sale.chosen) {
            sale.submit(onClose);
            return;
        }
        form.post(route('club.memberships.store', member.id), { onSuccess: onClose });
    };

    return (
        <Modal
            open={open}
            onClose={onClose}
            title={`${member.membership ? 'تجديد' : 'بيع اشتراك'} — ${member.full_name}`}
            footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button onClick={submit} loading={form.processing || sale.form.processing} disabled={sale.chosen ? !sale.ready : !form.data.membership_plan_id || !form.data.payment_method}>{!sale.chosen && form.data.payment_method === 'link' ? 'إنشاء رابط الدفع' : 'تسجيل الدفع والتفعيل'}</Button></>}
        >
            <form onSubmit={submit} className="space-y-4">
                <div>
                    {packages.length > 0 && <p className="mb-2 text-sm font-medium">اشتراكات النادي</p>}
                    <div className="grid gap-2 sm:grid-cols-2">
                        {plans.map((p) => (
                            <ChoiceCard key={p.id} selected={form.data.membership_plan_id === String(p.id)} onClick={() => { sale.clear(); form.setData('membership_plan_id', String(p.id)); }}>
                                <span className="block text-sm font-medium">{p.name}</span>
                                <span className="block text-xs text-muted">{p.type_label} · {p.duration_label}</span>
                                <span className="mt-1 block text-sm font-semibold num">{money(p.price, currency)}</span>
                            </ChoiceCard>
                        ))}
                    </div>
                </div>
                {form.errors.membership_plan_id && <p className="text-xs text-red-600">{form.errors.membership_plan_id}</p>}
                <PackageChoices sale={sale} onChoose={() => form.setData('membership_plan_id', '')} />
                {sale.chosen ? (
                    <>
                        <PackageTotal sale={sale} />
                        <PackageSaleFields sale={sale} trainers={trainers} />
                    </>
                ) : (
                    <>
                        <Field label="كود الخصم" error={form.errors.coupon_code}>
                            <Input dir="ltr" value={form.data.coupon_code} onChange={(e) => form.setData('coupon_code', e.target.value.toUpperCase())} />
                        </Field>
                        <QuoteBox quote={quote} loading={loading} />
                        <PaymentPicker
                            method={form.data.payment_method}
                            reference={form.data.payment_reference}
                            onMethod={(m) => form.setData('payment_method', m)}
                            onReference={(v) => form.setData('payment_reference', v)}
                            errors={form.errors}
                            allowLink={onlinePayments}
                        />
                    </>
                )}
                <p className="text-xs text-muted">{sale.chosen ? paymentNote(sale.form.data.payment_method) : <>{member.membership ? 'يبدأ التجديد بعد انتهاء الاشتراك الحالي، فلا يخسر المشترك أي يوم.' : 'يبدأ الاشتراك اليوم.'} {paymentNote(form.data.payment_method)}</>}</p>
            </form>
        </Modal>
    );
}

function QuickBookModal({ open, onClose, memberId, sessions }: { open: boolean; onClose: () => void; memberId: number; sessions: SessionItem[] }) {
    const [sessionId, setSessionId] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const upcoming = sessions.filter((s) => s.status === 'scheduled' && new Date(s.starts_at.replace(' ', 'T')) > new Date());

    const submit = () => {
        if (!sessionId) return;
        setBusy(true);
        setError(null);
        router.post(route('club.bookings.store', Number(sessionId)), { member_id: memberId }, {
            preserveScroll: true,
            onError: (errors) => setError(Object.values(errors)[0] as string),
            onSuccess: () => { setSessionId(''); onClose(); },
            onFinish: () => setBusy(false),
        });
    };

    return (
        <Modal open={open} onClose={onClose} title="حجز حصة اليوم" size="compact" footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button onClick={submit} loading={busy} disabled={!sessionId}>حجز</Button></>}>
            {upcoming.length === 0 ? (
                <p className="text-sm text-muted">لا توجد حصص متبقية اليوم. للحجز في أيام أخرى افتح «الحصص والحجوزات».</p>
            ) : (
                <div className="space-y-2">
                    {upcoming.map((s) => (
                        <label key={s.id} className={cn('flex cursor-pointer items-center gap-3', choiceClass(sessionId === String(s.id), s.is_full))}>
                            <input type="radio" name="session" disabled={s.is_full} checked={sessionId === String(s.id)} onChange={() => setSessionId(String(s.id))} className="accent-[var(--brand)]" />
                            <span className="flex-1 text-sm">
                                <span className="font-medium">{s.program}</span> · {time(s.time)}
                                <span className="block text-xs text-muted">{s.trainer ?? '—'}</span>
                            </span>
                            {s.is_full ? <Badge tone="red">مكتملة</Badge> : <Badge tone="green"><span className="num">{s.seats_left}</span> مقعد</Badge>}
                        </label>
                    ))}
                </div>
            )}
            {error && <p className="mt-3 text-sm font-medium text-red-600">{error}</p>}
        </Modal>
    );
}

function QuickPayModal({ invoice, onClose }: { invoice: { id: number; number: string; balance: string | null; pending_transfer: PendingTransfer | null } | null; onClose: () => void }) {
    const currency = useCurrency();
    const takesCash = useTakesCash();
    const form = useForm({ amount: '', method: takesCash ? 'cash' : 'card', reference: '', client_key: '' });
    const warning = pendingTransferWarning(invoice?.pending_transfer, form.data.method, currency);

    // A new key each time it opens: the same form sent twice records one payment (SubmittedOnce).
    useEffect(() => {
        if (invoice) form.setData((d) => ({ ...d, amount: invoice.balance ?? '', client_key: clientKey() }));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [invoice?.id]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!invoice) return;
        form.post(route('club.payments.store', invoice.id), { preserveScroll: true, onSuccess: () => { form.reset(); onClose(); router.reload(); } });
    };

    return (
        <Modal
            open={invoice !== null}
            onClose={onClose}
            title={`تحصيل — ${invoice?.number ?? ''}`} size="compact"
            footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button onClick={submit} loading={form.processing}>تسجيل الدفعة</Button></>}
        >
            <form onSubmit={submit} className="space-y-4">
                <p className="text-sm text-muted">المتبقي: <span className="font-semibold text-ink num">{money(invoice?.balance ?? 0, currency)}</span></p>
                <Field label="المبلغ" error={form.errors.amount} required>
                    <Input type="number" step="0.001" min="0.001" value={form.data.amount} onChange={(e) => form.setData('amount', e.target.value)} />
                </Field>
                <Field label="طريقة الدفع" error={form.errors.method}>
                    <Select value={form.data.method} onChange={(e) => form.setData('method', e.target.value)}>
                        {takesCash && <option value="cash">نقدًا</option>}
                        <option value="card">بطاقة (جهاز الشبكة)</option>
                        <option value="bank_transfer">تحويل بنكي (بانتظار تأكيد المالية)</option>
                    </Select>
                </Field>
                {warning && <Notice tone="amber" icon={<AlertTriangle />}>{warning}</Notice>}
                {form.data.method !== 'cash' && (
                    <Field label={form.data.method === 'card' ? 'رقم العملية من جهاز الشبكة' : 'مرجع التحويل'} error={form.errors.reference} required={form.data.method === 'card'}>
                        <Input dir="ltr" value={form.data.reference} onChange={(e) => form.setData('reference', e.target.value)} />
                    </Field>
                )}
                {invoice && <Link href={route('club.invoices.show', invoice.id)} className="block text-xs text-brand">فتح الفاتورة كاملة (مع إرفاق إثبات تحويل)</Link>}
            </form>
        </Modal>
    );
}
