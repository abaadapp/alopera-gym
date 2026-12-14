import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { Archive, Boxes, Pencil, Plus, Wallet, Wrench } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import { Badge, Button, DataTable, PageHeader, StatCard, type Column, type PageMeta, type TableFilter } from '@/Components/ui';
import { AssetModal, AssetStatusBadge, MaintenanceModal, RetireModal, type AssetOptions, type AssetRow } from '@/Components/Finance/FixedAssets';
import { useCurrency } from '@/hooks/useShared';
import { date, money } from '@/lib/format';
import type { Paginated } from '@/types';

type Filters = Record<string, string | undefined>;

interface Props extends AssetOptions {
    assets: Paginated<AssetRow>;
    totals: { count: number; cost: string };
    filters: Filters;
}

type Dialog = { kind: 'edit' | 'retire' | 'maintenance'; asset: AssetRow } | { kind: 'new' } | null;

/** «الأصول الثابتة» (2026-12-11): the register, its filters and totals; each asset opens with its details and maintenance log. */
export default function AssetsIndex({ assets, totals, filters, ...options }: Props) {
    const currency = useCurrency();
    const [dialog, setDialog] = useState<Dialog>(null);
    const { canManage, statuses } = options;

    const Actions = ({ a }: { a: AssetRow }) =>
        canManage && a.status !== 'retired' ? (
            <div className="flex justify-end gap-1">
                <Button variant="ghost" size="sm" icon={<Wrench className="size-3.5" />} onClick={() => setDialog({ kind: 'maintenance', asset: a })}>تسجيل صيانة</Button>
                <Button variant="ghost" size="sm" icon={<Pencil className="size-3.5" />} onClick={() => setDialog({ kind: 'edit', asset: a })} aria-label="تعديل" />
                <Button variant="ghost" size="sm" icon={<Archive className="size-3.5 text-red-600" />} onClick={() => setDialog({ kind: 'retire', asset: a })} aria-label="استبعاد" />
            </div>
        ) : null;

    const Flags = ({ a }: { a: AssetRow }) => (
        <span className="flex flex-wrap gap-1">
            {a.maintenance_overdue ? <Badge tone="red">صيانة متأخرة</Badge> : a.maintenance_due && <Badge tone="amber">صيانة قريبة</Badge>}
            {a.warranty_ending && <Badge tone="amber">الضمان ينتهي قريبًا</Badge>}
        </span>
    );

    const columns: Column<AssetRow>[] = [
        { key: 'number', header: 'الرقم', cell: (a) => <span className="text-xs text-muted num">{a.number}</span> },
        {
            key: 'name',
            header: 'الأصل',
            cell: (a) => (
                <Link href={route('club.fixed-assets.show', a.id)} className="font-medium hover:underline">
                    {a.name}
                    {a.location && <span className="block text-xs font-normal text-muted">{a.location}{a.branch ? ` · ${a.branch}` : ''}</span>}
                </Link>
            ),
        },
        { key: 'category', header: 'التصنيف', cell: (a) => a.category ?? <span className="text-muted">—</span> },
        { key: 'status', header: 'الحالة', cell: (a) => <div className="space-y-1"><AssetStatusBadge status={a.status} label={statuses[a.status]} /><Flags a={a} /></div> },
        { key: 'warranty', header: 'الضمان حتى', cell: (a) => <span className={a.warranty_ended ? 'text-muted line-through' : undefined}>{date(a.warranty_until)}</span> },
        { key: 'maintenance', header: 'الصيانة القادمة', cell: (a) => (a.status === 'retired' ? '—' : date(a.next_maintenance_on)) },
        { key: 'cost', header: 'التكلفة', align: 'end', cell: (a) => <span className="font-medium num">{money(a.cost, currency)}</span> },
        { key: 'actions', header: '', align: 'end', cell: (a) => <Actions a={a} /> },
    ];

    const tableFilters: TableFilter[] = [
        {
            param: 'status',
            label: 'الحالة',
            options: [
                { value: 'in_service', label: statuses.in_service },
                { value: 'under_maintenance', label: statuses.under_maintenance },
                { value: 'retired', label: statuses.retired },
                { value: 'all', label: 'الكل مع المستبعدة' },
            ],
        },
        ...(options.branches.length > 1 ? [{ param: 'branch_id', label: 'الفرع', options: options.branches.map((b) => ({ value: String(b.id), label: b.name })) }] : []),
        ...(options.categories.length ? [{ param: 'category', label: 'التصنيف', options: options.categories.map((c) => ({ value: c, label: c })) }] : []),
        { param: 'warranty', label: 'الضمان', options: [{ value: 'ending', label: 'ينتهي خلال 30 يومًا' }] },
        { param: 'maintenance', label: 'الصيانة', options: [{ value: 'due', label: 'مستحقة أو خلال 7 أيام' }] },
        { param: 'per_page', label: 'عدد الصفوف', options: ['30', '50', '100'].map((n) => ({ value: n, label: n })) },
    ];

    return (
        <ClubLayout title="الأصول الثابتة">
            <PageHeader
                title="الأصول الثابتة"
                subtitle="أجهزة النادي وأثاثه: التكلفة والمورد والضمان وجدول الصيانة. سجل فقط، دون إهلاك أو قيود."
                actions={canManage && <Button icon={<Plus className="size-4" />} onClick={() => setDialog({ kind: 'new' })}>أصل جديد</Button>}
            />

            <div className="mb-4 grid auto-rows-fr grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <StatCard label="عدد الأصول (حسب الفلاتر)" value={<span className="num">{totals.count}</span>} tone="blue" icon={<Boxes className="size-5" />} />
                <StatCard label="إجمالي التكلفة" value={money(totals.cost, currency)} tone="brand" icon={<Wallet className="size-5" />} />
            </div>

            <DataTable
                rows={assets.data}
                columns={columns}
                rowKey={(a) => a.id}
                params={filters}
                pagination={assets as unknown as PageMeta}
                search={{ placeholder: 'الاسم أو الرقم أو الرقم التسلسلي' }}
                filters={tableFilters}
                empty="لا توجد أصول"
                card={(a) => (
                    <div className="space-y-1 px-4 py-3 text-[13px]">
                        <div className="flex items-start justify-between gap-3">
                            <Link href={route('club.fixed-assets.show', a.id)} className="font-medium">{a.name}</Link>
                            <span className="font-medium num">{money(a.cost, currency)}</span>
                        </div>
                        <p className="text-muted">{[a.category, a.location, a.branch].filter(Boolean).join(' · ') || '—'}</p>
                        <div className="flex flex-wrap items-center gap-1"><AssetStatusBadge status={a.status} label={statuses[a.status]} /><Flags a={a} /></div>
                        <div className="flex items-center justify-between"><span className="text-xs text-muted num">{a.number}</span><Actions a={a} /></div>
                    </div>
                )}
            />

            {dialog?.kind === 'new' && <AssetModal asset={null} options={options} onClose={() => setDialog(null)} />}
            {dialog?.kind === 'edit' && <AssetModal asset={dialog.asset} options={options} onClose={() => setDialog(null)} />}
            {dialog?.kind === 'retire' && <RetireModal asset={dialog.asset} onClose={() => setDialog(null)} />}
            {dialog?.kind === 'maintenance' && <MaintenanceModal asset={dialog.asset} onClose={() => setDialog(null)} />}
        </ClubLayout>
    );
}
