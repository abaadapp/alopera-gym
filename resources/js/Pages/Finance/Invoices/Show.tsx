import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Link, useForm } from '@inertiajs/react';
import { toast } from 'sonner';
import { AlertTriangle, ArrowLeftRight, Ban, Banknote, Check, Clock, Copy, CreditCard, ExternalLink, FileDown, MessageCircle, Paperclip, Receipt, Undo2, Wallet, X } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import PaperPanel, { DocumentMeta, LtrDates, PaperAside, type PaperData } from '@/Components/Papers/PaperPanel';
import { clientKey } from '@/Components/Inventory/parts';
import { SALE_KIND_LABELS } from '@/lib/labels';
import { Badge, Button, Card, ChoiceCard, ConfirmAction, Field, Input, Modal, Notice, PageHeader, Select, Textarea, BackLink, FileInput } from '@/Components/ui';
import { useCan, useCurrency, useTakesCash } from '@/hooks/useShared';
import { cn } from '@/lib/cn';
import { date, dayCount, money } from '@/lib/format';
import { invoiceStatus, invoiceType, label, paymentMethod, paymentStatus, refundStatus } from '@/lib/labels';
import { activatedBy, defaultRefundMethod, pendingTransferWarning, voidNote, type PendingTransfer } from '@/lib/invoice-words';
import { INVOICE_STATES } from './Index';
import PrintButton, { PrintLink } from '@/Components/Printing/PrintButton';
import PaymentReviews, { type PaymentReviewRow } from '@/Components/PaymentReviews';
import { InvoicePaymentLink, type InvoicePaymentLinkData } from '@/Components/PaymentLinks';
import SendInvoiceWhatsApp from '@/Components/Messaging/SendInvoiceWhatsApp';

interface Item {
    id: number;
    /** The product line an add-on was sold with (an add-on billed from the invoice editor). */
    parent_id: number | null;
    /** An add-on's line: under its product, marked as one. */
    addon: boolean;
    description: string;
    quantity: string;
    unit_price: string;
    discount: string;
    line_total: string;
}

interface PaymentRow {
    id: number;
    receipt_number: string | null;
    kind: 'payment' | 'refund';
    method: string;
    status: string;
    amount: string;
    reference: string | null;
    notes: string | null;
    rejection_reason: string | null;
    paid_at: string | null;
    receiver: string | null;
    has_proof: boolean;
    /** The cash box or bank account it went into or left from. */
    account: string | null;
    gateway: boolean;
    cancel_reason: string | null;
    from_credit: boolean;
    /** Money of this payment not applied to the invoice and not yet used: the customer's credit. */
    credit_left: string | null;
}

type MoneyAccount = { id: number; name: string; kind: string };

interface CreditNoteRow {
    id: number;
    number: string;
    amount: string;
    refunded_total: string;
    refundable: string;
    reason: string;
    issued_at: string;
    creator: string | null;
}

interface Invoice {
    id: number;
    number: string;
    /** What it sold, by its lines. */
    categories?: string[];
    /** The till sale or website order it is the invoice of. */
    sale?: { id: number; source: string; number: string } | null;
    type: string;
    status: string;
    customer_name: string;
    customer_phone: string | null;
    subtotal: string;
    discount_total: string;
    tax_total: string;
    tax_rate: string;
    total: string;
    credited_total: string;
    net_total: string;
    paid_total: string;
    refund_due: string;
    currency: string;
    billable_type: string | null;
    billable_id: number | null;
    balance: string;
    issue_date: string;
    due_date: string | null;
    overdue: boolean;
    days_overdue: number;
    state: string;
    notes: string | null;
    internal_notes: string | null;
    attachments: { id: number; name: string; size: number; url: string }[];
    void_reason: string | null;
    creator: string | null;
    paid_at: string | null;
    items: Item[];
    payments: PaymentRow[];
    allocations: { id: number; amount: string; from: string | null; date: string }[];
    credit_notes: CreditNoteRow[];
    pay_link: string | null;
    /** A bank transfer still waiting for approval: the payment dialog warns before cash or a card is taken. */
    pending_transfer: PendingTransfer | null;
    public_link: string;
}

interface Intent {
    id: number;
    reference: string;
    amount: string;
    status: string;
    channel: string;
    failure_reason: string | null;
    created_at: string;
}

interface Props {
    invoice: Invoice;
    intents: Intent[];
    paymentReviews: PaymentReviewRow[];
    onlinePayments: boolean;
    whatsappEnabled: boolean;
    paper: PaperData;
    moneyAccounts: MoneyAccount[];
    creditTargets: { id: number; number: string; balance: string }[];
    isSale: boolean;
    paymentLink: InvoicePaymentLinkData;
}

const intentStatus: Record<string, ['green' | 'amber' | 'red' | 'gray', string]> = {
    pending: ['amber', 'بانتظار الدفع'],
    paid: ['green', 'مدفوع'],
    failed: ['red', 'فشل'],
    expired: ['gray', 'انتهت مهلته — قد يصل إشعار متأخر فيُراجع'],
};

const channelLabel: Record<string, string> = { portal: 'البوابة', website: 'الموقع', whatsapp: 'رابط واتساب', reception: 'الاستقبال' };

