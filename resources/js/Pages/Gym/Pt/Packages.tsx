import { useState, type FormEvent } from 'react';
import { useForm } from '@inertiajs/react';
import { Check, MessageCircle, Package, Pencil, Plus, Trash2, X } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import { Badge, Button, Card, CardFooter, ConfirmAction, EmptyState, EnglishFields, Field, Input, linesOf, Modal, PageHeader, Select, Tabs, Textarea, Toggle, BackLink } from '@/Components/ui';
import { useCan, useCurrency } from '@/hooks/useShared';
import { money } from '@/lib/format';
import { roleForService, teamFor, type TeamOption } from '@/lib/team';

type Service = 'training' | 'nutrition';

type PtPackage = {
    id: number;
    name: string;
    description: string | null;
    name_en?: string | null;
    description_en?: string | null;
    sessions_count: number;
    session_minutes: number;
    price: string;
    /** Both empty: the package does not expire. Months, when set, decide the end date. */
    validity_days: number | null;
    validity_months: number | null;
    validity_label: string;
    trainer_id: number | null;
    service: Service;
    features: string[] | null;
    features_en: string[] | null;
    sort: number;
    /** «تُضاف المشتركة إلى مجموعة واتساب…»: a note on the website and on her subscription. */
    whatsapp_group: boolean;
    is_public: boolean;
    is_active: boolean;
    giftable?: boolean;
    trainer: string | null;
};

type PackageForm = {
    name: string;
    description: string;
    name_en: string;
    description_en: string;
    sessions_count: number | string;
    session_minutes: number | string;
    price: number | string;
    validity_days: number | string;
    validity_months: number | string;
    trainer_id: number | string | null;
    service: Service;
    features: string[];
    features_en: string[];
    sort: number | string;
    whatsapp_group: boolean;
    is_public: boolean;
    is_active: boolean;
    giftable: boolean;
};

const SERVICE_LABEL: Record<Service, string> = { training: 'التدريب الشخصي', nutrition: 'المتابعة الغذائية' };

const blankFor = (service: Service): PackageForm => ({
    name: '', description: '', name_en: '', description_en: '',
    sessions_count: service === 'nutrition' ? 0 : 8, session_minutes: service === 'nutrition' ? 30 : 60, price: '',
    validity_days: service === 'nutrition' ? '' : 60, validity_months: service === 'nutrition' ? 1 : '',
    trainer_id: null, service, features: [], features_en: [], sort: 0, whatsapp_group: false, is_public: true, is_active: true, giftable: true,
});

