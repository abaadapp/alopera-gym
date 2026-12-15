import { useState } from 'react';
import { router } from '@inertiajs/react';
import { CalendarClock, CalendarPlus, ClipboardPen, Copy, FileText, Phone, Plus, Printer } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import MeasurementsTab, { Signed } from '@/Components/Gym/Nutrition/MeasurementsTab';
import PlanEditor from '@/Components/Gym/Nutrition/PlanEditor';
import PlanView from '@/Components/Gym/Nutrition/PlanView';
import ProfileForm from '@/Components/Gym/Nutrition/ProfileForm';
import SessionActions from '@/Components/Gym/Nutrition/SessionActions';
import { changeSince, emptyPlan, GOALS, planFrom, type Measurement, type Plan, type PlanForm, type Profile } from '@/Components/Gym/Nutrition/nutritionLabels';
import { BackLink, Badge, Button, Card, EmptyState, Field, Input, Notice, PageHeader, StatCard, StatGrid, Tabs } from '@/Components/ui';
import { useCan } from '@/hooks/useShared';
import { date, dayName, phone as fmtPhone, time, WEEKDAYS } from '@/lib/format';
import { NUTRITION_STATUS, type NutritionRow } from './Index';

type Visit = { adherence: number | null; notes: string | null; measurement_id: number | null; plan_version: number | null };
type FollowUp = { id: number; starts_at: string; ends_at: string; status: string; notes: string | null; started: boolean; visit: Visit | null };
type Version = { id: number; version: number; starts_on: string | null; created_at: string | null; author: string | null };

const SESSION_STATUS: Record<string, [string, 'blue' | 'green' | 'red' | 'gray']> = {
    scheduled: ['مجدولة', 'blue'],
    completed: ['تمت', 'green'],
    no_show: ['غابت', 'red'],
    cancelled: ['ملغاة', 'gray'],
};

type Tab = 'profile' | 'measurements' | 'plan' | 'sessions';

/** «الأربعاء» alone: the date beside it already gives the day and month. */
const weekday = (at: string) => WEEKDAYS[new Date(`${at.slice(0, 10)}T00:00:00`).getDay()];

type Props = {
    subscription: NutritionRow & { session_minutes: number | null; member_id: number };
    access: 'write' | 'read';
    profile: Profile | null;
    measurements: Measurement[];
    plan: Plan | null;
    versions: Version[];
    sessions: FollowUp[];
    next_session: { id: number; starts_at: string; started: boolean } | null;
    can_close: boolean;
    can_run: boolean;
    can_book: boolean;
    /** The club's day (Asia/Muscat), not the phone's. */
    today: string;
};

/**
 * A member's nutrition file (#290): the summary (first against latest measurement, the next follow-up and «ابدئي
 * الجلسة»), then the assessment, the measurements, the plan and its versions, and the follow-ups with their visits.
 * Read only once her package with the member has ended.
 */
