import { useState, type FormEvent } from 'react';
import { Link, useForm } from '@inertiajs/react';
import { Banknote, CheckCircle2, Download, FileText, MinusCircle, Pencil, Percent, Plus, Printer, RefreshCw, Trash2, Wallet, X } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import { Badge, Button, Card, ConfirmAction, EmptyState, Field, Input, Modal, PageHeader, Select, StatCard } from '@/Components/ui';
import { useCurrency, useCan } from '@/hooks/useShared';
import { cn } from '@/lib/cn';
import { date, money, number } from '@/lib/format';
import PrintButton, { PrintLink } from '@/Components/Printing/PrintButton';

export type RunSummary = { id: number; number: string; period: string; label: string; status: string; gross: string; deductions: string; net: string; items_count: number | null; paid_count: number | null };
export type Item = {
    id: number; employee_id: number; name: string; job_title: string | null; basic: string; allowances: string; allowance_lines: { name: string; amount: string }[];
    overtime_hours: string; overtime: string; commission: string; bonuses: string; bonus_notes: string | null; commissions: Commission[]; deductions: string; deduction_notes: string | null; earnings: string; net: string; notes: string | null;
    attendance_days: number | null; attendance_hours: string | null; payment_method: string; paid_at: string | null; payout: { number: string; paid_on: string; status?: string } | null;
};
export type Commission = { id: number; service: string; service_label: string; description: string; paid_on: string; base: string; rate: string; amount: string; invoice_id: number | null };
export type RunDetail = RunSummary & { approved_at: string | null; approver: string | null; month_end: string; items: Item[]; unpaid: string };
type Can = { prepare: boolean; edit: boolean; approve: boolean; pay: boolean; payslips: boolean; reports: boolean };

export const runStatus: Record<string, ['مسودة' | 'معتمدة' | 'مصروفة', 'gray' | 'blue' | 'green']> = { draft: ['مسودة', 'gray'], approved: ['معتمدة', 'blue'], paid: ['مصروفة', 'green'] };

interface Props {
    runs: RunSummary[];
    run: RunDetail | null;
    months: { value: string; label: string }[];
    can: Can;
}

