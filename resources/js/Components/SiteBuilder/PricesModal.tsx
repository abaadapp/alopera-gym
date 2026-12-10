import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Badge, Button, Input, Modal, Toggle } from '@/Components/ui';

export type PriceRow = { id: number; name: string; price: string; is_public: boolean; kind: 'plan' | 'package' };

/**
 * «الأسعار والباقات» from the site editor: a plan's or a package's name, price and whether it shows on the site, saved
 * one row at a time and live at once (system data, not the draft). Memberships already sold keep their price.
 */
export default function PricesModal({ open, onClose, prices }: { open: boolean; onClose: () => void; prices: { plans: PriceRow[]; packages: PriceRow[] } }) {
    return (
        <Modal open={open} onClose={onClose} title="الأسعار والباقات" footer={<Button variant="outline" onClick={onClose}>إغلاق</Button>}>
            <p className="mb-4 rounded-xl bg-[#f2f2f0] p-3 text-[13px]">التغيير هنا يظهر في الموقع فورًا دون «نشر». الاشتراكات المباعة سابقًا تحتفظ بأسعارها. للتفاصيل الأخرى (المدة، المزايا، الحصص) افتحي «الاشتراكات والباقات».</p>
            <Group title="باقات الاشتراك" rows={prices.plans} />
            {prices.packages.length > 0 && <Group title="التدريب الشخصي والتغذية" rows={prices.packages} />}
        </Modal>
    );
}

function Group({ title, rows }: { title: string; rows: PriceRow[] }) {
    return (
        <div className="mb-5">
            <p className="mb-2 text-[13px] font-semibold">{title}</p>
            <ul className="space-y-2">{rows.map((r) => <Row key={`${r.kind}-${r.id}`} row={r} />)}</ul>
        </div>
    );
}

function Row({ row }: { row: PriceRow }) {
    const [name, setName] = useState(row.name);
    const [price, setPrice] = useState(String(Number(row.price)));
    const [visible, setVisible] = useState(row.is_public);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const changed = name !== row.name || Number(price) !== Number(row.price) || visible !== row.is_public;
    const save = () => {
        setBusy(true);
        setError(null);
        router.put(route('club.website.prices.update'), { kind: row.kind, id: row.id, name, price, is_public: visible }, {
            preserveScroll: true, preserveState: true,
            onError: (e) => setError(Object.values(e)[0] ?? 'تعذّر الحفظ'),
            onFinish: () => setBusy(false),
        });
    };
    return (
        <li className="rounded-xl border border-line p-3">
            <div className="grid items-center gap-2 sm:grid-cols-[1fr_8rem_auto_auto]">
                <Input value={name} onChange={(e) => setName(e.target.value)} aria-label="الاسم" />
                <Input type="number" min="0" step="0.001" dir="ltr" value={price} onChange={(e) => setPrice(e.target.value)} aria-label="السعر" />
                <Toggle checked={visible} onChange={setVisible} label="في الموقع" />
                <Button size="sm" disabled={!changed} loading={busy} onClick={save}>حفظ</Button>
            </div>
            {!visible && <Badge tone="gray" className="mt-2">مخفية من الموقع</Badge>}
            {error && <p className="mt-1 text-[12px] text-red-600">{error}</p>}
        </li>
    );
}