export default function NutritionShow(props: Props) {
    const { subscription: s, access, measurements, next_session, can_run, can_close, today } = props;
    const writable = access === 'write';
    const can = useCan();
    const [label, tone] = NUTRITION_STATUS[s.status] ?? [s.status, 'gray'];
    const [tab, setTab] = useState<Tab>(props.profile ? 'measurements' : 'profile');

    return (
        <ClubLayout title={s.member?.name ?? 'ملف التغذية'}>
            <PageHeader
                back={<BackLink href={route('club.nutrition.index')}>مشتركات التغذية</BackLink>}
                title={s.member?.name ?? '—'}
                subtitle={<span className="flex flex-wrap items-center gap-2">{s.package}<Badge tone={tone}>{label}</Badge>{props.profile && <Badge tone="blue">{GOALS[props.profile.goal] ?? props.profile.goal}</Badge>}</span>}
                actions={
                    <>
                        {s.member?.phone && <Button variant="outline" external href={`tel:+${s.member.phone}`} icon={<Phone className="size-4" />}><span className="num" dir="ltr">{fmtPhone(s.member.phone)}</span></Button>}
                        {/* Her files (reports, tests): the member's documents, uploaded from her profile. */}
                        {can('members.view') && can('members.documents') && (
                            <Button variant="outline" href={route('club.members.show', { member: s.member_id, tab: 'documents' })} icon={<FileText className="size-4" />}>الملفات</Button>
                        )}
                    </>
                }
            />

            {!writable && <Notice tone="amber" className="mb-4">اشتراكها معكِ منتهٍ: الملف للقراءة فقط.</Notice>}

            <StatGrid cols={4} className="mb-6">
                <Progress label="الوزن" unit="كجم" field="weight_kg" measurements={measurements} />
                <Progress label="نسبة الدهون" unit="%" field="body_fat_pct" measurements={measurements} />
                <Progress label="محيط الخصر" unit="سم" field="waist_cm" measurements={measurements} />
                <StatCard
                    label="الجلسة القادمة"
                    value={next_session ? <span className="text-base">{dayName(next_session.starts_at.slice(0, 10))} · {time(next_session.starts_at)}</span> : '—'}
                    hint={next_session ? <span className="num">{date(next_session.starts_at.slice(0, 10))}</span> : `المتبقي ${s.remaining} من ${s.sessions_total}`}
                    icon={<CalendarClock className="size-5" />}
                />
            </StatGrid>

            {next_session && can_run && (
                <div className="mb-4 flex flex-wrap gap-2">
                    <SessionActions id={next_session.id} started={next_session.started} canClose={can_close} />
                </div>
            )}

            <Card>
                <Tabs<Tab>
                    className="mb-4"
                    value={tab}
                    onChange={setTab}
                    tabs={[
                        { key: 'profile', label: 'التشخيص' },
                        { key: 'measurements', label: 'القياسات', count: measurements.length || null },
                        { key: 'plan', label: 'الخطة الغذائية' },
                        { key: 'sessions', label: 'الجلسات', count: props.sessions.length || null },
                    ]}
                />
                {tab === 'profile' && <ProfileForm memberId={s.member_id} profile={props.profile} writable={writable} />}
                {tab === 'measurements' && <MeasurementsTab memberId={s.member_id} measurements={measurements} writable={writable} today={today} />}
                {tab === 'plan' && <PlanTab memberId={s.member_id} plan={props.plan} versions={props.versions} writable={writable} today={today} />}
                {tab === 'sessions' && <SessionsTab {...props} />}
            </Card>
        </ClubLayout>
    );
}

/** First against latest of one measure, with the change. */
function Progress({ label, unit, field, measurements }: { label: string; unit: string; field: keyof Measurement; measurements: Measurement[] }) {
    const values = measurements.filter((m) => m[field] !== null);
    const first = values[0]?.[field] as number | undefined;
    const last = values[values.length - 1]?.[field] as number | undefined;
    const change = values.length >= 2 ? changeSince(first ?? null, last ?? null) : null;

    return (
        <StatCard
            label={label}
            value={last !== undefined ? <span className="num">{last} <span className="text-sm font-normal text-muted">{unit}</span></span> : '—'}
            hint={change !== null ? <>منذ أول قياس <Signed value={change} unit={unit} /></> : values.length ? 'أول قياس' : 'لا قياس بعد'}
        />
    );
}

