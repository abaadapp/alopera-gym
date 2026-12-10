import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Pencil } from 'lucide-react';
import { Button, Checkbox, EmptyState, Field, Input, Select, Textarea } from '@/Components/ui';
import { CONDITIONS, GOALS, LEVELS, type Profile } from './trainingLabels';

type TextKey = 'goal_note' | 'experience' | 'injuries' | 'surgeries' | 'conditions_other' | 'medications' | 'clearance_note' | 'limitations' | 'notes';

const HEALTH: { key: TextKey; label: string }[] = [
    { key: 'injuries', label: 'الإصابات السابقة أو الحالية' },
    { key: 'surgeries', label: 'العمليات الجراحية' },
    { key: 'medications', label: 'الأدوية' },
    { key: 'limitations', label: 'تمارين أو حركات تتجنبها' },
];

function formOf(p: Profile | null) {
    const text = (v: string | null | undefined) => v ?? '';
    const num = (v: number | null | undefined) => (v === null || v === undefined ? '' : String(v));
    return {
        goal: p?.goal ?? '',
        goal_note: text(p?.goal_note),
        fitness_level: p?.fitness_level ?? '',
        experience: text(p?.experience),
        injuries: text(p?.injuries),
        surgeries: text(p?.surgeries),
        conditions: p?.conditions ?? [],
        conditions_other: text(p?.conditions_other),
        medications: text(p?.medications),
        doctor_clearance: p?.doctor_clearance === null || p?.doctor_clearance === undefined ? '' : p.doctor_clearance ? '1' : '0',
        clearance_note: text(p?.clearance_note),
        days_per_week: num(p?.days_per_week),
        preferred_times: text(p?.preferred_times),
        limitations: text(p?.limitations),
        notes: text(p?.notes),
        height_cm: num(p?.height_cm),
    };
}

