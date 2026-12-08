import { useState } from 'react';
import { Trash2, X } from 'lucide-react';
import { Badge, Button, Modal } from '@/Components/ui';
import { postJson } from '@/lib/http';
import type { DeviceResetStep } from '@/Components/Devices/DeviceReset';

const STEP_TONE: Record<string, 'gray' | 'blue' | 'green' | 'red' | 'amber'> = { queued: 'gray', sent: 'blue', done: 'green', failed: 'red', expired: 'amber', cancelled: 'gray' };

const open = (s: DeviceResetStep) => s.status === 'queued' || s.status === 'sent';

/** Whether a «حذف من الجهاز» is still waiting for a device: the card that holds it polls while it is. */
export const removalRunning = (removal: DeviceResetStep[] | undefined) => !!removal?.some(open);

/**
 * «حذف من الجهاز» (owner's decision, 2026-12-08): after a confirmation, the person is deleted with their face and finger
 * from every door device they are on. Their past entries and attendance stay; once every device says done they are
 * «not on the device» and can be enrolled again. Shows the result device by device; what still waits for a device that
 * has not connected can be cancelled («إلغاء الحذف»).
 */
export default function DeviceRemove<S>({ url, cancelUrl, name, onDevice, removal, showDevice, onState }: {
    url: string;
    cancelUrl: string;
    name: string;
    onDevice: boolean;
    removal: DeviceResetStep[];
    showDevice: boolean;
    onState: (state: S) => void;
}) {
    const [asking, setAsking] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const running = removalRunning(removal);
    const failed = removal.some((s) => s.status === 'failed' || s.status === 'expired' || s.status === 'cancelled');
    const waiting = removal.some((s) => s.status === 'queued');

    if (!onDevice && removal.length === 0) return null;

    const send = async (to: string) => {
        setBusy(true);
        setError(null);
        const res = await postJson(to, {});
        const body = await res.json().catch(() => null);
        if (res.ok) {
            onState(body as S);
            setAsking(false);
        } else {
            setError(body?.message ?? 'تعذّر إرسال الأمر إلى الجهاز.');
        }
        setBusy(false);
    };

    return (
        <div className="mt-4 space-y-2 border-t pt-3 text-sm">
            {removal.length > 0 && (
                <ul className="space-y-1.5">
                    {removal.map((s) => (
                        <li key={s.id} className="flex items-center justify-between gap-3">
                            <span>{s.label}{showDevice && s.device ? ` — ${s.device}` : ''}</span>
                            <Badge tone={STEP_TONE[s.status] ?? 'gray'}>{s.status_label}{s.status === 'failed' && s.return_code !== null ? ` (${s.return_code})` : ''}</Badge>
                        </li>
                    ))}
                </ul>
            )}
            {!onDevice && !running && <p className="text-muted">حُذف من الجهاز. سجلّ دخوله وحضوره السابق باقٍ.</p>}
            {failed && onDevice && !running && <p className="text-amber-700">لم يُحذف من جهاز أو أكثر: تأكد أن الجهاز متصل ثم اضغط «حذف من الجهاز» مرة أخرى.</p>}
            {waiting && <p className="text-muted">ينتظر الأمر اتصال الجهاز. يمكنك إلغاؤه ما دام لم يُرسل.</p>}
            {onDevice && (
                <Button size="sm" variant="outline" className="text-red-600" icon={<Trash2 className="size-4" />} loading={running} disabled={running} onClick={() => { setError(null); setAsking(true); }}>
                    حذف من الجهاز
                </Button>
            )}
            {waiting && (
                <Button size="sm" variant="ghost" className="ms-2" icon={<X className="size-4" />} loading={busy} onClick={() => void send(cancelUrl)}>
                    إلغاء الحذف
                </Button>
            )}
            {error && !asking && <p className="text-xs text-red-600">{error}</p>}
            <Modal
                open={asking}
                onClose={() => setAsking(false)}
                title="حذف من جهاز البوابة"
                size="confirm"
                footer={
                    <>
                        <Button variant="outline" onClick={() => setAsking(false)}>تراجع</Button>
                        <Button variant="danger" loading={busy} onClick={() => void send(url)}>حذف</Button>
                    </>
                }
            >
                <p className="text-sm text-[#4b4b4b]">سيُحذف {name} من جهاز البوابة مع بصمة الوجه والإصبع، ولن يستطيع الدخول ولا تسجيل الحضور. سجلّه السابق يبقى، ويمكن تسجيله على الجهاز من جديد. هل أنت متأكد؟</p>
                {error && <p className="mt-2 text-sm text-red-600">{error}</p>}
            </Modal>
        </div>
    );
}
