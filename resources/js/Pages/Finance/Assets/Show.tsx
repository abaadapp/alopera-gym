import { useState, type ReactNode } from 'react';
import { Archive, Paperclip, Pencil, Wrench } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import { BackLink, Badge, Button, Card, CardHeader, EmptyState, Notice, PageHeader } from '@/Components/ui';
import { AssetModal, AssetStatusBadge, MaintenanceModal, RetireModal, type AssetDetail, type AssetOptions } from '@/Components/Finance/FixedAssets';
import { useCurrency } from '@/hooks/useShared';
import { date, money } from '@/lib/format';

interface Maintenance {
    id: number;
    done_on: string;
    description: string;
    cost: string | null;
    performed_by: string | null;
    recorded_by: string | null;
}

interface Props extends AssetOptions {
    asset: AssetDetail;
    maintenances: Maintenance[];
    maintenanceCost: string;
}

function Item({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex justify-between gap-3 border-b border-line/60 py-2 last:border-0">
            <dt className="text-muted">{label}</dt>
            <dd className="text-end">{children}</dd>
        </div>
    );
}

/** One fixed asset: its details, its photo or document, and its maintenance log, with edit, retire and «تسجيل صيانة». */
export default function AssetShow({ asset, maintenances, maintenanceCost, ...options }: Props) {
    const currency = useCurrency();
    const [dialog, setDialog] = useState<'edit' | 'retire' | 'maintenance' | null>(null);
    const retired = asset.status === 'retired';
    const manage = options.canManage && !retired;

    return (
        <ClubLayout title={`${asset.name} — ${asset.number}`}>
            <PageHeader
                back={<BackLink href={route('club.fixed-assets.index')}>الأصول الثابتة</BackLink>}
                title={<span className="flex flex-wrap items-center gap-2">{asset.name}<span className="text-sm font-normal text-muted num">{asset.number}</span><AssetStatusBadge status={asset.status} label={options.statuses[asset.status]} /></span>}
                subtitle={[asset.category, asset.location, asset.branch].filter(Boolean).join(' · ') || undefined}
                actions={
                    manage && (
                        <>
                            <Button icon={<Wrench className="size-4" />} onClick={() => setDialog('maintenance')}>تسجيل صيانة</Button>
                            <Button variant="outline" icon={<Pencil className="size-4" />} onClick={() => setDialog('edit')}>تعديل</Button>
                            <Button variant="outline" icon={<Archive className="size-4" />} onClick={() => setDialog('retire')}>استبعاد</Button>
                        </>
                    )
                }
            />

            {retired && (
                <Notice tone="gray" className="mb-4">
                    استُبعد في {date(asset.retired_on)}: {asset.retired_reason}
                </Notice>
            )}
            {!retired && asset.maintenance_overdue && <Notice tone="red" className="mb-4">الصيانة متأخرة منذ {date(asset.next_maintenance_on)}.</Notice>}
            {!retired && !asset.maintenance_overdue && asset.maintenance_due && <Notice tone="amber" className="mb-4">الصيانة مستحقة في {date(asset.next_maintenance_on)}.</Notice>}
            {asset.warranty_ending && <Notice tone="amber" className="mb-4">الضمان ينتهي في {date(asset.warranty_until)}.</Notice>}

            <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)]">
                <Card>
                    <CardHeader title="البيانات" />
                    <dl className="text-[13px]">
                        <Item label="التكلفة"><span className="font-medium num">{money(asset.cost, currency)}</span></Item>
                        <Item label="تاريخ الشراء">{date(asset.purchase_date)}</Item>
                        <Item label="المورد">{asset.supplier ?? '—'}</Item>
                        <Item label="الرقم التسلسلي"><span dir="ltr" className="num">{asset.serial_number ?? '—'}</span></Item>
                        <Item label="الضمان حتى">
                            {date(asset.warranty_until)}
                            {asset.warranty_ended && <Badge tone="gray" className="ms-2">انتهى</Badge>}
                        </Item>
                        <Item label="الصيانة الدورية">{asset.maintenance_interval_months ? `كل ${asset.maintenance_interval_months} شهر` : 'لا توجد'}</Item>
                        <Item label="الصيانة القادمة">{retired ? '—' : date(asset.next_maintenance_on)}</Item>
                        {asset.created_by && <Item label="أضافه">{asset.created_by}</Item>}
                    </dl>
                    {asset.notes && <p className="mt-3 whitespace-pre-line rounded-[10px] bg-[#fafafa] p-3 text-[13px]">{asset.notes}</p>}
                    {asset.has_file && (
                        <div className="mt-3">
                            {asset.file_is_image && <img src={route('club.fixed-assets.file', asset.id)} alt={asset.name} className="mb-2 max-h-56 rounded-[10px] border border-line object-contain" />}
                            <Button variant="outline" size="sm" href={route('club.fixed-assets.file', asset.id)} external icon={<Paperclip className="size-3.5" />}>
                                {asset.file_name ?? 'المرفق'}
                            </Button>
                        </div>
                    )}
                </Card>

                <Card padded={false}>
                    <CardHeader className="px-5 pt-5" title="سجل الصيانة" subtitle={maintenances.length ? `${maintenances.length} · التكلفة ${money(maintenanceCost, currency)}` : undefined} />
                    {maintenances.length === 0 ? (
                        <EmptyState icon={<Wrench className="size-5" />} title="لا صيانة مسجّلة بعد" description={manage ? 'سجّل كل صيانة تُنفَّذ، فتتقدم الصيانة القادمة تلقائيًا.' : undefined} />
                    ) : (
                        <table className="table-base">
                            <thead>
                                <tr><th>التاريخ</th><th>ما الذي نُفّذ</th><th>نفّذها</th><th>سجّلها</th><th className="text-end">التكلفة</th></tr>
                            </thead>
                            <tbody>
                                {maintenances.map((m) => (
                                    <tr key={m.id}>
                                        <td className="whitespace-nowrap">{date(m.done_on)}</td>
                                        <td>{m.description}</td>
                                        <td className="text-muted">{m.performed_by ?? '—'}</td>
                                        <td className="text-xs text-muted">{m.recorded_by ?? '—'}</td>
                                        <td className="text-end num">{m.cost ? money(m.cost, currency) : '—'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </Card>
            </div>

            {dialog === 'edit' && <AssetModal asset={asset} options={options} onClose={() => setDialog(null)} />}
            {dialog === 'retire' && <RetireModal asset={asset} onClose={() => setDialog(null)} />}
            {dialog === 'maintenance' && <MaintenanceModal asset={asset} onClose={() => setDialog(null)} />}
        </ClubLayout>
    );
}
