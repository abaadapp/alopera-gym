import { useEffect, useState } from 'react';
import { Link } from '@inertiajs/react';
import { Download, Menu, X } from 'lucide-react';
import InstallAppModal from '@/Components/InstallAppModal';
import { cn } from '@/lib/cn';
import { usePhoneTabs } from '@/lib/nav';
import { isStandalone } from '@/lib/staff-app';

/*
 * The staff app's bottom bar on phones and tablets (under lg), as a phone's own apps have it: up to four of the
 * screens this user works in all day and «المزيد», which opens the full menu. 64px high plus the phone's home-bar
 * inset; 44px+ tap targets; the open screen in the brand colour. While the on-screen keyboard is up it steps aside
 * (data-kb, lib/keyboard), so a form's fields keep the room. `data-phone-tabbar` lets the page and the notices sit above it (app.css).
 */
export default function PhoneTabBar({ onMore }: { onMore: () => void }) {
    const { tabs } = usePhoneTabs();

    return (
        <>
            <InstallBanner />
            <nav
                data-phone-tabbar
                aria-label="التنقل السريع"
                className="no-print fixed inset-x-0 bottom-0 z-20 border-t border-[#e8e8e8] bg-white/95 pb-[env(safe-area-inset-bottom)] backdrop-blur lg:hidden [[data-kb]_&]:hidden"
            >
                <ul className="mx-auto flex h-16 max-w-xl items-stretch px-1">
                    {tabs.map((tab) => (
                        <li key={tab.route} className="flex-1">
                            <Link
                                href={tab.href}
                                aria-current={tab.active ? 'page' : undefined}
                                className={cn(
                                    'flex h-full flex-col items-center justify-center gap-1 rounded-xl text-[11px] leading-none transition-colors active:bg-[rgba(17,17,17,0.05)]',
                                    tab.active ? 'font-bold text-brand' : 'font-medium text-[#6b7280]',
                                )}
                            >
                                <tab.icon className={cn('size-[22px]', tab.active && 'stroke-[2.25]')} aria-hidden />
                                <span className="max-w-full truncate px-0.5">{tab.label}</span>
                            </Link>
                        </li>
                    ))}
                    <li className="flex-1">
                        <button
                            type="button"
                            onClick={onMore}
                            className="flex h-full w-full flex-col items-center justify-center gap-1 rounded-xl text-[11px] font-medium leading-none text-[#6b7280] transition-colors active:bg-[rgba(17,17,17,0.05)]"
                        >
                            <Menu className="size-[22px]" aria-hidden />
                            <span>المزيد</span>
                        </button>
                    </li>
                </ul>
            </nav>
        </>
    );
}

const DISMISSED = 'staff-app-install-dismissed';

/**
 * Once, on a phone in the browser: a slim card above the bar offering to put the app on the home screen. Closed, it
 * stays closed on this device; it is in the user menu as well («تثبيت التطبيق»).
 */
function InstallBanner() {
    const [show, setShow] = useState(false);
    const [open, setOpen] = useState(false);

    useEffect(() => {
        let dismissed = false;
        try {
            dismissed = window.localStorage.getItem(DISMISSED) === '1';
        } catch {
            dismissed = true;
        }
        setShow(!dismissed && !isStandalone() && window.matchMedia('(max-width: 1023.98px)').matches);
    }, []);

    if (!show) return null;

    const dismiss = () => {
        setShow(false);
        try {
            window.localStorage.setItem(DISMISSED, '1');
        } catch {
            // Private browsing: it shows again next time, which is harmless.
        }
    };

    return (
        <>
            <div data-install-card className="no-print fixed inset-x-3 bottom-[calc(4.75rem+env(safe-area-inset-bottom))] z-20 mx-auto flex max-w-xl items-center gap-3 rounded-2xl border border-[#e8e8e8] bg-white p-3 shadow-lg lg:hidden [[data-kb]_&]:hidden">
                <img src="/brand/alopera-gym-icon-192.png" alt="" className="size-10 shrink-0 rounded-xl border border-[#f0f0f0]" width={40} height={40} />
                <button type="button" onClick={() => setOpen(true)} className="min-w-0 flex-1 text-start">
                    <span className="block text-sm font-bold text-[#111]">ثبّتي التطبيق على جوالك</span>
                    <span className="block truncate text-xs text-[#6b7280]">أيقونة على الشاشة الرئيسية تفتح اللوحة مباشرة</span>
                </button>
                <button type="button" onClick={() => setOpen(true)} className="grid size-10 shrink-0 place-items-center rounded-xl bg-[#111] text-white" aria-label="تثبيت التطبيق">
                    <Download className="size-[18px]" />
                </button>
                <button type="button" onClick={dismiss} className="grid size-8 shrink-0 place-items-center rounded-lg text-[#9ca3af]" aria-label="إغلاق">
                    <X className="size-4" />
                </button>
            </div>
            <InstallAppModal open={open} onClose={() => setOpen(false)} onInstalled={dismiss} />
        </>
    );
}
