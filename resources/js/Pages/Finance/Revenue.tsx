import { Link, router } from '@inertiajs/react';
import { Gift, TrendingUp } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import PeriodTabs, { periodParams, type Period } from '@/Components/PeriodTabs';
import { Badge, Card, CardHeader, EmptyState, PageHeader, Pagination, SearchInput, Select, StatCard } from '@/Components/ui';
import { useCan, useCurrency } from '@/hooks/useShared';
import { cn } from '@/lib/cn';
import { date, money } from '@/lib/format';
import type { Paginated } from '@/types';

type Row = {
    id: number; date: string; entry: string; description: string; type: string; amount: string; customer: string | null; items: string[];
    invoice: { id: number; number: string } | null; receipts: string[]; paid_by: string; paid_by_label: string; methods: string[]; by: string | null;
};
type Share = { name: string; amount: string; count: number };

interface Props {
    rows: Paginated<Row>;
    total: string;
    filteredTotal: string | null;
    types: (Share & { id: number })[];
    payments: (Share & { key: string })[];
    giftsOwed: string;
    filters: { account_id: number | null; paid_by: string | null; q: string | null };
    period: Period;
}

const paidTone = (key: string) => (key === 'unpaid' ? 'red' : key === 'partial' ? 'amber' : key === 'void' || key === 'none' ? 'gray' : 'green');

