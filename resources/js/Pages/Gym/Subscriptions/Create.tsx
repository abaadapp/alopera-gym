import { useEffect, useMemo, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { router, useForm } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, Check, CircleCheckBig, Copy, FileText, Fingerprint, HeartPulse, Link2, Lock, MessageCircle, Plus, Search, Send, UserPlus, UserRound, X } from 'lucide-react';
import ClubLayout from '@/Layouts/ClubLayout';
import HealthQuestionnaire from '@/Components/HealthQuestionnaire';
import PaymentPicker, { paymentNote, type SaleMethod } from '@/Components/Gym/PaymentPicker';
import PrintButton from '@/Components/Printing/PrintButton';
import { clientKey } from '@/Components/Inventory/parts';
import { BackLink, Badge, Button, Card, ChoiceCard, Field, Input, MemberPicker, Notice, PageHeader, Select, SummaryRow, type MemberHit } from '@/Components/ui';
import { useCan, useCurrency } from '@/hooks/useShared';
import { cn } from '@/lib/cn';
import { date, money, whatsappUrl } from '@/lib/format';
import { anyAnswered, anyYes, healthAnswers, healthErrors, healthPayload, type HealthAnswers, type HealthQuestion } from '@/lib/health';
import { label, membershipStatus } from '@/lib/labels';
import { planAccess } from '@/lib/plan-access';
import { defaultMethod, defaultMode, looseErrors, normalizePhone, phoneReady, samePhone, stepForErrors, submitLabel, WIZARD_STEPS } from '@/lib/subscription-wizard';

interface Plan {
    id: number;
    name: string;
    description: string | null;
    price: string;
    signup_fee: string;
    duration_label: string;
    type_label: string;
    sessions_limit: number | null;
    features: string[] | null;
    on_offer: boolean;
    allows_gym: boolean;
    allows_classes: boolean;
}

/** A search hit, with whether she has had a membership (club.members.search). */
type Subscriber = MemberHit & { has_memberships?: boolean };

interface Done {
    membership: { id: number; plan: string; status: string; starts_on: string; ends_on: string; total: string };
    member: { id: number; full_name: string; member_no: string; phone: string; enrolled: boolean };
    invoice: { id: number; number: string; total: string; reachable: boolean } | null;
    payment: { id: number; method: string; amount: string; reachable: boolean } | null;
}

interface Quote {
    price: string;
    signup_fee: string;
    discount: string;
    total: string;
    vat_rate?: number;
    tax?: string;
    due?: string;
    coupon_error: string | null;
    discount_error?: string | null;
    ends_on: string;
}

/** A payment link just sent (SubscriptionWizardController::linkSent). */
interface LinkSent {
    id: number;
    status: 'open' | 'completed' | 'abandoned';
    member: { id: number; full_name: string; member_no: string; phone: string };
    plan: string | null;
    amount: string | null;
    url: string | null;
    membership_id: number | null;
    whatsapp: { sent: boolean; why: string | null };
}

interface Props {
    plans: Plan[];
    earliestStart: string;
    today: string;
    done: Done | null;
    /** Online payment works: the WhatsApp payment link is offered (first). */
    onlinePayments: boolean;
    healthQuestions: HealthQuestion[];
    linkSent: LinkSent | null;
}

/** A registered subscriber's saved health answers (club.members.health). */
interface SavedHealth {
    answers: Record<string, { answer: string; detail: string | null }> | null;
    notes: string | null;
    answered_at: string | null;
    source_label: string | null;
}

/**
 * «اشتراك جديد»: a subscriber (found, or typed in) with her health answers, a plan, the summary and the payment, in
 * four steps — as the website's sign-up (Pages/Site/Join.tsx), in the panel's look. Nothing is sent before the last
 * step; then the server registers the subscriber and either sells the plan and records the whole payment (card or
 * transfer) in one go, or sends her the payment link on WhatsApp and sells nothing until she pays; or does none of it
 * (a refused field sends the user back to the step holding it). No cash here (owner's decision, 2026-12-10). The fifth
 * screen is the sale made, or the link sent.
 */
export default function Create({ plans, earliestStart, today, done, onlinePayments, healthQuestions, linkSent }: Props) {
    if (done) return <DoneView done={done} />;
    if (linkSent) return <LinkSentView link={linkSent} />;

    return <Wizard plans={plans} earliestStart={earliestStart} today={today} onlinePayments={onlinePayments} healthQuestions={healthQuestions} />;
}

