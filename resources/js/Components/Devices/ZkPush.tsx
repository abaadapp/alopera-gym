import { Fragment, type ReactNode } from 'react';
import { AlertTriangle, BellRing, CheckCircle2, Copy, Info, Link2, Lock, Plus, Power, RefreshCw, ShieldCheck, Wifi, WifiOff } from 'lucide-react';
import { Badge, Button, Card, CardHeader, ConfirmAction } from '@/Components/ui';

/** What a ZKTeco PUSH device said about itself (DeviceController::pushDetails). */
export type PushDetails = {
    model: string | null;
    firmware: string | null;
    protocol: string | null;
    attendance_terminal: boolean;
    reads: string[];
    users: number | null;
    fingerprints: number | null;
    faces: number | null;
    records: number | null;
    described: boolean;
    handshake_ago: string | null;
    settings: Record<string, string>;
    stale: boolean;
    handshake_at: string | null;
    commands: DeviceCmd[];
    punches: Punch[];
    unlinked: Unlinked[];
};

/** The device's own commands lately: refresh its settings, restart it. */
export type DeviceCmd = { id: number; kind: 'refresh' | 'reboot'; label: string; status: string; status_label: string; ago: string };

/** One entry record the device sent (DeviceController::punches). */
export type Punch = {
    id: number;
    at: string;
    ago: string;
    pin: string;
    method: string | null;
    who: string | null;
    outcome: 'member' | 'staff' | 'staff_door' | 'unlinked' | 'not_for_staff' | 'before_listing' | 'bad_time';
    outcome_label: string;
    result: 'allowed' | 'denied' | 'duplicate' | null;
    reason: string | null;
};

export type Unlinked = { pin: string; scans: number; last_ago: string };

export type PushDevice = {
    id: number;
    name: string;
    serial_number: string | null;
    is_active: boolean;
    online: boolean;
    last_seen_ago: string | null;
    last_ip: string | null;
    push: PushDetails;
};

export type LineEvent = { id: number; at: string; ago: string; device: string | null; level: 'info' | 'warning' | 'error'; message: string; detail: string | null };
export type Knocking = { serial: string; ip: string | null; ago: string; attendance_terminal: boolean };

function copy(text: string) {
    void navigator.clipboard?.writeText(text);
}

function Fact({ label, children, wide }: { label: string; children: ReactNode; wide?: boolean }) {
    return (
        <div className={`rounded-xl bg-canvas px-3 py-2.5 ${wide ? 'col-span-2' : ''}`}>
            <p className="text-[11px] text-muted">{label}</p>
            <p className="mt-0.5 text-sm font-semibold text-ink num">{children}</p>
        </div>
    );
}

const count = (n: number | null) => (n === null ? '—' : String(n));

/** A device that knocked with a serial nobody listed: the owner adds it with one click, or ignores it. */
export function KnockingDevices({ devices, onAdd }: { devices: Knocking[]; onAdd: (k: Knocking) => void }) {
    if (devices.length === 0) return null;

    return (
        <Card className="mb-6 border-sky-200 bg-sky-50">
            <div className="flex items-start gap-3">
                <BellRing className="mt-0.5 size-5 shrink-0 text-sky-700" />
                <div className="min-w-0 flex-1 space-y-3">
                    <div>
                        <p className="font-semibold text-sky-900">جهاز جديد يحاول الاتصال بالنظام</p>
                        <p className="mt-1 text-sm text-sky-800">رُفض اتصاله لأنه غير مسجّل. إذا كان جهاز النادي فأضفه، وسيتصل خلال دقيقة. إذا لم تعرفه فتجاهل هذه الرسالة.</p>
                    </div>
                    {devices.map((k) => (
                        <div key={k.serial} className="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-white px-3 py-2.5">
                            <div className="text-sm">
                                <p className="font-medium">{k.attendance_terminal ? 'جهاز بصمة ووجه من ZKTeco' : 'جهاز ZKTeco'}</p>
                                <p className="text-xs text-muted">
                                    الرقم التسلسلي <span className="font-mono" dir="ltr">{k.serial}</span> · آخر محاولة {k.ago}
                                </p>
                            </div>
                            <Button size="sm" icon={<Plus className="size-4" />} onClick={() => onAdd(k)}>إضافة هذا الجهاز</Button>
                        </div>
                    ))}
                </div>
            </div>
        </Card>
    );
}

