import { useState, type ReactNode } from 'react';
import { router } from '@inertiajs/react';
import { CalendarClock, Copy, Dumbbell, Phone, Plus, Printer, UserRound } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import { Signed } from '@/Components/Gym/Nutrition/MeasurementsTab';
import LogsTab, { type OpenSession } from '@/Components/Gym/Training/LogsTab';
import MeasurementsTab from '@/Components/Gym/Training/MeasurementsTab';
import ProfileForm from '@/Components/Gym/Training/ProfileForm';
import ProgramEditor from '@/Components/Gym/Training/ProgramEditor';
import ProgramView from '@/Components/Gym/Training/ProgramView';
import { changeSince, emptyProgram, GENDERS, GOALS, programFrom, type Log, type Measurement, type Profile, type Program, type ProgramForm } from '@/Components/Gym/Training/trainingLabels';
import { BackLink, Badge, Button, Card, EmptyState, Notice, PageHeader, StatCard, StatGrid, Tabs } from '@/Components/ui';
import { date, dayName, phone as fmtPhone, time } from '@/lib/format';
import { trainingStatus, type TrainingSubscription } from './Index';

type Version = { id: number; version: number; title: string | null; starts_on: string | null; created_at: string | null; author: string | null };

type MemberInfo = {
    id: number;
    name: string;
    phone: string | null;
    member_no: string | null;
    gender: string | null;
    date_of_birth: string | null;
    age: number | null;
    emergency_contact_name: string | null;
    emergency_contact_phone: string | null;
};

type Tab = 'profile' | 'measurements' | 'program' | 'logs';

type Props = {
    member: MemberInfo;
    subscriptions: TrainingSubscription[];
    profile: Profile | null;
    measurements: Measurement[];
    program: Program | null;
    versions: Version[];
    logs: Log[];
    sessions: OpenSession[];
    can_close_early: boolean;
    /** The club's day (Asia/Muscat), not the phone's. */
    today: string;
};

/**
 * A member's training file: the summary (her package, the latest weight and push-ups against the first, the next
 * session), then her data and health file, her measurements and progress, the program and its versions, and the
 * session log.
 */
export default function TrainingShow(props: Props) {
    const { member, subscriptions, measurements, sessions, today } = props;
    const current = subscriptions[0] ?? null;
    const [label, tone] = trainingStatus(current?.status);
    const [tab, setTab] = useState<Tab>(props.profile ? (props.program ? 'logs' : 'program') : 'profile');
    const next = sessions.find((s) => s.status === 'scheduled' && !s.started) ?? null;

    return (
        <ClubLayout title={`ملف التدريب — ${member.name}`}>
            <PageHeader
                back={<BackLink href={route('club.training.index')}>ملفات التدريب</BackLink>}
                title={member.name}
                subtitle={
                    <span className="flex flex-wrap items-center gap-2">
                        ملف التدريب{current?.package ? ` · ${current.package}` : ''}
                        {current && <Badge tone={tone}>{label}</Badge>}
                        {props.profile && <Badge tone="blue">{GOALS[props.profile.goal] ?? props.profile.goal}</Badge>}
                    </span>
                }
                actions={member.phone ? <Button variant="outline" external href={`tel:+${member.phone}`} icon={<Phone className="size-4" />}><span className="num" dir="ltr">{fmtPhone(member.phone)}</span></Button> : undefined}
            />

            <StatGrid cols={4} className="mb-6">
                <StatCard
                    label="الجلسات المتبقية"
                    value={current ? <span className="num">{current.remaining}</span> : '—'}
                    hint={current ? <>من <span className="num">{current.sessions_total}</span>{current.expires_on ? <> · حتى <span className="num">{date(current.expires_on)}</span></> : null}</> : 'لا باقة تدريب'}
                    icon={<Dumbbell className="size-5" />}
                />
                <Progress label="الوزن" unit="كجم" field="weight_kg" measurements={measurements} />
                <Progress label="الضغط" unit="مرة" field="pushups" measurements={measurements} />
                <StatCard
                    label="الجلسة القادمة"
                    value={next ? <span className="text-base">{dayName(next.starts_at.slice(0, 10))} · {time(next.starts_at)}</span> : '—'}
                    hint={next ? <span className="num">{date(next.starts_at.slice(0, 10))}</span> : 'لا جلسة محجوزة'}
                    icon={<CalendarClock className="size-5" />}
                />
            </StatGrid>

            <Card>
                <Tabs<Tab>
                    className="mb-4"
                    value={tab}
                    onChange={setTab}
                    tabs={[
                        { key: 'profile', label: 'البيانات والملف الصحي' },
                        { key: 'measurements', label: 'القياسات والتقدم', count: measurements.length || null },
                        { key: 'program', label: 'البرنامج التدريبي' },
                        { key: 'logs', label: 'سجل الجلسات', count: props.logs.length || null },
                    ]}
                />
                {tab === 'profile' && (
                    <div className="space-y-6">
                        <MemberData member={member} />
                        <ProfileForm memberId={member.id} profile={props.profile} />
                    </div>
                )}
                {tab === 'measurements' && <MeasurementsTab memberId={member.id} measurements={measurements} today={today} />}
                {tab === 'program' && <ProgramTab memberId={member.id} program={props.program} versions={props.versions} goal={props.profile?.goal ?? ''} today={today} />}
                {tab === 'logs' && <LogsTab memberId={member.id} logs={props.logs} sessions={sessions} program={props.program} canCloseEarly={props.can_close_early} today={today} />}
            </Card>
        </ClubLayout>
    );
}

