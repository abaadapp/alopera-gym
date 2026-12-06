import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Check, CircleCheckBig, Phone, UserRound, Users, X } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import { BackLink, Badge, Card, ConfirmAction, EmptyState, Notice } from '@/Components/ui';
import { dayName, phone as fmtPhone, time } from '@/lib/format';
import { cn } from '@/lib/cn';

type Session = {
    id: number;
    program: string | null;
    color: string | null;
    trainer: string | null;
    starts_at: string;
    date: string;
    time: string;
    end_time: string;
    capacity: number;
    booked: number;
    room: string | null;
    status: string;
};

type Row = { id: number; status: string; member: { id: number; full_name: string; member_no: string; phone: string } | null };

export default function TrainerSession({ session, bookings }: { session: Session; bookings: Row[] }) {
    const [busy, setBusy] = useState<number | null>(null);
    const startsIn = new Date(session.starts_at.replace(' ', 'T')).getTime() - Date.now();
    const canMark = startsIn <= 30 * 60 * 1000 && session.status !== 'cancelled';
    const attended = bookings.filter((b) => b.status === 'attended').length;
    const absent = bookings.filter((b) => b.status === 'no_show').length;
    const unmarked = bookings.filter((b) => b.status === 'booked').length;
    // «إنهاء الحصة» once it has started: the unmarked become absent and it is «منتهية» (#263).
    const canFinish = session.status === 'scheduled' && startsIn <= 0;

    const mark = (b: Row, status: 'attended' | 'no_show') => {
        setBusy(b.id);
        router.post(route('club.bookings.attendance', b.id), { status }, { preserveScroll: true, onFinish: () => setBusy(null) });
    };

    return (
        <ClubLayout title={session.program ?? 'الحصة'}>
            <BackLink href={route('club.trainer')}>حصصي</BackLink>

            <div className="mb-5 overflow-hidden rounded-3xl p-5 text-white" style={{ background: `linear-gradient(135deg, ${session.color ?? 'var(--brand)'}, ${session.color ?? 'var(--brand)'}cc)` }}>
                <p className="font-display text-2xl font-semibold">{session.program}</p>
                <p className="mt-1 text-white/85">{dayName(session.date)} · {time(session.time)} – {time(session.end_time)}{session.room ? ` · ${session.room}` : ''}</p>
                <div className="mt-4 flex flex-wrap gap-2 text-sm">
                    <span className="rounded-full bg-white/20 px-3 py-1"><Users className="me-1 inline size-4" /><span className="num">{session.booked}/{session.capacity}</span></span>
                    <span className="rounded-full bg-white/20 px-3 py-1">حضر <span className="num">{attended}</span></span>
                    <span className="rounded-full bg-white/20 px-3 py-1">غاب <span className="num">{absent}</span></span>
                </div>
            </div>

            {session.status === 'cancelled' && <Notice tone="red" className="mb-4">الحصة ملغاة.</Notice>}
            {!canMark && session.status !== 'cancelled' && <Notice tone="blue" className="mb-4">يُفتح تسجيل الحضور قبل الحصة بنصف ساعة.</Notice>}
            {session.status === 'completed' && <Notice tone="green" className="mb-4">الحصة منتهية. يمكنكِ تصحيح الحضور إن لزم.</Notice>}

            {bookings.length === 0 ? (
                <Card><EmptyState icon={<Users className="size-6" />} title="لا حجوزات في هذه الحصة" /></Card>
            ) : (
                <ul className="space-y-3">
                    {bookings.map((b) => (
                        <li key={b.id} className={cn('rounded-[12px] border bg-white p-4', b.status === 'attended' ? 'border-[#a7f3d0] bg-[#ecfdf5]/50' : b.status === 'no_show' ? 'border-[#fecaca] bg-[#fef2f2]/50' : 'border-line')}>
                            <div className="flex items-center gap-3">
                                <span className="grid size-11 shrink-0 place-items-center rounded-full bg-brand-50 text-brand"><UserRound className="size-5" /></span>
                                <div className="min-w-0 flex-1">
                                    <p className="truncate font-medium">{b.member?.full_name ?? '—'}</p>
                                    <p className="text-xs text-muted">
                                        <span className="num">{b.member?.member_no}</span>
                                        {b.member?.phone && <> · <a href={`tel:+${b.member.phone}`} className="num"><Phone className="me-0.5 inline size-3.5" />{fmtPhone(b.member.phone)}</a></>}
                                    </p>
                                </div>
                                {b.status === 'attended' && <Badge tone="green">حضر</Badge>}
                                {b.status === 'no_show' && <Badge tone="red">غاب</Badge>}
                            </div>
                            {canMark && (
                                <div className="mt-3 grid grid-cols-2 gap-2">
                                    <button
                                        type="button"
                                        disabled={busy === b.id}
                                        onClick={() => mark(b, 'attended')}
                                        className={cn('flex h-12 items-center justify-center gap-2 rounded-xl text-base font-medium transition disabled:opacity-60', b.status === 'attended' ? 'bg-emerald-600 text-white' : 'border border-emerald-300 text-emerald-700 hover:bg-emerald-50')}
                                    >
                                        <Check className="size-5" /> حضر
                                    </button>
                                    <button
                                        type="button"
                                        disabled={busy === b.id}
                                        onClick={() => mark(b, 'no_show')}
                                        className={cn('flex h-12 items-center justify-center gap-2 rounded-xl text-base font-medium transition disabled:opacity-60', b.status === 'no_show' ? 'bg-red-600 text-white' : 'border border-red-200 text-red-700 hover:bg-red-50')}
                                    >
                                        <X className="size-5" /> غاب
                                    </button>
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {canFinish && (
                <div className="sticky bottom-[calc(1rem+var(--tabbar,0px)+var(--install-card,0px))] mt-5 [&>button]:h-12 [&>button]:w-full [&>button]:text-base [&>button]:shadow-lg">
                    <ConfirmAction
                        url={route('club.trainer.complete', session.id)}
                        title="إنهاء الحصة"
                        message={unmarked > 0 ? `${unmarked} لم يُسجَّل حضورهن بعد، ويُسجَّلن غائبات. يمكن تصحيح الحضور بعد الإنهاء.` : 'تصبح الحصة «منتهية». يمكن تصحيح الحضور بعد الإنهاء.'}
                        confirmLabel="إنهاء الحصة"
                        tone="primary"
                        variant="primary"
                        size="md"
                        icon={<CircleCheckBig className="size-5" />}
                    >
                        إنهاء الحصة
                    </ConfirmAction>
                </div>
            )}
        </ClubLayout>
    );
}
