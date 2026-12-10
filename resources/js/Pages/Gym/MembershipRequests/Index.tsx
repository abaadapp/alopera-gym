import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { Check, Inbox, Undo2, X } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import { Badge, Button, Card, CardHeader, EmptyState, Field, Input, Modal, Notice, PageHeader } from '@/Components/ui';
import { date } from '@/lib/format';

export type MembershipRequestRow = {
    id: number;
    type: 'upgrade' | 'start_date';
    type_label: string;
    status: string;
    status_label: string;
    member: string | null;
    member_id: number;
    membership_id: number;
    member_no: string | null;
    plan_from: string | null;
    plan_to: string | null;
    starts_on: string | null;
    /** Only to whoever sees what members pay: the difference, and what the desk collects with VAT. */
    difference?: string;
    due?: string;
    reason: string;
    requested_by: string | null;
    created_at: string | null;
    decided_by: string | null;
    decision_note: string | null;
    can_decide: boolean;
    can_withdraw: boolean;
    can_collect: boolean;
};

const TONES: Record<string, 'amber' | 'blue' | 'green' | 'red' | 'gray'> = { pending: 'amber', approved: 'blue', done: 'green', rejected: 'red', withdrawn: 'gray' };

/** What the request asks, in a line. */
export function requestSummary(r: MembershipRequestRow): string {
    return r.type === 'upgrade'
        ? `من «${r.plan_from ?? ''}» إلى «${r.plan_to ?? ''}»${r.due ? ` — يُحصَّل ${r.due}` : ''}`
        : `بداية «${r.plan_from ?? ''}» من ${r.starts_on ? date(r.starts_on) : ''}`;
}

/** «طلبات الموافقة» (2026-12-10): waiting for a decision first, then approved moves up waiting for the desk, then the last decided. */
export default function MembershipRequestsIndex({ pending, approved, done }: { pending: MembershipRequestRow[]; approved: MembershipRequestRow[]; done: MembershipRequestRow[] }) {
    const [rejecting, setRejecting] = useState<MembershipRequestRow | null>(null);
    const problem = (usePage().props.errors as Record<string, string> | undefined)?.request;

    return (
        <ClubLayout title="طلبات الموافقة">
            <PageHeader title="طلبات الموافقة" subtitle="انتقال لباقة أعلى وتعديل تاريخ البداية — من لا تملك الصلاحية ترسل الطلب، والانتقال المعتمد يُحصَّل فرقه في الاستقبال" />
            {problem && <Notice tone="red" className="mb-4">{problem}</Notice>}

            <div className="space-y-5">
                <Card>
                    <CardHeader title={`بانتظار القرار (${pending.length})`} />
                    {pending.length === 0 ? <EmptyState icon={<Inbox />} title="لا طلبات بانتظار القرار" /> : (
                        <ul className="divide-y divide-line">
                            {pending.map((r) => (
                                <Row key={r.id} r={r} actions={<>
                                    {r.can_decide && <Button size="sm" icon={<Check className="size-4" />} onClick={() => router.post(route('club.membership-requests.approve', r.id), {}, { preserveScroll: true })}>اعتماد</Button>}
                                    {r.can_decide && <Button size="sm" variant="outline" icon={<X className="size-4" />} onClick={() => setRejecting(r)}>رفض</Button>}
                                    {!r.can_decide && r.can_withdraw && <Withdraw r={r} />}
                                </>} />
                            ))}
                        </ul>
                    )}
                </Card>

                {approved.length > 0 && (
                    <Card>
                        <CardHeader title={`معتمدة بانتظار التحصيل (${approved.length})`} subtitle="يُحصَّل الفرق من ملف المشتركة فيُنفَّذ الانتقال." />
                        <ul className="divide-y divide-line">
                            {approved.map((r) => <Row key={r.id} r={r} actions={<>
                                <Button size="sm" href={route('club.members.show', r.member_id)}>ملف المشتركة</Button>
                                {r.can_withdraw && <Withdraw r={r} />}
                            </>} />)}
                        </ul>
                    </Card>
                )}

                {done.length > 0 && (
                    <Card>
                        <CardHeader title="آخر الطلبات المنتهية" />
                        <ul className="divide-y divide-line">{done.map((r) => <Row key={r.id} r={r} />)}</ul>
                    </Card>
                )}
            </div>

            {rejecting && <RejectDialog r={rejecting} onClose={() => setRejecting(null)} />}
        </ClubLayout>
    );
}

function Withdraw({ r }: { r: MembershipRequestRow }) {
    return <Button size="sm" variant="ghost" icon={<Undo2 className="size-4" />} onClick={() => router.post(route('club.membership-requests.withdraw', r.id), {}, { preserveScroll: true })}>سحب</Button>;
}

function Row({ r, actions }: { r: MembershipRequestRow; actions?: React.ReactNode }) {
    return (
        <li className="flex flex-wrap items-start gap-3 py-3">
            <div className="min-w-0 flex-1 space-y-1">
                <div className="flex flex-wrap items-center gap-2">
                    <Link href={route('club.members.show', r.member_id)} className="font-medium hover:underline">{r.member}</Link>
                    <Badge tone="gray">{r.type_label}</Badge>
                    <Badge tone={TONES[r.status] ?? 'gray'}>{r.status_label}</Badge>
                </div>
                <p className="text-sm">{requestSummary(r)}</p>
                <p className="text-sm text-muted">السبب: {r.reason}</p>
                <p className="text-xs text-muted">من {r.requested_by}{r.created_at ? ` · ${date(r.created_at)}` : ''}{r.decided_by ? ` · القرار: ${r.decided_by}` : ''}{r.decision_note ? ` — ${r.decision_note}` : ''}</p>
            </div>
            {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
        </li>
    );
}

function RejectDialog({ r, onClose }: { r: MembershipRequestRow; onClose: () => void }) {
    const [note, setNote] = useState('');
    return (
        <Modal open onClose={onClose} size="confirm" title={`رفض طلب ${r.member ?? ''}`}
            footer={<><Button variant="outline" onClick={onClose}>رجوع</Button><Button onClick={() => router.post(route('club.membership-requests.reject', r.id), { note: note || null }, { preserveScroll: true, onSuccess: onClose })}>رفض الطلب</Button></>}>
            <Field label="ملاحظة (اختياري)"><Input value={note} onChange={(e) => setNote(e.target.value)} maxLength={255} /></Field>
        </Modal>
    );
}
