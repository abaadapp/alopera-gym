import { Download, Ellipsis, Share, SquarePlus } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button, Modal } from '@/Components/ui';
import { isAppleMobile, isStandalone, useInstallPrompt } from '@/lib/staff-app';

/**
 * How to put the staff app on this device's home screen: Android and the desktop browsers that can install it do it
 * in one tap (their own install prompt); an iPhone or iPad has no prompt, so the three steps are shown (Safari, or Chrome on iOS 16.4+).
 */
export default function InstallAppModal({ open, onClose, onInstalled }: { open: boolean; onClose: () => void; onInstalled?: () => void }) {
    const { canPrompt, install } = useInstallPrompt();
    const apple = isAppleMobile();
    const installed = isStandalone();

    const installNow = async () => {
        if (await install()) {
            onInstalled?.();
            onClose();
        }
    };

    return (
        <Modal open={open} onClose={onClose} title="تثبيت التطبيق" size="compact" footer={<Button variant="outline" onClick={onClose}>إغلاق</Button>}>
            {installed ? (
                <p className="text-sm text-[#4b4b4b]">التطبيق مثبّت على هذا الجهاز وأنتِ تستخدمينه الآن.</p>
            ) : canPrompt ? (
                <div className="space-y-4">
                    <p className="text-sm text-[#4b4b4b]">تظهر أيقونة النادي على الشاشة الرئيسية، وتفتح اللوحة مباشرة بملء الشاشة كأي تطبيق.</p>
                    <Button onClick={installNow} icon={<Download className="size-4" />} className="w-full">تثبيت الآن</Button>
                </div>
            ) : apple ? (
                <ol className="space-y-3 text-sm text-[#4b4b4b]">
                    <Step n={1}>افتحي هذه الصفحة في <b>Safari</b> (أو <b>Chrome</b> بإصدار iOS 16.4 وما بعده).</Step>
                    <Step n={2}>اضغطي زر المشاركة <Share className="inline size-4 align-[-3px]" aria-label="مشاركة" /> (في Safari أسفل الشاشة، أو أعلاها في الآيباد؛ وفي Chrome بجانب شريط العنوان).</Step>
                    <Step n={3}>اختاري <b>«إضافة إلى الشاشة الرئيسية»</b> <SquarePlus className="inline size-4 align-[-3px]" aria-hidden />، ثم <b>«إضافة»</b>.</Step>
                </ol>
            ) : (
                <ol className="space-y-3 text-sm text-[#4b4b4b]">
                    <Step n={1}>افتحي قائمة المتصفح <Ellipsis className="inline size-4 rotate-90 align-[-3px]" aria-label="القائمة" /> (في Chrome أعلى الشاشة).</Step>
                    <Step n={2}>اختاري <b>«تثبيت التطبيق»</b> أو <b>«إضافة إلى الشاشة الرئيسية»</b>.</Step>
                    <Step n={3}>وافقي، فتظهر أيقونة النادي على الشاشة الرئيسية.</Step>
                </ol>
            )}
        </Modal>
    );
}

function Step({ n, children }: { n: number; children: ReactNode }) {
    return (
        <li className="flex gap-3">
            <span className="grid size-6 shrink-0 place-items-center rounded-full bg-[#111] text-xs font-bold text-white">{n}</span>
            <span className="leading-6">{children}</span>
        </li>
    );
}