export default function PayrollRuns({ runs, run, months, can }: Props) {
    const mayPrint = useCan()('papers.print');
    const currency = useCurrency();
    const m = (v: string) => money(v, currency);
    const [opening, setOpening] = useState(false);
    const [editing, setEditing] = useState<Item | null>(null);
    const [showing, setShowing] = useState<Item | null>(null);
    const commissionTotal = run ? run.items.reduce((sum, i) => sum + Number(i.commission || 0), 0) : 0;
    const draft = run?.status === 'draft';

    return (
        <ClubLayout title="مسيرات الرواتب">
            <PageHeader
                title="مسيرات الرواتب"
                subtitle="مسيرة لكل شهر: تُجهَّز مسودة، ثم تُعتمد فتُسجَّل الرواتب المستحقة في الحسابات، ثم تُصرف"
                actions={can.prepare && months.length > 0 && <Button icon={<Plus className="size-4" />} onClick={() => setOpening(true)}>مسيرة جديدة</Button>}
            />

            {runs.length === 0 ? (
                <Card><EmptyState icon={<FileText className="size-6" />} title="لا مسيرات بعد" description="افتح مسيرة الشهر؛ يُجلب الموظفون على رأس العمل برواتبهم وبدلاتهم من ملفاتهم." action={can.prepare && <Button variant="outline" onClick={() => setOpening(true)}>مسيرة جديدة</Button>} /></Card>
            ) : (
                <div className="grid items-start gap-4 lg:grid-cols-[17rem_minmax(0,1fr)]">
                    <RunList runs={runs} selected={run?.id} routeName="club.payroll.index" m={m} />

                    {run && (
                        <div className="min-w-0 space-y-4">
                            <Card>
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div>
                                        <div className="flex items-center gap-2">
                                            <h2 className="text-lg font-semibold">رواتب {run.label}</h2>
                                            <Badge tone={runStatus[run.status][1]}>{runStatus[run.status][0]}</Badge>
                                        </div>
                                        <p className="mt-0.5 text-[13px] text-muted num">{run.number}{run.approved_at && ` · اعتمدها ${run.approver ?? ''} في ${date(run.approved_at)}`}</p>
                                    </div>
                                    <div className="flex flex-wrap gap-2">
                                        {can.payslips && mayPrint && <PrintButton variant="outline" size="sm" url={route('club.payroll.print', run.id)} title={run.number} icon={<Printer className="size-3.5" />}>طباعة الكشف</PrintButton>}
                                        {can.payslips && mayPrint && <Button variant="outline" size="sm" href={route('club.papers.pdf', { type: 'payroll_sheet', id: run.id, download: 1 })} external icon={<Download className="size-3.5" />}>PDF</Button>}
                                        {can.reports && <Button variant="outline" size="sm" href={route('club.payroll.export', { run: run.id, format: 'xlsx' })} external icon={<Download className="size-3.5" />}>Excel</Button>}
                                        {draft && can.edit && (
                                            <ConfirmAction url={route('club.payroll.commissions', run.id)} title="تحديث العمولات" message="تُحسب عمولات التدريب الشخصي والتغذية من جديد من المبيعات المدفوعة في الشهر وبالنسب الحالية في ملفات الموظفات." variant="outline" size="sm" icon={<RefreshCw className="size-3.5" />} confirmLabel="تحديث">تحديث العمولات</ConfirmAction>
                                        )}
                                        {draft && can.edit && (
                                            <ConfirmAction url={route('club.payroll.destroy', run.id)} method="delete" title="حذف المسودة" message={`ستُحذف مسودة ${run.label} وسطورها.`} variant="ghost" size="sm" icon={<Trash2 className="size-3.5" />}>حذف</ConfirmAction>
                                        )}
                                        {draft && can.approve && (
                                            <ConfirmAction url={route('club.payroll.approve', run.id)} title={`اعتماد رواتب ${run.label}`} message={`سيُسجَّل ${m(run.net)} رواتب مستحقة في الحسابات، ولن تُعدَّل سطور المسيرة بعد الاعتماد.`} variant="primary" size="sm" icon={<CheckCircle2 className="size-3.5" />}>اعتماد</ConfirmAction>
                                        )}
                                        {run.status === 'approved' && can.pay && <Button size="sm" href={route('club.payroll.payouts', { run: run.id })} icon={<Wallet className="size-3.5" />}>إلى الصرف</Button>}
                                    </div>
                                </div>
                            </Card>

                            <RunSteps run={run} />

                            <div className="grid auto-rows-fr grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                                <StatCard label="المستحقات" value={m(run.gross)} hint="أساسي + بدلات + إضافي + عمولات + مكافآت" icon={<Banknote />} tone="blue" />
                                <StatCard label="العمولات" value={m(String(commissionTotal))} hint="تدريب شخصي وتغذية" icon={<Percent />} tone="violet" />
                                <StatCard label="الخصومات" value={m(run.deductions)} icon={<MinusCircle />} tone="amber" />
                                <StatCard label="الصافي" value={m(run.net)} hint={`${run.items.length} موظف`} icon={<Wallet />} tone="green" />
                            </div>

                            <Card padded={false}>
                                <div className="overflow-x-auto">
                                    <table className="table-base">
                                        <thead><tr><th>الموظف</th><th>الحضور</th><th className="text-end">الأساسي</th><th className="text-end">البدلات</th><th className="text-end">الإضافي</th><th className="text-end">العمولات والمكافآت</th><th className="text-end">الخصومات</th><th className="text-end">الصافي</th><th>الصرف</th><th /></tr></thead>
                                        <tbody>
                                            {run.items.map((i) => (
                                                <tr key={i.id}>
                                                    <td><span className="font-medium">{i.name}</span>{i.job_title && <span className="block text-xs text-muted">{i.job_title}</span>}</td>
                                                    <td className="text-[13px] text-muted">{i.attendance_days !== null ? `${i.attendance_days} يوم · ${number(i.attendance_hours, 1)} س` : '—'}</td>
                                                    <td className="text-end num">{m(i.basic)}</td>
                                                    <td className="text-end num">{Number(i.allowances) ? m(i.allowances) : '—'}</td>
                                                    <td className="text-end num">{Number(i.overtime) ? m(i.overtime) : '—'}</td>
                                                    <td className="text-end num">
                                                        {Number(i.commission) ? <button type="button" onClick={() => setShowing(i)} className="font-medium text-[#111] underline decoration-dotted underline-offset-4">{m(i.commission)}</button> : null}
                                                        {Number(i.bonuses) ? <span className="block text-[12px] text-muted">+ مكافأة {m(i.bonuses)}</span> : null}
                                                        {!Number(i.commission) && !Number(i.bonuses) && '—'}
                                                    </td>
                                                    <td className="text-end text-amber-700 num">{Number(i.deductions) ? m(i.deductions) : '—'}{i.deduction_notes && <span className="block text-[11px] text-muted">{i.deduction_notes}</span>}</td>
                                                    <td className="text-end font-semibold num">{m(i.net)}</td>
                                                    <td className="text-[13px]">{i.paid_at ? <Badge tone="green">صُرف {date(i.paid_at)}</Badge> : <span className="text-muted">{run.status === 'draft' ? '—' : 'بانتظار الصرف'}</span>}</td>
                                                    <td className="text-end">
                                                        <span className="inline-flex gap-1">
                                                            {can.payslips && mayPrint && <PrintLink url={route('club.payroll.print', { run: run.id, item: i.id })} title={`payslip-${i.id}`} className="grid size-8 place-items-center rounded-lg text-muted hover:bg-ink/[0.045] hover:text-ink"><FileText className="size-4" /></PrintLink>}
                                                            {draft && can.edit && (
                                                                <>
                                                                    <button type="button" onClick={() => setEditing(i)} className="grid size-8 place-items-center rounded-lg text-muted hover:bg-ink/[0.045] hover:text-ink" aria-label={`تعديل ${i.name}`}><Pencil className="size-4" /></button>
                                                                    <ConfirmAction url={route('club.payroll.items.destroy', i.id)} method="delete" title="إزالة من المسيرة" message={`سيُزال ${i.name} من مسيرة هذا الشهر.`} variant="ghost" size="sm" icon={<X className="size-4" />}>{''}</ConfirmAction>
                                                                </>
                                                            )}
                                                        </span>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </Card>
                            <p className="text-[12px] text-muted">الصافي = الأساسي + البدلات + الإضافي + العمولات + المكافآت − الخصومات، بالريال العماني حتى 3 منازل. سطور المسيرة نسخة من الملفات وقت فتحها: تعديل راتب لاحقًا لا يغيّرها.</p>
                        </div>
                    )}
                </div>
            )}

            {opening && <OpenRun months={months} onClose={() => setOpening(false)} />}
            {editing && <EditItem item={editing} onClose={() => setEditing(null)} />}
            {showing && <CommissionDetails item={showing} onClose={() => setShowing(null)} />}
        </ClubLayout>
    );
}

export function RunList({ runs, selected, routeName, m }: { runs: (RunSummary & { unpaid?: string })[]; selected?: number; routeName: string; m: (v: string) => string }) {
    return (
        <Card padded={false} className="lg:sticky lg:top-20">
            <ul className="divide-y divide-line">
                {runs.map((r) => (
                    <li key={r.id}>
                        <Link href={route(routeName, { run: r.id })} preserveScroll className={cn('flex items-center justify-between gap-3 px-4 py-3 transition', selected === r.id ? 'bg-[#f2f2f0]' : 'hover:bg-[#fafafa]')}>
                            <span className="min-w-0">
                                <span className="block text-sm font-semibold">{r.label}</span>
                                <span className="block text-xs text-muted num">{r.items_count ?? 0} موظف · {m(r.unpaid ?? r.net)}{r.unpaid !== undefined && ' متبقٍ'}</span>
                            </span>
                            <Badge tone={runStatus[r.status][1]}>{runStatus[r.status][0]}</Badge>
                        </Link>
                    </li>
                ))}
            </ul>
        </Card>
    );
}

function OpenRun({ months, onClose }: { months: { value: string; label: string }[]; onClose: () => void }) {
    const form = useForm({ month: months[0]?.value ?? '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('club.payroll.store'), { onSuccess: onClose });
    };
    return (
        <Modal open onClose={onClose} size="compact" title="مسيرة جديدة" footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button onClick={submit} loading={form.processing}>فتح المسيرة</Button></>}>
            <form onSubmit={submit} className="space-y-4">
                <Field label="الشهر" error={form.errors.month}><Select value={form.data.month} onChange={(e) => form.setData('month', e.target.value)}>{months.map((mo) => <option key={mo.value} value={mo.value}>{mo.label}</option>)}</Select></Field>
                <p className="text-[13px] text-muted">تُنسخ الرواتب والبدلات من ملفات الموظفين على رأس العمل، مع أيام الحضور وساعاته في الشهر.</p>
            </form>
        </Modal>
    );
}

function EditItem({ item, onClose }: { item: Item; onClose: () => void }) {
    const currency = useCurrency();
    const form = useForm({ overtime_hours: item.overtime_hours, overtime: item.overtime, allowances: item.allowances, bonuses: item.bonuses, bonus_notes: item.bonus_notes ?? '', deductions: item.deductions, deduction_notes: item.deduction_notes ?? '', notes: item.notes ?? '' });
    const net = Math.round((Number(item.basic) + Number(form.data.allowances || 0) + Number(form.data.overtime || 0) + Number(item.commission || 0) + Number(form.data.bonuses || 0) - Number(form.data.deductions || 0)) * 1000) / 1000;
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(route('club.payroll.items.update', item.id), { preserveScroll: true, onSuccess: onClose });
    };
    return (
        <Modal open onClose={onClose} title={`سطر ${item.name}`} footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button onClick={submit} loading={form.processing}>حفظ</Button></>}>
            <form onSubmit={submit} className="space-y-4">
                <p className="text-[13px] text-muted">الأساسي {money(item.basic, currency)}{Number(item.commission) ? ` · العمولات ${money(item.commission, currency)}` : ''}{item.attendance_days !== null && ` · حضر ${item.attendance_days} يومًا (${number(item.attendance_hours, 1)} ساعة)`}</p>
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label="البدلات" error={form.errors.allowances} hint={item.allowance_lines.map((a) => a.name).join('، ') || undefined}><Input type="number" step="0.001" min="0" dir="ltr" value={form.data.allowances} onChange={(e) => form.setData('allowances', e.target.value)} /></Field>
                    <Field label="ساعات إضافية" error={form.errors.overtime_hours}><Input type="number" step="0.25" min="0" dir="ltr" value={form.data.overtime_hours} onChange={(e) => form.setData('overtime_hours', e.target.value)} /></Field>
                    <Field label="مبلغ الإضافي" error={form.errors.overtime}><Input type="number" step="0.001" min="0" dir="ltr" value={form.data.overtime} onChange={(e) => form.setData('overtime', e.target.value)} /></Field>
                    <Field label="مكافأة" error={form.errors.bonuses}><Input type="number" step="0.001" min="0" dir="ltr" value={form.data.bonuses} onChange={(e) => form.setData('bonuses', e.target.value)} /></Field>
                    <Field label="سبب المكافأة" error={form.errors.bonus_notes}><Input value={form.data.bonus_notes} onChange={(e) => form.setData('bonus_notes', e.target.value)} placeholder="تميّز، هدف مبيعات…" /></Field>
                    <Field label="الخصومات" error={form.errors.deductions}><Input type="number" step="0.001" min="0" dir="ltr" value={form.data.deductions} onChange={(e) => form.setData('deductions', e.target.value)} /></Field>
                </div>
                <Field label="سبب الخصم" error={form.errors.deduction_notes}>
                    <Input value={form.data.deduction_notes} onChange={(e) => form.setData('deduction_notes', e.target.value)} placeholder="غياب، تأخير، سلفة…" />
                    <div className="mt-2 flex flex-wrap gap-1.5">
                        {['غياب', 'تأخير', 'سلفة', 'جزاء'].map((r) => (
                            <button key={r} type="button" onClick={() => form.setData('deduction_notes', form.data.deduction_notes ? `${form.data.deduction_notes}، ${r}` : r)} className="rounded-full border border-line px-2.5 py-0.5 text-[12px] hover:bg-canvas">{r}</button>
                        ))}
                    </div>
                </Field>
                <Field label="ملاحظة" error={form.errors.notes}><Input value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} /></Field>
                <div className={cn('rounded-xl p-3 text-[13px]', net < 0 ? 'bg-red-50 text-red-700' : 'bg-[#f2f2f0]')}>
                    <dl className="space-y-1">
                        {([
                            ['الراتب الأساسي', item.basic],
                            ['البدلات', form.data.allowances],
                            ['العمل الإضافي', form.data.overtime],
                            ['العمولات', item.commission],
                            ['المكافأة', form.data.bonuses],
                        ] as [string, string][]).filter(([, v]) => Number(v || 0) !== 0).map(([label, v]) => (
                            <div key={label} className="flex justify-between"><dt className="text-muted">{label}</dt><dd className="num">+ {money(Number(v || 0), currency)}</dd></div>
                        ))}
                        {Number(form.data.deductions || 0) > 0 && <div className="flex justify-between text-amber-800"><dt>الخصومات</dt><dd className="num">− {money(Number(form.data.deductions), currency)}</dd></div>}
                        <div className="flex justify-between border-t border-black/10 pt-1.5 text-sm font-semibold"><dt>صافي الراتب</dt><dd className="num">{money(net, currency)}</dd></div>
                    </dl>
                </div>
            </form>
        </Modal>
    );
}