function Wizard({ plans, earliestStart, today, onlinePayments, healthQuestions }: Omit<Props, 'done' | 'linkSent'>) {
    const can = useCan();
    const currency = useCurrency();
    const canPick = can('members.view');
    const canCreate = can('members.manage');
    const [who, setWho] = useState<'existing' | 'new'>(canPick ? 'existing' : 'new');
    const [picked, setPicked] = useState<Subscriber | null>(null);
    const [step, setStep] = useState(0);
    const [local, setLocal] = useState<Record<string, string>>({});
    const top = useRef<HTMLDivElement>(null);

    const form = useForm({
        full_name: '',
        phone: '',
        email: '',
        gender: 'female',
        date_of_birth: '',
        national_id: '',
        membership_plan_id: '',
        mode: 'new' as 'new' | 'renewal',
        starts_on: today,
        coupon_code: '',
        discount: '',
        notes: '',
        // The WhatsApp payment link first while online payment works; never cash on this screen.
        payment_method: defaultMethod(onlinePayments) as SaleMethod | '',
        payment_reference: '',
        client_key: clientKey(),
    });
    // Her health answers: typed for a new subscriber (required), loaded for a registered one (changed only by who may
    // edit members, and sent only if changed). Kept apart, so switching between the two loses neither.
    const [typed, setTyped] = useState<{ answers: HealthAnswers; notes: string }>(() => ({ answers: healthAnswers(healthQuestions), notes: '' }));
    const [hers, setHers] = useState<{ answers: HealthAnswers; notes: string; changed: boolean }>(() => ({ answers: healthAnswers(healthQuestions), notes: '', changed: false }));
    const saved = useSavedHealth(who === 'existing' ? picked?.id ?? null : null);
    useEffect(() => {
        setHers({ answers: healthAnswers(healthQuestions, saved.data?.answers), notes: saved.data?.notes ?? '', changed: false });
    }, [saved.data, healthQuestions]);
    const health = who === 'new' ? typed : hers;
    const editHealth = (patch: { answers?: HealthAnswers; notes?: string }) => {
        if (who === 'new') setTyped((h) => ({ ...h, ...patch }));
        else setHers((h) => ({ ...h, ...patch, changed: true }));
        setLocal((l) => Object.fromEntries(Object.entries(l).filter(([k]) => !k.startsWith('health'))));
    };
    const sendsHealth = who === 'new' || (hers.changed && canCreate && anyAnswered(hers.answers));
    const errors = { ...(form.errors as Record<string, string | undefined>), ...local };
    const plan = useMemo(() => plans.find((p) => String(p.id) === form.data.membership_plan_id) ?? null, [plans, form.data.membership_plan_id]);
    const existing = who === 'existing' ? picked : null;
    // A new subscriber has nothing to renew.
    const mode = existing ? form.data.mode : 'new';
    const duplicate = usePhoneOwner(who === 'new' && canPick ? form.data.phone : '');
    const { quote, loading } = useQuote({
        member_id: existing?.id ?? null,
        membership_plan_id: form.data.membership_plan_id,
        coupon_code: form.data.coupon_code,
        discount: can('plans.manage') ? form.data.discount : '',
        starts_on: mode === 'new' ? form.data.starts_on : '',
    });

    const go = (n: number) => {
        setStep(n);
        top.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    // The server refused something: back to the first step that holds it.
    useEffect(() => {
        const n = stepForErrors(form.errors);
        if (n !== null) go(n);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [form.errors]);

    const set = <K extends keyof typeof form.data>(key: K, value: (typeof form.data)[K]) => {
        form.setData((d) => ({ ...d, [key]: value }));
        if (local[key as string]) setLocal(({ [key as string]: _gone, ...rest }) => rest);
    };

    const pick = (m: Subscriber) => {
        setPicked(m);
        setWho('existing');
        form.setData((d) => ({ ...d, mode: defaultMode(m), starts_on: today }));
        setLocal({});
        form.clearErrors();
    };

    /** Light checks before moving on, so a field is fixed where it was typed; the server checks everything again. */
    const check = (n: number): boolean => {
        const e: Record<string, string> = {};
        if (n === 0) {
            if (who === 'existing' && !picked) e.member_id = 'اختر المشترك من نتائج البحث، أو سجّل مشتركًا جديدًا.';
            if (who === 'new') {
                if (!form.data.full_name.trim()) e.full_name = 'اكتب الاسم الكامل.';
                if (!phoneReady(form.data.phone)) e.phone = 'اكتب رقم هاتف صحيحًا (8 أرقام على الأقل).';
                else if (duplicate) e.phone = 'هذا الرقم مسجّل لمشترك آخر: اختره بدل تسجيل مشترك جديد.';
                if (form.data.email && !/^\S+@\S+\.\S+$/.test(form.data.email)) e.email = 'البريد الإلكتروني غير صحيح.';
            }
            // Every health question for a new subscriber; for a registered one, all of them once any was changed.
            if (sendsHealth) Object.assign(e, healthErrors(healthQuestions, health.answers));
        }
        if (n === 1) {
            if (!plan) e.membership_plan_id = 'اختر الباقة.';
            if (mode === 'new' && form.data.starts_on && form.data.starts_on < earliestStart) e.starts_on = 'لا يبدأ الاشتراك قبل أكثر من 7 أيام.';
        }
        if (n === 2) {
            if (quote?.coupon_error) e.coupon_code = quote.coupon_error;
            if (quote?.discount_error) e.discount = quote.discount_error;
        }
        if (n === 3) {
            if (!form.data.payment_method) e.payment_method = 'اختاري طريقة الدفع.';
            if (form.data.payment_method === 'link' && !onlinePayments) e.payment_method = 'الدفع الإلكتروني غير مفعّل، فلا يُرسل رابط دفع.';
            if (form.data.payment_method === 'card' && !form.data.payment_reference.trim()) e.payment_reference = 'أدخل رقم العملية من جهاز الشبكة.';
        }
        setLocal(e);
        return Object.keys(e).length === 0;
    };

    const next = () => { if (check(step)) { form.clearErrors(); go(step + 1); } };
    const back = () => { setLocal({}); go(step - 1); };

    const submit = (e?: FormEvent) => {
        e?.preventDefault();
        if (step < WIZARD_STEPS.length - 1) return next();
        if (![0, 1, 2, 3].every((n) => check(n))) return;
        form.transform((d) => {
            const { full_name, phone, email, gender, date_of_birth, national_id, ...sale } = d;
            const base = existing ? { ...sale, member_id: existing.id } : { ...sale, mode: 'new', full_name, phone, email, gender, date_of_birth, national_id };
            const payload: Record<string, unknown> = sendsHealth ? { ...base, health: healthPayload(health.answers), health_notes: health.notes } : base;
            if (!can('plans.manage')) payload.discount = '';
            return payload as typeof d;
        });
        // A refused sale keeps its key: nothing was recorded, so the corrected form may be sent with it again.
        form.post(route('club.subscriptions.store'), { preserveScroll: true, preserveState: 'errors' });
    };

    const last = step === WIZARD_STEPS.length - 1;
    const due = quote ? quote.due ?? quote.total : plan ? String(Number(plan.price) + Number(plan.signup_fee)) : null;
    const loose = looseErrors(form.errors as Record<string, string | undefined>);

    if (!canPick && !canCreate) return null;

    return (
        <ClubLayout title="اشتراك جديد">
            <div ref={top} className="scroll-mt-20">
                <PageHeader
                    back={canPick ? <BackLink href={route('club.members.index')}>المشتركين</BackLink> : undefined}
                    title="اشتراك جديد"
                    subtitle="المشتركة وأسئلتها الصحية، ثم الباقة، ثم الملخص والدفع: رابط دفع بالواتساب، أو بطاقة أو تحويل. لا يُفعَّل الاشتراك قبل الدفع."
                />

                <StepBar step={step} onGo={go} />

                <form onSubmit={submit} noValidate className="mx-auto mt-5 max-w-3xl space-y-5 pb-6">
                    {loose.length > 0 && <Notice tone="red">{loose.map((m, i) => <p key={i}>{m}</p>)}</Notice>}

                    {step === 0 && (
                        <Card className="space-y-5">
                            {canPick && canCreate && (
                                <div className="grid grid-cols-2 gap-2" role="radiogroup" aria-label="المشترك">
                                    <ChoiceCard selected={who === 'existing'} onClick={() => { setWho('existing'); setLocal({}); }} className="py-2.5 text-center">
                                        <span className="flex items-center justify-center gap-2 text-sm font-medium"><Search className="size-4" />مشترك مسجّل</span>
                                    </ChoiceCard>
                                    <ChoiceCard selected={who === 'new'} onClick={() => { setWho('new'); setLocal({}); }} className="py-2.5 text-center">
                                        <span className="flex items-center justify-center gap-2 text-sm font-medium"><UserPlus className="size-4" />مشترك جديد</span>
                                    </ChoiceCard>
                                </div>
                            )}

                            {who === 'existing' && (
                                <div className="space-y-3">
                                    {picked ? (
                                        <SubscriberCard m={picked} onClear={() => setPicked(null)} />
                                    ) : (
                                        <Field label="ابحث عن المشترك" error={errors.member_id} hint="بالاسم أو رقم الهاتف أو رقم المشترك.">
                                            <MemberPicker onSelect={(m) => pick(m as Subscriber)} autoFocus placeholder="الاسم أو الهاتف أو رقم المشترك…" />
                                        </Field>
                                    )}
                                </div>
                            )}

                            {who === 'new' && (
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <Field label="الاسم الكامل" error={errors.full_name} required className="sm:col-span-2">
                                        <Input value={form.data.full_name} onChange={(e) => set('full_name', e.target.value)} autoComplete="off" autoFocus enterKeyHint="next" />
                                    </Field>
                                    <Field label="رقم الهاتف (واتساب)" error={errors.phone} required hint="الرقم المحلي يكفي، مثل 9123 4567">
                                        <Input dir="ltr" type="tel" inputMode="tel" value={form.data.phone} onChange={(e) => set('phone', e.target.value)} autoComplete="off" enterKeyHint="next" />
                                    </Field>
                                    <Field label="البريد الإلكتروني" error={errors.email} hint="اختياري">
                                        <Input dir="ltr" type="email" inputMode="email" value={form.data.email} onChange={(e) => set('email', e.target.value)} autoComplete="off" />
                                    </Field>
                                    {duplicate && (
                                        <div className="sm:col-span-2">
                                            <Notice tone="amber" icon={<UserRound />}>
                                                <p>هذا الرقم مسجّل للمشترك <b>{duplicate.full_name}</b> (<span className="num">{duplicate.member_no}</span>). اختره ليُباع له الاشتراك بدل تسجيله مرة ثانية.</p>
                                                <Button type="button" size="sm" variant="outline" className="mt-2" onClick={() => pick(duplicate)}>اختيار هذا المشترك</Button>
                                            </Notice>
                                        </div>
                                    )}
                                    <Field label="الجنس" error={errors.gender}>
                                        <Select value={form.data.gender} onChange={(e) => set('gender', e.target.value)}>
                                            <option value="female">أنثى</option>
                                            <option value="male">ذكر</option>
                                        </Select>
                                    </Field>
                                    <Field label="تاريخ الميلاد" error={errors.date_of_birth} hint="اختياري">
                                        <Input type="date" max={today} value={form.data.date_of_birth} onChange={(e) => set('date_of_birth', e.target.value)} />
                                    </Field>
                                    <Field label="الرقم المدني / الهوية" error={errors.national_id} hint="اختياري" className="sm:col-span-2">
                                        <Input dir="ltr" value={form.data.national_id} onChange={(e) => set('national_id', e.target.value)} autoComplete="off" />
                                    </Field>
                                </div>
                            )}
                        </Card>
                    )}

                    {step === 0 && (who === 'new' || picked) && (
                        <Card className="space-y-3">
                            <div>
                                <p className="flex items-center gap-2 text-[15px] font-bold text-ink"><HeartPulse className="size-4 text-[#6d28d9]" />الأسئلة الصحية</p>
                                <p className="mt-0.5 text-[12px] leading-5 text-[#6b7280]">
                                    {who === 'new'
                                        ? 'اسألي المشتركة وأجيبي عنها: كل سؤال مطلوب. تُحفظ مشفّرة في ملفها.'
                                        : saved.loading ? 'جارٍ تحميل إجاباتها…'
                                        : saved.data?.answered_at ? <>إجاباتها المحفوظة ({saved.data.source_label ?? '—'} · <span className="num">{saved.data.answered_at}</span>).{canCreate ? ' عدّليها إن تغيّر شيء.' : ''}</>
                                        : canCreate ? 'لم تُجب بعد. أجيبي عنها الآن إن أمكن، وإلا سألها رابط الدفع قبل أن تدفع.' : 'لم تُجب بعد.'}
                                </p>
                            </div>
                            {who === 'existing' && !canCreate && saved.data?.answers && anyYes(saved.data.answers) && (
                                <Notice tone="amber" icon={<HeartPulse />}>في إجاباتها «نعم»: راجعي ملفها قبل التمرين.</Notice>
                            )}
                            {(who === 'new' || canCreate || saved.data?.answers) && !saved.loading && (
                                <HealthQuestionnaire
                                    questions={healthQuestions}
                                    answers={health.answers}
                                    onChange={(answers) => editHealth({ answers })}
                                    errors={errors}
                                    notes={health.notes}
                                    onNotes={(notes) => editHealth({ notes })}
                                    readOnly={who === 'existing' && !canCreate}
                                />
                            )}
                        </Card>
                    )}

                    {step === 1 && (
                        <div className="space-y-4">
                            {existing && (
                                <Card className="space-y-3">
                                    <p className="text-[13px] text-[#6b7280]">نوع الاشتراك لـ <b className="text-ink">{existing.full_name}</b></p>
                                    <div className="grid grid-cols-2 gap-2">
                                        {(['renewal', 'new'] as const).map((m) => (
                                            <ChoiceCard key={m} selected={form.data.mode === m} onClick={() => set('mode', m)} className="py-2.5 text-center text-sm">
                                                {m === 'renewal' ? 'تجديد (يبدأ بعد الحالي)' : 'اشتراك بتاريخ محدد'}
                                            </ChoiceCard>
                                        ))}
                                    </div>
                                    {form.data.mode === 'renewal' && (
                                        <p className="text-[12px] text-[#6b7280]">
                                            {existing.membership && existing.membership.ends_on >= today
                                                ? <>يبدأ بعد نهاية اشتراكه الحالي ({date(existing.membership.ends_on)})، فلا يضيع منه يوم.</>
                                                : 'لا اشتراك جاريًا له: يبدأ التجديد اليوم.'}
                                        </p>
                                    )}
                                </Card>
                            )}
                            <Field label="الباقة" error={errors.membership_plan_id} required>
                                {plans.length === 0 ? (
                                    <Notice tone="gray">لا توجد باقات نشطة للبيع. أضفها من «الباقات والأسعار».</Notice>
                                ) : (
                                    <div className="grid gap-2 sm:grid-cols-2" role="radiogroup" aria-label="الباقات">
                                        {plans.map((p) => (
                                            <PlanCard key={p.id} plan={p} selected={form.data.membership_plan_id === String(p.id)} onSelect={() => set('membership_plan_id', String(p.id))} />
                                        ))}
                                    </div>
                                )}
                            </Field>
                            {mode === 'new' && (
                                <Card>
                                    <Field label="تاريخ البدء" error={errors.starts_on} hint="اليوم افتراضيًا. يمكن اختيار يوم سابق حتى 7 أيام، أو يوم قادم.">
                                        <Input type="date" min={earliestStart} value={form.data.starts_on} onChange={(e) => set('starts_on', e.target.value)} />
                                    </Field>
                                    {quote && plan && <p className="mt-2 text-[12px] text-[#6b7280]">ينتهي في <span className="num">{date(quote.ends_on)}</span>.</p>}
                                </Card>
                            )}
                        </div>
                    )}

                    {step === 2 && plan && (
                        <div className="grid gap-4 md:grid-cols-5">
                            <Card className="space-y-4 md:col-span-3">
                                <SummaryBlock title="المشترك" onEdit={() => go(0)}>
                                    {existing ? (
                                        <p className="text-sm"><b>{existing.full_name}</b> · <span className="num">{existing.member_no}</span> · <span dir="ltr" className="num">{existing.phone_display}</span></p>
                                    ) : (
                                        <p className="text-sm"><b>{form.data.full_name}</b> · <span dir="ltr" className="num">{form.data.phone}</span> <Badge tone="blue">مشترك جديد</Badge></p>
                                    )}
                                </SummaryBlock>
                                <SummaryBlock title="الباقة" onEdit={() => go(1)}>
                                    <p className="text-sm"><b>{plan.name}</b> · {plan.duration_label}</p>
                                    <p className="text-[12px] text-[#6b7280]">
                                        {mode === 'renewal' ? 'تجديد: يبدأ بعد نهاية الاشتراك الحالي.' : <>من <span className="num">{date(form.data.starts_on || today)}</span>{quote && <> إلى <span className="num">{date(quote.ends_on)}</span></>}</>}
                                    </p>
                                </SummaryBlock>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <Field label="كود الخصم" error={errors.coupon_code ?? quote?.coupon_error ?? undefined} hint="اختياري">
                                        <Input dir="ltr" value={form.data.coupon_code} onChange={(e) => set('coupon_code', e.target.value.toUpperCase())} autoCapitalize="characters" autoComplete="off" />
                                    </Field>
                                    {can('plans.manage') && (
                                        <Field label="خصم يدوي" error={errors.discount ?? quote?.discount_error ?? undefined} hint="اختياري">
                                            <Input type="number" step="0.001" min={0} value={form.data.discount} onChange={(e) => set('discount', e.target.value)} />
                                        </Field>
                                    )}
                                </div>
                                <Field label="ملاحظات" error={errors.notes} hint="اختياري">
                                    <Input value={form.data.notes} onChange={(e) => set('notes', e.target.value)} maxLength={500} />
                                </Field>
                            </Card>
                            <div className="md:col-span-2">
                                <Totals quote={quote} loading={loading} link={form.data.payment_method === 'link'} />
                            </div>
                        </div>
                    )}

                    {step === 3 && plan && (
                        <div className="grid gap-4 md:grid-cols-5">
                            <Card className="md:col-span-3">
                                <PaymentPicker
                                    method={form.data.payment_method}
                                    reference={form.data.payment_reference}
                                    onMethod={(m) => set('payment_method', m)}
                                    onReference={(v) => set('payment_reference', v)}
                                    errors={{ payment_method: errors.payment_method ?? errors.method, payment_reference: errors.payment_reference ?? errors.reference }}
                                    allowCash={false}
                                    allowLink={onlinePayments}
                                    link={{ label: 'إرسال رابط الدفع بالواتساب', hint: 'تصلها رسالة من رقم النادي فيها رابط الدفع، ويُفعَّل الاشتراك بعد دفعها.', first: true }}
                                />
                                {!onlinePayments && (
                                    <p className="mt-3 text-[12px] leading-6 text-[#92400e]">رابط الدفع بالواتساب غير متاح الآن: الدفع الإلكتروني (Paymob) غير مفعّل. النقد من نقطة البيع أو ملف المشتركة.</p>
                                )}
                                <p className="mt-3 text-[12px] leading-6 text-[#6b7280]">{form.data.payment_method === 'link'
                                    ? 'لا يُسجَّل اشتراك ولا فاتورة الآن: يُرسل الرابط إلى واتساب المشتركة، وعند دفعها تُصدر الفاتورة مدفوعة ويُفعَّل الاشتراك تلقائيًا.'
                                    : paymentNote(form.data.payment_method)}</p>
                            </Card>
                            <div className="md:col-span-2">
                                <Totals quote={quote} loading={loading} link={form.data.payment_method === 'link'} />
                            </div>
                        </div>
                    )}

                    {/* Actions: pinned above the phone's bottom bar, under the step on wider screens. */}
                    <div className="sticky bottom-[calc(var(--tabbar,0px)+var(--install-card,0px))] z-10 -mx-4 border-t border-line bg-white/95 px-4 pt-3 pb-3 backdrop-blur sm:static sm:mx-0 sm:border-0 sm:bg-transparent sm:p-0 sm:backdrop-blur-none">
                        <div className="flex items-center gap-3">
                            {step > 0 && (
                                <Button type="button" variant="outline" size="lg" onClick={back} icon={<ArrowRight className="size-4" />} className="shrink-0 max-sm:px-4" aria-label="رجوع"><span className="max-sm:hidden">رجوع</span></Button>
                            )}
                            {plan && due !== null && (
                                <span className="flex min-w-0 flex-col">
                                    <span className="truncate text-[11px] text-[#6b7280]">{plan.name}</span>
                                    <span className="text-base font-bold num">{money(due, currency)}</span>
                                </span>
                            )}
                            <Button type="submit" size="lg" loading={form.processing} disabled={step === 1 && plans.length === 0} className="ms-auto min-w-0 flex-1 sm:max-w-xs">
                                {last
                                    ? <>{submitLabel(form.data.payment_method as 'link' | 'card' | 'bank_transfer' | '')} {form.data.payment_method === 'link' ? <Send className="size-4 max-sm:hidden" /> : <Lock className="size-4 max-sm:hidden" />}</>
                                    : <>التالي <ArrowLeft className="size-4" /></>}
                            </Button>
                        </div>
                    </div>
                </form>
            </div>
        </ClubLayout>
    );
}

/** The four steps, kept in view; a step already done can be opened again. */
function StepBar({ step, onGo }: { step: number; onGo: (n: number) => void }) {
    return (
        <nav aria-label="خطوات الاشتراك" className="sticky top-0 z-10 -mx-4 border-b border-line bg-[#fafafa]/95 px-4 py-3 backdrop-blur sm:mx-auto sm:max-w-3xl sm:rounded-2xl sm:border sm:bg-white">
            <ol className="flex items-start">
                {WIZARD_STEPS.map((name, i) => {
                    const done = i < step;
                    const current = i === step;
                    return (
                        <li key={name} className="flex min-w-0 flex-1 flex-col items-center gap-1.5">
                            <div className="flex w-full items-center">
                                <span className={cn('h-0.5 flex-1 rounded-full', i === 0 ? 'opacity-0' : i <= step ? 'bg-ink' : 'bg-line')} />
                                <button
                                    type="button"
                                    onClick={() => done && onGo(i)}
                                    disabled={!done}
                                    aria-current={current ? 'step' : undefined}
                                    aria-label={name}
                                    className={cn('grid size-9 shrink-0 place-items-center rounded-full text-sm font-bold transition-colors',
                                        current && 'bg-ink text-white ring-4 ring-[#111]/10',
                                        done && 'cursor-pointer bg-emerald-600 text-white',
                                        !current && !done && 'border border-line bg-white text-[#9ca3af]')}
                                >
                                    {done ? <Check className="size-4" strokeWidth={3} /> : <span className="num">{i + 1}</span>}
                                </button>
                                <span className={cn('h-0.5 flex-1 rounded-full', i === WIZARD_STEPS.length - 1 ? 'opacity-0' : i < step ? 'bg-ink' : 'bg-line')} />
                            </div>
                            <span className={cn('truncate text-xs sm:text-[13px]', current ? 'font-bold text-ink' : 'text-[#6b7280]')}>{name}</span>
                        </li>
                    );
                })}
            </ol>
        </nav>
    );
}

/** The subscriber picked: name, number, phone and where her membership stands; «تغيير» searches again. */
function SubscriberCard({ m, onClear }: { m: Subscriber; onClear: () => void }) {
    const [statusLabel, tone] = m.membership ? label(membershipStatus, m.membership.status) : ['بدون اشتراك', 'gray' as const];
    return (
        <div className="flex items-center gap-3 rounded-[12px] border border-ink bg-[#fafafa] p-3">
            {m.photo_url ? <img src={m.photo_url} alt="" className="size-11 rounded-full object-cover" /> : <span className="grid size-11 place-items-center rounded-full bg-brand-50 text-brand"><UserRound className="size-5" /></span>}
            <span className="min-w-0 flex-1">
                <span className="block truncate text-[15px] font-semibold text-ink">{m.full_name}</span>
                <span className="block text-[12px] text-[#6b7280]"><span className="num">{m.member_no}</span> · <span dir="ltr" className="num">{m.phone_display}</span></span>
                <span className="mt-1 flex flex-wrap items-center gap-1.5 text-[12px] text-[#6b7280]">
                    <Badge tone={tone}>{statusLabel}</Badge>
                    {m.membership && <span>{m.membership.plan} · <span className="whitespace-nowrap">حتى <span className="num">{date(m.membership.ends_on)}</span></span></span>}
                </span>
            </span>
            <Button type="button" size="sm" variant="ghost" icon={<X className="size-4" />} onClick={onClear}>تغيير</Button>
        </div>
    );
}

/** A plan to choose: its name, price and length, and what it gives (the owner's «صلاحيات الباقة»). */
function PlanCard({ plan, selected, onSelect }: { plan: Plan; selected: boolean; onSelect: () => void }) {
    const currency = useCurrency();
    const access = planAccess(plan);
    const say = (x: { text: string; vars?: Record<string, number> }) => x.text.replace(/:(\w+)/g, (_, k: string) => String(x.vars?.[k] ?? ''));
    return (
        <ChoiceCard selected={selected} onClick={onSelect} disabled={!plan.on_offer} className="flex h-full flex-col gap-1.5">
            <span className="flex w-full items-start justify-between gap-2">
                <span className="min-w-0 flex-1">
                    <span className="block text-[15px] font-semibold">{plan.name}</span>
                    <span className="block text-[12px] text-[#6b7280]">{plan.type_label} · {plan.duration_label}</span>
                </span>
                <span className="shrink-0 text-end">
                    <span className="block text-[17px] font-bold num">{money(plan.price, currency)}</span>
                    {Number(plan.signup_fee) > 0 && <span className="block text-[11px] text-[#6b7280]">+ رسوم تسجيل <span className="num">{money(plan.signup_fee, currency)}</span> لأول اشتراك</span>}
                </span>
            </span>
            {access.included.length > 0 && <span className="block text-[12px] font-medium text-[#374151]">{access.included.map(say).join(' · ')}</span>}
            {access.notes.map((x, i) => <span key={i} className="block text-[12px] text-[#6b7280]">{say(x)}</span>)}
            {!plan.on_offer && <Badge tone="amber" className="self-start">خارج فترة العرض</Badge>}
        </ChoiceCard>
    );
}

function SummaryBlock({ title, onEdit, children }: { title: string; onEdit: () => void; children: ReactNode }) {
    return (
        <div className="space-y-1 border-b border-line pb-3">
            <div className="flex items-center justify-between">
                <span className="text-[12px] font-semibold text-[#9ca3af]">{title}</span>
                <button type="button" onClick={onEdit} className="text-[13px] font-medium text-ink underline underline-offset-4">تعديل</button>
            </div>
            {children}
        </div>
    );
}

/** The price as the sale will make it (MembershipController::quote): the plan, a first one's signup fee, the discounts, VAT. */
function Totals({ quote, loading, link = false }: { quote: Quote | null; loading: boolean; link?: boolean }) {
    const currency = useCurrency();
    return (
        <Card className="space-y-1">
            <p className="mb-2 text-[13px] font-semibold text-ink">الإجمالي</p>
            {!quote ? (
                <p className="text-sm text-[#9ca3af]">{loading ? 'جارٍ حساب السعر…' : '—'}</p>
            ) : (
                <>
                    <SummaryRow label="سعر الباقة" value={money(quote.price, currency)} />
                    {Number(quote.signup_fee) > 0 && <SummaryRow label="رسوم التسجيل (أول اشتراك)" value={money(quote.signup_fee, currency)} />}
                    {Number(quote.discount) > 0 && <SummaryRow label="الخصم" value={`− ${money(quote.discount, currency)}`} />}
                    {Number(quote.tax ?? 0) > 0 && (
                        <>
                            <SummaryRow label="الإجمالي قبل الضريبة" value={money(quote.total, currency)} />
                            <SummaryRow label={<>ضريبة القيمة المضافة (<span className="num">{quote.vat_rate}%</span>)</>} value={money(quote.tax ?? 0, currency)} />
                        </>
                    )}
                    <SummaryRow label={link ? 'مبلغ رابط الدفع' : 'المطلوب دفعه'} value={money(quote.due ?? quote.total, currency)} strong />
                    {link && <p className="pt-1 text-[12px] leading-5 text-[#6b7280]">تدفعه المشتركة من الرابط؛ لا يُسجَّل شيء قبل دفعها.</p>}
                </>
            )}
        </Card>
    );
}

/** The sale made: the membership is active and paid; its receipt, its invoice, the door's enrollment, her file, another sale. */
function DoneView({ done }: { done: Done }) {
    const can = useCan();
    const currency = useCurrency();
    const [statusLabel, tone] = label(membershipStatus, done.membership.status);
    // A renewal paid early waits for the current period to end, and starts on its own.
    const scheduled = done.membership.status === 'scheduled';
    // A new member's membership waits for her first day (2026-12-10): it starts when she comes, not on these dates.
    const waiting = Boolean((done.membership as { waiting?: boolean }).waiting);
    return (
        <ClubLayout title="تم الاشتراك">
            <div className="mx-auto max-w-2xl py-4">
                <Card className="text-center">
                    <span className="mx-auto grid size-14 place-items-center rounded-full bg-emerald-50 text-emerald-600"><CircleCheckBig className="size-8" /></span>
                    <h1 className="mt-3 text-xl font-bold text-ink">{scheduled ? 'تم الدفع والاشتراك' : 'تم الدفع وتفعيل الاشتراك'}</h1>
                    <p className="mt-1 text-[13px] text-[#6b7280]">
                        <b className="text-ink">{done.member.full_name}</b> · <span className="num">{done.member.member_no}</span>
                    </p>
                    {waiting ? (
                        <p className="mt-1 text-[13px] text-[#6b7280]">يبدأ من أول يوم تحضر فيه وتُفعَّل بصمتها، وتُحسب مدته من ذلك اليوم.</p>
                    ) : scheduled && <p className="mt-1 text-[13px] text-[#6b7280]">يبدأ تلقائيًا في <span className="num">{date(done.membership.starts_on)}</span> بعد نهاية اشتراكه الحالي.</p>}
                    <div className="mx-auto mt-5 max-w-sm space-y-0 text-start">
                        <SummaryRow label="الباقة" value={done.membership.plan} />
                        <SummaryRow label="يبدأ" value={waiting ? 'بأول حضور' : <span className="num">{date(done.membership.starts_on)}</span>} />
                        {!waiting && <SummaryRow label="ينتهي" value={<span className="num">{date(done.membership.ends_on)}</span>} />}
                        <SummaryRow label="الحالة" value={<Badge tone={tone}>{statusLabel}</Badge>} />
                        {done.payment && <SummaryRow label="المدفوع" value={money(done.payment.amount, currency)} strong />}
                    </div>
                    <div className="mt-6 flex flex-wrap justify-center gap-2">
                        {done.payment?.reachable && can('papers.print') && (
                            <PrintButton url={route('club.payments.receipt', done.payment.id)} title={`receipt-${done.payment.id}`} variant="outline">طباعة الإيصال</PrintButton>
                        )}
                        {done.invoice?.reachable && can('invoices.view') && (
                            <Button variant="outline" href={route('club.invoices.show', done.invoice.id)} icon={<FileText className="size-4" />}>الفاتورة <span className="num">{done.invoice.number}</span></Button>
                        )}
                        {can('members.manage') && !done.member.enrolled && (
                            <Button variant="outline" href={route('club.members.device-enrollment', done.member.id)} icon={<Fingerprint className="size-4" />}>تسجيل الوجه والبصمة</Button>
                        )}
                        {can('members.view') && (
                            <Button variant="outline" href={route('club.members.show', done.member.id)} icon={<UserRound className="size-4" />}>ملف المشترك</Button>
                        )}
                        <Button onClick={() => router.visit(route('club.subscriptions.create'))} icon={<Plus className="size-4" />}>اشتراك جديد</Button>
                    </div>
                </Card>
            </div>
        </ClubLayout>
    );
}

/**
 * The registered subscriber whose phone is the one being typed for a new one (club.members.search, then the exact
 * number), so the same person is not registered twice.
 */
function usePhoneOwner(phone: string): Subscriber | null {
    const [owner, setOwner] = useState<Subscriber | null>(null);
    useEffect(() => {
        if (!phoneReady(phone)) {
            setOwner(null);
            return;
        }
        const controller = new AbortController();
        const id = setTimeout(async () => {
            try {
                // The local part finds her however the number was stored; the exact number decides.
                const res = await fetch(route('club.members.search', { q: normalizePhone(phone).slice(-8) }), { headers: { Accept: 'application/json' }, signal: controller.signal });
                if (res.ok) setOwner(samePhone(phone, (await res.json()) as Subscriber[]));
            } catch {
                /* aborted */
            }
        }, 350);
        return () => {
            clearTimeout(id);
            controller.abort();
        };
    }, [phone]);
    return owner;
}

function useQuote(params: { member_id: number | null; membership_plan_id: string; coupon_code: string; discount: string; starts_on: string }) {
    const [quote, setQuote] = useState<Quote | null>(null);
    const [loading, setLoading] = useState(false);
    const { member_id, membership_plan_id, coupon_code, discount, starts_on } = params;

    useEffect(() => {
        if (!membership_plan_id) {
            setQuote(null);
            return;
        }
        const controller = new AbortController();
        const id = setTimeout(async () => {
            setLoading(true);
            try {
                const query: Record<string, string | number> = { membership_plan_id };
                if (member_id) query.member_id = member_id;
                if (coupon_code.trim()) query.coupon_code = coupon_code.trim();
                if (Number(discount) > 0) query.discount = discount;
                if (starts_on) query.starts_on = starts_on;
                const res = await fetch(route('club.memberships.quote', query), { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal });
                if (res.ok) setQuote(await res.json());
            } catch {
                /* aborted */
            } finally {
                setLoading(false);
            }
        }, 300);
        return () => {
            clearTimeout(id);
            controller.abort();
        };
    }, [member_id, membership_plan_id, coupon_code, discount, starts_on]);

    return { quote, loading };
}

/** A registered subscriber's saved health answers, once she is picked (club.members.health). */
function useSavedHealth(memberId: number | null): { data: SavedHealth | null; loading: boolean } {
    const [state, setState] = useState<{ data: SavedHealth | null; loading: boolean }>({ data: null, loading: false });
    useEffect(() => {
        if (!memberId) {
            setState({ data: null, loading: false });
            return;
        }
        const controller = new AbortController();
        setState({ data: null, loading: true });
        fetch(route('club.members.health', memberId), { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal })
            .then(async (res) => setState({ data: res.ok ? ((await res.json()) as SavedHealth) : null, loading: false }))
            .catch(() => { /* aborted */ });
        return () => controller.abort();
    }, [memberId]);
    return state;
}

/**
 * The payment link sent: to whom, for what and how much; whether WhatsApp took it (and why not, with her number's
 * own WhatsApp to send it from this phone); the link to copy. Nothing is sold until she pays.
 */
function LinkSentView({ link }: { link: LinkSent }) {
    const can = useCan();
    const currency = useCurrency();
    const [copied, setCopied] = useState(false);
    const first = link.member.full_name.trim().split(' ')[0];
    const text = link.url ? `مرحبًا ${first}، رابط دفع اشتراكك${link.plan ? ` في باقة ${link.plan}` : ''}${link.amount ? ` بمبلغ ${money(link.amount, currency)}` : ''}: ${link.url} — يتفعّل اشتراكك فور الدفع.` : '';
    const paid = link.status === 'completed';
    return (
        <ClubLayout title="رابط الدفع">
            <div className="mx-auto max-w-2xl py-4">
                <Card className="text-center">
                    <span className={cn('mx-auto grid size-14 place-items-center rounded-full', paid ? 'bg-emerald-50 text-emerald-600' : 'bg-blue-50 text-blue-600')}>
                        {paid ? <CircleCheckBig className="size-8" /> : <Link2 className="size-7" />}
                    </span>
                    <h1 className="mt-3 text-xl font-bold text-ink">
                        {paid ? 'دفعت المشتركة وفُعّل الاشتراك' : link.status === 'abandoned' ? 'أُلغي رابط الدفع' : link.whatsapp.sent ? 'أُرسل رابط الدفع بالواتساب' : 'أُنشئ رابط الدفع'}
                    </h1>
                    <p className="mt-1 text-[13px] text-[#6b7280]">
                        <b className="text-ink">{link.member.full_name}</b> · <span className="num">{link.member.member_no}</span>
                    </p>
                    <div className="mx-auto mt-5 max-w-sm space-y-0 text-start">
                        {link.plan && <SummaryRow label="الباقة" value={link.plan} />}
                        {link.amount && <SummaryRow label="المبلغ" value={money(link.amount, currency)} strong />}
                    </div>
                    {link.status === 'open' && (
                        <div className="mx-auto mt-5 max-w-md space-y-3 text-start">
                            {link.whatsapp.sent ? (
                                <Notice tone="green" icon={<MessageCircle />}>أُرسل الرابط إلى واتسابها من رقم النادي. لا يُباع شيء قبل الدفع: تُصدر الفاتورة ويُفعَّل الاشتراك تلقائيًا عند دفعها، وتجيب عن أسئلتها الصحية قبل الدفع إن لزم.</Notice>
                            ) : (
                                <Notice tone="amber" icon={<MessageCircle />}>{link.whatsapp.why} أرسليه لها من جوالك بالزر أدناه.</Notice>
                            )}
                            {link.url && <p dir="ltr" className="truncate rounded-lg bg-[#f5f5f5] px-3 py-2 text-[12px] text-[#1d4ed8]">{link.url}</p>}
                        </div>
                    )}
                    <div className="mt-6 flex flex-wrap justify-center gap-2">
                        {link.url && (
                            <>
                                <Button variant="outline" icon={<Copy className="size-4" />} onClick={() => { void navigator.clipboard?.writeText(link.url!); setCopied(true); }}>{copied ? 'تم النسخ' : 'نسخ الرابط'}</Button>
                                <Button variant="outline" href={whatsappUrl(link.member.phone, text)} external icon={<MessageCircle className="size-4" />}>{link.whatsapp.sent ? 'إرسال من جوالي' : 'إرسال عبر واتساب'}</Button>
                            </>
                        )}
                        {can('members.view') && (
                            <Button variant="outline" href={route('club.members.show', link.member.id)} icon={<UserRound className="size-4" />}>ملف المشترك</Button>
                        )}
                        <Button onClick={() => router.visit(route('club.subscriptions.create'))} icon={<Plus className="size-4" />}>اشتراك جديد</Button>
                    </div>
                </Card>
            </div>
        </ClubLayout>
    );
}
