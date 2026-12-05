import { useCallback, useEffect, useState } from 'react';
import { Fingerprint } from 'lucide-react';
import { Badge, Button, Card } from '@/Components/ui';
import { postJson } from '@/lib/http';

type Step = { id: number; kind: string; label: string; status: string; status_label: string; return_code: number | null; device: string | null };

/** StaffDeviceController::state. */
type StaffDeviceState = {
    has_account: boolean;
    pin: string | null;
    on_device: boolean;
    devices: { id: number; name: string; online: boolean }[];
    members_only: boolean;
    steps: Step[];
};

const STEP_TONE: Record<string, 'gray' | 'blue' | 'green' | 'red' | 'amber'> = { queued: 'gray', sent: 'blue', done: 'green', failed: 'red', expired: 'amber', cancelled: 'gray' };

/**
 * An owner or a user on the gate device, from their staff file: «ابدأ على الجهاز» adds them and opens the device's
 * screen for the face, then a finger — as for a member. Their reads then become their attendance.
 */
export default function StaffDeviceCard({ employeeId }: { employeeId: number }) {
    const [state, setState] = useState<StaffDeviceState | null>(null);
    const [deviceId, setDeviceId] = useState<number | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const load = useCallback(async () => {
        const res = await fetch(route('club.employees.device-enrollment', employeeId), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (res.ok) setState((await res.json()) as StaffDeviceState);
    }, [employeeId]);

    useEffect(() => { void load(); }, [load]);
    useEffect(() => {
        if (state && !deviceId && state.devices.length) setDeviceId(state.devices[0].id);
    }, [state, deviceId]);

    const running = !!state?.steps.some((s) => s.status === 'queued' || s.status === 'sent');
    useEffect(() => {
        if (!running) return;
        const timer = window.setInterval(() => void load(), 2000);
        return () => window.clearInterval(timer);
    }, [running, load]);

    const start = async () => {
        if (!deviceId) return;
        setBusy(true);
        setError(null);
        const res = await postJson(route('club.employees.device-enrollment.store', employeeId), { device_id: deviceId });
        const body = await res.json().catch(() => null);
        if (res.ok) setState(body as StaffDeviceState);
        else setError(body?.message ?? 'تعذّر بدء التسجيل على الجهاز.');
        setBusy(false);
    };

    if (!state) return null;
    const done = state.steps.length > 0 && state.steps.every((s) => s.status === 'done');

    return (
        <Card className="p-6">
            <h3 className="mb-3 flex items-center gap-2 text-sm font-bold text-ink"><Fingerprint className="size-4 text-brand" /> جهاز البوابة</h3>
            {!state.has_account ? (
                <p className="text-sm text-muted">افتح لهذا الموظف حساب دخول من «تعديل» أولًا: الحضور يُسجَّل لصاحب الحساب.</p>
            ) : state.devices.length === 0 ? (
                <p className="text-sm text-amber-700">
                    {state.members_only
                        ? 'جهاز البوابة مخصص للأعضاء فقط. من «التكاملات ← الأجهزة ← تعديل» اجعل «الغرض» «أعضاء وموظفين»، ثم ارجع هنا.'
                        : 'لا يوجد جهاز بوابة يستقبل أوامر من النظام.'}
                </p>
            ) : (
                <div className="space-y-3 text-sm">
                    <p className="text-muted">
                        رقمه في الجهاز <span className="num font-medium text-ink">{state.pin}</span>
                        {state.on_device && ' — مسجّل على الجهاز'}
                    </p>
                    {done && <p className="rounded-lg bg-emerald-50 px-3 py-2 text-emerald-800">تم تسجيل الوجه والإصبع. يُسجَّل حضوره من الجهاز.</p>}
                    {!done && <p className="text-muted">اضغط «ابدأ» واطلب منه الوقوف أمام الجهاز: تُفتح شاشة الوجه ثم الإصبع خلال ثوانٍ.</p>}
                    {state.devices.length > 1 && (
                        <select className="w-full rounded-lg border border-[#d1d5db] px-3 py-2" value={deviceId ?? ''} onChange={(e) => setDeviceId(Number(e.target.value))} disabled={running}>
                            {state.devices.map((d) => <option key={d.id} value={d.id}>{d.name}{d.online ? '' : ' (غير متصل)'}</option>)}
                        </select>
                    )}
                    {state.devices.length === 1 && !state.devices[0].online && <p className="text-amber-700">الجهاز غير متصل الآن: يُرسل الأمر عند اتصاله.</p>}
                    {state.steps.length > 0 && (
                        <ol className="space-y-1.5">
                            {state.steps.map((s) => (
                                <li key={s.id} className="flex items-center justify-between gap-3">
                                    <span>{s.label}</span>
                                    <Badge tone={STEP_TONE[s.status] ?? 'gray'}>{s.status_label}{s.status === 'failed' && s.return_code !== null ? ` (${s.return_code})` : ''}</Badge>
                                </li>
                            ))}
                        </ol>
                    )}
                    {error && <p className="text-xs text-red-600">{error}</p>}
                    <Button icon={<Fingerprint className="size-4" />} loading={busy || running} disabled={!deviceId || running} onClick={start}>
                        {state.steps.length ? 'إعادة التسجيل' : 'ابدأ على الجهاز'}
                    </Button>
                </div>
            )}
        </Card>
    );
}