/** Her basic data as the member file holds it, read only here: corrected from her member page. */
function MemberData({ member: m }: { member: MemberInfo }) {
    const rows: [string, ReactNode][] = [
        ['الاسم', m.name],
        ['رقم المشتركة', m.member_no ? <bdi className="num">{m.member_no}</bdi> : '—'],
        ['الهاتف', m.phone ? <span className="num" dir="ltr">{fmtPhone(m.phone)}</span> : '—'],
        ['العمر', m.age !== null ? <><span className="num">{m.age}</span> سنة{m.date_of_birth ? <span className="text-muted"> · <span className="num">{date(m.date_of_birth)}</span></span> : null}</> : '—'],
        ['الجنس', m.gender ? GENDERS[m.gender] ?? m.gender : '—'],
        ['جهة الطوارئ', m.emergency_contact_name || m.emergency_contact_phone
            ? <>{m.emergency_contact_name}{m.emergency_contact_phone ? <> · <span className="num" dir="ltr">{fmtPhone(m.emergency_contact_phone)}</span></> : null}</>
            : '—'],
    ];
    return (
        <section className="rounded-[12px] bg-canvas p-4">
            <p className="mb-3 flex items-center gap-1.5 text-sm font-medium"><UserRound className="size-4 text-muted" />البيانات الأساسية</p>
            <dl className="grid grid-cols-2 gap-x-6 gap-y-3 sm:grid-cols-3">
                {rows.map(([k, v]) => (
                    <div key={k}>
                        <dt className="text-xs text-muted">{k}</dt>
                        <dd className="text-sm">{v}</dd>
                    </div>
                ))}
            </dl>
        </section>
    );
}

/** First against latest of one measure, with the change. */
function Progress({ label, unit, field, measurements }: { label: string; unit: string; field: keyof Measurement; measurements: Measurement[] }) {
    const values = measurements.filter((m) => m[field] !== null);
    const first = values[0]?.[field] as number | undefined;
    const last = values[values.length - 1]?.[field] as number | undefined;
    const change = values.length >= 2 ? changeSince(first, last) : null;

    return (
        <StatCard
            label={label}
            value={last !== undefined ? <span className="num">{last} <span className="text-sm font-normal text-muted">{unit}</span></span> : '—'}
            hint={change !== null ? <>منذ أول قياس <Signed value={change} unit={unit} /></> : values.length ? 'أول قياس' : 'لا قياس بعد'}
        />
    );
}

function ProgramTab({ memberId, program, versions, goal, today }: { memberId: number; program: Program | null; versions: Version[]; goal: string; today: string }) {
    const [form, setForm] = useState<ProgramForm | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    if (form) {
        const save = () => {
            setBusy(true);
            router.post(route('club.training.programs.store', memberId), form, {
                preserveScroll: true,
                onSuccess: () => { setForm(null); setErrors({}); },
                onError: setErrors,
                onFinish: () => setBusy(false),
            });
        };
        return (
            <div className="space-y-4">
                <Notice tone="blue">الحفظ ينشئ نسخة جديدة{program ? ` (النسخة ${program.version + 1})` : ''}، والنسخ السابقة تبقى كما هي.</Notice>
                <ProgramEditor value={form} onChange={setForm} errors={errors} />
                <div className="flex gap-2">
                    <Button loading={busy} onClick={save}>حفظ البرنامج</Button>
                    <Button variant="outline" onClick={() => setForm(null)}>إلغاء</Button>
                </div>
            </div>
        );
    }

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap gap-2">
                {program && <Button icon={<Copy className="size-4" />} onClick={() => setForm(programFrom(program, today))}>عدّلي البرنامج الحالي</Button>}
                <Button variant={program ? 'outline' : 'primary'} icon={<Plus className="size-4" />} onClick={() => setForm(emptyProgram(today, goal))}>برنامج جديد</Button>
                {program && <Button variant="outline" external href={route('club.training.programs.print', program.id)} icon={<Printer className="size-4" />}>طباعة</Button>}
            </div>
            {program ? (
                <>
                    <p className="text-sm text-muted">النسخة <span className="num">{program.version}</span>{program.author ? ` · ${program.author}` : ''}{program.created_at ? <> · <span className="num">{date(program.created_at.slice(0, 10))}</span></> : null}</p>
                    <ProgramView program={program} />
                </>
            ) : (
                <EmptyState title="لا برنامج بعد" description="اكتبي أيام التمرين وتمارين كل يوم؛ كل حفظ نسخة جديدة، والسابقة تبقى في السجل." />
            )}
            {versions.length > 1 && (
                <div>
                    <p className="mb-2 text-sm font-medium">النسخ السابقة</p>
                    <ul className="divide-y divide-line rounded-[12px] border border-line">
                        {versions.slice(1).map((v) => (
                            <li key={v.id} className="flex items-center justify-between gap-2 px-3 py-2 text-sm">
                                <span>النسخة <span className="num">{v.version}</span>{v.title ? ` · ${v.title}` : ''}{v.author ? ` · ${v.author}` : ''}{v.created_at ? <> · <span className="num">{date(v.created_at.slice(0, 10))}</span></> : null}</span>
                                <a href={route('club.training.programs.print', v.id)} target="_blank" rel="noreferrer" className="text-brand-700 hover:underline">عرض</a>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}
