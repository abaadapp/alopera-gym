import { useState, type FormEvent } from 'react';
import { router, useForm } from '@inertiajs/react';
import { Check, CreditCard, Pencil, Plus, RotateCcw, Store, TriangleAlert, Upload } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import PeriodTabs, { type Period } from '@/Components/PeriodTabs';
import { Badge, Button, Card, CardHeader, ConfirmAction, EmptyState, Field, FileInput, Input, Modal, PageHeader, Pagination, Select, Textarea } from '@/Components/ui';
import { useCurrency } from '@/hooks/useShared';
import { date, money } from '@/lib/format';
import type { Paginated } from '@/types';

type Kind = 'terminal' | 'vending';
type Compare = { from: string; to: string; recorded: string; difference: string; matched: boolean };
type Deposit = { id: number; device: string; kind: Kind; posted_on: string; amount: string; status: 'pending' | 'confirmed' | 'disputed'; note: string | null; by: string | null; compare: Compare | null; can_confirm: boolean };
type Device = { id: number; name: string; kind: Kind; merchant_account: string; is_active: boolean; confirmed: string; total: string };
type Unknown = { id: number; posted_on: string; amount: string; description: string; merchant_account: string | null };

interface Props {
    deposits: Paginated<Deposit>;
    waiting: number;
    disputed: number;
    lastDeposit: string | null;
    period: Period;
    canManage: boolean;
    devices: Device[];
    unknown: Unknown[];
    kinds: Record<Kind, string>;
}

const STATUS = { pending: ['بانتظار المطابقة', 'amber'], confirmed: ['مؤكد', 'green'], disputed: ['فيه فرق', 'red'] } as const;

