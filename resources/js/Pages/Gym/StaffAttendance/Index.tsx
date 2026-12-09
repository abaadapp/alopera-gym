import { useState, type FormEvent } from 'react';
import { router, useForm } from '@inertiajs/react';
import { BarChart3, Clock, Fingerprint, LogIn, Pencil, UserRoundCheck } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import PeriodTabs, { periodParams, type Period } from '@/Components/PeriodTabs';
import { Badge, Button, Card, DataTable, Field, Input, Modal, PageHeader, StatCard, Textarea, type Column, type PageMeta } from '@/Components/ui';
import { date, number } from '@/lib/format';
import type { Option, Paginated } from '@/types';

type Row = { id: number; user: string | null; method: string; device: string | null; date: string; in: string; out: string | null; hours: number | null };

const METHODS: Record<string, string> = { manual: 'يدوي من اللوحة', fingerprint: 'بصمة', face: 'الوجه', palm: 'كف اليد', device: 'جهاز البوابة', card: 'بطاقة', pin: 'رمز PIN', correction: 'تصحيح' };

export default function StaffAttendanceIndex({ rows, stats, staff, filters, period, can }: { rows: Paginated<Row>; stats: { hours: number; open: number }; staff: Option[]; filters: { employee_id: number | null }; period: Period; can: { manage: boolean; shifts: boolean } }) {
    const employeeId = filters.employee_id ? String(filters.employee_id) : '';
    const [editing, setEditing] = useState<Row | null>(null);
    const columns: Column<Row>[] = [
        { key: 'user', header: 'الموظف', cell: (r) => <span className="font-medium">{r.user ?? '—'}</span> },
        { key: 'date', header: 'التاريخ', cell: (r) => date(r.date) },
        { key: 'in', header: 'الحضور', cell: (r) => <span className="num">{r.in}</span> },
        { key: 'out', header: 'الانصراف', cell: (r) => (r.out ? <span className="num">{r.out}</span> : <Badge tone="amber">لم ينصرف</Badge>) },
        { key: 'hours', header: 'الساعات', cell: (r) => <span className="num">{r.hours ?? '—'}</span> },
        {
            key: 'method',
            header: 'الطريقة',
            cell: (r) => (
                <>
                    {METHODS[r.method] ?? r.method}
                    {r.device && <p className="text-xs text-muted">{r.device}</p>}
                </>
            ),
        },
        ...(can.manage ? [{ key: 'edit', header: '', cell: (r: Row) => <Button size="sm" variant="ghost" icon={<Pencil className="size-4" />} onClick={() => setEditing(r)}>تعديل</Button> }] : []),
    ];

    return (
        <ClubLayout title="الحضور والانصراف">
            <PageHeader
                title="الحضور والانصراف"
                subtitle="حضور الموظفين من أجهزة البصمة والتسجيل اليدوي — منفصل عن دخول المشتركين"
                actions={
                    <>
                        {can.shifts && <Button variant="outline" href={route('club.reports.show', { report: 'staff-shifts', ...periodParams(period), ...(employeeId ? { employee_id: employeeId } : {}) })} icon={<Clock className="size-4" />}>كشف الالتزام بالدوام</Button>}
                        <Button variant="outline" href={route('club.reports.show', { report: 'staff-attendance', ...periodParams(period), ...(employeeId ? { employee_id: employeeId } : {}) })} icon={<BarChart3 className="size-4" />}>تقرير الحضور</Button>
                        <Button icon={<LogIn className="size-4" />} onClick={() => router.post(route('club.staff-attendance.punch'), {}, { preserveScroll: true })}>تسجيل حضوري/انصرافي</Button>
                    </>
                }
            />

            {/* The same period as every screen, under the title and over what it counts; the employee is the list's filter. */}
            <PeriodTabs period={period} params={{ employee_id: filters.employee_id }} />

            <div className="mb-4 grid auto-rows-fr grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <StatCard label="سجلات الفترة" value={number(rows.total)} icon={<UserRoundCheck className="size-5" />} />
                <StatCard label="ساعات العمل في الفترة" value={number(stats.hours, 1)} icon={<Clock className="size-5" />} tone="blue" />
                <StatCard label="لم يُسجّل انصرافه" value={number(stats.open)} icon={<Fingerprint className="size-5" />} tone="amber" />
            </div>

            <Card padded={false} className="overflow-hidden">
                <DataTable
                    rows={rows.data}
                    columns={columns}
                    rowKey={(r) => r.id}
                    params={{ ...periodParams(period), employee_id: filters.employee_id }}
                    pagination={rows as PageMeta}
                    filters={[{ param: 'employee_id', label: 'الموظف', options: staff.map((s) => ({ value: String(s.id), label: s.name })) }]}
                    empty="لا سجلات في هذه الفترة"
                />
            </Card>
            {editing && <EditPunch row={editing} onClose={() => setEditing(null)} />}
        </ClubLayout>
    );
}

/** Another time for a recorded punch, with the reason (the old times stay in the audit trail). */
function EditPunch({ row, onClose }: { row: Row; onClose: () => void }) {
    const form = useForm({ date: row.date, in: row.in, out: row.out ?? '', reason: '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(route('club.staff-attendance.update', row.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal open onClose={onClose} size="compact" title={`تعديل بصمة ${row.user ?? ''}`} description="الأوقات القديمة تبقى في سجل التدقيق." footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button type="submit" form="edit-punch" loading={form.processing}>حفظ التعديل</Button></>}>
            <form id="edit-punch" onSubmit={submit} className="space-y-4">
                <Field label="التاريخ" error={form.errors.date} required><Input type="date" dir="ltr" value={form.data.date} onChange={(e) => form.setData('date', e.target.value)} /></Field>
                <div className="grid grid-cols-2 gap-3">
                    <Field label="الحضور" error={form.errors.in} required><Input type="time" dir="ltr" value={form.data.in} onChange={(e) => form.setData('in', e.target.value)} /></Field>
                    <Field label="الانصراف" error={form.errors.out} hint="فارغ: لم تنصرف بعد"><Input type="time" dir="ltr" value={form.data.out} onChange={(e) => form.setData('out', e.target.value)} /></Field>
                </div>
                <Field label="سبب التعديل" error={form.errors.reason} required><Textarea rows={2} maxLength={255} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} placeholder="مثل: الجهاز لم يقرأ البصمة عند الدخول" /></Field>
            </form>
        </Modal>
    );
}
