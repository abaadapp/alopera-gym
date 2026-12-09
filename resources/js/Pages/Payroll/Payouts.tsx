import { useMemo, useState, type FormEvent } from 'react';
import { router, useForm } from '@inertiajs/react';
import { Banknote, CheckCircle2, Clock, Paperclip, Printer, Upload, Wallet } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import { Badge, Button, Card, CardHeader, ConfirmAction, EmptyState, Field, Input, Modal, PageHeader, Select, StatCard } from '@/Components/ui';
import { useCurrency, useCan } from '@/hooks/useShared';
import { date, money, isoDate } from '@/lib/format';
import { RunList, type RunDetail, type RunSummary } from './Runs';
import { PrintLink } from '@/Components/Printing/PrintButton';
import { payoutProgress } from '@/lib/payroll';

type Payout = { id: number; number: string; status: 'awaiting_receipt' | 'pending_approval' | 'approved'; status_label: string; receipt: { name: string | null; url: string } | null; paid_on: string; account: string | null; total: string; reference: string | null; items: number; by: string | null; period: string | null; voided: boolean; void_reason: string | null; voidable: boolean };
type MoneyAccount = { id: number; name: string; kind: string; balance: string | null };

interface Props {
    runs: (RunSummary & { unpaid: string })[];
    run: RunDetail | null;
    payouts: Payout[];
    waiting: string;
    accounts: MoneyAccount[];
    defaultAccount: number | null;
    can: { pay: boolean; approve: boolean; payslips: boolean; reports: boolean };
}