/** «الملف الصحي»: the training questionnaire, read, and edited by whoever opens the file. Only the goal is required. */
export default function ProfileForm({ memberId, profile }: { memberId: number; profile: Profile | null }) {
    const [editing, setEditing] = useState(false);
    const form = useForm(formOf(profile));

    if (!editing) {
        if (!profile) {
            return (
                <EmptyState
                    title="لا ملف صحي بعد"
                    description="يُملأ في أول جلسة: الهدف ومستوى اللياقة والإصابات والحالات الصحية وما تتجنبه في التمرين."
                    action={<Button onClick={() => setEditing(true)}>ابدئي الملف الصحي</Button>}
                />
            );
        }
        return <ProfileView profile={profile} onEdit={() => { form.setData(formOf(profile)); setEditing(true); }} />;
    }

    const toggle = (key: string) => form.setData('conditions', form.data.conditions.includes(key) ? form.data.conditions.filter((c) => c !== key) : [...form.data.conditions, key]);
    const submit = () => {
        form.transform((d) => ({ ...d, doctor_clearance: d.doctor_clearance === '' ? null : d.doctor_clearance === '1' }));
        form.put(route('club.training.profile', memberId), { preserveScroll: true, onSuccess: () => setEditing(false) });
    };
    const text = (key: TextKey, label: string, rows = 2) => (
        <Field key={key} label={label} error={form.errors[key]}>
            <Textarea rows={rows} maxLength={2000} value={form.data[key]} onChange={(e) => form.setData(key, e.target.value)} />
        </Field>
    );

    return (
        <form onSubmit={(e) => { e.preventDefault(); submit(); }} className="space-y-5">
            <section className="grid gap-3 sm:grid-cols-3">
                <Field label="الهدف" error={form.errors.goal} required>
                    <Select value={form.data.goal} onChange={(e) => form.setData('goal', e.target.value)} placeholder="اختاري الهدف">
                        {Object.entries(GOALS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                    </Select>
                </Field>
                <Field label="مستوى اللياقة" error={form.errors.fitness_level}>
                    <Select value={form.data.fitness_level} onChange={(e) => form.setData('fitness_level', e.target.value)} placeholder="—">
                        <option value="">—</option>
                        {Object.entries(LEVELS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                    </Select>
                </Field>
                <Field label="الطول (سم)" error={form.errors.height_cm}>
                    <Input type="number" inputMode="decimal" step="0.5" min="0" value={form.data.height_cm} onChange={(e) => form.setData('height_cm', e.target.value)} />
                </Field>
                <div className="sm:col-span-3">{text('goal_note', 'ملاحظة على الهدف')}</div>
                <div className="sm:col-span-3">{text('experience', 'خبرتها السابقة في التمرين')}</div>
            </section>

            <section>
                <p className="mb-2 text-sm font-medium">الحالات الصحية</p>
                <div className="flex flex-wrap gap-x-4 gap-y-2">
                    {Object.entries(CONDITIONS).map(([k, v]) => <Checkbox key={k} label={v} checked={form.data.conditions.includes(k)} onChange={() => toggle(k)} />)}
                </div>
                {form.data.conditions.includes('other') && <div className="mt-2">{text('conditions_other', 'حالات أخرى')}</div>}
            </section>

            <section className="grid gap-3 sm:grid-cols-2">{HEALTH.map((t) => text(t.key, t.label))}</section>

            <section className="grid gap-3 sm:grid-cols-2">
                <Field label="موافقة الطبيب على التمرين" error={form.errors.doctor_clearance}>
                    <Select value={form.data.doctor_clearance} onChange={(e) => form.setData('doctor_clearance', e.target.value)} placeholder="—">
                        <option value="">—</option>
                        <option value="1">نعم</option>
                        <option value="0">لا</option>
                    </Select>
                </Field>
                {text('clearance_note', 'ملاحظة الموافقة الطبية', 1)}
            </section>

            <section className="grid gap-3 sm:grid-cols-2">
                <Field label="أيام التمرين في الأسبوع" error={form.errors.days_per_week}>
                    <Input type="number" inputMode="numeric" step="1" min="1" max="7" value={form.data.days_per_week} onChange={(e) => form.setData('days_per_week', e.target.value)} />
                </Field>
                <Field label="الأوقات المفضلة" error={form.errors.preferred_times}>
                    <Input maxLength={255} value={form.data.preferred_times} placeholder="مثلًا: مساءً بعد الخامسة" onChange={(e) => form.setData('preferred_times', e.target.value)} />
                </Field>
                <div className="sm:col-span-2">{text('notes', 'ملاحظات')}</div>
            </section>

            <div className="flex gap-2">
                <Button type="submit" loading={form.processing}>حفظ الملف الصحي</Button>
                <Button type="button" variant="outline" onClick={() => setEditing(false)}>إلغاء</Button>
            </div>
        </form>
    );
}

function ProfileView({ profile: p, onEdit }: { profile: Profile; onEdit: () => void }) {
    const conditions = (p.conditions ?? []).map((c) => (c === 'other' && p.conditions_other ? p.conditions_other : CONDITIONS[c] ?? c));
    const clearance = p.doctor_clearance === null ? null : p.doctor_clearance ? 'نعم' : 'لا';
    const rows: [string, string | null][] = [
        ['الهدف', [GOALS[p.goal] ?? p.goal, p.goal_note].filter(Boolean).join(' — ')],
        ['مستوى اللياقة', p.fitness_level ? LEVELS[p.fitness_level] ?? p.fitness_level : null],
        ['الطول', p.height_cm ? `${p.height_cm} سم` : null],
        ['خبرتها السابقة', p.experience],
        ['الحالات الصحية', conditions.join('، ') || null],
        ['الإصابات', p.injuries],
        ['العمليات الجراحية', p.surgeries],
        ['الأدوية', p.medications],
        ['موافقة الطبيب', [clearance, p.clearance_note].filter(Boolean).join(' — ') || null],
        ['تتجنب', p.limitations],
        ['أيام التمرين', p.days_per_week !== null ? `${p.days_per_week} في الأسبوع` : null],
        ['الأوقات المفضلة', p.preferred_times],
        ['ملاحظات', p.notes],
    ];

    return (
        <div>
            {(p.injuries || p.limitations || (p.conditions ?? []).length > 0) && (
                <p className="mb-3 rounded-[12px] border border-amber-200 bg-amber-50/60 px-3 py-2 text-sm text-amber-800">انتبهي: في ملفها حالات صحية أو إصابات أو تمارين تتجنبها.</p>
            )}
            <dl className="grid gap-x-6 gap-y-3 sm:grid-cols-2">
                {rows.filter(([, v]) => v).map(([k, v]) => (
                    <div key={k}>
                        <dt className="text-xs text-muted">{k}</dt>
                        <dd className="whitespace-pre-line text-sm">{v}</dd>
                    </div>
                ))}
            </dl>
            <Button className="mt-4" variant="outline" icon={<Pencil className="size-4" />} onClick={onEdit}>تعديل الملف الصحي</Button>
        </div>
    );
}
