import { type FormEvent } from 'react';
import { useForm } from '@inertiajs/react';
import { Badge, Button, Field, FileInput, Input, Modal, Select, Textarea } from '@/Components/ui';
import { isoDate } from '@/lib/format';
import type { Option } from '@/types';

/** «الأصول الثابتة» (2026-12-11): the register's rows, its status badge and its three forms (asset, retire, maintenance). */

export type AssetStatus = 'in_service' | 'under_maintenance' | 'retired';

export interface AssetRow {
    id: number;
    number: string;
    name: string;
    category: string | null;
    location: string | null;
    serial_number: string | null;
    cost: string;
    status: AssetStatus;
    branch_id: number | null;
    branch: string | null;
    supplier_id: number | null;
    supplier_name: string | null;
    /** The linked supplier's name, else the name written in. */
    supplier: string | null;
    purchase_date: string | null;
    warranty_until: string | null;
    maintenance_interval_months: number | null;
    next_maintenance_on: string | null;
    notes: string | null;
    has_file: boolean;
    warranty_ending: boolean;
    warranty_ended: boolean;
    maintenance_due: boolean;
    maintenance_overdue: boolean;
}

export interface AssetDetail extends AssetRow {
    retired_on: string | null;
    retired_reason: string | null;
    file_name: string | null;
    file_is_image: boolean;
    created_by: string | null;
}

export interface AssetOptions {
    branches: Option[];
    categories: string[];
    suppliers: Option[];
    statuses: Record<AssetStatus, string>;
    canManage: boolean;
}

const STATUS_TONES: Record<AssetStatus, 'green' | 'amber' | 'gray'> = { in_service: 'green', under_maintenance: 'amber', retired: 'gray' };

export function AssetStatusBadge({ status, label }: { status: AssetStatus; label: string }) {
    return <Badge tone={STATUS_TONES[status]}>{label}</Badge>;
}

/** The day a number of months after another (YYYY-MM-DD), kept within the month (31 Jan + 1 → 28/29 Feb), as the server does. */
export function addMonths(day: string, months: number): string {
    const [y, m, d] = day.split('-').map(Number);
    const target = new Date(y, m - 1 + months, 1);
    const last = new Date(target.getFullYear(), target.getMonth() + 1, 0).getDate();
    target.setDate(Math.min(d, last));
    return isoDate(target);
}

const today = () => isoDate();