export default function PayrollPayouts({ runs, run, payouts, waiting, accounts, defaultAccount, can }: Props) {
    const mayPrint = useCan()('papers.print');
    const currency = useCurrency();
    const m = (v: string | number) => money(v, currency);
    const unpaid = useMemo(() => run?.items.filter((i) => !i.paid_at && !i.payout) ?? [], [run]);
    const waitingProof = payouts.filter((p) => !p.voided && p.status !== 'approved');
    const [selected, setSelected] = useState<number[]>([]);
    const [paying, setPaying] = useState<number[] | null>(null);
    const toggle = (id: number) => setSelected((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]));

    return (
        <ClubLayout title="صرف الرواتب">
            <PageHeader title="صرف الرواتب" subtitle="رواتب المسيرات المعتمدة: اصرف لموظف أو أكثر من الصندوق أو حساب بنكي، دون انتظار صرف الجميع" />

            <div className="mb-6 grid auto-rows-fr grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <StatCard label="بانتظار الصرف في كل المسيرات" value={m(waiting)} icon={<Clock className="size-5" />} tone={Number(waiting) ? 'amber' : 'gray'} />
                <StatCard label={run ? `المتبقي في ${run.label}` : 'المتبقي'} value={m(run?.unpaid ?? '0')} icon={<Wallet className="size-5" />} tone="blue" />
                <StatCard label="دفعات الصرف المسجلة" value={payouts.length} icon={<Banknote className="size-5" />} tone="green" />
            </div>

            {waitingProof.length > 0 && (
                <Card className="mb-6 border-amber-200 bg-amber-50/60">
                    <CardHeader title="تحويلات بنكية بانتظار الإيصال أو الاعتماد" subtitle="لا تُسجَّل الرواتب مدفوعة ولا يُخصم من الحساب البنكي إلا بعد رفع إيصال التحويل واعتماده" className="mb-3" />
                    <ul className="divide-y divide-amber-200/70">
                        {waitingProof.map((p) => (
                            <li key={p.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                                <div>
                                    <p className="font-medium"><span className="num">{p.number}</span> · {p.period} · <span className="num">{m(p.total)}</span></p>
                                    <p className="text-[12px] text-muted">{p.items} موظف · من «{p.account}» · {date(p.paid_on)}</p>
                                </div>
                                <div className="flex flex-wrap items-center gap-2">
                                    <Badge tone={p.status === 'awaiting_receipt' ? 'amber' : 'blue'}>{p.status_label}</Badge>
                                    {p.receipt && <Button size="sm" variant="ghost" href={p.receipt.url} external icon={<Paperclip className="size-3.5" />}>الإيصال</Button>}
                                    {can.pay && <ReceiptUpload payout={p} />}
                                    {can.approve && p.status === 'pending_approval' && (
                                        <ConfirmAction url={route('club.payroll.payouts.approve', p.id)} title={`اعتماد الصرف ${p.number}`} confirmLabel="اعتماد" variant="primary" size="sm" icon={<CheckCircle2 className="size-3.5" />}
                                            message={<>راجع الإيصال أولًا. بعد الاعتماد تُسجَّل رواتب {p.items} موظف مدفوعة ويُخصم <b className="num">{m(p.total)}</b> من «{p.account}».</>}>اعتماد</ConfirmAction>
                                    )}
                                    {can.pay && (
                                        <ConfirmAction url={route('club.payroll.payouts.void', p.id)} title={`إلغاء طلب الصرف ${p.number}`} confirmLabel="إلغاء الطلب" reason="سبب الإلغاء" variant="ghost" size="sm"
                                            message="يُلغى الطلب وتعود الرواتب مستحقة الصرف. لم يُسجَّل شيء في الحسابات بعد.">إلغاء</ConfirmAction>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                </Card>
            )}

            {runs.length === 0 ? (
                <Card><EmptyState icon={<Wallet className="size-6" />} title="لا مسيرات معتمدة" description="تظهر هنا المسيرات بعد اعتمادها." /></Card>
            ) : (
                <div className="grid items-start gap-4 lg:grid-cols-[17rem_minmax(0,1fr)]">
                    <RunList runs={runs} selected={run?.id} routeName="club.payroll.payouts" m={m} />
                    {run && (
                        <div className="min-w-0 space-y-4">
                            <Card padded={false}>
                                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-line p-4">
                                    <CardHeader title={`رواتب ${run.label}`} subtitle={payoutProgress(run.items).text} className="mb-0" />
                                    {can.pay && unpaid.length > 0 && (
                                        <div className="flex gap-2">
                                            <Button variant="outline" disabled={selected.length === 0} onClick={() => setPaying(selected)}>صرف المحدد ({selected.length})</Button>
                                            <Button onClick={() => setPaying(unpaid.map((i) => i.id))}>صرف الباقي</Button>
                                        </div>
                                    )}
                                </div>
                                <div className="overflow-x-auto">
                                    <table className="table-base">
                                        <thead>
                                            <tr>
                                                <th className="w-10">{can.pay && unpaid.length > 0 && <input type="checkbox" aria-label="تحديد الكل" className="size-4 accent-[var(--brand)]" checked={selected.length === unpaid.length} onChange={(e) => setSelected(e.target.checked ? unpaid.map((i) => i.id) : [])} />}</th>
                                                <th>الموظف</th><th>طريقة الصرف</th><th className="text-end">الصافي</th><th>الحالة</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {run.items.map((i) => (
                                                <tr key={i.id}>
                                                    <td>{can.pay && !i.paid_at && !i.payout && <input type="checkbox" aria-label={`تحديد ${i.name}`} className="size-4 accent-[var(--brand)]" checked={selected.includes(i.id)} onChange={() => toggle(i.id)} />}</td>
                                                    <td><span className="font-medium">{i.name}</span>{i.job_title && <span className="block text-xs text-muted">{i.job_title}</span>}</td>
                                                    <td className="text-muted">{i.payment_method === 'cash' ? 'نقدًا' : 'تحويل بنكي'}</td>
                                                    <td className="text-end font-semibold num">{m(i.net)}</td>
                                                    <td>{i.paid_at ? <Badge tone="green">صُرف {date(i.payout?.paid_on ?? i.paid_at)} · {i.payout?.number}</Badge> : i.payout ? <Badge tone="blue">{i.payout.status === 'awaiting_receipt' ? 'بانتظار الإيصال' : 'بانتظار الاعتماد'} · {i.payout.number}</Badge> : <Badge tone="amber">بانتظار الصرف</Badge>}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </Card>

                            <Card padded={false}>
                                <div className="p-5 pb-2"><CardHeader title="سجل الصرف" className="mb-0" /></div>
                                {payouts.length ? (
                                    <div className="overflow-x-auto">
                                        <table className="table-base">
                                            <thead><tr><th>الرقم</th><th>المسيرة</th><th>التاريخ</th><th>من حساب</th><th>الموظفون</th><th>المرجع</th><th className="text-end">المبلغ</th><th /></tr></thead>
                                            <tbody>
                                                {payouts.map((p) => (
                                                    <tr key={p.id}>
                                                        <td className="num">{p.number}{p.voided ? <span title={p.void_reason ?? undefined}><Badge tone="red" className="ms-1">ملغى</Badge></span> : p.status !== 'approved' && <Badge tone="amber" className="ms-1">{p.status_label}</Badge>}{p.receipt && <a href={p.receipt.url} target="_blank" rel="noreferrer" className="ms-1 inline-flex align-middle text-muted hover:text-ink" title="إيصال التحويل"><Paperclip className="size-3.5" /></a>}</td>
                                                        <td>{p.period}</td>
                                                        <td className="num">{date(p.paid_on)}</td>
                                                        <td>{p.account}</td>
                                                        <td className="num">{p.items}</td>
                                                        <td className="text-muted">{p.reference ?? '—'}</td>
                                                        <td className={`text-end font-medium num ${p.voided ? 'text-muted line-through' : ''}`}>{m(p.total)}</td>
                                                        <td className="text-end">{can.pay && p.voidable && p.status === 'approved' && (
                                                            <ConfirmAction url={route('club.payroll.payouts.void', p.id)} title={`إلغاء الصرف ${p.number}`} confirmLabel="إلغاء الصرف" reason="سبب الإلغاء" variant="ghost"
                                                                message={<>سيُلغى صرف <b className="num">{m(p.total)}</b> من «{p.account}» بقيد عكسي بتاريخ الصرف، وتعود رواتبه مستحقة الصرف. الإلغاء في الدفاتر لا يعكس تحويلًا بنكيًا نُفّذ فعلًا؛ استرجعه من البنك إن كان قد نُفّذ.</>}>
                                                                إلغاء الصرف
                                                            </ConfirmAction>
                                                        )}{mayPrint && <PrintLink url={route('club.papers.show', { type: 'payroll_payout', id: p.id, print: 1 })} title={p.number} className="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-[12px] text-muted hover:bg-ink/[0.045] hover:text-ink"><Printer className="size-3.5" /> السند</PrintLink>}</td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                ) : (
                                    <EmptyState title="لا صرف بعد" />
                                )}
                            </Card>
                        </div>
                    )}
                </div>
            )}

            {paying && run && <PayForm run={run} ids={paying} accounts={accounts} defaultAccount={defaultAccount} onClose={() => { setPaying(null); setSelected([]); }} />}
        </ClubLayout>
    );
}

function PayForm({ run, ids, accounts, defaultAccount, onClose }: { run: RunDetail; ids: number[]; accounts: MoneyAccount[]; defaultAccount: number | null; onClose: () => void }) {
    const currency = useCurrency();
    const items = run.items.filter((i) => ids.includes(i.id) && !i.paid_at);
    const total = items.reduce((t, i) => t + Math.round(Number(i.net) * 1000), 0) / 1000;
    const form = useForm<{ items: number[]; account_id: string; paid_on: string; reference: string; receipt: File | null }>({ items: items.map((i) => i.id), account_id: String(defaultAccount ?? accounts[0]?.id ?? ''), paid_on: isoDate(), reference: '', receipt: null });
    const bank = accounts.find((a) => String(a.id) === form.data.account_id)?.kind === 'bank';
    const errors = form.errors as Record<string, string>;
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('club.payroll.pay', run.id), { preserveScroll: true, forceFormData: true, onSuccess: onClose });
    };

    return (
        <Modal open onClose={onClose} title={`صرف رواتب ${run.label}`} footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button onClick={submit} loading={form.processing}>{bank ? 'تسجيل طلب التحويل' : 'تسجيل الصرف'}</Button></>}>
            <form onSubmit={submit} className="space-y-4">
                <div className="rounded-xl bg-[#f2f2f0] p-4">
                    <p className="text-[13px] text-muted">{items.length} موظف</p>
                    <p className="mt-1 text-xl font-bold num">{money(total, currency)}</p>
                </div>
                <Field label="من حساب" error={errors.account_id} required>
                    <Select value={form.data.account_id} onChange={(e) => form.setData('account_id', e.target.value)}>
                        {accounts.map((a) => <option key={a.id} value={a.id}>{a.balance !== null ? `${a.name} — الرصيد ${money(a.balance, currency)}` : a.name}</option>)}
                    </Select>
                </Field>
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label="تاريخ الصرف" error={errors.paid_on}><Input type="date" value={form.data.paid_on} onChange={(e) => form.setData('paid_on', e.target.value)} /></Field>
                    <Field label="المرجع" error={errors.reference}><Input value={form.data.reference} onChange={(e) => form.setData('reference', e.target.value)} placeholder="رقم التحويل البنكي" /></Field>
                </div>
                {bank && (
                    <Field label="إيصال التحويل البنكي" error={errors.receipt} hint="صورة أو PDF من تطبيق البنك. يمكن رفعه الآن أو لاحقًا؛ لا تُسجَّل الرواتب مدفوعة قبل رفعه واعتماده.">
                        <Input type="file" accept="image/*,application/pdf" onChange={(e) => form.setData('receipt', e.target.files?.[0] ?? null)} />
                    </Field>
                )}
                {errors.error && <p className="text-xs font-medium text-red-600">{errors.error}</p>}
                <p className="text-[12px] text-muted">{bank
                    ? 'التحويل البنكي يمر بثلاث خطوات: طلب الصرف ← رفع إيصال التحويل ← الاعتماد. عند الاعتماد فقط تُسجَّل الرواتب مدفوعة ويُخصم من الحساب البنكي.'
                    : 'الصرف النقدي يُسجَّل فورًا في الحسابات (تُخفض الرواتب المستحقة ورصيد الصندوق).'}</p>
            </form>
        </Modal>
    );
}

function ReceiptUpload({ payout }: { payout: Payout }) {
    const [busy, setBusy] = useState(false);
    const upload = (file: File | undefined) => {
        if (!file) return;
        setBusy(true);
        router.post(route('club.payroll.payouts.attach-receipt', payout.id), { receipt: file }, { forceFormData: true, preserveScroll: true, onFinish: () => setBusy(false) });
    };
    return (
        <label className={`inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-line bg-white px-3 py-1.5 text-[13px] font-medium hover:bg-canvas ${busy ? 'pointer-events-none opacity-60' : ''}`}>
            <Upload className="size-3.5" /> {payout.receipt ? 'استبدال الإيصال' : 'رفع الإيصال'}
            <input type="file" accept="image/*,application/pdf" className="sr-only" onChange={(e) => upload(e.target.files?.[0])} />
        </label>
    );
}
