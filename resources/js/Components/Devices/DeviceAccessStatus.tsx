import { Badge } from '@/Components/ui';

/** A «إيقاف مؤقت» or «إعادة التفعيل» command, device by device (ZkPushCommands::accessProgress). */
export interface DeviceAccessStep { status: string }

/** Saved and not yet taken by a device (it is offline, or has not asked yet): sent when it connects. */
export const accessWaiting = (access: DeviceAccessStep[]) => access.some((s) => s.status === 'queued');

/** On a device right now, its answer due within a minute: the buttons wait for it. A command still waiting does not
 *  stop the next press — the latest press wins and replaces it (ZkPushCommands::setAccess). */
export const accessSending = (access: DeviceAccessStep[]) => access.some((s) => s.status === 'sent');

/**
 * What the member's file says of her on the door device (RCP-04): what the device does now, not what was pressed. A
 * suspend or a resume that waits for a device that has not taken it says so — the device keeps to the last command it
 * received until it connects — instead of «موقوف مؤقتًا» or «يدخل».
 */
export default function DeviceAccessStatus({ suspended, pin, access, devices }: {
    suspended: boolean;
    pin: string;
    access: DeviceAccessStep[];
    devices: { online: boolean }[];
}) {
    const number = <>رقمه في الجهاز <span className="num">{pin}</span>.</>;

    if (accessWaiting(access)) {
        const offline = devices.some((d) => !d.online);
        return (
            <p className="text-sm">
                <Badge tone="amber">{suspended ? 'الإيقاف بانتظار الجهاز' : 'إعادة التفعيل بانتظار الجهاز'}</Badge>{' '}
                <span className="text-muted">
                    {offline ? 'الجهاز غير متصل الآن. ' : ''}الأمر محفوظ ويُرسل حين يتصل الجهاز، وحتى ذلك الحين يعمل الجهاز على آخر أمر وصله. {number}
                </span>
            </p>
        );
    }
    if (accessSending(access)) {
        return (
            <p className="text-sm">
                <Badge tone="blue">{suspended ? 'الإيقاف على الجهاز الآن' : 'إعادة التفعيل على الجهاز الآن'}</Badge> <span className="text-muted">{number}</span>
            </p>
        );
    }

    return suspended ? (
        <p className="text-sm"><Badge tone="red">موقوف مؤقتًا</Badge> <span className="text-muted">الجهاز لا يُدخله، وبصمته محفوظة فيه. {number}</span></p>
    ) : (
        <p className="text-sm"><Badge tone="green">يدخل</Badge> <span className="text-muted">{number}</span></p>
    );
}