/** الإيرادات: each revenue of the period — who, for what, how it was paid, who recorded it. Adds up to the summary's revenue. */
export default function FinanceRevenue({ rows, total, filteredTotal, types, payments, giftsOwed, filters, period }: Props) {
    const currency = useCurrency();
    const canInvoice = useCan()('invoices.view');
    const m = (v: string) => money(v, currency);
    const go = (patch: Partial<Props['filters']>) =>
        router.get(route('club.finance.revenue'), Object.fromEntries(Object.entries({ ...periodParams(period), ...filters, ...patch }).filter(([, v]) => v)) as Record<string, string>, { preserveState: true, preserveScroll: true, replace: true });

    return (
        <ClubLayout title="الإيرادات">
            <PageHeader title="الإيرادات" subtitle={period.from ? `كل إيراد ومن أين جاء، من ${date(period.from)} إلى ${date(period.to ?? '')}` : 'كل إيراد ومن أين جاء، في كل الفترات'} />

            <PeriodTabs period={period} params={filters} />

            <div className="mb-6 grid auto-rows-fr grid-cols-1 gap-4 sm:grid-cols-2">
                <StatCard label="مجموع الإيرادات" value={m(total)} hint="يطابق الإيرادات في الملخص المالي" icon={<TrendingUp className="size-5" />} tone="green" />
                <StatCard label="هدايا لم تُستخدم بعد (الرصيد الحالي)" value={m(giftsOwed)} hint="ليست ضمن المجموع: تُحسب إيرادًا عند استخدامها" icon={<Gift className="size-5" />} tone="gray" />
            </div>

            <div className="mb-6 grid gap-4 lg:grid-cols-2">
                <Shares title="من أين جاءت" shares={types.map((t) => ({ ...t, active: filters.account_id === t.id, onPick: () => go({ account_id: filters.account_id === t.id ? null : t.id }) }))} m={m} />
                <Shares title="كيف دُفعت" shares={payments.map((p) => ({ ...p, active: filters.paid_by === p.key, onPick: () => go({ paid_by: filters.paid_by === p.key ? null : p.key }) }))} m={m} />
            </div>

            <Card padded={false}>
                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-line p-4">
                    <div className="flex w-full flex-wrap items-center gap-2 sm:w-auto">
                        <div className="w-full max-w-xs"><SearchInput value={filters.q} placeholder="الاسم أو رقم الفاتورة…" extra={{ ...periodParams(period), account_id: filters.account_id, paid_by: filters.paid_by }} /></div>
                        <Select className="w-44" value={filters.account_id ?? ''} aria-label="نوع الإيراد" onChange={(e) => go({ account_id: Number(e.target.value) || null })}>
                            <option value="">كل الأنواع</option>
                            {types.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
                        </Select>
                        <Select className="w-44" value={filters.paid_by ?? ''} aria-label="طريقة الدفع" onChange={(e) => go({ paid_by: e.target.value || null })}>
                            <option value="">كل طرق الدفع</option>
                            {payments.map((p) => <option key={p.key} value={p.key}>{p.name}</option>)}
                        </Select>
                    </div>
                    <span className="text-[13px] text-muted">عدد السطور: <span className="num">{rows.total}</span>{filteredTotal !== null && <> · المجموع <b className="text-ink num">{m(filteredTotal)}</b></>}</span>
                </div>
                {rows.data.length ? (
                    <>
                        <div className="overflow-x-auto">
                            <table className="table-base">
                                <thead><tr><th>التاريخ</th><th>من</th><th>مقابل</th><th>النوع</th><th>الدفع</th><th>الفاتورة</th><th>سجّلها</th><th className="text-end">المبلغ</th></tr></thead>
                                <tbody>
                                    {rows.data.map((r) => (
                                        <tr key={r.id}>
                                            <td className="whitespace-nowrap num">{date(r.date)}</td>
                                            <td className="min-w-40 font-medium">{r.customer ?? '—'}</td>
                                            <td className="min-w-56 max-w-96">
                                                {r.items.length ? r.items.map((item, i) => <span key={i} className="block">{item}</span>) : r.description}
                                                {Number(r.amount) < 0 && r.items.length > 0 && <span className="block text-xs text-red-700">{r.description}</span>}
                                            </td>
                                            <td className="whitespace-nowrap">{r.type}</td>
                                            <td>
                                                <Badge tone={paidTone(r.paid_by)}>{r.paid_by_label}</Badge>
                                                {r.methods.length > 0 && <span className="mt-1 block text-xs">{r.methods.join(' + ')}</span>}
                                                {r.receipts.map((n) => <span key={n} className="mt-1 block text-xs text-muted num">{n}</span>)}
                                            </td>
                                            <td className="whitespace-nowrap num">
                                                {r.invoice ? (canInvoice ? <Link href={route('club.invoices.show', r.invoice.id)} className="text-[#1d4ed8] hover:underline">{r.invoice.number}</Link> : r.invoice.number) : <span className="text-muted">{r.entry}</span>}
                                            </td>
                                            <td className="whitespace-nowrap">{r.by ?? '—'}</td>
                                            <td className={cn('text-end font-semibold whitespace-nowrap num', Number(r.amount) < 0 && 'text-red-700')}>{m(r.amount)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <Pagination data={rows} />
                    </>
                ) : (
                    <EmptyState title="لا إيرادات بهذا الاختيار" description="غيّر الفترة أو التصفية." />
                )}
            </Card>
        </ClubLayout>
    );
}

/** Parts of the total; pressing one shows its rows, pressing it again shows all. */
function Shares({ title, shares, m }: { title: string; shares: (Share & { active: boolean; onPick: () => void })[]; m: (v: string) => string }) {
    return (
        <Card>
            <CardHeader title={title} subtitle="اضغط على سطر لعرض تفاصيله" />
            {shares.length ? (
                <ul className="divide-y divide-line">
                    {shares.map((s) => (
                        <li key={s.name}>
                            <button type="button" aria-pressed={s.active} onClick={s.onPick} className={cn('-mx-2 flex w-[calc(100%+1rem)] items-center justify-between gap-3 rounded-[10px] px-2 py-3 text-start text-sm transition-colors hover:bg-[#fafafa]', s.active && 'bg-[#f2f2f0]')}>
                                <span className="font-medium">{s.name} <span className="text-xs font-normal text-muted num">({s.count})</span></span>
                                <span className={cn('font-semibold num', Number(s.amount) < 0 && 'text-red-700')}>{m(s.amount)}</span>
                            </button>
                        </li>
                    ))}
                </ul>
            ) : <p className="text-sm text-muted">لا إيرادات في هذه الفترة.</p>}
        </Card>
    );
}