export function AssetModal({ asset, options, onClose }: { asset: AssetRow | null; options: AssetOptions; onClose: () => void }) {
    const form = useForm<{
        name: string;
        category: string;
        branch_id: string;
        location: string;
        serial_number: string;
        purchase_date: string;
        cost: string;
        supplier_id: string;
        supplier_name: string;
        warranty_until: string;
        maintenance_interval_months: string;
        next_maintenance_on: string;
        status: AssetStatus;
        notes: string;
        file: File | null;
    }>({
        name: asset?.name ?? '',
        category: asset?.category ?? '',
        branch_id: asset?.branch_id ? String(asset.branch_id) : '',
        location: asset?.location ?? '',
        serial_number: asset?.serial_number ?? '',
        purchase_date: asset?.purchase_date ?? '',
        cost: asset?.cost ?? '',
        supplier_id: asset?.supplier_id ? String(asset.supplier_id) : '',
        supplier_name: asset?.supplier_name ?? '',
        warranty_until: asset?.warranty_until ?? '',
        maintenance_interval_months: asset?.maintenance_interval_months ? String(asset.maintenance_interval_months) : '',
        next_maintenance_on: asset?.next_maintenance_on ?? '',
        status: asset && asset.status !== 'retired' ? asset.status : 'in_service',
        notes: asset?.notes ?? '',
        file: null,
    });

    // An interval chosen and no date yet: the first maintenance an interval from today, to change if it is sooner.
    const setInterval = (value: string) =>
        form.setData((d) => ({ ...d, maintenance_interval_months: value, next_maintenance_on: d.next_maintenance_on || (Number(value) > 0 ? addMonths(today(), Number(value)) : '') }));

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = { forceFormData: true, preserveScroll: true, onSuccess: onClose };
        if (asset) form.post(route('club.fixed-assets.update', asset.id), options);
        else form.post(route('club.fixed-assets.store'), options);
    };

    return (
        <Modal
            open
            onClose={onClose}
            size="large"
            title={asset ? `تعديل ${asset.number}` : 'أصل جديد'}
            footer={
                <>
                    <Button variant="outline" onClick={onClose}>إلغاء</Button>
                    <Button type="submit" form="asset-form" loading={form.processing}>حفظ</Button>
                </>
            }
        >
            <form id="asset-form" onSubmit={submit} className="grid gap-4 sm:grid-cols-2">
                <Field label="اسم الأصل" error={form.errors.name} required className="sm:col-span-2">
                    <Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} placeholder="جهاز المشي، مكيف الصالة…" required />
                </Field>
                <Field label="التصنيف" error={form.errors.category} hint="اكتب تصنيفًا جديدًا أو اختر من المستخدمة">
                    <Input list="asset-categories" value={form.data.category} onChange={(e) => form.setData('category', e.target.value)} />
                    <datalist id="asset-categories">{options.categories.map((c) => <option key={c} value={c} />)}</datalist>
                </Field>
                <Field label="الحالة" error={form.errors.status}>
                    <Select value={form.data.status} clearable={false} onChange={(e) => form.setData('status', e.target.value as AssetStatus)}>
                        <option value="in_service">{options.statuses.in_service}</option>
                        <option value="under_maintenance">{options.statuses.under_maintenance}</option>
                    </Select>
                </Field>
                {options.branches.length > 1 && (
                    <Field label="الفرع" error={form.errors.branch_id}>
                        <Select value={form.data.branch_id} onChange={(e) => form.setData('branch_id', e.target.value)} placeholder="الفرع الرئيسي">
                            {options.branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                        </Select>
                    </Field>
                )}
                <Field label="الموقع في النادي" error={form.errors.location}>
                    <Input value={form.data.location} onChange={(e) => form.setData('location', e.target.value)} placeholder="صالة الكارديو" />
                </Field>
                <Field label="الرقم التسلسلي" error={form.errors.serial_number}>
                    <Input dir="ltr" value={form.data.serial_number} onChange={(e) => form.setData('serial_number', e.target.value)} />
                </Field>
                <Field label="تاريخ الشراء" error={form.errors.purchase_date}>
                    <Input type="date" max={today()} value={form.data.purchase_date} onChange={(e) => form.setData('purchase_date', e.target.value)} />
                </Field>
                <Field label="التكلفة" error={form.errors.cost} required>
                    <Input type="number" step="0.001" min="0" dir="ltr" value={form.data.cost} onChange={(e) => form.setData('cost', e.target.value)} required />
                </Field>
                {options.suppliers.length > 0 && (
                    <Field label="المورد" error={form.errors.supplier_id}>
                        <Select value={form.data.supplier_id} onChange={(e) => form.setData('supplier_id', e.target.value)} placeholder="من خارج قائمة الموردين">
                            {options.suppliers.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                        </Select>
                    </Field>
                )}
                {!form.data.supplier_id && (
                    <Field label="اسم المورد أو المتجر" error={form.errors.supplier_name}>
                        <Input value={form.data.supplier_name} onChange={(e) => form.setData('supplier_name', e.target.value)} />
                    </Field>
                )}
                <Field label="الضمان حتى" error={form.errors.warranty_until}>
                    <Input type="date" value={form.data.warranty_until} onChange={(e) => form.setData('warranty_until', e.target.value)} />
                </Field>
                <Field label="الصيانة كل (شهر)" error={form.errors.maintenance_interval_months} hint="اتركه فارغًا إن لم تكن له صيانة دورية">
                    <Input type="number" min="1" max="120" step="1" dir="ltr" value={form.data.maintenance_interval_months} onChange={(e) => setInterval(e.target.value)} />
                </Field>
                <Field label="الصيانة القادمة" error={form.errors.next_maintenance_on} required={form.data.maintenance_interval_months !== ''}>
                    <Input type="date" value={form.data.next_maintenance_on} onChange={(e) => form.setData('next_maintenance_on', e.target.value)} />
                </Field>
                <Field label={asset?.has_file ? 'استبدال الصورة أو المستند' : 'صورة أو مستند (فاتورة الشراء، الضمان)'} error={form.errors.file}>
                    <FileInput accept="image/*,application/pdf" file={form.data.file} onChange={(f) => form.setData('file', f)} />
                </Field>
                <Field label="ملاحظات" error={form.errors.notes} className="sm:col-span-2">
                    <Textarea rows={2} value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                </Field>
            </form>
        </Modal>
    );
}

