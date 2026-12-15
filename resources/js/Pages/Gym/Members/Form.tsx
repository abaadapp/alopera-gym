import { useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Camera, Check, HeartPulse, MessageCircle, StickyNote, Tags, UserRound } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import HealthQuestionnaire from '@/Components/HealthQuestionnaire';
import { BackLink, Button, Card, Field, FormSection, Input, PageHeader, Select, Textarea, Toggle } from '@/Components/ui';
import type { Option } from '@/types';
import { useBranchDefault, useShared } from '@/hooks/useShared';
import { IMAGE_ACCEPT, imagesReady, keptHint, localPreview, optimizeSpec, pickImage, withTickets } from '@/lib/image-prep';
import { anyAnswered, healthAnswers, healthErrors, healthPayload, type HealthQuestion } from '@/lib/health';

interface MemberData {
    id: number;
    full_name: string;
    phone: string;
    phone_alt: string | null;
    email: string | null;
    gender: string | null;
    national_id: string | null;
    nationality: string | null;
    address: string | null;
    emergency_contact_name: string | null;
    emergency_contact_phone: string | null;
    goals: string | null;
    source: string | null;
    status: string;
    notes: string | null;
    whatsapp_opt_in: boolean;
    marketing_opt_in: boolean;
    /** The language of her WhatsApp messages. */
    message_language?: 'ar' | 'en' | 'ur';
    branch_id: number | null;
    date_of_birth: string | null;
    health_notes: string | null;
    /** Her health answers, as saved (HealthQuestions). */
    health?: Record<string, { answer: string; detail: string | null }> | null;
    photo_url: string | null;
    photo_download_url?: string | null;
    photo_has_original?: boolean;
}

export const SOURCES: Record<string, string> = {
    walk_in: 'زيارة مباشرة',
    website: 'الموقع الإلكتروني',
    instagram: 'إنستغرام',
    tiktok: 'تيك توك',
    referral: 'ترشيح صديق',
    whatsapp: 'واتساب',
    other: 'أخرى',
};

