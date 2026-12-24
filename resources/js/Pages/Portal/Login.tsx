import type { FormEvent } from 'react';
import { Link, useForm } from '@inertiajs/react';
import { LogIn, UserRound } from 'lucide-react';
import SiteLayout, { type SiteInfo } from '@/Layouts/SiteLayout';
import { Button, Checkbox, Field, Input } from '@/Components/ui';
import { useShared } from '@/hooks/useShared';
import { useT } from '@/lib/i18n';

export default function Login({ site, seo }: { site: SiteInfo; seo: { title: string } }) {
    const { tenant } = useShared();
    const t = useT();
    const form = useForm({ login: '', remember: true });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('portal.login.store'));
    };

    return (
        <SiteLayout site={site} seoTitle={seo.title}>
            <section className="relative overflow-hidden">
                <div className="absolute inset-0 bg-gradient-to-b from-brand-50 to-[#fffafb]" />
                <div className="relative mx-auto flex max-w-md flex-col px-4 py-16">
                    <div className="rounded-[2rem] border border-line bg-white p-8 shadow-xl shadow-brand/5">
                        <div className="mx-auto grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand"><UserRound className="size-7" /></div>
                        <h1 className="mt-4 text-center font-display text-2xl font-semibold">{t('بوابة الأعضاء')}</h1>
                        <p className="mt-1 text-center text-sm text-muted">{t('تابع اشتراكك واحجز حصصك في :club', { club: tenant?.name })}</p>

                        <form onSubmit={submit} data-enter-submits className="mt-8 space-y-4">
                            {/* The phone number alone signs her in (owner's decision, 2026-12-24). */}
                            <Field label={t('رقم الهاتف')} error={form.errors.login}>
                                <Input type="tel" inputMode="tel" dir="ltr" value={form.data.login} onChange={(e) => form.setData('login', e.target.value)} autoComplete="tel" placeholder="9XXXXXXX" autoFocus required />
                            </Field>
                            <Checkbox label={t('تذكّرني على هذا الجهاز')} checked={form.data.remember} onChange={(e) => form.setData('remember', e.target.checked)} />
                            <Button type="submit" size="lg" className="w-full rounded-full" loading={form.processing} icon={<LogIn className="size-4" />}>{t('دخول')}</Button>
                        </form>

                        <div className="mt-6 space-y-2 border-t border-line pt-5 text-center text-sm text-muted">
                            {site.signup_enabled && (
                                <p>{t('جديد في النادي؟')} <Link href={route('site.join')} className="font-medium text-brand">{t('اشتركي الآن')}</Link></p>
                            )}
                        </div>
                    </div>
                </div>
            </section>
        </SiteLayout>
    );
}