/** One ZKTeco device in the owner's words: is it working, what is it, and what the system does with it. */
export function PushDeviceCard({ device, address }: { device: PushDevice; address: string }) {
    const p = device.push;
    const status = !device.is_active
        ? { tone: 'gray' as const, icon: <WifiOff className="size-4" />, title: 'الجهاز موقوف', text: 'لن يُقبل اتصاله حتى تفعّله من «تعديل».' }
        : device.online
            ? { tone: 'green' as const, icon: <Wifi className="size-4" />, title: 'متصل ويعمل', text: `آخر اتصال ${device.last_seen_ago ?? 'الآن'}` }
            : device.last_seen_ago
                ? { tone: 'amber' as const, icon: <WifiOff className="size-4" />, title: 'غير متصل الآن', text: `آخر اتصال ${device.last_seen_ago}. تأكد أن الجهاز يعمل وأن الإنترنت متصل به.` }
                : { tone: 'amber' as const, icon: <WifiOff className="size-4" />, title: 'بانتظار أول اتصال', text: 'أدخل إعدادات الاتصال أدناه في الجهاز، ثم انتظر دقيقة.' };

    return (
        <Card>
            <CardHeader
                title={<span className="flex items-center gap-2">{device.name}<Badge tone={status.tone}>{status.icon}{status.title}</Badge></span>}
                subtitle={[p.model ?? 'ZKTeco', device.serial_number].filter(Boolean).join(' · ')}
            />
            <p className="-mt-2 mb-4 text-sm text-muted">{status.text}</p>

            {device.is_active && device.last_seen_ago && <DeviceControls device={device} />}

            {p.described ? (
                <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                    <Fact label="الأشخاص المسجّلون فيه">{count(p.users)}</Fact>
                    <Fact label="الوجوه">{count(p.faces)}</Fact>
                    <Fact label="البصمات">{count(p.fingerprints)}</Fact>
                    <Fact label="سجلات حضور في ذاكرته">{count(p.records)}</Fact>
                    <Fact label="يتعرّف على" wide>{p.reads.length ? p.reads.join(' · ') : '—'}</Fact>
                    <Fact label="الاتصال" wide><span className="inline-flex items-center gap-1 text-emerald-700"><Lock className="size-3.5" />مشفّر (HTTPS)</span></Fact>
                    <Fact label="إصدار برنامج الجهاز" wide><span dir="ltr" className="break-all font-mono text-xs">{p.firmware ?? '—'}</span></Fact>
                    <Fact label="عنوان الإنترنت" wide><span dir="ltr" className="font-mono text-xs">{device.last_ip ?? '—'}</span></Fact>
                </div>
            ) : device.last_seen_ago ? (
                <p className="rounded-xl bg-canvas p-3 text-sm text-muted">اتصل الجهاز، وتظهر معلوماته هنا حين يرسلها (عادة خلال دقيقة).</p>
            ) : null}

            <div className="mt-4 space-y-1.5 rounded-xl bg-emerald-50 p-3 text-xs leading-6 text-emerald-900">
                <p className="flex gap-2 font-semibold"><ShieldCheck className="mt-1 size-3.5 shrink-0" />ما يفعله النظام الآن</p>
                <p className="flex gap-2"><CheckCircle2 className="mt-1 size-3.5 shrink-0" />يتابع اتصال الجهاز ويقرأ معلوماته، ويستقبل سجلات الدخول منه.</p>
                <p className="flex gap-2"><CheckCircle2 className="mt-1 size-3.5 shrink-0" />رقم الشخص في الجهاز إذا رُبط بمشترك يُسجَّل دخولًا له حسب اشتراكه، وإذا رُبط بموظف يُسجَّل حضورًا أو انصرافًا.</p>
                <p className="flex gap-2"><CheckCircle2 className="mt-1 size-3.5 shrink-0" />يضيف المشترك الجديد إلى الجهاز ويفتح شاشة تسجيل وجهه وإصبعه فقط حين تضغط الاستقبال «ابدأ على الجهاز» في «تفعيل المشترك»، برقم من 100001 فما فوق، ويُربط به تلقائيًا.</p>
                <p className="flex gap-2"><CheckCircle2 className="mt-1 size-3.5 shrink-0" />يوقف المشترك مؤقتًا أو يعيد تفعيله من ملفه («وسائل الدخول ← جهاز البوابة») دون أن تُمس بصمته.</p>
                <p className="flex gap-2"><CheckCircle2 className="mt-1 size-3.5 shrink-0" />لا يحذف أي شخص أو بصمة أو وجه في الجهاز، ولا يكتب فوق بصمة مسجّلة.</p>
                <p className="flex gap-2"><CheckCircle2 className="mt-1 size-3.5 shrink-0" />البصمات وصور الوجوه تبقى داخل الجهاز ولا تُحفظ في النظام.</p>
                <p className="flex gap-2"><Info className="mt-1 size-3.5 shrink-0" />الجهاز نفسه يقرر فتح الباب الآن. إيقاف المشترك في الجهاز حسب اشتراكه يأتي في خطوة تالية.</p>
            </div>

            <UnlinkedNumbers numbers={p.unlinked} />
            <Punches punches={p.punches} />

            <details className="mt-4 rounded-xl border border-line p-3 text-sm" open={!device.last_seen_ago}>
                <summary className="cursor-pointer font-medium">إعداد الاتصال في الجهاز</summary>
                <p className="mt-2 text-xs text-muted">في الجهاز: القائمة ← COMM. ← Cloud Server Setting، ثم أدخل:</p>
                <dl className="mt-2 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5 text-xs">
                    <dt className="text-muted">Server Mode</dt><dd dir="ltr" className="font-mono">ADMS</dd>
                    <dt className="text-muted">Enable Domain Name</dt><dd dir="ltr" className="font-mono">ON</dd>
                    <dt className="text-muted">Server Address</dt>
                    <dd className="flex items-center gap-2"><span dir="ltr" className="font-mono">{address}</span>
                        <button type="button" onClick={() => copy(address)} aria-label="نسخ"><Copy className="size-3.5 text-muted" /></button>
                    </dd>
                    <dt className="text-muted">Enable Proxy Server</dt><dd dir="ltr" className="font-mono">OFF</dd>
                </dl>
            </details>

            {(p.protocol || Object.keys(p.settings).length > 0) && (
                <details className="mt-2 rounded-xl border border-line p-3 text-sm">
                    <summary className="cursor-pointer font-medium text-muted">تفاصيل تقنية</summary>
                    <dl className="mt-2 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-xs" dir="ltr">
                        <dt className="text-muted">Push protocol</dt><dd className="font-mono">{p.protocol ?? '—'}</dd>
                        <dt className="text-muted">Device type</dt><dd className="font-mono">{p.attendance_terminal ? 'att' : '—'}</dd>
                        {p.handshake_ago && (<><dt className="text-muted">Handshake</dt><dd className="font-mono">{p.handshake_ago}</dd></>)}
                        {Object.entries(p.settings).map(([k, v]) => (
                            <Fragment key={k}><dt className="text-muted">{k}</dt><dd className="break-all font-mono">{v}</dd></Fragment>
                        ))}
                    </dl>
                </details>
            )}
        </Card>
    );
}