function CommissionDetails({ item, onClose }: { item: Item; onClose: () => void }) {
    const currency = useCurrency();
    const m = (v: string) => money(v, currency);
    return (
        <Modal open onClose={onClose} title={`عمولات ${item.name}`} footer={<Button variant="outline" onClick={onClose}>إغلاق</Button>}>
            <p className="mb-3 text-[13px] text-muted">كل باقة بيعت لها ودُفعت في الشهر، والنسبة من ملفها. الباقة تُحسب مرة واحدة فقط.</p>
            <div className="overflow-x-auto">
                <table className="table-base">
                    <thead><tr><th>الباقة</th><th>الخدمة</th><th>تاريخ الدفع</th><th className="text-end">المدفوع</th><th className="text-end">النسبة</th><th className="text-end">العمولة</th></tr></thead>
                    <tbody>
                        {item.commissions.map((c) => (
                            <tr key={c.id}>
                                <td>{c.invoice_id ? <Link href={route('club.invoices.show', c.invoice_id)} className="hover:underline">{c.description}</Link> : c.description}</td>
                                <td><Badge tone={c.service === 'nutrition' ? 'green' : 'blue'}>{c.service_label}</Badge></td>
                                <td className="num">{date(c.paid_on)}</td>
                                <td className="text-end num">{m(c.base)}</td>
                                <td className="text-end num">{Number(c.rate)}%</td>
                                <td className="text-end font-semibold num">{m(c.amount)}</td>
                            </tr>
                        ))}
                    </tbody>
                    <tfoot><tr><td colSpan={5} className="font-semibold">الإجمالي</td><td className="text-end font-semibold num">{m(item.commission)}</td></tr></tfoot>
                </table>
            </div>
        </Modal>
    );
}