function PlanTab({ memberId, plan, versions, writable, today }: { memberId: number; plan: Plan | null; versions: Version[]; writable: boolean; today: string }) {
    const [form, setForm] = useState<PlanForm | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    if (form) {
        const save = () => {
            setBusy(true);
            router.post(route('club.nutrition.plans.store', memberId), form, {
                preserveScroll: true,
                onSuccess: () => { setForm(null); setErrors({}); },
                onError: setErrors,
                onFinish: () => setBusy(false),
            });
        };
        return (
            <div className="space-y-4">
                <Notice tone="blue">الحفظ ينشئ نسخة جديدة{plan ? ` (النسخة ${plan.version + 1})` : ''}، والنسخ السابقة تبقى كما هي.</Notice>
                <PlanEditor value={form} onChange={setForm} errors={errors} />
                <div className="flex gap-2">
                    <Button loading={busy} onClick={save}>حفظ الخطة</Button>
                    <Button variant="outline" onClick={() => setForm(null)}>إلغاء</Button>
                </div>
            </div>
        );
    }

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap gap-2">
                {writable && plan && <Button icon={<Copy className="size-4" />} onClick={() => setForm(planFrom(plan, today))}>انسخي من الخطة الحالية</Button>}
                {writable && <Button variant={plan ? 'outline' : 'primary'} icon={<Plus className="size-4" />} onClick={() => setForm(emptyPlan(today))}>خطة جديدة</Button>}
                {plan && <Button variant="outline" external href={route('club.nutrition.plans.print', plan.id)} icon={<Printer className="size-4" />}>طباعة</Button>}
            </div>
            {plan ? (
                <>
                    <p className="text-sm text-muted">النسخة <span className="num">{plan.version}</span>{plan.author ? ` · ${plan.author}` : ''}{plan.created_at ? <> · <span className="num">{date(plan.created_at.slice(0, 10))}</span></> : null}</p>
                    <PlanView plan={plan} />
                </>
            ) : (
                <EmptyState title="لا خطة بعد" description="تُكتب في الجلسة أو من هنا، وكل حفظ نسخة جديدة." />
            )}
            {versions.length > 1 && (
                <div>
                    <p className="mb-2 text-sm font-medium">النسخ السابقة</p>
                    <ul className="divide-y divide-line rounded-[12px] border border-line">
                        {versions.slice(1).map((v) => (
                            <li key={v.id} className="flex items-center justify-between gap-2 px-3 py-2 text-sm">
                                <span>النسخة <span className="num">{v.version}</span>{v.author ? ` · ${v.author}` : ''}{v.created_at ? <> · <span className="num">{date(v.created_at.slice(0, 10))}</span></> : null}</span>
                                <a href={route('club.nutrition.plans.print', v.id)} target="_blank" rel="noreferrer" className="text-brand-700 hover:underline">عرض</a>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}

function SessionsTab({ subscription: s, sessions, can_run, can_close, can_book }: Props) {
    const [at, setAt] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const book = () => {
        setBusy(true);
        router.post(route('club.nutrition.book', s.id), { starts_at: at.replace('T', ' ') }, {
            preserveScroll: true,
            onSuccess: () => { setAt(''); setError(undefined); },
            onError: (e) => setError(e.starts_at ?? e.error ?? Object.values(e)[0]),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <div className="space-y-4">
            {can_book && (
                <div className="flex flex-wrap items-end gap-2 rounded-[12px] bg-canvas p-3">
                    <Field label="حجز موعد متابعة" error={error} className="min-w-56">
                        <Input type="datetime-local" value={at} onChange={(e) => setAt(e.target.value)} />
                    </Field>
                    <Button loading={busy} disabled={!at} onClick={book} icon={<CalendarPlus className="size-4" />}>حجز</Button>
                    {s.session_minutes && <p className="pb-2 text-xs text-muted">مدة الجلسة {s.session_minutes} دقيقة</p>}
                </div>
            )}
            {sessions.length === 0 ? (
                <EmptyState title="لا جلسات متابعة بعد" />
            ) : (
                <ul className="space-y-2">
                    {sessions.map((p) => {
                        const [pl, ptone] = SESSION_STATUS[p.status] ?? [p.status, 'gray'];
                        return (
                            <li key={p.id} className="rounded-[12px] border border-line p-3">
                                <div className="flex items-start justify-between gap-2">
                                    <p className="text-sm font-medium">{weekday(p.starts_at)} · <span className="num">{date(p.starts_at.slice(0, 10))}</span> · {time(p.starts_at)}</p>
                                    <Badge tone={ptone}>{pl}</Badge>
                                </div>
                                {p.visit ? (
                                    <div className="mt-2 space-y-1 text-sm">
                                        <p className="flex flex-wrap gap-x-3 text-xs text-muted">
                                            <span><ClipboardPen className="me-1 inline size-3.5" />زيارة مسجّلة</span>
                                            {p.visit.adherence && <span>الالتزام <span className="num">{p.visit.adherence}</span>/5</span>}
                                            {p.visit.measurement_id && <span>قياس</span>}
                                            {p.visit.plan_version && <span>الخطة: النسخة <span className="num">{p.visit.plan_version}</span></span>}
                                        </p>
                                        {p.visit.notes && <p className="whitespace-pre-line">{p.visit.notes}</p>}
                                    </div>
                                ) : (
                                    p.status === 'completed' && <p className="mt-1 text-xs text-muted">بلا تسجيل زيارة</p>
                                )}
                                {p.notes && <p className="mt-1 text-xs text-muted">{p.notes}</p>}
                                {can_run && p.status === 'scheduled' && (
                                    <div className="mt-2 flex gap-1.5">
                                        <SessionActions id={p.id} started={p.started} canClose={can_close} />
                                    </div>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
        </div>
    );
}
