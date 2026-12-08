import type { FormEvent } from 'react';
import { useForm } from '@inertiajs/react';
import { CalendarClock, Gift, Sparkles } from 'lucide-react';
import { PageActions, SettingsScreen, SettingsSection } from '@/Components/Settings';
import { Field, Input, Toggle } from '@/Components/ui';

type Settings = { enabled: boolean; points_per_omr: number; value_per_100: string; min_redeem: number; expiry_months: number; code_days: number; earn_on: Record<string, boolean> };

/** نقاط الولاء: how points are earned, what they are worth, when they expire — in plain words for the owner. */
export default function LoyaltySettings({ settings, kinds }: { settings: Settings; kinds: Record<string, string> }) {
    const form = useForm({ ...settings, points_per_omr: String(settings.points_per_omr), value_per_100: String(settings.value_per_100), min_redeem: String(settings.min_redeem), expiry_months: String(settings.expiry_months), code_days: String(settings.code_days) });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(route('club.settings.loyalty.update'), { preserveScroll: true });
    };
    const perOmr = Number(form.data.points_per_omr) || 0;
    const per100 = Number(form.data.value_per_100) || 0;
    // What a member gets back for each rial she pays, as a share: points per rial × the worth of one point.
    const back = perOmr * (per100 / 100) * 100;

    return (
        <SettingsScreen title="نقاط الولاء">
            <form onSubmit={submit} className="space-y-6">
                <SettingsSection icon={Sparkles} title="تشغيل نقاط الولاء" description="تكسب المشتركة نقاطًا على كل فاتورة تدفعها كاملة، وتستبدلها بكود خصم خاص بها">
                    <Toggle checked={form.data.enabled} onChange={(v) => form.setData('enabled', v)} label="تفعيل نقاط الولاء" />
                </SettingsSection>

                <SettingsSection icon={Gift} title="الاكتساب والقيمة">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="النقاط لكل 1 ريال مدفوع" error={form.errors.points_per_omr}><Input type="number" min="1" dir="ltr" value={form.data.points_per_omr} onChange={(e) => form.setData('points_per_omr', e.target.value)} /></Field>
                        <Field label="قيمة 100 نقطة (ريال)" error={form.errors.value_per_100}><Input type="number" min="0.001" step="0.001" dir="ltr" value={form.data.value_per_100} onChange={(e) => form.setData('value_per_100', e.target.value)} /></Field>
                        <Field label="أقل عدد نقاط للاستبدال" error={form.errors.min_redeem}><Input type="number" min="1" dir="ltr" value={form.data.min_redeem} onChange={(e) => form.setData('min_redeem', e.target.value)} /></Field>
                    </div>
                    <p className="mt-3 rounded-xl bg-[#f2f2f0] p-3 text-[13px]">
                        مثال: اشتراك بـ 25 ريال يكسب <b className="num">{Math.floor(25 * perOmr)}</b> نقطة، قيمتها <b className="num">{((Math.floor(25 * perOmr) * per100) / 100).toFixed(3)}</b> ريال — أي يعود للمشتركة نحو <b className="num">{back.toFixed(1)}%</b> مما تدفعه.
                    </p>
                    <p className="mb-2 mt-4 text-[13px] font-medium">تُكتسب النقاط على:</p>
                    <div className="grid gap-2 sm:grid-cols-2">
                        {Object.entries(kinds).map(([key, label]) => (
                            <Toggle key={key} checked={form.data.earn_on[key] ?? false} onChange={(v) => form.setData('earn_on', { ...form.data.earn_on, [key]: v })} label={label} />
                        ))}
                    </div>
                </SettingsSection>

                <SettingsSection icon={CalendarClock} title="الصلاحية">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="صلاحية النقاط (أشهر)" error={form.errors.expiry_months} hint="0 = لا تنتهي. تُستخدم الأقدم أولًا."><Input type="number" min="0" max="60" dir="ltr" value={form.data.expiry_months} onChange={(e) => form.setData('expiry_months', e.target.value)} /></Field>
                        <Field label="صلاحية كود الخصم بعد الاستبدال (يوم)" error={form.errors.code_days}><Input type="number" min="1" max="365" dir="ltr" value={form.data.code_days} onChange={(e) => form.setData('code_days', e.target.value)} /></Field>
                    </div>
                </SettingsSection>
                <PageActions processing={form.processing} note="النقاط تُحسب بعد الدفع الكامل فقط، وتُلغى إذا أُلغيت الفاتورة" />
            </form>
        </SettingsScreen>
    );
}
