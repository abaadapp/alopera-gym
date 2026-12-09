import { useForm } from '@inertiajs/react';
import { Button, Field, Input, Modal, Select } from '@/Components/ui';
import type { ShiftDef } from '@/lib/shifts';

/** A whole day closed (Eid, a holiday) or one shift not needed that day: no absence, no warning. */
export default function CloseDayDialog({ date, shifts, onClose }: { date: string; shifts: ShiftDef[]; onClose: () => void }) {
    const form = useForm({ date, shift_id: '', reason: '' });

    return (
        <Modal open onClose={onClose} size="compact" title="إغلاق يوم" description="لا يُحسب غياب في يوم مغلق، ولا يظهر تحذير."
            footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button loading={form.processing} onClick={() => form.post(route('club.shifts.closures.store'), { preserveScroll: true, onSuccess: onClose })}>حفظ</Button></>}>
            <div className="space-y-4">
                <Field label="اليوم" required error={form.errors.date}><Input type="date" dir="ltr" value={form.data.date} onChange={(e) => form.setData('date', e.target.value)} /></Field>
                <Field label="ما المغلق" error={form.errors.shift_id}>
                    <Select value={form.data.shift_id} onChange={(e) => form.setData('shift_id', e.target.value)}>
                        <option value="">النادي كله</option>
                        {shifts.filter((s) => s.kind === 'work' && !s.archived).map((s) => <option key={s.id} value={s.id}>فترة {s.name} فقط</option>)}
                    </Select>
                </Field>
                <Field label="السبب" required error={form.errors.reason}><Input value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} maxLength={255} placeholder="مثل: العيد الوطني" /></Field>
            </div>
        </Modal>
    );
}
