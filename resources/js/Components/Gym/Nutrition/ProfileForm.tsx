import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Pencil } from 'lucide-react';
import { Button, Checkbox, EmptyState, Field, Input, Select, Textarea } from '@/Components/ui';
import { ACTIVITY, CONDITIONS, EATING_OUT, GOALS, type Profile } from './nutritionLabels';

type TextKey = 'goal_note' | 'conditions_other' | 'medications' | 'supplements' | 'allergies' | 'avoided_foods' | 'work_pattern' | 'sugars' | 'notes';
type NumberKey = 'sleep_hours' | 'water_liters' | 'meals_per_day' | 'height_cm';

const TEXTS: { key: TextKey; label: string }[] = [
    { key: 'medications', label: 'الأدوية' },
    { key: 'supplements', label: 'المكملات' },
    { key: 'allergies', label: 'الحساسية' },
    { key: 'avoided_foods', label: 'أطعمة لا تأكلها' },
];

function formOf(p: Profile | null) {
    const text = (v: string | null | undefined) => v ?? '';
    const num = (v: number | null | undefined) => (v === null || v === undefined ? '' : String(v));
    return {
        goal: p?.goal ?? '',
        goal_note: text(p?.goal_note),
        conditions: p?.conditions ?? [],
        conditions_other: text(p?.conditions_other),
        medications: text(p?.medications),
        supplements: text(p?.supplements),
        allergies: text(p?.allergies),
        avoided_foods: text(p?.avoided_foods),
        sleep_hours: num(p?.sleep_hours),
        water_liters: num(p?.water_liters),
        activity_level: p?.activity_level ?? '',
        work_pattern: text(p?.work_pattern),
        meals_per_day: num(p?.meals_per_day),
        eating_out: p?.eating_out ?? '',
        sugars: text(p?.sugars),
        notes: text(p?.notes),
        height_cm: num(p?.height_cm),
    };
}