export default function InvoiceShow({ invoice, intents, paymentReviews = [], onlinePayments, whatsappEnabled, paper, moneyAccounts, creditTargets, isSale, paymentLink }: Props) {
    const mayPrint = useCan()('papers.print');
    const can = useCan();
    const currency = useCurrency() || invoice.currency;
    const [payOpen, setPayOpen] = useState(false);
    const [creditOpen, setCreditOpen] = useState(false);
    // «إرسال عبر واتساب»: the member, the invoice and the language, the message read before it leaves.
    const [sending, setSending] = useState(false);
    const [refundNote, setRefundNote] = useState<CreditNoteRow | null>(null);
    const [creditAction, setCreditAction] = useState<{ payment: PaymentRow; mode: 'apply' | 'refund' } | null>(null);
    const hasGatewayPayment = invoice.payments.some((p) => p.gateway && p.status === 'completed' && p.kind === 'payment');
    const canCredit = can('invoices.credit') && invoice.status !== 'void' && Number(invoice.net_total) > 0;
    const [statusLabel, statusTone] = label(invoiceStatus, invoice.status);
    const isOpen = invoice.status === 'issued' || invoice.status === 'partially_paid';
    const discounted = invoice.items.some((i) => Number(i.discount) > 0);
    const overdueBadge = invoice.overdue && <Badge tone="red">متأخرة {dayCount(invoice.days_overdue)}</Badge>;
    const canVoid = can('invoices.void') && invoice.status !== 'void' && Number(invoice.paid_total) === 0
        && Number(invoice.credited_total) === 0 && !invoice.payments.some((p) => p.status === 'pending');

    const copy = async (text: string) => {
        try {
            await navigator.clipboard.writeText(text);
            toast.success('تم نسخ الرابط');
        } catch {
            toast.error('تعذّر النسخ');
        }
    };

    return (
        <ClubLayout title={`فاتورة ${invoice.number}`}>
            <PageHeader
                back={<BackLink href={route('club.invoices.index')}>المبيعات</BackLink>}
                title={<span className="num">{invoice.number}</span>}
                subtitle={`${invoice.customer_name} — ${INVOICE_STATES[invoice.state]?.[0] ?? statusLabel} · ${invoiceType[invoice.type] ?? invoice.type}`}
                actions={
                    <>
                        {isOpen && can('payments.record') && <Button icon={<Wallet />} onClick={() => setPayOpen(true)}>تسجيل دفعة</Button>}
                        {canCredit && <Button variant="outline" icon={<Undo2 />} onClick={() => setCreditOpen(true)}>إشعار دائن</Button>}
                        {can('whatsapp.send') && invoice.billable_type === 'member' && invoice.status === 'paid' && whatsappEnabled && (
                            <ConfirmAction url={route('club.invoices.send-pdf', invoice.id)} title="إرسال الفاتورة PDF" message="تُرسل الفاتورة ملفًا (PDF) إلى واتساب المشتركة مع رسالة شكر على الدفع." confirmLabel="إرسال" variant="outline" icon={<MessageCircle />}>إرسال الفاتورة PDF</ConfirmAction>
                        )}
                        {can('whatsapp.send') && invoice.billable_type === 'member' && isOpen && whatsappEnabled && (
                            <Button variant="outline" icon={<MessageCircle />} onClick={() => setSending(true)}>إرسال عبر واتساب</Button>
                        )}
                        {/* On a narrow screen the paper sits under the details: a way to it from the top. */}
                        {mayPrint && <PrintButton variant="outline" className="xl:hidden" url={route('club.invoices.print', invoice.id)} title={invoice.number}>طباعة</PrintButton>}
                    </>
                }
            />

            {invoice.overdue ? (
                <Notice tone="red" icon={<AlertTriangle />} className="mb-6">
                    متأخرة السداد منذ {dayCount(invoice.days_overdue)} — استحقت في <span className="num">{date(invoice.due_date)}</span>.{' '}
                    {Number(invoice.paid_total) > 0 ? <>دُفع <b className="num">{money(invoice.paid_total, currency)}</b> من <span className="num">{money(invoice.net_total, currency)}</span>، والمتبقي <b className="num">{money(invoice.balance, currency)}</b>.</> : <>لم يُدفع منها شيء، والمتبقي <b className="num">{money(invoice.balance, currency)}</b>.</>}
                </Notice>
            ) : invoice.status === 'partially_paid' && (
                <Notice tone="blue" icon={<Clock />} className="mb-6">
                    مدفوعة جزئيًا — دُفع <b className="num">{money(invoice.paid_total, currency)}</b> من <span className="num">{money(invoice.net_total, currency)}</span>، والمتبقي <b className="num">{money(invoice.balance, currency)}</b>{invoice.due_date ? <> يستحق في <span className="num">{date(invoice.due_date)}</span></> : null}.
                </Notice>
            )}

            {invoice.payments.some((p) => p.gateway && p.credit_left !== null && Number(p.credit_left) > 0) && (
                <Notice tone="amber" icon={<AlertTriangle />} className="mb-6">
                    وصلت دفعة إلكترونية مؤكدة من Paymob ولم تُطبَّق على فاتورة بعد، وهي قيد المراجعة رصيدًا دائنًا للعميل. لا يُطلب من العميل الدفع مرة أخرى.
                </Notice>
            )}

            {invoice.status === 'void' && (
                <Notice tone="red" className="mb-6">
                    هذه الفاتورة ملغاة{invoice.void_reason ? `: ${invoice.void_reason}` : '.'}
                </Notice>
            )}

            <div className="grid grid-cols-1 gap-6 xl:grid-cols-5">
                <div className="min-w-0 space-y-4 xl:col-span-3">
                    <DocumentMeta cells={[
                        { label: 'الحالة', value: <span className="flex flex-wrap items-center gap-1"><Badge tone={statusTone}>{statusLabel}</Badge>{overdueBadge}</span> },
                        { label: invoice.billable_type === 'member' ? 'المشترك' : 'العميل', value: invoice.billable_type === 'member' && invoice.billable_id ? <Link href={route('club.members.show', invoice.billable_id)} className="font-medium hover:text-brand">{invoice.customer_name}</Link> : invoice.customer_name },
                        invoice.customer_phone ? { label: 'الهاتف', value: invoice.customer_phone, ltr: true } : null,
                        { label: 'نوع الفاتورة', value: invoiceType[invoice.type] ?? invoice.type },
                        // What it sold, and the till sale or website order it is the invoice of (its receipt, the order's steps).
                        { label: 'ما بيع', value: (invoice.categories ?? ['other']).map((c) => SALE_KIND_LABELS[c] ?? c).join('، ') },
                        ...(invoice.sale ? [{ label: invoice.sale.source === 'website' ? 'طلب الموقع' : 'عملية نقطة البيع', value: <Link href={route('club.sales.show', invoice.sale.id)} className="font-medium text-[#1d4ed8] num">{invoice.sale.number}</Link> }] : []),
                        { label: 'تاريخ الإصدار', value: invoice.issue_date, ltr: true },
                        invoice.due_date ? { label: 'الاستحقاق', value: invoice.due_date, ltr: true } : null,
                        invoice.paid_at ? { label: 'تاريخ السداد', value: invoice.paid_at, ltr: true } : null,
                        invoice.creator ? { label: 'أصدرها', value: invoice.creator } : null,
                        invoice.notes ? { label: 'ملاحظات تُطبع', value: invoice.notes, wide: true } : null,
                    ]} />

                    <Card className="p-4">
                        <h2 className="mb-3 font-bold text-ink">البنود</h2>
                        <div className="overflow-x-auto">
                            <table className="table-base text-[13px]">
                                <thead className="text-[12px] text-[#71717a]">
                                    <tr>
                                        <th className="p-2 text-start font-medium">البيان</th>
                                        <th className="p-2 text-end font-medium">الكمية</th>
                                        <th className="p-2 text-end font-medium">السعر</th>
                                        {discounted && <th className="p-2 text-end font-medium">الخصم</th>}
                                        <th className="p-2 text-end font-medium">الإجمالي</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {invoice.items.map((item) => (
                                        <tr key={item.id} className={cn('border-t border-line', item.addon && 'bg-[#faf9ff] text-[#4b4b4b]')}>
                                            <td className={cn('p-2', item.addon && 'ps-6')}>
                                                {item.addon && <span className="me-1.5 rounded-full bg-[#f5f3ff] px-1.5 py-0.5 text-[11px] font-medium text-[#6d28d9]">إضافة</span>}
                                                <LtrDates text={item.description} />
                                            </td>
                                            <td className="p-2 text-end tabular-nums">{Number(item.quantity)}</td>
                                            <td className="p-2 text-end tabular-nums">{money(item.unit_price, currency)}</td>
                                            {discounted && <td className="p-2 text-end tabular-nums text-[#6b7280]">{Number(item.discount) > 0 ? `− ${money(item.discount, currency)}` : '—'}</td>}
                                            <td className="p-2 text-end font-semibold tabular-nums">{money(item.line_total, currency)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <dl className="mt-4 ms-auto max-w-xs space-y-1.5 border-t border-line pt-4 text-[13px]">
                            <Row label="المجموع الفرعي" value={money(invoice.subtotal, currency)} />
                            {Number(invoice.discount_total) > 0 && <Row label="الخصم" value={`− ${money(invoice.discount_total, currency)}`} />}
                            {Number(invoice.tax_total) > 0 && <Row label={`ضريبة القيمة المضافة (${Number(invoice.tax_rate)}%)`} value={money(invoice.tax_total, currency)} />}
                            <Row label="الإجمالي" value={money(invoice.total, currency)} strong />
                            {Number(invoice.credited_total) > 0 && (
                                <>
                                    <Row label="الإشعارات الدائنة" value={`− ${money(invoice.credited_total, currency)}`} />
                                    <Row label="صافي الفاتورة" value={money(invoice.net_total, currency)} strong />
                                </>
                            )}
                            <Row label="المدفوع" value={money(invoice.paid_total, currency)} />
                            {invoice.status !== 'void' && <Row label="المتبقي" value={money(invoice.balance, currency)} strong />}
                            {Number(invoice.refund_due) > 0 && <Row label="مستحق ردّه للعميل" value={money(invoice.refund_due, currency)} />}
                        </dl>
                    </Card>

                    {(invoice.payments.length > 0 || invoice.allocations.length > 0) && (
                        <Card className="p-4">
                            <h3 className="mb-2 text-[13px] font-bold">التحصيلات</h3>
                            {invoice.payments.map((p) => {
                                const refund = p.kind === 'refund';
                                const [pLabel, pTone] = label(refund ? refundStatus : paymentStatus, p.status);
                                const title = <>{p.receipt_number ?? (refund ? 'رد مبلغ' : 'دفعة')} — {refund ? `رد ${paymentMethod[p.method] ?? p.method}` : paymentMethod[p.method] ?? p.method}</>;
                                const cancellable = !refund && p.status === 'completed' && !p.gateway && !isSale && p.credit_left === null && can('payments.cancel');
                                return (
                                    <div key={p.id} className="border-t border-line py-2 text-[13px]">
                                        <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
                                            {p.status === 'completed' && mayPrint
                                                ? <PrintLink url={route('club.payments.receipt', p.id)} title={String(title)} className="min-w-0 truncate text-[#1d4ed8] hover:underline">{title}</PrintLink>
                                                : <span className="min-w-0 truncate">{title}</span>}
                                            <span dir="ltr" className="text-[#6b7280] num">{p.paid_at ?? '—'}</span>
                                            {p.status !== 'completed' && <Badge tone={pTone}>{pLabel}</Badge>}
                                            <span className={cn('tabular-nums', refund && 'text-[#b91c1c]', p.status === 'cancelled' && 'text-muted line-through')}>{refund ? '− ' : ''}{money(p.amount, currency)}</span>
                                        </div>
                                        {(p.reference || p.receiver || p.notes || p.account) && <p className="mt-0.5 text-[12px] text-[#9ca3af]">{[p.account && (refund ? `من ${p.account}` : `إلى ${p.account}`), p.reference && `مرجع ${p.reference}`, p.receiver, p.notes].filter(Boolean).join(' · ')}</p>}
                                        {p.rejection_reason && <p className="mt-0.5 text-[12px] text-[#b91c1c]">{refund ? 'سبب الإلغاء' : 'سبب الرفض'}: {p.rejection_reason}</p>}
                                        {p.cancel_reason && <p className="mt-0.5 text-[12px] text-[#6b7280]">أُلغيت: {p.cancel_reason}</p>}
                                        {refund && p.status === 'pending' && <p className="mt-0.5 text-[12px] text-amber-700">لا يدخل الدفاتر ولا يُخصم من الفاتورة حتى يُؤكَّد تنفيذه.</p>}
                                        {p.credit_left !== null && Number(p.credit_left) > 0 && (
                                            <p className="mt-1 rounded-[8px] bg-[#eff6ff] px-2 py-1 text-[12px] text-[#1d4ed8]">رصيد دائن للعميل من هذه الدفعة: <span className="num font-medium">{money(p.credit_left, currency)}</span></p>
                                        )}
                                        {(p.has_proof || (p.status === 'pending' && can('payments.confirm')) || cancellable || (p.credit_left !== null && Number(p.credit_left) > 0)) && (
                                            <div className="mt-1.5 flex flex-wrap gap-1.5">
                                                {p.has_proof && <Button variant="ghost" size="sm" href={route('club.payments.proof', p.id)} external icon={<FileDown />}>الإثبات</Button>}
                                                {p.status === 'pending' && can('payments.confirm') && (refund ? (
                                                    <>
                                                        <ConfirmAction url={route('club.payments.confirm', p.id)} title="تأكيد تنفيذ الرد" message={p.method === 'paymob' ? 'أكّد بعد أن تنفّذ الرد من لوحة Paymob وتراه مكتملًا هناك.' : 'أكّد بعد أن يخرج التحويل من الحساب البنكي فعلًا.'} reason="مرجع التنفيذ (رقم العملية)" reasonName="reference" reasonOptional confirmLabel="تأكيد التنفيذ" tone="primary" variant="success" icon={<Check />}>تأكيد التنفيذ</ConfirmAction>
                                                        <ConfirmAction url={route('club.payments.reject', p.id)} title="إلغاء طلب الرد" reason="سبب الإلغاء" confirmLabel="إلغاء الطلب" icon={<X />}>إلغاء</ConfirmAction>
                                                    </>
                                                ) : (
                                                    <>
                                                        <ConfirmAction url={route('club.payments.confirm', p.id)} title="تأكيد التحويل" message={`تأكد من وصول المبلغ في كشف الحساب. سيُطبَّق على الفاتورة${activatedBy(invoice.categories) ? ` ويتم تفعيل ${activatedBy(invoice.categories)} إن اكتمل السداد` : ''}.`} confirmLabel="تأكيد الاستلام" tone="primary" variant="success" icon={<Check />}>تأكيد</ConfirmAction>
                                                        <ConfirmAction url={route('club.payments.reject', p.id)} title="رفض التحويل" reason="سبب الرفض" confirmLabel="رفض" icon={<X />}>رفض</ConfirmAction>
                                                    </>
                                                ))}
                                                {p.credit_left !== null && Number(p.credit_left) > 0 && (
                                                    <>
                                                        {can('payments.record') && creditTargets.length > 0 && <Button variant="outline" size="sm" icon={<ArrowLeftRight />} onClick={() => setCreditAction({ payment: p, mode: 'apply' })}>تخصيص لفاتورة</Button>}
                                                        {can('payments.refund') && <Button variant="outline" size="sm" icon={<Undo2 />} onClick={() => setCreditAction({ payment: p, mode: 'refund' })}>رد الرصيد</Button>}
                                                    </>
                                                )}
                                                {cancellable && (
                                                    <ConfirmAction url={route('club.payments.cancel', p.id)} title="إلغاء الدفعة" message="للدفعة المسجّلة بالخطأ فقط (طريقة أو فاتورة خاطئة). لا تُحذف: تبقى ظاهرة ملغاة، ويُعكس قيدها بتاريخ اليوم، وتعود الفاتورة مستحقة بمبلغها. الاشتراك أو الباقة لا يتغيّران." reason="سبب الإلغاء" confirmLabel="إلغاء الدفعة" variant="ghost" icon={<Ban />}>إلغاء الدفعة</ConfirmAction>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                            {invoice.allocations.map((a) => (
                                <div key={`a${a.id}`} className="flex flex-wrap items-center justify-between gap-x-3 border-t border-line py-2 text-[13px]">
                                    <span>من رصيد الدفعة <span className="num">{a.from ?? '—'}</span></span>
                                    <span dir="ltr" className="text-[#6b7280] num">{a.date}</span>
                                    <span className="tabular-nums">{money(a.amount, currency)}</span>
                                </div>
                            ))}
                        </Card>
                    )}

                    {(invoice.internal_notes || invoice.attachments.length > 0) && (
                        <Card className="p-4">
                            <h3 className="mb-1 text-[13px] font-bold">للفريق</h3>
                            <p className="mb-2 text-[12px] text-[#9ca3af]">لا يظهر للعميل ولا يُطبع.</p>
                            {invoice.internal_notes && <p className="whitespace-pre-line rounded-[10px] bg-[#fafafa] p-3 text-[13px] text-[#4b4b4b]">{invoice.internal_notes}</p>}
                            {invoice.attachments.length > 0 && (
                                <ul className="mt-2 space-y-1.5 text-[13px]">
                                    {invoice.attachments.map((a) => (
                                        <li key={a.id} className="flex items-center gap-2">
                                            <Paperclip className="size-4 shrink-0 text-[#9ca3af]" />
                                            <a href={a.url} className="min-w-0 flex-1 truncate text-[#1d4ed8] hover:underline">{a.name}</a>
                                            <span className="shrink-0 text-[11px] text-[#9ca3af] num">{Math.max(1, Math.round(a.size / 1024))} KB</span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Card>
                    )}

                    {invoice.credit_notes.length > 0 && (
                        <Card className="p-4">
                            <h3 className="mb-2 text-[13px] font-bold">إشعارات دائنة</h3>
                            {invoice.credit_notes.map((n) => (
                                <div key={n.id} className="border-t border-line py-2 text-[13px]">
                                    <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
                                        <PrintLink url={route('club.credit-notes.print', n.id)} title={n.number} className="min-w-0 truncate text-[#1d4ed8] hover:underline"><span className="num">{n.number}</span>{n.reason ? ` — ${n.reason}` : ''}</PrintLink>
                                        <span dir="ltr" className="text-[#6b7280] num">{n.issued_at}</span>
                                        <span className="tabular-nums">− {money(n.amount, currency)}</span>
                                    </div>
                                    {Number(n.refunded_total) > 0 && <p className="mt-0.5 text-[12px] text-[#047857]">رُدّ للعميل: <span className="num">{money(n.refunded_total, currency)}</span></p>}
                                    {Number(n.refundable) > 0 && Number(invoice.refund_due) > 0 && can('payments.refund') && (
                                        <Button variant="outline" size="sm" className="mt-1.5" icon={<Undo2 />} onClick={() => setRefundNote(n)}>رد المبلغ</Button>
                                    )}
                                </div>
                            ))}
                        </Card>
                    )}

                    <InvoicePaymentLink invoiceId={invoice.id} data={paymentLink} />

                    <Card className="p-4">
                        <h2 className="mb-3 font-bold text-ink">المشاركة والدفع الإلكتروني</h2>
                        <div className="space-y-3 text-[13px]">
                            {/* An invoice with payment links is paid through its live one (the card above). */}
                            {invoice.pay_link && paymentLink.history.length === 0 && (
                                <div>
                                    <p className="mb-1 text-[12px] text-[#6b7280]">رابط الدفع</p>
                                    {onlinePayments ? (
                                        <div className="flex gap-2">
                                            <Input readOnly dir="ltr" value={invoice.pay_link} className="text-xs" onFocus={(e) => e.currentTarget.select()} />
                                            <Button type="button" variant="outline" onClick={() => copy(invoice.pay_link!)} icon={<Copy />} aria-label="نسخ" />
                                        </div>
                                    ) : (
                                        <p className="rounded-[12px] bg-[#fffbeb] px-3 py-2 text-[12px] text-[#92400e]">الدفع الإلكتروني غير مفعّل. فعّل Paymob من الإعدادات ← الربط.</p>
                                    )}
                                </div>
                            )}
                            <div className="flex flex-wrap gap-2">
                                <Button variant="outline" size="sm" href={invoice.public_link} external icon={<ExternalLink />}>عرض نسخة المشترك</Button>
                                <Button variant="ghost" size="sm" onClick={() => copy(invoice.public_link)} icon={<Copy />}>نسخ الرابط</Button>
                            </div>
                            {can('whatsapp.send') && invoice.billable_type === 'member' && isOpen && !whatsappEnabled && <p className="text-[12px] text-[#9ca3af]">واتساب غير مفعّل لهذا النادي.</p>}
                        </div>
                    </Card>

                    <PaymentReviews reviews={paymentReviews} />

                    {intents.length > 0 && (
                        <Card className="p-4">
                            <h2 className="mb-1 font-bold text-ink">محاولات الدفع الإلكتروني</h2>
                            <p className="mb-3 text-[12px] text-[#9ca3af]">تُؤكَّد الدفعة فقط بإشعار موقَّع من البوابة.</p>
                            {intents.map((it) => {
                                const [tone, text] = intentStatus[it.status] ?? ['gray', it.status];
                                return (
                                    <div key={it.id} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-t border-line py-2 text-[13px]">
                                        <span dir="ltr" className="min-w-0 truncate text-[#6b7280] num">{it.reference}</span>
                                        <span className="text-[#6b7280]">{it.created_at} · {channelLabel[it.channel] ?? it.channel}</span>
                                        <Badge tone={tone}>{text}</Badge>
                                        <span className="tabular-nums">{money(it.amount, currency)}</span>
                                        {it.failure_reason && <p className="w-full text-[12px] text-[#b91c1c]">{it.failure_reason}</p>}
                                    </div>
                                );
                            })}
                        </Card>
                    )}

                    {canVoid && <VoidCard invoice={invoice} />}
                </div>

                <PaperAside className="xl:col-span-2">
                    <PaperPanel paper={paper} printUrl={route('club.invoices.print', invoice.id)} pdfUrl={route('club.papers.pdf', { type: 'invoice', id: invoice.id })} note="الورقة نفسها التي يراها العميل في رابطه وتُطبع وتُنزَّل؛ شكلها من «قوالب الأوراق» في الإعدادات." />
                </PaperAside>
            </div>

            <RecordPaymentModal open={payOpen} onClose={() => setPayOpen(false)} invoice={invoice} currency={currency} accounts={moneyAccounts} />
            <CreditNoteModal open={creditOpen} onClose={() => setCreditOpen(false)} invoice={invoice} currency={currency} canRefund={can('payments.refund')} gateway={hasGatewayPayment} />
            <CreditRefundModal note={refundNote} invoice={invoice} onClose={() => setRefundNote(null)} currency={currency} gateway={hasGatewayPayment} />
            {creditAction?.mode === 'apply' && <CreditApplyModal payment={creditAction.payment} targets={creditTargets} onClose={() => setCreditAction(null)} currency={currency} />}
            {creditAction?.mode === 'refund' && <CreditPayBackModal payment={creditAction.payment} onClose={() => setCreditAction(null)} currency={currency} />}
                    {can('whatsapp.send') && invoice.billable_type === 'member' && invoice.billable_id && (
                <SendInvoiceWhatsApp open={sending} onClose={() => setSending(false)} member={{ id: invoice.billable_id, label: invoice.customer_name }} invoiceId={invoice.id} />
            )}
        </ClubLayout>
    );
}

function Row({ label, value, strong }: { label: string; value: string; strong?: boolean }) {
    return (
        <div className={cn('flex justify-between gap-4', strong && 'font-bold')}>
            <dt className="text-[#71717a]">{label}</dt>
            <dd className="num">{value}</dd>
        </div>
    );
}

/** Cancelling: the reason, then the red button — open only while nothing is paid on it (refund first). */
function VoidCard({ invoice }: { invoice: Invoice }) {
    const form = useForm({ reason: '' });
    return (
        <Card className="p-4">
            <form onSubmit={(e) => { e.preventDefault(); form.post(route('club.invoices.void', invoice.id), { preserveScroll: true }); }} className="flex flex-wrap items-end gap-2">
                <label className="min-w-48 flex-1 text-[13px]">
                    سبب الإلغاء
                    <Input className="mt-1" value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} maxLength={255} required />
                    {form.errors.reason && <span className="mt-1 block text-[12px] text-[#b91c1c]">{form.errors.reason}</span>}
                </label>
                <Button type="submit" variant="danger" loading={form.processing}>إلغاء الفاتورة</Button>
            </form>
            {voidNote(invoice.categories) && <p className="mt-2 text-[12px] text-[#9ca3af]">{voidNote(invoice.categories)}</p>}
        </Card>
    );
}

const methods = [
    { key: 'cash', label: 'نقدًا', icon: Banknote },
    { key: 'card', label: 'بطاقة (جهاز الشبكة)', icon: CreditCard },
    { key: 'bank_transfer', label: 'تحويل بنكي', icon: Wallet },
    { key: 'other', label: 'أخرى', icon: Receipt },
] as const;

/** The kinds of money account each method may land in (as the server checks it). */
const METHOD_KINDS: Record<string, string[]> = { cash: ['cash'], bank_transfer: ['bank'], card: ['card', 'bank'], other: ['cash', 'bank'] };

function RecordPaymentModal({ open, onClose, invoice, currency, accounts }: { open: boolean; onClose: () => void; invoice: Invoice; currency: string; accounts: MoneyAccount[] }) {
    const takesCash = useTakesCash();
    const form = useForm<{ amount: string; method: string; reference: string; notes: string; proof: File | null; client_key: string; account_id: string }>({
        amount: invoice.balance,
        method: takesCash ? 'cash' : 'card',
        reference: '',
        notes: '',
        proof: null,
        client_key: '',
        account_id: '',
    });
    const suiting = accounts.filter((a) => METHOD_KINDS[form.data.method]?.includes(a.kind) && (takesCash || a.kind !== 'cash'));
    const warning = pendingTransferWarning(invoice.pending_transfer, form.data.method, currency);

    // The balance shrinks after each payment; reopening the modal must offer what is left now.
    useEffect(() => {
        // A new key each time it opens: the same form sent twice records one payment (SubmittedOnce).
        if (open) form.setData((d) => ({ ...d, amount: invoice.balance, client_key: clientKey() }));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, invoice.balance]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('club.payments.store', invoice.id), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onClose();
            },
        });
    };

    return (
        <Modal
            open={open}
            onClose={onClose}
            title="تسجيل دفعة"
            footer={
                <>
                    <Button variant="outline" onClick={onClose}>إلغاء</Button>
                    <Button type="submit" form="record-payment" loading={form.processing}>تسجيل</Button>
                </>
            }
        >
            <form id="record-payment" onSubmit={submit} className="space-y-4">
                <div className="rounded-xl bg-brand-50 px-4 py-3 text-sm">
                    المتبقي على الفاتورة: <span className="font-semibold num">{money(invoice.balance, currency)}</span>
                </div>
                <div className="grid grid-cols-2 gap-2">
                    {methods.filter((x) => takesCash || x.key !== 'cash').map(({ key, label: text, icon: Icon }) => (
                        <ChoiceCard key={key} selected={form.data.method === key} onClick={() => form.setData((d) => ({ ...d, method: key, account_id: '' }))} className="flex items-center gap-2 py-2.5 text-sm">
                            <Icon className="size-4" /> {text}
                        </ChoiceCard>
                    ))}
                </div>
                {form.errors.method && <p className="text-xs text-red-600">{form.errors.method}</p>}
                {warning && <Notice tone="amber" icon={<AlertTriangle />}>{warning}</Notice>}
                <Field label="المبلغ" error={form.errors.amount} required>
                    <Input type="number" step="0.001" min="0.001" max={invoice.balance} dir="ltr" value={form.data.amount} onChange={(e) => form.setData('amount', e.target.value)} required />
                </Field>
                {form.data.method === 'card' && (
                    <Field label="رقم العملية من جهاز الشبكة" error={form.errors.reference} required hint="يربط الدفعة بإيصال جهاز البنك">
                        <Input dir="ltr" value={form.data.reference} onChange={(e) => form.setData('reference', e.target.value)} required />
                    </Field>
                )}
                {form.data.method === 'bank_transfer' && (
                    <>
                        <div className="rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-800">التحويل يُسجَّل «بانتظار التأكيد»{activatedBy(invoice.categories) ? ` ولا يتم تفعيل ${activatedBy(invoice.categories)} حتى تؤكده المالية` : ' ولا يُحتسب حتى تؤكده المالية'}.</div>
                        <Field label="رقم مرجع التحويل" error={form.errors.reference}>
                            <Input dir="ltr" value={form.data.reference} onChange={(e) => form.setData('reference', e.target.value)} />
                        </Field>
                        <Field label="إثبات التحويل (صورة أو PDF)" error={form.errors.proof}>
                            <FileInput accept="image/*,application/pdf" file={form.data.proof} onChange={(f) => form.setData('proof', f)} />
                        </Field>
                    </>
                )}
                {(form.data.method === 'cash' || form.data.method === 'other') && (
                    <Field label="مرجع (اختياري)" error={form.errors.reference}>
                        <Input value={form.data.reference} onChange={(e) => form.setData('reference', e.target.value)} />
                    </Field>
                )}
                {suiting.length > 1 && (
                    <Field label="إلى حساب" error={form.errors.account_id} hint="فارغ: الحساب المحدد لهذه الطريقة في الإعدادات المالية.">
                        <Select value={form.data.account_id} onChange={(e) => form.setData('account_id', e.target.value)}>
                            <option value="">الحساب الافتراضي</option>
                            {suiting.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
                        </Select>
                    </Field>
                )}
                <Field label="ملاحظات" error={form.errors.notes}>
                    <Textarea rows={2} value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                </Field>
            </form>
        </Modal>
    );
}

const refundMethods = [
    { key: 'cash', label: 'نقدًا' },
    { key: 'bank_transfer', label: 'تحويل بنكي' },
    { key: 'card', label: 'بطاقة (جهاز الشبكة)' },
    { key: 'other', label: 'أخرى' },
];

/** The refund methods offered: Paymob only when the invoice was paid through it. */
const refundChoices = (gateway: boolean, takesCash: boolean) => [...refundMethods.filter((m) => takesCash || m.key !== 'cash'), ...(gateway ? [{ key: 'paymob', label: 'إلكتروني (Paymob)' }] : [])];

/** A bank transfer out or a refund through Paymob is recorded as waiting until finance confirms it was made. */
function RefundWaits({ method }: { method: string }) {
    if (method !== 'bank_transfer' && method !== 'paymob') return null;

    return (
        <Notice tone="amber">
            {method === 'paymob' ? 'نفّذ الرد من لوحة Paymob، ثم أكّده هنا بمرجعه.' : 'حوّل المبلغ من الحساب البنكي، ثم أكّد التنفيذ هنا.'} يبقى الرد «بانتظار التنفيذ» ولا يدخل الدفاتر حتى التأكيد، ومبلغه محجوز فلا يُرد مرتين.
        </Notice>
    );
}

function CreditNoteModal({ open, onClose, invoice, currency, canRefund, gateway }: { open: boolean; onClose: () => void; invoice: Invoice; currency: string; canRefund: boolean; gateway: boolean }) {
    const paid = Number(invoice.paid_total) > 0;
    // The way it was paid, when money can go back that way (QA FIN-06); cash otherwise. Taken again each time it opens.
    const takesCash = useTakesCash();
    const refundDefault = defaultRefundMethod(invoice.payments, refundChoices(gateway, takesCash).map((c) => c.key));
    const form = useForm({ amount: '', reason: '', refund_now: paid && canRefund, method: refundDefault, reference: '' });
    useEffect(() => {
        if (open) form.setData('method', refundDefault);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, refundDefault]);
    // One key per note: a double click or a retry issues it (and refunds) once.
    const key = useRef(clientKey());
    // What this note refunds now (CreditNoteService): what the customer is owed after it (paid minus the new net
    // total), never more than the note itself. In thousandths, as the server counts.
    const amount = Math.round(Number(form.data.amount || 0) * 1000);
    const owed = Math.min(amount, Math.max(0, Math.round(Number(invoice.paid_total) * 1000) - (Math.round(Number(invoice.net_total) * 1000) - amount))) / 1000;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((x) => ({ ...x, client_key: key.current }));
        form.post(route('club.credit-notes.store', invoice.id), {
            preserveScroll: true,
            onSuccess: () => {
                key.current = clientKey();
                form.reset();
                onClose();
            },
        });
    };

    return (
        <Modal
            open={open}
            onClose={onClose}
            title="إصدار إشعار دائن"
            footer={
                <>
                    <Button variant="outline" onClick={onClose}>إلغاء</Button>
                    <Button type="submit" form="credit-form" loading={form.processing}>إصدار الإشعار</Button>
                </>
            }
        >
            <form id="credit-form" onSubmit={submit} className="space-y-4">
                <div className="rounded-xl bg-brand-50 px-4 py-3 text-sm">
                    صافي الفاتورة الحالي: <span className="font-semibold num">{money(invoice.net_total, currency)}</span>
                    {paid && <> · المدفوع: <span className="num">{money(invoice.paid_total, currency)}</span></>}
                </div>
                <Field label="قيمة الإشعار" error={form.errors.amount} required>
                    <Input type="number" step="0.001" min="0.001" max={invoice.net_total} dir="ltr" value={form.data.amount} onChange={(e) => form.setData('amount', e.target.value)} required />
                </Field>
                <Field label="السبب" error={form.errors.reason} required>
                    <Textarea rows={2} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} required />
                </Field>
                {paid && canRefund && (
                    <div className="space-y-3 rounded-xl border border-line p-3">
                        <label className="flex items-center gap-2 text-sm">
                            <input type="checkbox" className="size-4 accent-[var(--brand)]" checked={form.data.refund_now} onChange={(e) => form.setData('refund_now', e.target.checked)} />
                            رد المبلغ للعميل الآن
                            {owed > 0 && <span className="text-muted">(<span className="num">{money(owed, currency)}</span>)</span>}
                        </label>
                        {form.data.refund_now && (
                            <>
                                <Field label="طريقة الرد" error={form.errors.method}>
                                    <Select value={form.data.method} onChange={(e) => form.setData('method', e.target.value)}>
                                        {refundChoices(gateway, takesCash).map((m) => <option key={m.key} value={m.key}>{m.label}</option>)}
                                    </Select>
                                </Field>
                                <RefundWaits method={form.data.method} />
                                <Field label={form.data.method === 'card' ? 'رقم العملية من جهاز الشبكة' : 'مرجع (اختياري)'} error={form.errors.reference} required={form.data.method === 'card'}>
                                    <Input dir="ltr" value={form.data.reference} onChange={(e) => form.setData('reference', e.target.value)} required={form.data.method === 'card'} />
                                </Field>
                            </>
                        )}
                        {!form.data.refund_now && <p className="text-xs text-muted">يمكن رد المبلغ لاحقًا من قائمة الإشعارات الدائنة.</p>}
                    </div>
                )}
                {activatedBy(invoice.categories) && <p className="text-xs text-muted">الإشعار لا يلغي {activatedBy(invoice.categories)} تلقائيًا. يُلغى من ملف المشتركة إذا لزم.</p>}
            </form>
        </Modal>
    );
}

function CreditRefundModal({ note, invoice, onClose, currency, gateway }: { note: CreditNoteRow | null; invoice: Invoice; onClose: () => void; currency: string; gateway: boolean }) {
    const takesCash = useTakesCash();
    const refundDefault = defaultRefundMethod(invoice.payments, refundChoices(gateway, takesCash).map((c) => c.key));
    const form = useForm({ amount: '', method: refundDefault, reference: '' });
    const key = useRef(clientKey());
    const available = note ? Math.min(Number(note.refundable), Number(invoice.refund_due)).toFixed(3) : '0';

    useEffect(() => {
        if (note) form.setData((d) => ({ ...d, amount: available, method: refundDefault }));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [note?.id, available, refundDefault]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!note) return;
        form.transform((x) => ({ ...x, client_key: key.current }));
        form.post(route('club.credit-notes.refund', note.id), {
            preserveScroll: true,
            onSuccess: () => {
                key.current = clientKey();
                form.reset();
                onClose();
            },
        });
    };

    return (
        <Modal
            open={note !== null}
            onClose={onClose}
            title="رد مبلغ" size="compact"
            footer={
                <>
                    <Button variant="outline" onClick={onClose}>إلغاء</Button>
                    <Button type="submit" form="credit-refund-form" variant="danger" loading={form.processing}>تسجيل الرد</Button>
                </>
            }
        >
            {note && (
                <form id="credit-refund-form" onSubmit={submit} className="space-y-4">
                    <p className="text-sm text-muted">
                        الإشعار <span className="num">{note.number}</span> · المتاح للرد: <span className="num font-medium text-ink">{money(available, currency)}</span>
                    </p>
                    <Field label="مبلغ الرد" error={form.errors.amount} required>
                        <Input type="number" step="0.001" min="0.001" max={available} dir="ltr" value={form.data.amount} onChange={(e) => form.setData('amount', e.target.value)} required />
                    </Field>
                    <Field label="طريقة الرد" error={form.errors.method}>
                        <Select value={form.data.method} onChange={(e) => form.setData('method', e.target.value)}>
                            {refundChoices(gateway, takesCash).map((m) => <option key={m.key} value={m.key}>{m.label}</option>)}
                        </Select>
                    </Field>
                    <RefundWaits method={form.data.method} />
                    <Field label={form.data.method === 'card' ? 'رقم العملية من جهاز الشبكة' : 'مرجع (اختياري)'} error={form.errors.reference} required={form.data.method === 'card'}>
                        <Input dir="ltr" value={form.data.reference} onChange={(e) => form.setData('reference', e.target.value)} required={form.data.method === 'card'} />
                    </Field>
                </form>
            )}
        </Modal>
    );
}

/** Apply a customer's credit to another open invoice of theirs. */
function CreditApplyModal({ payment, targets, onClose, currency }: { payment: PaymentRow; targets: Props['creditTargets']; onClose: () => void; currency: string }) {
    const key = useRef(clientKey());
    const first = targets[0];
    const form = useForm({ invoice_id: first ? String(first.id) : '', amount: first ? Math.min(Number(payment.credit_left), Number(first.balance)).toFixed(3) : '', reason: '' });
    const target = targets.find((t) => String(t.id) === form.data.invoice_id);
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((x) => ({ ...x, client_key: key.current }));
        form.post(route('club.payments.allocate', payment.id), { preserveScroll: true, onSuccess: () => onClose() });
    };

    return (
        <Modal open onClose={onClose} title="تخصيص الرصيد لفاتورة" size="compact"
            footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button type="submit" form="credit-apply" loading={form.processing}>تخصيص</Button></>}>
            <form id="credit-apply" onSubmit={submit} className="space-y-4">
                <p className="text-sm text-muted">الرصيد المتاح: <span className="num font-medium text-ink">{money(payment.credit_left, currency)}</span>. تُسدَّد به فاتورة للعميل نفسه كأي دفعة، ويُفعَّل اشتراكها إن اكتمل سدادها.</p>
                <Field label="الفاتورة" error={form.errors.invoice_id} required>
                    <Select value={form.data.invoice_id} onChange={(e) => {
                        const t = targets.find((x) => String(x.id) === e.target.value);
                        form.setData((d) => ({ ...d, invoice_id: e.target.value, amount: t ? Math.min(Number(payment.credit_left), Number(t.balance)).toFixed(3) : d.amount }));
                    }}>
                        {targets.map((t) => <option key={t.id} value={t.id}>{t.number} — المتبقي {money(t.balance, currency)}</option>)}
                    </Select>
                </Field>
                <Field label="المبلغ" error={form.errors.amount} required>
                    <Input type="number" step="0.001" min="0.001" max={target ? Math.min(Number(payment.credit_left), Number(target.balance)) : undefined} dir="ltr" value={form.data.amount} onChange={(e) => form.setData('amount', e.target.value)} required />
                </Field>
                {payment.gateway && <ReasonField value={form.data.reason} error={form.errors.reason} onChange={(v) => form.setData('reason', v)} />}
            </form>
        </Modal>
    );
}

/** Pay a customer's credit back: at the desk at once, by bank transfer or Paymob once confirmed made. */
function CreditPayBackModal({ payment, onClose, currency }: { payment: PaymentRow; onClose: () => void; currency: string }) {
    const key = useRef(clientKey());
    const takesCash = useTakesCash();
    const form = useForm({ amount: payment.credit_left ?? '', method: payment.gateway ? 'paymob' : takesCash ? 'cash' : 'bank_transfer', reference: '', reason: '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((x) => ({ ...x, client_key: key.current }));
        form.post(route('club.payments.refund-credit', payment.id), { preserveScroll: true, onSuccess: () => onClose() });
    };

    return (
        <Modal open onClose={onClose} title="رد الرصيد الدائن" size="compact"
            footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button type="submit" form="credit-payback" variant="danger" loading={form.processing}>تسجيل الرد</Button></>}>
            <form id="credit-payback" onSubmit={submit} className="space-y-4">
                <p className="text-sm text-muted">الرصيد المتاح: <span className="num font-medium text-ink">{money(payment.credit_left, currency)}</span></p>
                <Field label="مبلغ الرد" error={form.errors.amount} required>
                    <Input type="number" step="0.001" min="0.001" max={payment.credit_left ?? undefined} dir="ltr" value={form.data.amount} onChange={(e) => form.setData('amount', e.target.value)} required />
                </Field>
                <Field label="طريقة الرد" error={form.errors.method}>
                    <Select value={form.data.method} onChange={(e) => form.setData('method', e.target.value)}>
                        {refundChoices(payment.gateway, takesCash).map((m) => <option key={m.key} value={m.key}>{m.label}</option>)}
                    </Select>
                </Field>
                <RefundWaits method={form.data.method} />
                <Field label={form.data.method === 'card' ? 'رقم العملية من جهاز الشبكة' : 'مرجع (اختياري)'} error={form.errors.reference} required={form.data.method === 'card'}>
                    <Input dir="ltr" value={form.data.reference} onChange={(e) => form.setData('reference', e.target.value)} required={form.data.method === 'card'} />
                </Field>
                {payment.gateway && <ReasonField value={form.data.reason} error={form.errors.reason} onChange={(v) => form.setData('reason', v)} />}
            </form>
        </Modal>
    );
}

/** Confirmed online money is applied or paid back only with a reason, kept in the audit trail with who and when. */
function ReasonField({ value, error, onChange }: { value: string; error?: string; onChange: (value: string) => void }) {
    return (
        <Field label="السبب (يُسجَّل في سجل التدقيق)" error={error} required>
            <Input value={value} maxLength={500} onChange={(e) => onChange(e.target.value)} required />
        </Field>
    );
}
