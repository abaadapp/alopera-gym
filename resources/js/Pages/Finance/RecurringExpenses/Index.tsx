import { useRef, useState, type FormEvent } from 'react';
import { Link, useForm } from '@inertiajs/react';
import { AlarmClock, CalendarClock, CalendarX, Pause, Pencil, Play, Plus, Receipt } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import { clientKey } from '@/Components/Inventory/parts';
import { Badge, Button, Card, CardHeader, Checkbox, ConfirmAction, EmptyState, Field, FileInput, Input, Modal, PageHeader, Select, StatCard, Textarea } from '@/Components/ui';
import { useCurrency } from '@/hooks/useShared';
import { date, dayCount, money } from '@/lib/format';
import { paymentMethod } from '@/lib/labels';
import type { Option } from '@/types';

interface ItemSummary {
    id: number;
    name: string;
    payee: string | null;
    category: string | null;
    branch: string | null;
    amount_varies: boolean;
    payment_method: string;
}

interface Due {
    id: number;
    due_on: string;
    expected_amount: string;
    state: 'overdue' | 'today' | 'soon';
    days: number;
    item: ItemSummary;
}

interface HistoryRow {
    id: number;
    due_on: string;
    status: 'paid' | 'skipped';
    name: string;
    expense_number: string | null;
    amount: string | null;
    skipped_reason: string | null;
    expense_url: string | null;
}

interface Item extends ItemSummary {
    expense_category_id: number | null;
    branch_id: number | null;
    expected_amount: string;
    day_of_month: number;
    interval_months: number;
    remind_days_before: number;
    is_active: boolean;
    notes: string | null;
    starts_on: string;
    ends_on: string | null;
    next_due_on: string | null;
}

type MoneyAccount = { id: number; name: string; kind: string };

interface Props {
    dues: Due[];
    history: HistoryRow[];
    items: Item[];
    categories: Option[];
    branches: Option[];
    moneyAccounts: MoneyAccount[];
    today: string;
}

const INTERVALS: Record<number, string> = { 1: 'كل شهر', 2: 'كل شهرين', 3: 'كل 3 أشهر', 6: 'كل 6 أشهر', 12: 'كل سنة' };

/** «يوم 10 من كل شهر»، «آخر يوم من كل 3 أشهر». */
function schedule(item: Pick<Item, 'day_of_month' | 'interval_months'>): string {
    const day = item.day_of_month === 0 ? 'آخر يوم' : `يوم ${item.day_of_month}`;
    return `${day} — ${INTERVALS[item.interval_months] ?? `كل ${item.interval_months} أشهر`}`;
}

function DueBadge({ due }: { due: Due }) {
    if (due.state === 'overdue') return <Badge tone="red">متأخر {dayCount(due.days)}</Badge>;
    if (due.state === 'today') return <Badge tone="amber">يستحق اليوم</Badge>;
    return <Badge tone="blue">بعد {dayCount(due.days)}</Badge>;
}