export default function PtPackages({ packages, trainers }: { packages: PtPackage[]; trainers: TeamOption[] }) {
    const currency = useCurrency();
    // Opened from «الباقات والأسعار» on one kind (?tab=nutrition): that tab first.
    const [tab, setTab] = useState<Service>(() => (typeof window !== 'undefined' && new URLSearchParams(window.location.search).get('tab') === 'nutrition' ? 'nutrition' : 'training'));
    // Viewing needs pt.view (or scheduling); changing a package, its sessions or its price needs pt.manage.
    const manages = useCan()('pt.manage');
    const [editing, setEditing] = useState<PtPackage | null>(null);
    const [open, setOpen] = useState(false);
    const [featuresEn, setFeaturesEn] = useState('');
    const [feature, setFeature] = useState('');
    const form = useForm<PackageForm>(blankFor('training'));
    const shown = packages.filter((p) => (p.service ?? 'training') === tab);
    const nutrition = form.data.service === 'nutrition';
    const noSessions = Number(form.data.sessions_count) === 0;

    const openForm = (p: PtPackage | null) => {
        setEditing(p);
        form.clearErrors();
        form.setData(p ? {
            name: p.name, description: p.description ?? '', name_en: p.name_en ?? '', description_en: p.description_en ?? '', sessions_count: p.sessions_count, session_minutes: p.session_minutes,
            price: p.price, validity_days: p.validity_days ?? '', validity_months: p.validity_months ?? '', trainer_id: p.trainer_id, service: p.service ?? 'training',
            features: p.features ?? [], features_en: p.features_en ?? [], sort: p.sort ?? 0, whatsapp_group: p.whatsapp_group, is_public: p.is_public, is_active: p.is_active, giftable: p.giftable ?? true,
        } : blankFor(tab));
        setFeaturesEn((p?.features_en ?? []).join('\n'));
        setFeature('');
        setOpen(true);
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => setOpen(false) };
        form.transform((d) => ({ ...d, validity_days: d.validity_days === '' ? null : d.validity_days, validity_months: d.validity_months === '' ? null : d.validity_months }));
        if (editing) form.put(route('club.pt-packages.update', editing.id), options);
        else form.post(route('club.pt-packages.store'), options);
    };

    const addFeature = () => {
        const f = feature.trim();
        if (!f) return;
        form.setData('features', [...form.data.features, f]);
        setFeature('');
    };

    const perSession = Number(form.data.sessions_count) > 0 && form.data.price !== '' ? Number(form.data.price) / Number(form.data.sessions_count) : null;
    const err = form.errors as Record<string, string | undefined>;

    return (
        <ClubLayout title="باقات التدريب الشخصي والتغذية">
            <PageHeader
                back={<BackLink href={route('club.pt.index')}>التدريب الشخصي</BackLink>}
                title="باقات التدريب الشخصي والتغذية"
                subtitle="السعر والجلسات ومدة الباقة وما تشمله — تظهر في صفحة الأسعار على الموقع إن كانت عامة ومتاحة"
                actions={manages ? <Button icon={<Plus className="size-4" />} onClick={() => openForm(null)}>باقة {tab === 'nutrition' ? 'تغذية' : 'تدريب'} جديدة</Button> : undefined}
            />

            <Tabs
                className="mb-4"
                value={tab}
                onChange={setTab}
                tabs={(['training', 'nutrition'] as const).map((key) => ({ key, label: SERVICE_LABEL[key], count: packages.filter((p) => (p.service ?? 'training') === key).length }))}
            />

            {shown.length === 0 ? (
                <Card><EmptyState icon={<Package className="size-6" />} title={tab === 'nutrition' ? 'لا توجد باقات تغذية' : 'لا توجد باقات تدريب'} action={manages ? <Button onClick={() => openForm(null)}>إضافة باقة</Button> : undefined} /></Card>
            ) : (
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    {shown.map((p) => (
                        <Card key={p.id} fill className={p.is_active ? '' : 'opacity-60'}>
                            <div className="flex items-start justify-between gap-2">
                                <div>
                                    <p className="text-[15px] font-semibold text-[#111]">{p.name}</p>
                                    <p className="text-xs text-muted">{p.service === 'nutrition' ? 'تغذية' : 'تدريب شخصي'} · {p.trainer ?? (p.service === 'nutrition' ? 'أي أخصائية' : 'أي مدرب')}</p>
                                </div>
                                <div className="flex flex-col items-end gap-1">
                                    {p.is_public ? <Badge tone="green">في الموقع</Badge> : <Badge tone="gray">داخلية</Badge>}
                                    {!p.is_active && <Badge tone="gray">موقوفة</Badge>}
                                </div>
                            </div>
                            <p className="mt-3 text-[22px] font-bold leading-8 tracking-tight text-[#111]"><span className="num">{money(p.price, currency)}</span></p>
                            <div className="mt-3 grid grid-cols-3 gap-2 text-center">
                                <div className="rounded-xl bg-canvas p-2">
                                    <p className="text-lg font-semibold num">{p.sessions_count}</p>
                                    <p className="text-[11px] text-muted">{p.service === 'nutrition' ? 'جلسة متابعة' : 'جلسة'}</p>
                                </div>
                                <div className="rounded-xl bg-canvas p-2"><p className="text-lg font-semibold num">{p.sessions_count > 0 ? p.session_minutes : '—'}</p><p className="text-[11px] text-muted">دقيقة</p></div>
                                <div className="rounded-xl bg-canvas p-2"><p className="text-sm font-semibold leading-7">{p.validity_label}</p><p className="text-[11px] text-muted">المدة</p></div>
                            </div>
                            {p.features && p.features.length > 0 && (
                                <ul className="mt-3 space-y-1 text-sm text-ink/80">
                                    {p.features.slice(0, 4).map((f, i) => <li key={i} className="flex items-center gap-1.5"><Check className="size-3.5 text-emerald-600" />{f}</li>)}
                                </ul>
                            )}
                            {p.whatsapp_group && <p className="mt-2 flex items-center gap-1.5 text-xs text-emerald-700"><MessageCircle className="size-3.5" />مجموعة واتساب مع أخصائيات التغذية</p>}
                            {p.description && <p className="mt-3 line-clamp-2 text-sm text-muted">{p.description}</p>}
                            {manages && (
                                <CardFooter>
                                    <Button size="sm" variant="outline" icon={<Pencil className="size-3.5" />} onClick={() => openForm(p)}>تعديل</Button>
                                    <ConfirmAction url={route('club.pt-packages.destroy', p.id)} method="delete" title="حذف الباقة" message="الاشتراكات المباعة سابقًا لا تتأثر." variant="ghost" icon={<Trash2 className="size-3.5" />} confirmLabel="حذف">حذف</ConfirmAction>
                                </CardFooter>
                            )}
                        </Card>
                    ))}
                </div>
            )}

            <Modal open={open} onClose={() => setOpen(false)} title={editing ? 'تعديل الباقة' : 'باقة جديدة'} size="wide" footer={
                <>
                    <Button variant="outline" onClick={() => setOpen(false)}>إلغاء</Button>
                    <Button type="submit" form="pkg-form" loading={form.processing}>حفظ</Button>
                </>
            }>
                <form id="pkg-form" onSubmit={submit} className="grid gap-4 sm:grid-cols-2">
                    <Field label="نوع الخدمة" error={err.service} hint="تُحسب عمولة الموظفة بنسبة هذا النوع في ملفها، وتظهر الباقة في مجموعتها على الموقع" className="sm:col-span-2">
                        <div className="grid grid-cols-2 gap-2">
                            {([['training', 'تدريب شخصي'], ['nutrition', 'تغذية']] as const).map(([value, label]) => (
                                <button key={value} type="button" onClick={() => form.setData((d) => ({ ...d, service: value, ...(value === d.service ? {} : value === 'training' ? { validity_months: '', whatsapp_group: false } : { validity_days: '' }) }))}
                                    className={`rounded-xl border px-3 py-2.5 text-sm font-medium transition ${form.data.service === value ? 'border-[#111] bg-[#111] text-white' : 'border-line bg-white text-[#111] hover:bg-canvas'}`}>{label}</button>
                            ))}
                        </div>
                    </Field>
                    <Field label="اسم الباقة" error={err.name} required className="sm:col-span-2">
                        <Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} required autoFocus />
                    </Field>
                    <Field label={`السعر (${currency})`} error={err.price} hint={perSession ? `≈ ${money(perSession, currency)} للجلسة` : undefined}>
                        <Input type="number" step="0.001" min={0} dir="ltr" value={form.data.price} onChange={(e) => form.setData('price', e.target.value)} required />
                    </Field>
                    <Field label={nutrition ? 'عدد جلسات المتابعة' : 'عدد الجلسات'} error={err.sessions_count} hint="0 = بلا جلسات متابعة (استشارة أو ملفات فقط)">
                        <Input type="number" min={0} value={form.data.sessions_count} onChange={(e) => form.setData('sessions_count', e.target.value)} />
                    </Field>
                    {!noSessions && (
                        <Field label="مدة الجلسة (دقيقة)" error={err.session_minutes}>
                            <Input type="number" min={15} max={240} value={form.data.session_minutes} onChange={(e) => form.setData('session_minutes', e.target.value)} />
                        </Field>
                    )}
                    {nutrition ? (
                        <Field label="مدة المتابعة (بالأشهر)" error={err.validity_months} hint="تبدأ يوم التفعيل بعد الدفع. فارغ = بلا مدة">
                            <Input type="number" min={1} max={36} value={form.data.validity_months} onChange={(e) => form.setData('validity_months', e.target.value)} />
                        </Field>
                    ) : (
                        <Field label="الصلاحية (يوم)" error={err.validity_days ?? err.validity_months} hint="تبدأ من تاريخ التفعيل بعد الدفع. فارغ = بلا انتهاء">
                            <Input type="number" min={1} value={form.data.validity_days} onChange={(e) => form.setData('validity_days', e.target.value)} />
                        </Field>
                    )}
                    <Field label={nutrition ? 'الأخصائية' : 'المدرب'} error={err.trainer_id}>
                        <Select value={form.data.trainer_id ?? ''} onChange={(e) => form.setData('trainer_id', e.target.value || null)} placeholder={nutrition ? 'أي أخصائية' : 'أي مدرب'}>
                            {teamFor(trainers, roleForService(form.data.service), form.data.trainer_id).map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
                        </Select>
                    </Field>
                    <Field label="الوصف" error={err.description} className="sm:col-span-2">
                        <Textarea value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} rows={2} />
                    </Field>
                    <Field label="ما تشمله الباقة (تظهر في الموقع)" error={err.features ?? Object.entries(err).find(([k]) => k.startsWith('features.'))?.[1]} className="sm:col-span-2">
                        <div className="flex gap-2">
                            <Input value={feature} onChange={(e) => setFeature(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); addFeature(); } }} placeholder={nutrition ? 'خطة غذائية مخصّصة' : 'برنامج تمارين'} />
                            <Button type="button" variant="secondary" onClick={addFeature}>إضافة</Button>
                        </div>
                        <ul className="mt-2 space-y-1">
                            {form.data.features.map((f, i) => (
                                <li key={i} className="flex items-center justify-between rounded-lg bg-canvas px-3 py-1.5 text-sm">
                                    {f}
                                    <button type="button" onClick={() => form.setData('features', form.data.features.filter((_, j) => j !== i))} className="text-muted hover:text-red-600"><X className="size-3.5" /></button>
                                </li>
                            ))}
                        </ul>
                    </Field>
                    <EnglishFields filled={Boolean(form.data.name_en || form.data.description_en || form.data.features_en.length)} className="sm:col-span-2">
                        <Field label="الاسم بالإنجليزية" error={err.name_en}>
                            <Input dir="ltr" lang="en" maxLength={120} value={form.data.name_en} onChange={(e) => form.setData('name_en', e.target.value)} />
                        </Field>
                        <Field label="الوصف بالإنجليزية" error={err.description_en}>
                            <Textarea dir="ltr" lang="en" rows={2} maxLength={1000} value={form.data.description_en} onChange={(e) => form.setData('description_en', e.target.value)} />
                        </Field>
                        <Field label="ما تشمله بالإنجليزية (سطر لكل بند)" error={err.features_en ?? Object.entries(err).find(([k]) => k.startsWith('features_en.'))?.[1]}>
                            <Textarea dir="ltr" lang="en" rows={3} value={featuresEn} onChange={(e) => { setFeaturesEn(e.target.value); form.setData('features_en', linesOf(e.target.value, 12)); }} />
                        </Field>
                    </EnglishFields>
                    <Field label="الترتيب في الموقع" error={err.sort} hint="الأصغر أولًا">
                        <Input type="number" value={form.data.sort} onChange={(e) => form.setData('sort', e.target.value)} />
                    </Field>
                    <div className="space-y-2 sm:col-span-2">
                        {nutrition && (
                            <Toggle checked={form.data.whatsapp_group} onChange={(v) => form.setData('whatsapp_group', v)} label="مجموعة واتساب مع أخصائيات التغذية"
                                hint="يظهر في الموقع وفي اشتراك المشتركة: «تُضاف المشتركة إلى مجموعة واتساب تفاعلية مع أخصائيات التغذية طوال فترة الاشتراك»" />
                        )}
                        <Toggle checked={form.data.is_public} onChange={(v) => form.setData('is_public', v)} label="تظهر في الموقع" />
                        <Toggle checked={form.data.is_active} onChange={(v) => form.setData('is_active', v)} label="متاحة للبيع" />
                        <Toggle checked={form.data.giftable} onChange={(v) => form.setData('giftable', v)} label="متاحة للإهداء" />
                    </div>
                </form>
            </Modal>
        </ClubLayout>
    );
}