export function RetireModal({ asset, onClose }: { asset: AssetRow; onClose: () => void }) {
    const form = useForm({ retired_on: today(), retired_reason: '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('club.fixed-assets.retire', asset.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal
            open
            onClose={onClose}
            size="compact"
            title={`استبعاد ${asset.number}`}
            description="يبقى الأصل في السجل بتاريخ استبعاده وسببه، ولا تصل عنه تنبيهات بعد ذلك."
            footer={
                <>
                    <Button variant="outline" onClick={onClose}>إلغاء</Button>
                    <Button type="submit" form="retire-form" variant="danger" loading={form.processing}>استبعاد</Button>
                </>
            }
        >
            <form id="retire-form" onSubmit={submit} className="grid gap-4">
                <Field label="تاريخ الاستبعاد" error={form.errors.retired_on} required>
                    <Input type="date" max={today()} value={form.data.retired_on} onChange={(e) => form.setData('retired_on', e.target.value)} required />
                </Field>
                <Field label="السبب" error={form.errors.retired_reason} required>
                    <Input value={form.data.retired_reason} onChange={(e) => form.setData('retired_reason', e.target.value)} placeholder="تلف، بيع، استبدال…" required />
                </Field>
            </form>
        </Modal>
    );
}

export function MaintenanceModal({ asset, onClose }: { asset: AssetRow; onClose: () => void }) {
    const form = useForm({ done_on: today(), description: '', cost: '', performed_by: '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('club.fixed-assets.maintenances.store', asset.id), { preserveScroll: true, onSuccess: onClose });
    };
    const next = asset.maintenance_interval_months ? addMonths(form.data.done_on || today(), asset.maintenance_interval_months) : null;

    return (
        <Modal
            open
            onClose={onClose}
            title={`تسجيل صيانة — ${asset.name}`}
            description={next ? `تصبح الصيانة القادمة ${next} (كل ${asset.maintenance_interval_months} شهر من تاريخ التنفيذ).` : 'لا صيانة دورية لهذا الأصل: لا تُحدَّد صيانة قادمة.'}
            footer={
                <>
                    <Button variant="outline" onClick={onClose}>إلغاء</Button>
                    <Button type="submit" form="maintenance-form" loading={form.processing}>تسجيل</Button>
                </>
            }
        >
            <form id="maintenance-form" onSubmit={submit} className="grid gap-4 sm:grid-cols-2">
                <Field label="تاريخ التنفيذ" error={form.errors.done_on} required>
                    <Input type="date" max={today()} value={form.data.done_on} onChange={(e) => form.setData('done_on', e.target.value)} required />
                </Field>
                <Field label="التكلفة" error={form.errors.cost} hint="اختياري">
                    <Input type="number" step="0.001" min="0" dir="ltr" value={form.data.cost} onChange={(e) => form.setData('cost', e.target.value)} />
                </Field>
                <Field label="ما الذي نُفّذ" error={form.errors.description} required className="sm:col-span-2">
                    <Textarea rows={2} value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} required />
                </Field>
                <Field label="نفّذها" error={form.errors.performed_by} className="sm:col-span-2">
                    <Input value={form.data.performed_by} onChange={(e) => form.setData('performed_by', e.target.value)} placeholder="الفني أو شركة الصيانة" />
                </Field>
            </form>
        </Modal>
    );
}