/** الأجهزة: what the bank paid in for each machine, checked one by one. The page never holds the account's balance. */
export default function RevenueDevices({ deposits, waiting, disputed, lastDeposit, period, canManage, devices, unknown, kinds }: Props) {
    const currency = useCurrency();
    const m = (v: string) => money(v, currency);
    const [uploading, setUploading] = useState(false);
    const [editing, setEditing] = useState<Partial<Device> | null>(null);
    const [disputing, setDisputing] = useState<Deposit | null>(null);
    const [busy, setBusy] = useState<number | null>(null);
    const confirm = (d: Deposit) => {
        setBusy(d.id);
        router.post(route('club.revenue-devices.check', d.id), { correct: true }, { preserveScroll: true, onFinish: () => setBusy(null) });
    };

    return (
        <ClubLayout title="الأجهزة">
            <PageHeader
                title="الأجهزة"
                subtitle={[lastDeposit && `آخر مبلغ مقروء من كشف البنك: ${date(lastDeposit)}`, waiting ? `بانتظار المطابقة: ${waiting}` : 'لا شيء بانتظار المطابقة', disputed && `فيه فرق: ${disputed}`].filter(Boolean).join(' · ')}
                actions={canManage && <>
                    <Button variant="outline" icon={<Plus className="size-4" />} onClick={() => setEditing({})}>إضافة جهاز</Button>
                    <Button icon={<Upload className="size-4" />} onClick={() => setUploading(true)}>رفع كشف البنك</Button>
                </>}
            />
            <PeriodTabs period={period} />

            {devices.length > 0 && (
                <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    {devices.map((d) => (
                        <Card key={d.id}>
                            <div className="flex items-start gap-3">
                                <span className="grid size-10 shrink-0 place-items-center rounded-[12px] bg-[#f2f2f0]">{d.kind === 'terminal' ? <CreditCard className="size-5" /> : <Store className="size-5" />}</span>
                                <div className="min-w-0 flex-1">
                                    <p className="font-semibold">{d.name}</p>
                                    <p className="text-xs text-muted num" dir="ltr">{d.merchant_account}</p>
                                </div>
                                <Button variant="ghost" size="sm" aria-label={`تعديل ${d.name}`} icon={<Pencil className="size-4" />} onClick={() => setEditing(d)} />
                            </div>
                            <p className="mt-3 text-[20px] font-bold num">{m(d.total)}</p>
                            <p className="text-xs text-muted">نزل في البنك خلال الفترة · المؤكد منه <span className="num">{m(d.confirmed)}</span></p>
                            {d.kind === 'terminal' && <p className="mt-1 text-xs text-muted">تسوية لدفعات البطاقة المسجّلة، وليست إيرادًا إضافيًا.</p>}
                        </Card>
                    ))}
                </div>
            )}

            {unknown.length > 0 && (
                <Card className="mb-6">
                    <CardHeader title="مبالغ تحتاج تحديدًا" subtitle="تظهر لمن يدير الأجهزة فقط. أضف الجهاز إن كان المبلغ منه، أو استبعده." />
                    <ul className="divide-y divide-line">
                        {unknown.map((u) => (
                            <li key={u.id} className="flex flex-wrap items-center gap-3 py-3 text-sm">
                                <span className="num">{date(u.posted_on)}</span>
                                <span className="min-w-0 flex-1 basis-56 text-xs break-words text-muted" dir="ltr">{u.description}</span>
                                <span className="font-semibold num">{m(u.amount)}</span>
                                <span className="flex gap-2">
                                    {u.merchant_account && <Button size="sm" variant="outline" onClick={() => setEditing({ merchant_account: u.merchant_account!, kind: 'vending' })}>إضافة كجهاز</Button>}
                                    <Button size="sm" variant="ghost" onClick={() => router.post(route('club.revenue-devices.ignore', u.id), {}, { preserveScroll: true })}>ليس من الأجهزة</Button>
                                </span>
                            </li>
                        ))}
                    </ul>
                </Card>
            )}

            <Card padded={false}>
                <div className="p-5 pb-2"><CardHeader title="مطابقة المبالغ" subtitle="قارن كل مبلغ بتقرير الجهاز، ثم أكّده أو سجّل الفرق." className="mb-0" /></div>
                {deposits.data.length ? (
                    <>
                        <ul className="divide-y divide-line">
                            {deposits.data.map((d) => (
                                <li key={d.id} className="flex flex-wrap items-center gap-x-6 gap-y-3 p-5">
                                    <div className="min-w-36">
                                        <p className="font-semibold">{d.device}</p>
                                        <p className="text-xs text-muted">نزل في البنك {date(d.posted_on)}</p>
                                    </div>
                                    <p className="min-w-28 text-lg font-bold num">{m(d.amount)}</p>
                                    <div className="min-w-0 flex-1 basis-64 text-[13px]">
                                        {d.compare && (
                                            <>
                                                <p>دفعات البطاقة المسجّلة {d.compare.from === d.compare.to ? `يوم ${date(d.compare.to)}` : `من ${date(d.compare.from)} إلى ${date(d.compare.to)}`}: <b className="num">{m(d.compare.recorded)}</b></p>
                                                <p className={d.compare.matched ? 'text-emerald-700' : 'text-red-700'}>{d.compare.matched ? 'مطابق، والباقي عمولة البنك' : 'لا يطابق، الفرق'} <span className="num">{m(d.compare.difference)}</span></p>
                                            </>
                                        )}
                                        {d.note && <p className="text-muted">الملاحظة: {d.note}</p>}
                                        {d.by && <p className="text-xs text-muted">راجعها: {d.by}</p>}
                                    </div>
                                    <Badge tone={STATUS[d.status][1]}>{STATUS[d.status][0]}</Badge>
                                    <div className="flex flex-wrap gap-2">
                                        {d.status !== 'confirmed' && <>
                                            {d.can_confirm && <Button size="sm" loading={busy === d.id} icon={<Check className="size-4" />} onClick={() => confirm(d)}>{d.compare && !d.compare.matched ? 'قبول رغم الفرق' : 'صحيح'}</Button>}
                                            <Button size="sm" variant="outline" icon={<TriangleAlert className="size-4" />} onClick={() => setDisputing(d)}>فيه فرق</Button>
                                        </>}
                                        {d.status === 'confirmed' && canManage && (
                                            <ConfirmAction url={route('club.revenue-devices.reopen', d.id)} title="التراجع عن التأكيد" message="يُعكس قيد المبلغ في الدفاتر، ويعود بانتظار المطابقة." variant="ghost" icon={<RotateCcw className="size-3.5" />}>تراجع</ConfirmAction>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                        <Pagination data={deposits} />
                    </>
                ) : <EmptyState title="لا مبالغ في هذه الفترة" description={canManage ? 'ارفع كشف البنك PDF لتظهر مبالغ كل جهاز.' : 'تظهر المبالغ هنا بعد رفع كشف البنك.'} />}
            </Card>

            {uploading && <UploadForm onClose={() => setUploading(false)} />}
            {editing && <DeviceForm device={editing} kinds={kinds} onClose={() => setEditing(null)} />}
            {disputing && <DisputeForm deposit={disputing} amount={m(disputing.amount)} onClose={() => setDisputing(null)} />}
        </ClubLayout>
    );
}

function UploadForm({ onClose }: { onClose: () => void }) {
    const form = useForm<{ file: File | null }>({ file: null });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('club.revenue-devices.statement'), { forceFormData: true, preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal open onClose={onClose} title="رفع كشف البنك" footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button onClick={submit} loading={form.processing} disabled={!form.data.file}>قراءة الكشف</Button></>}>
            <form onSubmit={submit} className="space-y-4">
                <Field label="كشف الحساب PDF (البنك الوطني العماني)" error={form.errors.file} required><FileInput accept="application/pdf,.pdf" file={form.data.file} onChange={(file) => form.setData('file', file)} /></Field>
                <p className="text-[13px] text-muted">تُحفظ المبالغ الواردة فقط. لا يُحفظ الملف ولا الرصيد ولا ما خرج من الحساب. رفع كشف فيه أيام سابقة لا يكرر المبالغ.</p>
            </form>
        </Modal>
    );
}

function DeviceForm({ device, kinds, onClose }: { device: Partial<Device>; kinds: Props['kinds']; onClose: () => void }) {
    const form = useForm({ name: device.name ?? '', kind: device.kind ?? 'vending', merchant_account: device.merchant_account ?? '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };
        if (device.id) form.put(route('club.revenue-devices.update', device.id), options);
        else form.post(route('club.revenue-devices.store'), options);
    };

    return (
        <Modal open onClose={onClose} title={device.id ? 'تعديل الجهاز' : 'إضافة جهاز'} footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button onClick={submit} loading={form.processing}>حفظ</Button></>}>
            <form onSubmit={submit} className="space-y-4">
                <Field label="اسم الجهاز" error={form.errors.name} required><Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} placeholder="ثلاجة المنتجات الصحية" /></Field>
                <Field label="النوع" error={form.errors.kind} required>
                    <Select value={form.data.kind} onChange={(e) => form.setData('kind', e.target.value as Kind)}>
                        {Object.entries(kinds).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                    </Select>
                </Field>
                <Field label="رقم الجهاز في كشف البنك" error={form.errors.merchant_account} hint="أول رقم في بيان المبلغ" required><Input dir="ltr" inputMode="numeric" value={form.data.merchant_account} onChange={(e) => form.setData('merchant_account', e.target.value.trim())} /></Field>
            </form>
        </Modal>
    );
}

function DisputeForm({ deposit, amount, onClose }: { deposit: Deposit; amount: string; onClose: () => void }) {
    const form = useForm({ correct: false, note: deposit.note ?? '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('club.revenue-devices.check', deposit.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal open onClose={onClose} title={`فرق في ${deposit.device} · ${amount}`} footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button onClick={submit} loading={form.processing}>حفظ الفرق</Button></>}>
            <form onSubmit={submit}><Field label="ما الفرق؟" error={form.errors.note} required><Textarea rows={3} value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} placeholder="تقرير الجهاز يقول 120.000" /></Field></form>
        </Modal>
    );
}
