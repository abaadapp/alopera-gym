import { Link, router } from '@inertiajs/react';
import { CheckCircle2, Clock, RefreshCw, XCircle } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import PeriodTabs, { periodParams, type Period } from '@/Components/PeriodTabs';
import { Badge, Card, EmptyState, Input, PageHeader, Pagination, Tabs } from '@/Components/ui';
import type { Paginated } from '@/types';
import { useLiveReload } from '@/hooks/useLiveReload';

interface Row {
    id: number;
    method: string;
    direction: string;
    result: string;
    reason: string | null;
    reason_label: string | null;
    credential_hint: string | null;
    member: { id: number; full_name: string; member_no: string } | null;
    device: string | null;
    by: string | null;
    at: string;
}

const METHODS: Record<string, string> = { manual: 'يدوي (الاستقبال)', qr: 'رمز QR', card: 'بطاقة', fingerprint: 'بصمة', face: 'الوجه', palm: 'كف اليد', device: 'جهاز البوابة', barcode: 'باركود', pin: 'رمز سري' };

export default function CheckInsIndex({ checkins, filters, period }: { checkins: Paginated<Row>; filters: { result?: string }; period: Period }) {
    const go = (params: Record<string, string | undefined>) =>
        router.get(route('club.checkins.index'), { result: filters.result || undefined, ...periodParams(period), ...params }, { preserveState: true, preserveScroll: true });
    // New entries — from reception, a QR or the gate device — appear by themselves on the first page.
    const live = checkins.current_page === 1;
    const updatedAt = useLiveReload(['checkins'], 5000, live);

    return (
        <ClubLayout title="سجل الدخول">
            <PageHeader title="سجل الدخول" subtitle="كل قرار دخول — من الاستقبال أو QR أو أجهزة البوابة — مسموحًا أو مرفوضًا مع السبب" />

            <PeriodTabs period={period} params={{ ...filters }} />

            <Card padded={false}>
                <div className="flex flex-wrap items-center justify-between gap-3 p-4">
                    <Tabs
                        tabs={[{ key: '', label: 'الكل' }, { key: 'allowed', label: 'مسموح' }, { key: 'duplicate', label: 'مكرر' }, { key: 'denied', label: 'مرفوض' }]}
                        value={filters.result ?? ''}
                        onChange={(key) => go({ result: key || undefined })}
                        className="border-0"
                    />
                    {live && (
                        <span className="inline-flex items-center gap-1.5 text-xs text-muted" title="تظهر عمليات الدخول الجديدة هنا وحدها كل بضع ثوانٍ">
                            <RefreshCw className="size-3.5" />
                            يتحدّث تلقائيًا{updatedAt ? <> · آخر تحديث <span className="num">{updatedAt.toLocaleTimeString('en-GB')}</span></> : null}
                        </span>
                    )}
                </div>

                {checkins.data.length === 0 ? (
                    <EmptyState icon={<Clock className="size-6" />} title="لا توجد عمليات دخول" />
                ) : (
                    <div className="overflow-x-auto">
                        <table className="table-base">
                            <thead><tr><th>الوقت</th><th>المشترك</th><th>الطريقة</th><th>الجهاز / الموظف</th><th>النتيجة</th></tr></thead>
                            <tbody>
                                {checkins.data.map((c) => (
                                    <tr key={c.id}>
                                        <td className="whitespace-nowrap text-xs num">{c.at}</td>
                                        <td>
                                            {c.member ? (
                                                <Link href={route('club.members.show', c.member.id)} className="font-medium hover:text-brand">
                                                    {c.member.full_name}
                                                    <span className="block text-xs font-normal text-muted num">{c.member.member_no}</span>
                                                </Link>
                                            ) : (
                                                <span className="text-muted">غير معروف{c.credential_hint && <span className="ms-1 num">({c.credential_hint})</span>}</span>
                                            )}
                                        </td>
                                        <td className="text-sm">{METHODS[c.method] ?? c.method}{c.direction === 'out' && <span className="ms-1 text-xs text-muted">(خروج)</span>}</td>
                                        <td className="text-xs text-muted">{c.device ?? c.by ?? '—'}</td>
                                        <td>
                                            {c.result === 'allowed' ? (
                                                <Badge tone="green"><CheckCircle2 className="size-3.5" /> مسموح</Badge>
                                            ) : c.result === 'duplicate' ? (
                                                <Badge tone="amber"><Clock className="size-3.5" /> مكرر — لم يُحتسب</Badge>
                                            ) : (
                                                <Badge tone="red"><XCircle className="size-3.5" /> {c.reason_label ?? 'مرفوض'}</Badge>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination data={checkins} />
            </Card>
        </ClubLayout>
    );
}