export default function RecurringExpensesIndex({ dues, history, items, categories, branches, moneyAccounts, today }: Props) {
    const currency = useCurrency();
    const [paying, setPaying] = useState<Due | null>(null);
    const [editing, setEditing] = useState<Item | 'new' | null>(null);
    const count = (state: Due['state']) => dues.filter((d) => d.state === state).length;

    return (
        <ClubLayout title="المصاريف الثابتة">
            <PageHeader
                title="المصاريف الثابتة"
                subtitle="الإيجار والكهرباء والماء وكل ما يُدفع بموعد: تذكير قبل الموعد، ثم «دُفع» يسجّله مصروفًا. لا يُسجَّل شيء تلقائيًا."
                actions={<Button icon={<Plus className="size-4" />} onClick={() => setEditing('new')}>بند جديد</Button>}
            />

            <div className="mb-4 grid auto-rows-fr grid-cols-1 gap-4 sm:grid-cols-3">
                <StatCard label="متأخرة" value={count('overdue')} tone="red" icon={<CalendarX className="size-5" />} />
                <StatCard label="تستحق اليوم" value={count('today')} tone="amber" icon={<AlarmClock className="size-5" />} />
                <StatCard label="قادمة" value={count('soon')} tone="blue" icon={<CalendarClock className="size-5" />} />
            </div>

            <Card padded={false} className="mb-4">
                <CardHeader title="المواعيد المستحقة" subtitle="المتأخرة أولًا، ثم ما يستحق اليوم، ثم القادمة خلال مدة التذكير" className="px-5 pt-4" />
                {dues.length === 0 ? (
                    <div className="px-5 pb-5"><EmptyState icon={<Receipt className="size-6" />} title="لا مواعيد مستحقة الآن" /></div>
                ) : (
                    <ul className="divide-y divide-line">
                        {dues.map((d) => (
                            <li key={d.id} className="flex flex-wrap items-center justify-between gap-3 px-5 py-3 text-sm">
                                <div className="min-w-0 space-y-0.5">
                                    <div className="flex flex-wrap items-center gap-2"><span className="font-medium">{d.item.name}</span><DueBadge due={d} /></div>
                                    <p className="text-[13px] text-muted">
                                        {date(d.due_on)}{d.item.payee ? ` · ${d.item.payee}` : ''}{d.item.category ? ` · ${d.item.category}` : ''}{d.item.branch ? ` · ${d.item.branch}` : ''}
                                    </p>
                                </div>
                                <div className="flex items-center gap-2">
                                    <span className="font-medium num">{d.item.amount_varies && <span className="text-xs text-muted">نحو </span>}{money(d.expected_amount, currency)}</span>
                                    <Button size="sm" onClick={() => setPaying(d)}>دُفع</Button>
                                    <ConfirmAction url={route('club.recurring-expenses.skip', d.id)} title="تخطي هذا الموعد" message={`«${d.item.name}» بتاريخ ${date(d.due_on)} لن يُدفع ولن يُذكَّر به.`} reason="سبب التخطي" confirmLabel="تخطي" variant="ghost" tone="primary">
                                        تخطي
                                    </ConfirmAction>
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </Card>

            <Card padded={false} className="mb-4">
                <CardHeader title="البنود" subtitle="كل بند بموعده القادم" className="px-5 pt-4" />
                {items.length === 0 ? (
                    <div className="px-5 pb-5"><EmptyState icon={<Receipt className="size-6" />} title="لا بنود بعد" description="أضف الإيجار أو الكهرباء أو أي مصروف يتكرر." action={<Button size="sm" icon={<Plus className="size-3.5" />} onClick={() => setEditing('new')}>بند جديد</Button>} /></div>
                ) : (
                    <ul className="divide-y divide-line">
                        {items.map((i) => (
                            <li key={i.id} className="flex flex-wrap items-center justify-between gap-3 px-5 py-3 text-sm">
                                <div className="min-w-0 space-y-0.5">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="font-medium">{i.name}</span>
                                        {!i.is_active && <Badge>موقوف</Badge>}
                                        {i.amount_varies && <Badge tone="violet">المبلغ يتغير</Badge>}
                                    </div>
                                    <p className="text-[13px] text-muted">
                                        {schedule(i)} · {paymentMethod[i.payment_method] ?? i.payment_method}{i.category ? ` · ${i.category}` : ''}{i.branch ? ` · ${i.branch}` : ''}
                                    </p>
                                </div>
                                <div className="flex items-center gap-3">
                                    <div className="text-end">
                                        <span className="block font-medium num">{money(i.expected_amount, currency)}</span>
                                        <span className="block text-xs text-muted">{i.next_due_on ? `القادم ${date(i.next_due_on)}` : 'لا موعد قادم'}</span>
                                    </div>
                                    <Button variant="ghost" size="sm" icon={<Pencil className="size-3.5" />} onClick={() => setEditing(i)} aria-label="تعديل" />
                                    {i.is_active ? (
                                        <ConfirmAction url={route('club.recurring-expenses.active', i.id)} data={{ active: false }} title="إيقاف البند" message={`إيقاف «${i.name}»؟ تُحذف مواعيده القادمة ولا يُذكَّر به بعد اليوم. المتأخر منه يبقى حتى يُدفع أو يُتخطّى.`} confirmLabel="إيقاف" variant="ghost" icon={<Pause className="size-3.5" />}>
                                            <span className="sr-only">إيقاف</span>
                                        </ConfirmAction>
                                    ) : (
                                        <ConfirmAction url={route('club.recurring-expenses.active', i.id)} data={{ active: true }} title="استئناف البند" message={`استئناف «${i.name}» من اليوم؟`} confirmLabel="استئناف" variant="ghost" tone="primary" icon={<Play className="size-3.5" />}>
                                            <span className="sr-only">استئناف</span>
                                        </ConfirmAction>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </Card>

            {history.length > 0 && (
                <Card padded={false}>
                    <CardHeader title="آخر ما دُفع أو تُخطّي" className="px-5 pt-4" />
                    <ul className="divide-y divide-line">
                        {history.map((h) => (
                            <li key={h.id} className="flex flex-wrap items-center justify-between gap-3 px-5 py-3 text-sm">
                                <div className="min-w-0">
                                    <span className="font-medium">{h.name}</span> <span className="text-[13px] text-muted">· {date(h.due_on)}</span>
                                    {h.status === 'skipped' && h.skipped_reason && <p className="text-[13px] text-muted">{h.skipped_reason}</p>}
                                </div>
                                {h.status === 'paid' ? (
                                    <span className="flex items-center gap-2">
                                        <Badge tone="green">دُفع</Badge>
                                        {h.expense_url && <Link href={h.expense_url} className="text-xs text-brand-700 hover:underline num">{h.expense_number}</Link>}
                                        {h.amount && <span className="font-medium num">{money(h.amount, currency)}</span>}
                                    </span>
                                ) : (
                                    <Badge>تُخطّي</Badge>
                                )}
                            </li>
                        ))}
                    </ul>
                </Card>
            )}

            {paying && <PayModal due={paying} accounts={moneyAccounts} today={today} onClose={() => setPaying(null)} />}
            {editing && <ItemModal item={editing === 'new' ? null : editing} categories={categories} branches={branches} today={today} onClose={() => setEditing(null)} />}
        </ClubLayout>
    );
}

/** The accounts each method may pay from (as the server checks it): cash from a cash box, a transfer from a bank account. */
const PAYS_FROM: Record<string, string[]> = { cash: ['cash'], bank_transfer: ['bank'], card: ['cash', 'bank'], other: ['cash', 'bank'] };

function PayModal({ due, accounts, today, onClose }: { due: Due; accounts: MoneyAccount[]; today: string; onClose: () => void }) {
    // One key per dialog: a double click or a retry records one expense.
    const key = useRef(clientKey());
    const form = useForm<{ amount: string; expense_date: string; payment_method: string; account_id: string; reference: string; attachment: File | null }>({
        amount: due.expected_amount,
        expense_date: today,
        payment_method: due.item.payment_method,
        account_id: '',
        reference: '',
        attachment: null,
    });
    const suiting = accounts.filter((a) => PAYS_FROM[form.data.payment_method]?.includes(a.kind));

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({ ...d, client_key: key.current }));
        form.post(route('club.recurring-expenses.pay', due.id), { forceFormData: true, preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal
            open
            onClose={onClose}
            title={`دُفع «${due.item.name}»`}
            footer={
                <>
                    <Button variant="outline" onClick={onClose}>إلغاء</Button>
                    <Button type="submit" form="recurring-pay-form" loading={form.processing}>تسجيل المصروف</Button>
                </>
            }
        >
            <form id="recurring-pay-form" onSubmit={submit} className="grid gap-4 sm:grid-cols-2">
                <p className="text-[13px] text-muted sm:col-span-2">موعد {date(due.due_on)}. يُسجَّل مصروفًا كما في «المصروفات»: برقمه، ومن الصندوق أو الحساب، وفي قيود الدفاتر.</p>
                <Field label="المبلغ المدفوع" error={form.errors.amount} required hint={due.item.amount_varies ? 'المبلغ يتغير: اكتب ما في الفاتورة' : undefined}>
                    <Input type="number" step="0.001" min="0.001" dir="ltr" value={form.data.amount} onChange={(e) => form.setData('amount', e.target.value)} required autoFocus />
                </Field>
                <Field label="تاريخ الدفع" error={form.errors.expense_date} required>
                    <Input type="date" max={today} value={form.data.expense_date} onChange={(e) => form.setData('expense_date', e.target.value)} required />
                </Field>
                <Field label="طريقة الدفع" error={form.errors.payment_method}>
                    <Select value={form.data.payment_method} clearable={false} onChange={(e) => form.setData((d) => ({ ...d, payment_method: e.target.value, account_id: '' }))}>
                        <option value="cash">نقدًا</option>
                        <option value="bank_transfer">تحويل بنكي</option>
                        <option value="card">بطاقة</option>
                        <option value="other">أخرى</option>
                    </Select>
                </Field>
                {suiting.length > 1 && (
                    <Field label="من حساب" error={form.errors.account_id}>
                        <Select value={form.data.account_id} onChange={(e) => form.setData('account_id', e.target.value)}>
                            <option value="">الحساب الافتراضي للطريقة</option>
                            {suiting.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
                        </Select>
                    </Field>
                )}
                <Field label="المرجع" error={form.errors.reference}>
                    <Input value={form.data.reference} onChange={(e) => form.setData('reference', e.target.value)} />
                </Field>
                <Field label="الإيصال (اختياري)" error={form.errors.attachment}>
                    <FileInput accept="image/*,application/pdf" file={form.data.attachment} onChange={(f) => form.setData('attachment', f)} />
                </Field>
            </form>
        </Modal>
    );
}

function ItemModal({ item, categories, branches, today, onClose }: { item: Item | null; categories: Option[]; branches: Option[]; today: string; onClose: () => void }) {
    const form = useForm({
        name: item?.name ?? '',
        payee: item?.payee ?? '',
        expense_category_id: item?.expense_category_id ? String(item.expense_category_id) : '',
        branch_id: item?.branch_id ? String(item.branch_id) : '',
        expected_amount: item?.expected_amount ?? '',
        amount_varies: item?.amount_varies ?? false,
        day_of_month: String(item?.day_of_month ?? 1),
        interval_months: String(item?.interval_months ?? 1),
        starts_on: item?.starts_on ?? today,
        ends_on: item?.ends_on ?? '',
        payment_method: item?.payment_method ?? 'cash',
        remind_days_before: String(item?.remind_days_before ?? 3),
        notes: item?.notes ?? '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };
        if (item) {
            form.put(route('club.recurring-expenses.update', item.id), options);
        } else {
            form.post(route('club.recurring-expenses.store'), options);
        }
    };

    return (
        <Modal
            open
            onClose={onClose}
            size="large"
            title={item ? `تعديل «${item.name}»` : 'بند مصروف ثابت جديد'}
            footer={
                <>
                    <Button variant="outline" onClick={onClose}>إلغاء</Button>
                    <Button type="submit" form="recurring-item-form" loading={form.processing}>حفظ</Button>
                </>
            }
        >
            <form id="recurring-item-form" onSubmit={submit} className="grid gap-4 sm:grid-cols-2">
                <Field label="الاسم" error={form.errors.name} required>
                    <Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} placeholder="الإيجار" required autoFocus />
                </Field>
                <Field label="المستفيد" error={form.errors.payee}>
                    <Input value={form.data.payee} onChange={(e) => form.setData('payee', e.target.value)} />
                </Field>
                <Field label="المبلغ المتوقع" error={form.errors.expected_amount} required>
                    <Input type="number" step="0.001" min="0.001" dir="ltr" value={form.data.expected_amount} onChange={(e) => form.setData('expected_amount', e.target.value)} required />
                </Field>
                <Field label="التصنيف" error={form.errors.expense_category_id}>
                    <Select value={form.data.expense_category_id} onChange={(e) => form.setData('expense_category_id', e.target.value)} placeholder="بدون تصنيف">
                        {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                    </Select>
                </Field>
                <div className="sm:col-span-2">
                    <Checkbox label="المبلغ يتغير كل مرة (الكهرباء، الماء): يُكتب المبلغ الفعلي عند الدفع" checked={form.data.amount_varies} onChange={(e) => form.setData('amount_varies', e.target.checked)} />
                </div>
                <Field label="يوم الاستحقاق" error={form.errors.day_of_month} required>
                    <Select value={form.data.day_of_month} clearable={false} onChange={(e) => form.setData('day_of_month', e.target.value)}>
                        {Array.from({ length: 28 }, (_, i) => <option key={i + 1} value={String(i + 1)}>{`يوم ${i + 1}`}</option>)}
                        <option value="0">آخر يوم في الشهر</option>
                    </Select>
                </Field>
                <Field label="التكرار" error={form.errors.interval_months} required>
                    <Select value={form.data.interval_months} clearable={false} onChange={(e) => form.setData('interval_months', e.target.value)}>
                        {Object.entries(INTERVALS).map(([n, label]) => <option key={n} value={n}>{label}</option>)}
                    </Select>
                </Field>
                <Field label="يبدأ من" error={form.errors.starts_on} required hint="أول موعد في هذا التاريخ أو بعده، ولا مواعيد قبل يوم الإضافة">
                    <Input type="date" value={form.data.starts_on} onChange={(e) => form.setData('starts_on', e.target.value)} required />
                </Field>
                <Field label="ينتهي في (اختياري)" error={form.errors.ends_on}>
                    <Input type="date" min={form.data.starts_on} value={form.data.ends_on} onChange={(e) => form.setData('ends_on', e.target.value)} />
                </Field>
                <Field label="طريقة الدفع المعتادة" error={form.errors.payment_method}>
                    <Select value={form.data.payment_method} clearable={false} onChange={(e) => form.setData('payment_method', e.target.value)}>
                        <option value="cash">نقدًا</option>
                        <option value="bank_transfer">تحويل بنكي</option>
                        <option value="card">بطاقة</option>
                        <option value="other">أخرى</option>
                    </Select>
                </Field>
                <Field label="التذكير قبل الموعد بـ (أيام)" error={form.errors.remind_days_before} required>
                    <Input type="number" min="0" max="30" dir="ltr" value={form.data.remind_days_before} onChange={(e) => form.setData('remind_days_before', e.target.value)} required />
                </Field>
                {branches.length > 1 && (
                    <Field label="الفرع" error={form.errors.branch_id}>
                        <Select value={form.data.branch_id} onChange={(e) => form.setData('branch_id', e.target.value)} placeholder="الفرع الرئيسي">
                            {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                        </Select>
                    </Field>
                )}
                <Field label="ملاحظات" error={form.errors.notes} className="sm:col-span-2">
                    <Textarea value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                </Field>
            </form>
        </Modal>
    );
}