/** «التشخيص» (#290): the first assessment, read, and edited by whoever writes the file. Only the goal is required. */
export default function ProfileForm({ memberId, profile, writable }: { memberId: number; profile: Profile | null; writable: boolean }) {
    const [editing, setEditing] = useState(false);
    const form = useForm(formOf(profile));

    if (!editing) {
        if (!profile) {
            return (
                <EmptyState
                    title="لا تشخيص بعد"
                    description="يُملأ في أول زيارة: الهدف والحالات الصحية ونمط الحياة وعادات الأكل."
                    action={writable ? <Button onClick={() => setEditing(true)}>ابدئي التشخيص</Button> : undefined}
                />
            );
        }
        return <ProfileView profile={profile} onEdit={writable ? () => { form.setData(formOf(profile)); setEditing(true); } : undefined} />;
    }

    const toggle = (key: string) => form.setData('conditions', form.data.conditions.includes(key) ? form.data.conditions.filter((c) => c !== key) : [...form.data.conditions, key]);
    const submit = () => form.put(route('club.nutrition.profile', memberId), { preserveScroll: true, onSuccess: () => setEditing(false) });
    const text = (key: TextKey, label: string, rows = 2) => (
        <Field key={key} label={label} error={form.errors[key]}>
            <Textarea rows={rows} maxLength={2000} value={form.data[key]} onChange={(e) => form.setData(key, e.target.value)} />
        </Field>
    );
    const num = (key: NumberKey, label: string, step = '1') => (
        <Field label={label} error={form.errors[key]}>
            <Input type="number" inputMode="decimal" step={step} min="0" value={form.data[key]} onChange={(e) => form.setData(key, e.target.value)} />
        </Field>
    );

    return (
        <form onSubmit={(e) => { e.preventDefault(); submit(); }} className="space-y-5">
            <section className="grid gap-3 sm:grid-cols-2">
                <Field label="الهدف" error={form.errors.goal} required>
                    <Select value={form.data.goal} onChange={(e) => form.setData('goal', e.target.value)} placeholder="اختاري الهدف">
                        {Object.entries(GOALS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                    </Select>
                </Field>
                {num('height_cm', 'الطول (سم)', '0.5')}
                <div className="sm:col-span-2">{text('goal_note', 'ملاحظة على الهدف')}</div>
            </section>

            <section>
                <p className="mb-2 text-sm font-medium">الحالات الصحية</p>
                <div className="flex flex-wrap gap-x-4 gap-y-2">
                    {Object.entries(CONDITIONS).map(([k, v]) => <Checkbox key={k} label={v} checked={form.data.conditions.includes(k)} onChange={() => toggle(k)} />)}
                </div>
                {form.data.conditions.includes('other') && <div className="mt-2">{text('conditions_other', 'حالات أخرى')}</div>}
            </section>

            <section className="grid gap-3 sm:grid-cols-2">{TEXTS.map((t) => text(t.key, t.label))}</section>

            <section className="grid gap-3 sm:grid-cols-3">
                {num('sleep_hours', 'ساعات النوم', '0.5')}
                {num('water_liters', 'الماء يوميًا (لتر)', '0.5')}
                <Field label="مستوى النشاط" error={form.errors.activity_level}>
                    <Select value={form.data.activity_level} onChange={(e) => form.setData('activity_level', e.target.value)} placeholder="—">
                        <option value="">—</option>
                        {Object.entries(ACTIVITY).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                    </Select>
                </Field>
                <div className="sm:col-span-3">{text('work_pattern', 'طبيعة العمل', 1)}</div>
            </section>

            <section className="grid gap-3 sm:grid-cols-2">
                {num('meals_per_day', 'عدد الوجبات يوميًا')}
                <Field label="الأكل خارج البيت" error={form.errors.eating_out}>
                    <Select value={form.data.eating_out} onChange={(e) => form.setData('eating_out', e.target.value)} placeholder="—">
                        <option value="">—</option>
                        {Object.entries(EATING_OUT).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                    </Select>
                </Field>
                {text('sugars', 'السكريات والمشروبات')}
                {text('notes', 'ملاحظات')}
            </section>

            <div className="flex gap-2">
                <Button type="submit" loading={form.processing}>حفظ التشخيص</Button>
                <Button type="button" variant="outline" onClick={() => setEditing(false)}>إلغاء</Button>
            </div>
        </form>
    );
}

function ProfileView({ profile: p, onEdit }: { profile: Profile; onEdit?: () => void }) {
    const conditions = (p.conditions ?? []).map((c) => (c === 'other' && p.conditions_other ? p.conditions_other : CONDITIONS[c] ?? c));
    const rows: [string, string | null][] = [
        ['الهدف', [GOALS[p.goal] ?? p.goal, p.goal_note].filter(Boolean).join(' — ')],
        ['الطول', p.height_cm ? `${p.height_cm} سم` : null],
        ['الحالات الصحية', conditions.join('، ') || null],
        ['الأدوية', p.medications],
        ['المكملات', p.supplements],
        ['الحساسية', p.allergies],
        ['أطعمة لا تأكلها', p.avoided_foods],
        ['النوم', p.sleep_hours !== null ? `${p.sleep_hours} ساعة` : null],
        ['الماء', p.water_liters !== null ? `${p.water_liters} لتر` : null],
        ['النشاط', p.activity_level ? ACTIVITY[p.activity_level] : null],
        ['طبيعة العمل', p.work_pattern],
        ['الوجبات يوميًا', p.meals_per_day !== null ? String(p.meals_per_day) : null],
        ['الأكل خارج البيت', p.eating_out ? EATING_OUT[p.eating_out] : null],
        ['السكريات والمشروبات', p.sugars],
        ['ملاحظات', p.notes],
    ];

    return (
        <div>
            <dl className="grid gap-x-6 gap-y-3 sm:grid-cols-2">
                {rows.filter(([, v]) => v).map(([k, v]) => (
                    <div key={k}>
                        <dt className="text-xs text-muted">{k}</dt>
                        <dd className="whitespace-pre-line text-sm">{v}</dd>
                    </div>
                ))}
            </dl>
            {onEdit && <Button className="mt-4" variant="outline" icon={<Pencil className="size-4" />} onClick={onEdit}>تعديل التشخيص</Button>}
        </div>
    );
}