export default function MemberForm({ member, branches, healthQuestions }: { member: MemberData | null; branches: Option[]; healthQuestions: HealthQuestion[] }) {
    const editing = member !== null;
    const [preview, setPreview] = useState<string | null>(member?.photo_url ?? null);
    // Answered by the staff on her behalf: every question for a new member; an edit sends them only once answered.
    const [health, setHealth] = useState(() => healthAnswers(healthQuestions, member?.health));
    const [healthLocal, setHealthLocal] = useState<Record<string, string>>({});

    const branchDefault = useBranchDefault();
    const form = useForm({
        full_name: member?.full_name ?? '',
        phone: member?.phone ?? '',
        phone_alt: member?.phone_alt ?? '',
        email: member?.email ?? '',
        gender: member?.gender ?? 'female',
        date_of_birth: member?.date_of_birth ?? '',
        national_id: member?.national_id ?? '',
        nationality: member?.nationality ?? 'OM',
        address: member?.address ?? '',
        emergency_contact_name: member?.emergency_contact_name ?? '',
        emergency_contact_phone: member?.emergency_contact_phone ?? '',
        health_notes: member?.health_notes ?? '',
        goals: member?.goals ?? '',
        source: member?.source ?? 'walk_in',
        status: member?.status ?? 'active',
        notes: member?.notes ?? '',
        whatsapp_opt_in: member?.whatsapp_opt_in ?? true,
        marketing_opt_in: member?.marketing_opt_in ?? false,
        message_language: member?.message_language ?? 'ar',
        branch_id: member ? (member.branch_id ? String(member.branch_id) : '') : branchDefault,
        photo: null as File | null,
        photo_preview: null as File | null,
        photo_direct: null as string | null,
        _method: editing ? 'put' : 'post',
    });

    const { media } = useShared();
    const submit = async (e: FormEvent) => {
        e.preventDefault();
        // Every health question answered (a new member, or an edit that touched them): said under each one first.
        const missing = !editing || anyAnswered(health) ? healthErrors(healthQuestions, health) : {};
        setHealthLocal(missing);
        if (Object.keys(missing).length > 0) {
            requestAnimationFrame(() => document.getElementById('health-questions')?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
            return;
        }
        await imagesReady(); // a light copy still being made is sent, not the heavy file
        const url = editing ? route('club.members.update', member.id) : route('club.members.store');
        form.transform((d) => withTickets(anyAnswered(health) ? { ...d, health: healthPayload(health) } : d, ['photo']));
        form.post(url, {
            forceFormData: true,
            // Keep the position only when the form comes back with errors (not on the redirect to the profile).
            preserveScroll: 'errors',
            // On phones the submit button sits far below the fields: bring the first error into view.
            onError: () => requestAnimationFrame(() => document.querySelector('form .text-red-600')?.parentElement?.scrollIntoView({ behavior: 'smooth', block: 'center' })),
        });
    };

    const err = { ...healthLocal, ...(form.errors as Record<string, string | undefined>) };

    return (
        <ClubLayout title={editing ? 'تعديل بيانات مشترك' : 'مشترك جديد'}>
            <PageHeader
                back={<BackLink href={editing ? route('club.members.show', member.id) : route('club.members.index')}>{editing ? 'ملف المشترك' : 'المشتركين'}</BackLink>}
                title={editing ? `تعديل: ${member.full_name}` : 'تسجيل مشترك جديد'}
                subtitle={editing ? 'تحديث البيانات الأساسية والتواصل والموافقات' : 'يُنشأ رقم المشترك تلقائيًا، ثم يُباع الاشتراك من ملفه أو من نقطة البيع'}
            />

            <form onSubmit={submit} className="mx-auto min-w-0 max-w-3xl space-y-5">
                <FormSection icon={UserRound} title="البيانات الأساسية" hint="الاسم ورقم الواتساب مطلوبان؛ البقية تساعد في التواصل والتقارير">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="الاسم الكامل" error={err.full_name} required className="sm:col-span-2">
                            <Input value={form.data.full_name} onChange={(e) => form.setData('full_name', e.target.value)} required autoFocus={!editing} />
                        </Field>
                        <Field label="رقم الهاتف (واتساب)" error={err.phone} required hint="الرقم المحلي يكفي، مثل 9123 4567">
                            <Input dir="ltr" inputMode="tel" value={form.data.phone} onChange={(e) => form.setData('phone', e.target.value)} required />
                        </Field>
                        <Field label="هاتف إضافي" error={err.phone_alt}>
                            <Input dir="ltr" inputMode="tel" value={form.data.phone_alt} onChange={(e) => form.setData('phone_alt', e.target.value)} />
                        </Field>
                        <Field label="البريد الإلكتروني" error={err.email}>
                            <Input type="email" dir="ltr" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} />
                        </Field>
                        <Field label="تاريخ الميلاد" error={err.date_of_birth}>
                            <Input type="date" value={form.data.date_of_birth} onChange={(e) => form.setData('date_of_birth', e.target.value)} />
                        </Field>
                        <Field label="الرقم المدني / الهوية" error={err.national_id}>
                            <Input dir="ltr" value={form.data.national_id} onChange={(e) => form.setData('national_id', e.target.value)} />
                        </Field>
                        <Field label="الجنسية (رمز الدولة)" error={err.nationality} hint="مثل OM أو SA">
                            <Input dir="ltr" maxLength={2} value={form.data.nationality} onChange={(e) => form.setData('nationality', e.target.value.toUpperCase())} />
                        </Field>
                        <Field label="العنوان" error={err.address} className="sm:col-span-2">
                            <Input value={form.data.address} onChange={(e) => form.setData('address', e.target.value)} />
                        </Field>
                    </div>
                </FormSection>

                <FormSection icon={Camera} title="الصورة" hint="تظهر في ملف المشترك وعند الاستقبال">
                    <div className="flex flex-wrap items-start gap-5">
                        <div className="flex size-24 shrink-0 items-center justify-center overflow-hidden rounded-[14px] border border-[#e8e8e8] bg-[#fafafa]">
                            {preview ? <img src={preview} alt="" className="size-full object-contain" /> : <UserRound className="size-8 text-[#d1d5db]" />}
                        </div>
                        <div className="min-w-0 flex-1">
                            <Field error={err.photo ?? err.photo_preview} hint={`صورة واضحة للوجه. ${keptHint(media?.optimize)}`}>
                                <input
                                    type="file"
                                    accept={IMAGE_ACCEPT}
                                    capture="user"
                                    className="input h-auto py-2 file:me-3 file:rounded-lg file:border-0 file:bg-[#111] file:px-4 file:py-2 file:text-white"
                                    onChange={(e) =>
                                        pickImage(e.target.files?.[0] ?? null, (file, source, ticket) => {
                                            form.setData((d) => (source && d.photo !== file ? d : { ...d, photo: file, photo_preview: source, photo_direct: ticket }));
                                            if (file) setPreview(localPreview(file, source));
                                        }, media?.direct ? route('club.members.uploads') : null, optimizeSpec(media?.optimize, 'members'))
                                    }
                                />
                            </Field>
                            {member?.photo_download_url && !form.data.photo && (
                                <a href={member.photo_download_url} className="mt-2 inline-block text-[13px] font-medium text-[#111] underline-offset-2 hover:underline">
                                    {member.photo_has_original ? 'تنزيل الصورة الأصلية' : 'تنزيل الصورة'}
                                </a>
                            )}
                        </div>
                    </div>
                </FormSection>

                <div id="health-questions" className="scroll-mt-24">
                    <FormSection icon={HeartPulse} title="الأسئلة الصحية" hint={editing ? 'تُحفظ مشفّرة. غيّريها إن تغيّر شيء، أو اتركيها كما هي.' : 'اسألي المشتركة وأجيبي عنها: كل سؤال مطلوب. تُحفظ مشفّرة.'}>
                        <HealthQuestionnaire
                            questions={healthQuestions}
                            answers={health}
                            onChange={(a) => { setHealth(a); setHealthLocal({}); }}
                            errors={err}
                            notes={form.data.health_notes}
                            onNotes={(v) => form.setData('health_notes', v)}
                        />
                    </FormSection>
                </div>

                <FormSection icon={HeartPulse} title="الطوارئ والأهداف" hint="من نتصل به عند الحاجة، وما تريد المشتركة الوصول إليه">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="اسم جهة اتصال الطوارئ" error={err.emergency_contact_name}>
                            <Input value={form.data.emergency_contact_name} onChange={(e) => form.setData('emergency_contact_name', e.target.value)} />
                        </Field>
                        <Field label="هاتف الطوارئ" error={err.emergency_contact_phone}>
                            <Input dir="ltr" inputMode="tel" value={form.data.emergency_contact_phone} onChange={(e) => form.setData('emergency_contact_phone', e.target.value)} />
                        </Field>
                        <Field label="الأهداف" error={err.goals} className="sm:col-span-2">
                            <Textarea rows={2} value={form.data.goals} onChange={(e) => form.setData('goals', e.target.value)} placeholder="إنقاص الوزن، لياقة عامة، تقوية…" />
                        </Field>
                    </div>
                </FormSection>

                <FormSection icon={Tags} title="التصنيف" hint="من أين جاء المشترك، وفرعه، وحالة حسابه">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="مصدر التسجيل" error={err.source}>
                            <Select value={form.data.source} onChange={(e) => form.setData('source', e.target.value)}>
                                {Object.entries(SOURCES).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                            </Select>
                        </Field>
                        {branches.length > 1 && (
                            <Field label="الفرع" error={err.branch_id}>
                                <Select value={form.data.branch_id} onChange={(e) => form.setData('branch_id', e.target.value)} placeholder="—">
                                    {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                                </Select>
                            </Field>
                        )}
                        {editing && (
                            <Field label="حالة الحساب" error={err.status} hint="«موقوف» يمنع الدخول والحجز وبيع الاشتراكات">
                                <Select value={form.data.status} onChange={(e) => form.setData('status', e.target.value)}>
                                    <option value="active">نشط</option>
                                    <option value="inactive">غير نشط</option>
                                    <option value="blocked">موقوف</option>
                                </Select>
                            </Field>
                        )}
                    </div>
                </FormSection>

                <FormSection icon={MessageCircle} title="الموافقات" hint="مطلوبة لإرسال رسائل واتساب">
                    <div className="divide-y divide-line">
                        <Toggle checked={form.data.whatsapp_opt_in} onChange={(v) => form.setData('whatsapp_opt_in', v)} label="رسائل الخدمة عبر واتساب" hint="الفواتير، التذكير بالانتهاء، تأكيد الحجوزات" />
                        <Toggle checked={form.data.marketing_opt_in} onChange={(v) => form.setData('marketing_opt_in', v)} label="الرسائل التسويقية والعروض" hint="لا تُرسل الحملات إلا لمن وافق صراحةً" />
                    </div>
                    <Field label="لغة رسائل واتساب" error={err.message_language} hint="تُرسل الفاتورة بقالب هذه اللغة متى اعتمدته Meta؛ وإلا بالقالب العربي المعتمد. الأردية تُرسل بالقالب الإنجليزي." className="mt-3">
                        <Select value={form.data.message_language} onChange={(e) => form.setData('message_language', e.target.value as 'ar' | 'en' | 'ur')}>
                            <option value="ar">العربية</option>
                            <option value="en">English</option>
                            <option value="ur">اردو</option>
                        </Select>
                    </Field>
                </FormSection>

                <FormSection icon={StickyNote} title="ملاحظات داخلية" hint="للموظفين فقط، لا تظهر للمشترك">
                    <Field error={err.notes}>
                        <Textarea rows={3} value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                    </Field>
                </FormSection>

                <Card padded={false} className="mt-6 flex flex-col gap-3 p-4 sm:flex-row sm:justify-end">
                    <Button type="button" variant="outline" className="sm:w-32" href={editing ? route('club.members.show', member.id) : route('club.members.index')}>إلغاء</Button>
                    <Button type="submit" icon={<Check />} className="sm:w-40" loading={form.processing}>{editing ? 'حفظ التغييرات' : 'تسجيل المشترك'}</Button>
                </Card>
            </form>
        </ClubLayout>
    );
}