/**
 * Have the device take the system's settings again, without going to it: refresh (lighter), or restart (sure). A
 * warning when it shook hands before the system asked for entry records, so it sends none.
 */
function DeviceControls({ device }: { device: PushDevice }) {
    const p = device.push;
    const open = (kind: DeviceCmd['kind']) => p.commands.some((c) => c.kind === kind && (c.status === 'queued' || c.status === 'sent'));

    return (
        <div className={`mb-4 rounded-xl border p-3 text-sm ${p.stale ? 'border-red-200 bg-red-50' : 'border-line'}`}>
            {p.stale ? (
                <>
                    <p className="flex items-center gap-2 font-semibold text-red-900"><AlertTriangle className="size-4" />الجهاز يعمل بإعدادات قديمة ولا يرسل سجلات الدخول</p>
                    <p className="mt-1 text-xs leading-6 text-red-800">
                        آخر مرة أخذ فيها الإعدادات من النظام: <span className="num">{p.handshake_at}</span>. السجلات محفوظة فيه، وتصل للنظام بعد أن يأخذ الإعدادات من جديد.
                        جرّب «تحديث الإعدادات» أولًا، وإن بقيت هذه الرسالة بعد دقيقة فاستخدم «إعادة تشغيل الجهاز».
                    </p>
                </>
            ) : (
                <p className="text-xs text-muted">الجهاز يعمل بإعدادات النظام الحالية{p.handshake_at ? <> منذ <span className="num">{p.handshake_at}</span></> : null}.</p>
            )}
            <div className="mt-2 flex flex-wrap gap-2">
                <ConfirmAction url={route('club.devices.command', device.id)} data={{ kind: 'refresh' }} tone="primary" icon={<RefreshCw className="size-3.5" />}
                    title="تحديث إعدادات الجهاز" message="يطلب النظام من الجهاز أن يأخذ إعداداته من جديد. لا يُحذف شيء من الجهاز، ولا يتوقف عن العمل." confirmLabel="تحديث">
                    {open('refresh') ? 'التحديث بالانتظار…' : 'تحديث الإعدادات'}
                </ConfirmAction>
                <ConfirmAction url={route('club.devices.command', device.id)} data={{ kind: 'reboot' }} icon={<Power className="size-3.5" />}
                    title="إعادة تشغيل الجهاز" message="يُطفأ الجهاز ويعود خلال دقيقة تقريبًا، مثل فصل الكهرباء. لا يُحذف شيء منه: الأشخاص والبصمات والوجوه والسجلات تبقى. البوابة لا تعمل خلال هذه الدقيقة." confirmLabel="إعادة التشغيل">
                    {open('reboot') ? 'إعادة التشغيل بالانتظار…' : 'إعادة تشغيل الجهاز'}
                </ConfirmAction>
            </div>
            {p.commands.length > 0 && (
                <ul className="mt-2 space-y-0.5 text-xs text-muted">
                    {p.commands.map((c) => <li key={c.id}>{c.label}: <span className="font-medium text-ink">{c.status_label}</span> · {c.ago}</li>)}
                </ul>
            )}
        </div>
    );
}

