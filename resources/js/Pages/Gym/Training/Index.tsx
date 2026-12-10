import { Link } from '@inertiajs/react';
import { ChevronLeft, Dumbbell, Link2Off, Phone } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import { Badge, Card, EmptyState, PageHeader, Pagination, SearchInput } from '@/Components/ui';
import { date, phone as fmtPhone } from '@/lib/format';
import type { Paginated } from '@/types';

export type TrainingSubscription = {
    id: number;
    package: string | null;
    trainer: string | null;
    status: string;
    starts_on: string | null;
    expires_on: string | null;
    sessions_total: number;
    sessions_used: number;
    remaining: number;
};

type Trainee = {
    id: number;
    name: string;
    phone: string | null;
    member_no: string | null;
    age: number | null;
    active: boolean;
    subscription: TrainingSubscription | null;
    last_measured_on: string | null;
};

export const TRAINING_STATUS: Record<string, [string, 'green' | 'amber' | 'gray' | 'red']> = {
    active: ['نشطة', 'green'],
    pending: ['بانتظار الدفع', 'amber'],
    completed: ['مكتملة', 'gray'],
    expired: ['منتهية', 'gray'],
    cancelled: ['ملغاة', 'red'],
};

/** A training package's status as a badge's words and colour. */
export function trainingStatus(status: string | undefined): [string, 'green' | 'amber' | 'gray' | 'red'] {
    return status ? TRAINING_STATUS[status] ?? [status, 'gray'] : ['', 'gray'];
}

/**
 * «ملفات التدريب»: the trainer's trainees — hers only, unless she sees every file (the server scopes the query) —
 * those with a current package first, each with her package, the sessions left and her last measurement.
 */
export default function TrainingIndex({ members, filters, all, linked }: { members: Paginated<Trainee>; filters: { q: string }; all: boolean; linked: boolean }) {
    return (
        <ClubLayout title="ملفات التدريب">
            <PageHeader
                title="ملفات التدريب"
                subtitle={all ? 'كل المشتركات في باقات التدريب الشخصي' : 'متدرباتكِ في باقات التدريب الشخصي'}
                actions={<SearchInput value={filters.q} placeholder="ابحثي بالاسم أو الهاتف" />}
            />

            {!linked ? (
                <Card>
                    <EmptyState icon={<Link2Off className="size-6" />} title="حسابك غير مرتبط بملف مدربة" description="اطلبي من الإدارة ربط حسابك بملفك في فريق التدريب لتظهر متدرباتك هنا." />
                </Card>
            ) : (
                <Card padded={false}>
                    {members.data.length === 0 ? (
                        <EmptyState
                            icon={<Dumbbell className="size-6" />}
                            title={filters.q ? 'لا نتائج للبحث' : 'لا متدربات بعد'}
                            description={filters.q ? 'جرّبي اسمًا آخر أو رقم هاتف.' : 'تظهر هنا المشتركات في باقات التدريب الشخصي بعد بيعها وإسنادها إليكِ.'}
                        />
                    ) : (
                        <ul className="divide-y divide-line">
                            {members.data.map((m) => {
                                const s = m.subscription;
                                const [label, tone] = trainingStatus(s?.status);
                                return (
                                    <li key={m.id}>
                                        <Link href={route('club.training.show', m.id)} className={m.active ? 'flex items-center gap-3 px-4 py-3 hover:bg-canvas' : 'flex items-center gap-3 px-4 py-3 opacity-80 hover:bg-canvas'}>
                                            <div className="min-w-0 flex-1">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <p className="truncate font-medium text-ink">{m.name}</p>
                                                    {s && <Badge tone={tone}>{label}</Badge>}
                                                </div>
                                                <p className="mt-0.5 text-sm text-muted">
                                                    {s?.package ?? '—'}{all && s?.trainer ? ` · ${s.trainer}` : ''}
                                                </p>
                                                <p className="mt-0.5 text-xs text-muted">
                                                    {m.age !== null && <><span className="num">{m.age}</span> سنة · </>}
                                                    {m.last_measured_on ? <>آخر قياس <span className="num">{date(m.last_measured_on)}</span></> : 'لا قياس بعد'}
                                                    {m.phone && <> · <Phone className="inline size-3" /> <span className="num" dir="ltr">{fmtPhone(m.phone)}</span></>}
                                                </p>
                                            </div>
                                            {s && (
                                                <div className="shrink-0 text-center">
                                                    <p className="text-lg font-semibold text-ink num">{s.remaining}</p>
                                                    <p className="text-[11px] text-muted">جلسة متبقية</p>
                                                </div>
                                            )}
                                            <ChevronLeft className="size-4 shrink-0 text-[#d1d5db]" />
                                        </Link>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                    <Pagination data={members} />
                </Card>
            )}
        </ClubLayout>
    );
}
