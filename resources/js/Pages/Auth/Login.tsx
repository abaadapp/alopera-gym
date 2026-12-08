import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { AdminScope, Button, Checkbox, Field, Flash, Input } from '@/Components/ui';

/**
 * Sign in to the panel: the club's official logo, then e-mail, password, «تذكرني» and «دخول», alone in the middle of a
 * quiet page. It has its own layout on purpose: AuthLayout stays as it is for the password-reset pages, whose routes and
 * flow are unchanged (the link to them is simply not shown here). «تذكرني» is off until ticked and sends `remember`
 * (true or false) to Laravel's own remember-me; nothing typed here is kept in the browser.
 */
type QuickAccount = { id: number; name: string; role: string | null };
type QuickRole = { id: number; role: string };

export default function Login() {
    const { logo, quick, quickRoles } = usePage<{ logo: string; quick: QuickAccount[] | null; quickRoles: QuickRole[] | null }>().props;
    const form = useForm({ email: '', password: '', remember: false });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('login.store'), { onFinish: () => form.reset('password') });
    };

    return (
        <>
            <Head title="تسجيل الدخول" />
            <AdminScope className="flex min-h-dvh items-center justify-center bg-[#f7f8f9] px-4 py-10 sm:px-6">
                <main className="w-full max-w-[400px] rounded-[20px] border border-[#ececec] bg-white px-6 py-8 shadow-[0_24px_48px_-32px_rgba(17,17,17,0.28)] sm:px-8 sm:py-10">
                    <h1 className="sr-only">تسجيل الدخول</h1>
                    {/* The official logo as the system serves it: width set, height from its own proportions, never cropped. */}
                    <img src={logo} alt="Alopera Gym" width={150} height={113} className="mx-auto block h-auto w-[150px] max-w-full object-contain" />
                    <form onSubmit={submit} data-enter-submits className="mt-8 space-y-4">
                        <Field label="البريد الإلكتروني" error={form.errors.email}>
                            <Input type="email" dir="ltr" autoComplete="username" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} autoFocus required />
                        </Field>
                        <Field label="كلمة المرور" error={form.errors.password}>
                            <Input type="password" dir="ltr" autoComplete="current-password" value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} required />
                        </Field>
                        <Checkbox label="تذكرني" name="remember" checked={form.data.remember} onChange={(e) => form.setData('remember', e.target.checked)} />
                        <Button type="submit" className="w-full" loading={form.processing}>دخول</Button>
                    </form>
                    {quick && <QuickButtons accounts={quick} roles={quickRoles ?? []} />}
                </main>
            </AdminScope>
            <Flash />
        </>
    );
}

/**
 * TEMPORARY (#282): one tap in as a staff member, to compare their screens. Sent by the server only to a browser the
 * owner unlocked from her account menu; no password is in the page (the server checks the unlock again on each tap).
 */
function QuickButtons({ accounts, roles }: { accounts: QuickAccount[]; roles: QuickRole[] }) {
    const [busy, setBusy] = useState<string | null>(null);
    const go = (key: string, url: string) => { setBusy(key); router.post(url, {}, { onFinish: () => setBusy(null) }); };
    const row = 'flex min-h-11 w-full items-center justify-between gap-3 rounded-xl border px-3 py-2 text-start text-sm transition-colors disabled:opacity-60';

    return (
        <section className="mt-8 border-t border-[#ececec] pt-6" aria-labelledby="quick-title">
            <h2 id="quick-title" className="text-sm font-bold text-[#111]">دخول سريع</h2>
            <p className="mt-1 text-xs text-[#6b7280]">مؤقت، ويظهر على هذا المتصفح فقط. يُسجَّل كل دخول في سجل العمليات.</p>
            <ul className="mt-3 grid gap-2">
                {accounts.map((a) => (
                    <li key={`u${a.id}`}>
                        <button type="button" disabled={busy !== null} onClick={() => go(`u${a.id}`, route('login.quick', a.id))} className={`${row} border-[#e8e8e8] bg-white hover:bg-[#f7f8f9]`}>
                            <span className="truncate font-medium text-[#111]">{a.name}</span>
                            <span className="shrink-0 rounded-full bg-[#f3f4f6] px-2 py-0.5 text-xs text-[#4b5563]">{busy === `u${a.id}` ? '…' : (a.role ?? '—')}</span>
                        </button>
                    </li>
                ))}
            </ul>
            {roles.length > 0 && (
                <>
                    <p className="mt-4 text-xs text-[#6b7280]">أنواع موظفين بلا حساب بعد: معاينة الشاشة بحساب معاينة لكل نوع.</p>
                    <ul className="mt-2 grid gap-2">
                        {roles.map((r) => (
                            <li key={`r${r.id}`}>
                                <button type="button" disabled={busy !== null} onClick={() => go(`r${r.id}`, route('login.quick.role', r.id))} className={`${row} border-dashed border-[#d1d5db] bg-[#fafafa] hover:bg-[#f3f4f6]`}>
                                    <span className="truncate font-medium text-[#111]">{busy === `r${r.id}` ? '…' : r.role}</span>
                                    <span className="shrink-0 text-[11px] text-[#9ca3af]">معاينة</span>
                                </button>
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </section>
    );
}