/** Numbers on the device that read someone and are linked to nobody: how to link each one. */
function UnlinkedNumbers({ numbers }: { numbers: Unlinked[] }) {
    if (numbers.length === 0) return null;

    return (
        <div className="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm">
            <p className="flex items-center gap-2 font-semibold text-amber-900"><Link2 className="size-4" />أرقام في الجهاز غير مربوطة بأحد</p>
            <p className="mt-1 text-xs leading-6 text-amber-800">
                كل شخص في الجهاز له رقم (User ID). لربط الرقم بمشترك: صفحة المشترك ← «وسائل الدخول» ← النوع «بصمة» والرقم نفسه.
                لربطه بموظف: «بصمات وبطاقات الموظفين» في هذه الصفحة، النوع «بصمة». بعد الربط تُسجَّل مرات دخوله التالية.
            </p>
            <ul className="mt-2 flex flex-wrap gap-2">
                {numbers.map((n) => (
                    <li key={n.pin} className="rounded-lg bg-white px-2.5 py-1.5 text-xs">
                        <span className="font-mono font-semibold" dir="ltr">{n.pin}</span>
                        <span className="text-muted"> · {n.scans} مرة · آخرها {n.last_ago}</span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

const METHOD: Record<string, string> = { face: 'وجه', fingerprint: 'بصمة', palm: 'كف', card: 'بطاقة', pin: 'رمز', device: '—' };

const OUTCOME_TONE: Record<Punch['outcome'], 'green' | 'amber' | 'gray' | 'red'> = {
    member: 'green', staff: 'green', staff_door: 'gray', unlinked: 'amber', not_for_staff: 'amber', before_listing: 'gray', bad_time: 'red',
};

/** The device's latest entry records and what the system made of each. */
function Punches({ punches }: { punches: Punch[] }) {
    if (punches.length === 0) return null;

    return (
        <details className="mt-4 rounded-xl border border-line p-3 text-sm" open>
            <summary className="cursor-pointer font-medium">آخر سجلات الدخول من الجهاز</summary>
            <ul className="mt-2 divide-y divide-line">
                {punches.map((p) => {
                    const denied = p.result === 'denied';
                    return (
                        <li key={p.id} className="flex flex-wrap items-center gap-x-3 gap-y-1 py-2">
                            <span className="w-28 shrink-0 text-xs text-muted num" title={p.at}>{p.ago}</span>
                            <span className="min-w-0 flex-1">
                                <span className="font-medium">{p.who ?? 'غير مربوط'}</span>
                                <span className="text-xs text-muted"> · رقم <span className="font-mono" dir="ltr">{p.pin}</span>{p.method ? ` · ${METHOD[p.method] ?? p.method}` : ''}</span>
                            </span>
                            <Badge tone={denied ? 'red' : OUTCOME_TONE[p.outcome]}>
                                {p.outcome === 'member' && p.reason ? p.reason : p.outcome_label}
                            </Badge>
                        </li>
                    );
                })}
            </ul>
        </details>
    );
}

const LEVEL: Record<LineEvent['level'], string> = { info: 'bg-emerald-500', warning: 'bg-amber-500', error: 'bg-red-500' };

/** The line's story: connected, new address, refused calls — newest first. */
export function LineEvents({ events }: { events: LineEvent[] }) {
    if (events.length === 0) return null;

    return (
        <Card>
            <CardHeader title="سجل اتصال الأجهزة" subtitle="متى اتصلت الأجهزة، وأي مشكلة في الاتصال" />
            <ul className="divide-y divide-line">
                {events.map((e) => (
                    <li key={e.id} className="flex items-start gap-3 py-2.5 text-sm">
                        <span className={`mt-2 size-2 shrink-0 rounded-full ${LEVEL[e.level]}`} />
                        <div className="min-w-0 flex-1">
                            <p>{e.message}</p>
                            <p className="text-xs text-muted">
                                {e.device ?? '—'}{e.detail ? <> · <span dir="ltr" className="font-mono">{e.detail}</span></> : null}
                            </p>
                        </div>
                        <span className="shrink-0 text-xs text-muted" title={e.at}>{e.ago}</span>
                    </li>
                ))}
            </ul>
        </Card>
    );
}
