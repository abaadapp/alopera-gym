import type { FormEvent } from 'react';
import { useForm } from '@inertiajs/react';
import { Banknote, Fingerprint } from 'lucide-react';
import { PageActions, SettingsScreen, SettingsSection } from '@/Components/Settings';
import { Field, Input, Select } from '@/Components/ui';

interface Props {
    settings: { payout_account_id: number | null; punch_window_seconds: number; late_grace_minutes: number; early_leave_grace_minutes: number };
    accounts: { id: number; code: string; name: string; kind: string }[];
}

export default function PayrollSettings({ settings, accounts }: Props) {
    const form = useForm({
        payout_account_id: settings.payout_account_id ? String(settings.payout_account_id) : '',
        punch_window_seconds: String(settings.punch_window_seconds ?? 60),
        late_grace_minutes: String(settings.late_grace_minutes ?? 0),
        early_leave_grace_minutes: String(settings.early_leave_grace_minutes ?? 0),
    });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(route('club.settings.payroll.update'), { preserveScroll: true });
    };

    return (
        <SettingsScreen title="إعدادات الرواتب والحضور">
            <form onSubmit={submit} className="space-y-6">
                <SettingsSection icon={Banknote} title="الرواتب">
                    <div className="space-y-4">
                        <Field label="حساب صرف الرواتب الافتراضي" error={form.errors.payout_account_id} hint="يُقترح عند الصرف؛ الصندوق أو حساب بنكي فقط">
                            <Select value={form.data.payout_account_id} onChange={(e) => form.setData('payout_account_id', e.target.value)} placeholder="بدون">
                                {accounts.map((a) => <option key={a.id} value={a.id}>{a.code} · {a.name}</option>)}
                            </Select>
                        </Field>
                    </div>
                </SettingsSection>
                <SettingsSection icon={Fingerprint} title="حضور الموظفين" description="منفصل عن دخول المشتركين">
                    <Field label="مهلة البصمة المكررة (ثانية)" error={form.errors.punch_window_seconds} hint="بصمة ثانية خلال هذه المهلة تُتجاهل، فلا تُسجَّل انصرافًا فور الحضور. 0 لإيقافها.">
                        <Input type="number" min="0" max="900" dir="ltr" value={form.data.punch_window_seconds} onChange={(e) => form.setData('punch_window_seconds', e.target.value)} />
                    </Field>
                    <div className="mt-4 grid gap-4 sm:grid-cols-2">
                        <Field label="مهلة التأخير (دقيقة)" error={form.errors.late_grace_minutes} hint="دخول خلال هذه المهلة بعد بداية الفترة لا يُحسب تأخيرًا؛ بعدها يُحسب التأخير كاملًا. 0: أي دقيقة تأخير.">
                            <Input type="number" min="0" max="120" dir="ltr" value={form.data.late_grace_minutes} onChange={(e) => form.setData('late_grace_minutes', e.target.value)} />
                        </Field>
                        <Field label="مهلة الخروج المبكر (دقيقة)" error={form.errors.early_leave_grace_minutes} hint="خروج خلال هذه المهلة قبل نهاية الفترة لا يُحسب خروجًا مبكرًا. لا يُخصم شيء من الراتب.">
                            <Input type="number" min="0" max="120" dir="ltr" value={form.data.early_leave_grace_minutes} onChange={(e) => form.setData('early_leave_grace_minutes', e.target.value)} />
                        </Field>
                    </div>
                </SettingsSection>
                <PageActions processing={form.processing} note="القيم الافتراضية لمسيرات الرواتب وتسجيل حضور الموظفين" />
            </form>
        </SettingsScreen>
    );
}
