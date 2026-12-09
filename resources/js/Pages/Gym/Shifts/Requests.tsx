import { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { Check, Inbox, X } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import { Badge, Button, Card, CardHeader, EmptyState, Field, Input, Modal, Notice, PageHeader } from '@/Components/ui';
import { date } from '@/lib/format';
import { requestTone } from '@/lib/shifts';

export type ShiftRequestRow = {
    id: number;
    type: string;
    type_label: string;
    status: string;
    status_label: string;
    employee: string | null;
    colleague: string | null;
    summary: string;
    reason: string;
    created_at: string | null;
    decided_at: string | null;
    decided_by: string | null;
    decision_note: string | null;
    can_decide: boolean;
};

/** «الطلبات»: what staff asked, waiting for management first; then those waiting for a colleague; then the last decided. */
export default function ShiftsRequests({ pending, awaiting, done }: { pending: ShiftRequestRow[]; awaiting: ShiftRequestRow[]; done: ShiftRequestRow[] }) {
    const [rejecting, setRejecting] = useState<ShiftRequestRow | null>(null);
    // A request the roster moved under (or already decided) comes back with the reason.
    const problem = (usePage().props.errors as Record<string, string> | undefined)?.request;

    return (
        <ClubLayout title="طلبات الدوام">
            <PageHeader title="طلبات الدوام" subtitle="تبديل وتغطية وتغيير طارئ وتصحيح بصمة — يتغير الجدول وحده عند الاعتماد" />

            {problem && <Notice tone="red" className="mb-4">{problem}</Notice>}
            <div className="space-y-5">
                <Card>
                    <CardHeader title={`بانتظار قرارك (${pending.length})`} />
                    {pending.length === 0 ? <EmptyState icon={<Inbox />} title="لا طلبات بانتظار الاعتماد" /> : (
                        <ul className="divide-y divide-line">
                            {pending.map((r) => (
                                <RequestRow key={r.id} r={r} actions={r.can_decide && (
                                    <>
                                        <Button size="sm" icon={<Check className="size-4" />} onClick={() => router.post(route('club.shifts.requests.approve', r.id), {}, { preserveScroll: true })}>اعتماد</Button>
                                        <Button size="sm" variant="outline" icon={<X className="size-4" />} onClick={() => setRejecting(r)}>رفض</Button>
                                    </>
                                )} />
                            ))}
                        </ul>
                    )}
                </Card>

                {awaiting.length > 0 && (
                    <Card>
                        <CardHeader title={`بانتظار رد الزميلة (${awaiting.length})`} subtitle="تصل إليك بعد موافقة الزميلة." />
                        <ul className="divide-y divide-line">
                            {awaiting.map((r) => <RequestRow key={r.id} r={r} actions={r.can_decide && <Button size="sm" variant="ghost" onClick={() => setRejecting(r)}>رفض</Button>} />)}
                        </ul>
                    </Card>
                )}

                {done.length > 0 && (
                    <Card>
                        <CardHeader title="آخر الطلبات المنتهية" />
                        <ul className="divide-y divide-line">{done.map((r) => <RequestRow key={r.id} r={r} />)}</ul>
                    </Card>
                )}
            </div>

            {rejecting && <RejectDialog r={rejecting} onClose={() => setRejecting(null)} />}
        </ClubLayout>
    );
}

function RequestRow({ r, actions }: { r: ShiftRequestRow; actions?: React.ReactNode }) {
    return (
        <li className="flex flex-wrap items-start gap-3 py-3">
            <div className="min-w-0 flex-1 space-y-1">
                <div className="flex flex-wrap items-center gap-2">
                    <span className="font-medium">{r.employee}</span>
                    <Badge tone="gray">{r.type_label}</Badge>
                    <Badge tone={requestTone(r.status)}>{r.status_label}</Badge>
                    {r.created_at && <span className="text-xs text-muted">{date(r.created_at)}</span>}
                </div>
                <p className="text-sm">{r.summary}</p>
                <p className="text-sm text-muted">السبب: {r.reason}</p>
                {r.decided_by && <p className="text-xs text-muted">القرار: {r.decided_by}{r.decision_note ? ` — ${r.decision_note}` : ''}</p>}
            </div>
            {actions && <div className="flex gap-2">{actions}</div>}
        </li>
    );
}

function RejectDialog({ r, onClose }: { r: ShiftRequestRow; onClose: () => void }) {
    const [note, setNote] = useState('');

    return (
        <Modal open onClose={onClose} size="confirm" title={`رفض طلب ${r.employee ?? ''}`}
            footer={<><Button variant="outline" onClick={onClose}>رجوع</Button><Button onClick={() => router.post(route('club.shifts.requests.reject', r.id), { note: note || null }, { preserveScroll: true, onSuccess: onClose })}>رفض الطلب</Button></>}>
            <Field label="ملاحظة للموظفة (اختياري)"><Input value={note} onChange={(e) => setNote(e.target.value)} maxLength={255} /></Field>
        </Modal>
    );
}