/** Where this month's salaries are, in four plain steps: prepare, approve, pay, done. */
function RunSteps({ run }: { run: RunDetail }) {
    const waitingProof = run.items.some((i) => !i.paid_at && i.payout);
    const current = run.status === 'draft' ? 0 : run.status === 'paid' ? 3 : 2;
    const steps = [
        ['تجهيز', 'راجعي الأساسي والبدلات والعمولات، وأضيفي الإضافي والمكافآت والخصومات'],
        ['اعتماد', 'تُسجَّل الرواتب مستحقة في الحسابات، ولا تتغير بعدها'],
        ['صرف', waitingProof ? 'تحويلات بنكية تنتظر الإيصال أو الاعتماد في «صرف الرواتب»' : 'نقدًا فورًا، أو تحويل بنكي: طلب ← إيصال ← اعتماد'],
        ['تم', 'صُرفت رواتب الشهر كلها'],
    ];
    return (
        <ol className="grid gap-2 sm:grid-cols-4">
            {steps.map(([title, hint], i) => (
                <li key={title} className={cn('rounded-xl border p-3', i < current ? 'border-emerald-200 bg-emerald-50/60' : i === current ? 'border-[#111] bg-white' : 'border-line bg-white opacity-70')}>
                    <p className="flex items-center gap-2 text-[13px] font-semibold">
                        <span className={cn('grid size-5 place-items-center rounded-full text-[11px] num', i < current ? 'bg-emerald-600 text-white' : i === current ? 'bg-[#111] text-white' : 'bg-[#ececec]')}>{i < current ? '✓' : i + 1}</span>
                        {title}
                    </p>
                    <p className="mt-1 text-[12px] leading-5 text-muted">{hint}</p>
                </li>
            ))}
        </ol>
    );
}
