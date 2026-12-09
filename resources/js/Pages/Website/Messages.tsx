import { router } from '@inertiajs/react';
import { Check, Mail, MessageCircle, Phone } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import { Badge, Button, Card, EmptyState, PageHeader, Pagination } from '@/Components/ui';
import { phone as fmtPhone, whatsappUrl } from '@/lib/format';
import type { Paginated } from '@/types';

interface ContactMessage {
    id: number;
    name: string;
    phone: string | null;
    email: string | null;
    subject: string | null;
    message: string;
    status: string;
    at: string;
}

export default function ContactMessages({ messages }: { messages: Paginated<ContactMessage> }) {
    return (
        <ClubLayout title="رسائل التواصل">
            <PageHeader title="رسائل نموذج التواصل" subtitle="ما يصل من صفحة «تواصل معنا» في الموقع" />

            <Card padded={false}>
                {messages.data.length === 0 ? (
                    <EmptyState icon={<Mail className="size-6" />} title="لا توجد رسائل" />
                ) : (
                    <ul className="divide-y divide-line">
                        {messages.data.map((m) => {
                            // Stored as international digits (an older message as typed): no call or WhatsApp without a number.
                            const typed = (m.phone ?? '').replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x660)).replace(/\D/g, '');
                            const digits = typed.length === 8 ? `968${typed}` : typed;
                            const callable = digits.length >= 8;
                            return (
                                <li key={m.id} className={`p-5 ${m.status === 'new' ? 'bg-brand-50/50' : ''}`}>
                                    <div className="flex flex-wrap items-start justify-between gap-3">
                                        <div>
                                            <p className="font-semibold">
                                                {m.name} {m.status === 'new' && <Badge tone="brand" className="ms-1">جديدة</Badge>}
                                            </p>
                                            <p className="mt-0.5 text-xs text-muted num">{m.at}</p>
                                        </div>
                                        <div className="flex flex-wrap gap-1.5">
                                            {callable && <Button size="sm" variant="outline" href={`tel:+${digits}`} external icon={<Phone className="size-3.5" />}><span className="num">{fmtPhone(digits)}</span></Button>}
                                            {callable && <Button size="sm" variant="outline" href={whatsappUrl(digits, `مرحبًا ${m.name}`)} external icon={<MessageCircle className="size-3.5" />}>واتساب</Button>}
                                            {!callable && m.phone && <span className="self-center text-xs text-muted">الرقم المكتوب غير صحيح: <span dir="ltr">{m.phone}</span></span>}
                                            {m.email && <Button size="sm" variant="outline" href={`mailto:${m.email}`} external icon={<Mail className="size-3.5" />}>بريد</Button>}
                                            {m.status === 'new' && (
                                                <Button size="sm" variant="secondary" icon={<Check className="size-3.5" />} onClick={() => router.post(route('club.website.messages.read', m.id), {}, { preserveScroll: true })}>
                                                    تمت القراءة
                                                </Button>
                                            )}
                                        </div>
                                    </div>
                                    {m.subject && <p className="mt-3 text-sm font-medium">{m.subject}</p>}
                                    <p className="mt-1 whitespace-pre-wrap text-sm leading-7 text-ink/80">{m.message}</p>
                                </li>
                            );
                        })}
                    </ul>
                )}
                <Pagination data={messages} />
            </Card>
        </ClubLayout>
    );
}
