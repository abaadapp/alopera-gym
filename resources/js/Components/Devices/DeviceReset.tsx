import { useState } from 'react';
import { RotateCcw } from 'lucide-react';
import { Badge, Button, Select } from '@/Components/ui';
import { cn } from '@/lib/cn';
import { postJson } from '@/lib/http';

export interface DeviceResetStep { id: number; kind: string; label: string; status: string; status_label: string; return_code: number | null; device: string | null; reset?: boolean }

const STEP_TONE: Record<string, 'gray' | 'blue' | 'green' | 'red' | 'amber'> = { queued: 'gray', sent: 'blue', done: 'green', failed: 'red', expired: 'amber', cancelled: 'gray' };

const PARTS = [
    { key: 'face', label: 'الوجه' },
    { key: 'finger', label: 'الإصبع' },
    { key: 'both', label: 'الاثنين' },
] as const;
type Part = (typeof PARTS)[number]['key'];

/**
 * «إعادة تعيين البصمة» (owner's decision, 2026-12-07): for someone already on the door device, take the face, the finger
 * or both again; the device writes them over the old ones. Their user on the device and any suspend stay as they are.
 * The card that holds it polls while a step is open and passes the reset steps in.
 */
export default function DeviceReset<S>({ url, devices, steps, onState }: {
    url: string;
    devices: { id: number; name: string; online: boolean }[];
    steps: DeviceResetStep[];
    onState: (state: S) => void;
}) {
    const resetSteps = steps.filter((s) => s.reset);
    const running = resetSteps.some((s) => s.status === 'queued' || s.status === 'sent');
    const [open, setOpen] = useState(false);
    const [part, setPart] = useState<Part>('finger');
    const [deviceId, setDeviceId] = useState<number | null>(devices[0]?.id ?? null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    if (devices.length === 0) return null;
    const device = devices.find((d) => d.id === deviceId) ?? devices[0];

    const submit = async () => {
        setBusy(true);
        setError(null);
        const res = await postJson(url, { device_id: device.id, part });
        const body = await res.json().catch(() => null);
        if (res.ok) onState(body as S);
        else setError(body?.message ?? 'تعذّر إرسال الأمر إلى الجهاز.');
        setBusy(false);
    };

    if (!open && !running && resetSteps.length === 0) {
        return <Button size="sm" variant="outline" className="mt-3" icon={<RotateCcw className="size-4" />} onClick={() => setOpen(true)}>إعادة تعيين البصمة</Button>;
    }

    return (
        <div className="mt-4 space-y-3 border-t pt-3 text-sm">
            <p className="flex items-center gap-2 font-medium"><RotateCcw className="size-4" />إعادة تعيين البصمة</p>
            <p className="text-muted">اختر ما يُعاد أخذه واطلب من الشخص الوقوف أمام الجهاز: تُكتب البصمة الجديدة مكان القديمة، ولا يتغيّر شيء آخر.</p>
            <div className="inline-flex rounded-lg border p-0.5" role="radiogroup" aria-label="ما يُعاد">
                {PARTS.map((p) => (
                    <button
                        key={p.key}
                        type="button"
                        role="radio"
                        aria-checked={part === p.key}
                        disabled={running}
                        onClick={() => setPart(p.key)}
                        className={cn('rounded-md px-3 py-1', part === p.key ? 'bg-brand-600 text-white' : 'text-muted hover:text-ink')}
                    >
                        {p.label}
                    </button>
                ))}
            </div>
            {devices.length > 1 && (
                <Select value={device.id} onChange={(e) => setDeviceId(Number(e.target.value))} disabled={running}>
                    {devices.map((d) => <option key={d.id} value={d.id}>{d.name}{d.online ? '' : ' (غير متصل)'}</option>)}
                </Select>
            )}
            {!device.online && <p className="text-amber-700">الجهاز غير متصل الآن: يُرسل الأمر عند اتصاله.</p>}
            {resetSteps.length > 0 && (
                <ol className="space-y-1.5">
                    {resetSteps.map((s) => (
                        <li key={s.id} className="flex items-center justify-between gap-3">
                            <span>{s.label}{devices.length > 1 && s.device ? ` — ${s.device}` : ''}</span>
                            <Badge tone={STEP_TONE[s.status] ?? 'gray'}>{s.status_label}{s.status === 'failed' && s.return_code !== null ? ` (${s.return_code})` : ''}</Badge>
                        </li>
                    ))}
                </ol>
            )}
            {error && <p className="text-xs text-red-600">{error}</p>}
            <Button size="sm" icon={<RotateCcw className="size-4" />} loading={busy || running} disabled={running} onClick={() => void submit()}>
                {resetSteps.length > 0 && !running ? 'إعادة التعيين مرة أخرى' : 'إعادة التعيين'}
            </Button>
        </div>
    );
}
