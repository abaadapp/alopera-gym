import { useMemo } from 'react';
import { useForm } from '@inertiajs/react';
import { Button, Field, Input, Modal, Select } from '@/Components/ui';
import { useCurrency } from '@/hooks/useShared';
import { money, isoDate } from '@/lib/format';
import { clientKey } from './parts';

/** Pay a supplier bill (or part of it) from a cash box or bank account — a payment actually made, never more than owed. */
export default function PayBill({ bill, accounts, onClose }: { bill: { id: number; number: string; reference: string; supplier: string | null; balance: string; awaiting?: string }; accounts: { id: number; name: string; kind: string }[]; onClose: () => void }) {
    const currency = useCurrency();
    const key = useMemo(clientKey, []);
    const left = Math.round((Number(bill.balance) - Number(bill.awaiting ?? 0)) * 1000) / 1000;
    const form = useForm<{ account_id: string; amount: string; paid_on: string; reference: string; notes: string; client_key: string; receipt: File | null }>({ account_id: String(accounts[0]?.id ?? ''), amount: String(left), paid_on: isoDate(), reference: '', notes: '', client_key: key, receipt: null });
    const bank = accounts.find((a) => String(a.id) === form.data.account_id)?.kind === 'bank';

    return (
        <Modal open onClose={onClose} title={`سداد ${bill.reference} — ${bill.supplier ?? ''}`} footer={<><Button variant="outline" onClick={onClose}>إلغاء</Button><Button loading={form.processing} onClick={() => form.post(route('club.purchases.bills.pay', bill.id), { preserveScroll: true, forceFormData: true, onSuccess: onClose })}>{bank ? 'تسجيل طلب التحويل' : 'تسجيل السداد'}</Button></>}>
            <div className="space-y-4">
                <p className="rounded-[12px] bg-[#fafafa] px-4 py-3 text-[13px]">المتبقي على السند: <span className="font-semibold num">{money(left, currency)}</span>{Number(bill.awaiting ?? 0) > 0 && <span className="text-muted"> (بعد تحويلات بانتظار الاعتماد)</span>}</p>
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label="من حساب" error={form.errors.account_id} required>
                        <Select value={form.data.account_id} onChange={(e) => form.setData('account_id', e.target.value)}>{accounts.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}</Select>
                    </Field>
                    <Field label="المبلغ" error={form.errors.amount} required><Input type="number" min="0" step="0.001" dir="ltr" value={form.data.amount} onChange={(e) => form.setData('amount', e.target.value)} /></Field>
                    <Field label="تاريخ السداد" error={form.errors.paid_on} required><Input type="date" value={form.data.paid_on} onChange={(e) => form.setData('paid_on', e.target.value)} /></Field>
                    <Field label="رقم التحويل أو الشيك" error={form.errors.reference}><Input value={form.data.reference} onChange={(e) => form.setData('reference', e.target.value)} maxLength={120} /></Field>
                </div>
                {bank && (
                    <Field label="إيصال التحويل البنكي" error={(form.errors as Record<string, string>).receipt} hint="صورة أو PDF من تطبيق البنك؛ يمكن رفعه الآن أو لاحقًا.">
                        <Input type="file" accept="image/*,application/pdf" onChange={(e) => form.setData('receipt', e.target.files?.[0] ?? null)} />
                    </Field>
                )}
                <p className="text-[12px] text-[#9ca3af]">{bank
                    ? 'التحويل البنكي: طلب ← رفع إيصال التحويل ← اعتماد. عند الاعتماد فقط يُخصم من الحساب البنكي ويقل الالتزام للمورد.'
                    : 'يُخصم من الصندوق ويقل الالتزام للمورد بقيد واحد؛ الخطأ يُصحَّح بعكس الدفعة لا بحذفها.'}</p>
            </div>
        </Modal>
    );
}
