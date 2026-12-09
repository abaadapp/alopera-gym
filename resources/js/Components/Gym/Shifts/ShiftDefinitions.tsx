import { useState, type FormEvent } from 'react';
import { router, useForm } from '@inertiajs/react';
import { Archive, ArchiveRestore, Pencil, Plus } from 'lucide-react';
import { Badge, Button, Field, Input, Modal, Select } from '@/Components/ui';
import { span, type ShiftDef } from '@/lib/shifts';

const COLORS = ['#0ea5e9', '#f59e0b', '#8b5cf6', '#10b981', '#ef4444', '#64748b'];

/** The shifts management defines: name, times, work or a known break. Archived, never deleted. */
export default function ShiftDefinitions({ shifts, onClose }: { shifts: ShiftDef[]; onClose: () => void }) {
    const [editing, setEditing] = useState<ShiftDef | 'new' | null>(shifts.length ? null : 'new');

    return (
        <Modal open onClose={onClose} size="large" title="الفترات" description="تغيير وقت فترة يسري من الغد؛ الأيام الماضية واليوم تبقى كما كانت."
            footer={editing === null ? <><Button variant="outline" icon={<Plus className="size-4" />} onClick={() => setEditing('new')}>إضافة فترة</Button><span className="flex-1" /><Button variant="outline" onClick={onClose}>إغلاق</Button></> : undefined}>
            {editing !== null ? (
                <ShiftForm shift={editing === 'new' ? null : editing} onDone={() => setEditing(null)} />
            ) : (
                <ul className="divide-y divide-line rounded-xl border border-line">
                    {shifts.map((s) => (
                        <li key={s.id} className="flex flex-wrap items-center gap-2 px-3 py-2.5">
                            <span className="size-2.5 rounded-full" style={{ background: s.color ?? '#9ca3af' }} />
                            <span className="font-medium">{s.name}</span>
                            <span className="whitespace-nowrap text-sm text-muted">{span(s.starts_at, s.ends_at)}</span>
                            {s.kind === 'break' && <Badge tone="gray">استراحة</Badge>}
                            {s.archived && <Badge tone="gray">مؤرشفة</Badge>}
                            <span className="flex-1" />
                            <Button size="sm" variant="ghost" icon={<Pencil className="size-4" />} onClick={() => setEditing(s)}>تعديل</Button>
                            <Button size="sm" variant="ghost" icon={s.archived ? <ArchiveRestore className="size-4" /> : <Archive className="size-4" />}
                                onClick={() => router.post(route('club.shifts.definitions.archive', s.id), { archived: !s.archived }, { preserveScroll: true, preserveState: true })}>
                                {s.archived ? 'إعادة' : 'أرشفة'}
                            </Button>
                        </li>
                    ))}
                </ul>
            )}
        </Modal>
    );
}

function ShiftForm({ shift, onDone }: { shift: ShiftDef | null; onDone: () => void }) {
    const form = useForm({ name: shift?.name ?? '', kind: shift?.kind ?? 'work', starts_at: shift?.starts_at ?? '', ends_at: shift?.ends_at ?? '', color: shift?.color ?? COLORS[0] });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = { preserveScroll: true, preserveState: true, onSuccess: onDone };
        if (shift) form.put(route('club.shifts.definitions.update', shift.id), options);
        else form.post(route('club.shifts.definitions.store'), options);
    };

    return (
        <form onSubmit={submit} className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-2">
                <Field label="اسم الفترة" required error={form.errors.name}><Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} maxLength={60} placeholder="مثل: صباحي" autoFocus /></Field>
                <Field label="النوع" error={form.errors.kind}>
                    <Select value={form.data.kind} onChange={(e) => form.setData('kind', e.target.value as 'work' | 'break')}>
                        <option value="work">دوام</option>
                        <option value="break">استراحة (لا أحد فيها)</option>
                    </Select>
                </Field>
                <Field label="من" required error={form.errors.starts_at}><Input type="time" dir="ltr" value={form.data.starts_at} onChange={(e) => form.setData('starts_at', e.target.value)} /></Field>
                <Field label="إلى" required error={form.errors.ends_at}><Input type="time" dir="ltr" value={form.data.ends_at} onChange={(e) => form.setData('ends_at', e.target.value)} /></Field>
            </div>
            <Field label="اللون">
                <div className="flex gap-2">
                    {COLORS.map((c) => (
                        <button key={c} type="button" aria-label={c} aria-pressed={form.data.color === c} onClick={() => form.setData('color', c)}
                            className="size-8 rounded-full ring-offset-2 aria-pressed:ring-2 aria-pressed:ring-ink" style={{ background: c }} />
                    ))}
                </div>
            </Field>
            <div className="flex justify-end gap-2">
                <Button variant="outline" onClick={onDone}>رجوع</Button>
                <Button type="submit" loading={form.processing}>{shift ? 'حفظ' : 'إضافة'}</Button>
            </div>
        </form>
    );
}
