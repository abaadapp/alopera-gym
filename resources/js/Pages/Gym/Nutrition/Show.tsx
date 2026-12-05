import { CalendarCheck, Phone } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import PtCloseActions from '@/Components/PtCloseActions';
import { BackLink, Badge, Button, Card, CardHeader, EmptyState, PageHeader, StatCard, StatGrid } from '@/Components/ui';
import { date, dayName, phone as fmtPhone, time } from '@/lib/format';
import { NUTRITION_STATUS, type NutritionRow } from './Index';

type FollowUp = { id: number; starts_at: string; ends_at: string; status: string; notes: string | null; started: boolean };

const SESSION_STATUS: Record<string, [string, 'blue' | 'green' | 'red' | 'gray']> = {
    scheduled: ['مجدولة', 'blue'],
    completed: ['تمت', 'green'],
    no_show: ['غاب', 'red'],
    cancelled: ['ملغاة', 'gray'],
};

/**
 * One nutrition subscriber: the package, its dates and status, and the follow-up sessions (no money, no other member).
 * Her own follow-ups she closes here, «تمت / غاب», once their time has come (#263).
 */
export default function NutritionShow({ subscription: s, sessions, can_close }: { subscription: NutritionRow & { session_minutes: number | null }; sessions: FollowUp[]; can_close: boolean }) {
    const [label, tone] = NUTRITION_STATUS[s.status] ?? [s.status, 'gray'];

    return (
        <ClubLayout title={s.member?.name ?? 'مشتركة التغذية'}>
            <PageHeader
                back={<BackLink href={route('club.nutrition.index')}>مشتركات التغذية</BackLink>}
                title={s.member?.name ?? '—'}
                subtitle={<span className="flex flex-wrap items-center gap-2">{s.package}<Badge tone={tone}>{label}</Badge></span>}
                actions={s.member?.phone ? <Button variant="outline" external href={`tel:+${s.member.phone}`} icon={<Phone className="size-4" />}><span className="num" dir="ltr">{fmtPhone(s.member.phone)}</span></Button> : undefined}
            />

            <StatGrid cols={4} className="mb-6">
                <StatCard label="تاريخ البداية" value={date(s.starts_on)} />
                <StatCard label="تاريخ النهاية" value={date(s.expires_on)} />
                <StatCard label="جلسات المتابعة المتبقية" value={s.remaining} hint={`من ${s.sessions_total}`} tone="green" icon={<CalendarCheck className="size-5" />} />
                <StatCard label="المتابعات المنجزة" value={s.sessions_used} tone="blue" />
            </StatGrid>

            <Card>
                <CardHeader title="جلسات المتابعة" subtitle={s.session_minutes ? `مدة الجلسة ${s.session_minutes} دقيقة` : undefined} />
                {sessions.length === 0 ? (
                    <EmptyState title="لا جلسات متابعة بعد" />
                ) : (
                    <ul className="space-y-2">
                        {sessions.map((p) => {
                            const [pl, ptone] = SESSION_STATUS[p.status] ?? [p.status, 'gray'];
                            return (
                                <li key={p.id} className="rounded-[12px] border border-line p-3">
                                    <div className="flex items-start justify-between gap-2">
                                        <p className="text-sm font-medium">{dayName(p.starts_at.slice(0, 10))} · <span className="num">{date(p.starts_at.slice(0, 10))}</span> · {time(p.starts_at)}</p>
                                        <Badge tone={ptone}>{pl}</Badge>
                                    </div>
                                    {p.notes && <p className="mt-1 text-xs text-muted">{p.notes}</p>}
                                    {can_close && p.status === 'scheduled' && (
                                        <div className="mt-2 flex gap-1.5">
                                            <PtCloseActions id={p.id} started={p.started} />
                                        </div>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                )}
            </Card>
        </ClubLayout>
    );
}
