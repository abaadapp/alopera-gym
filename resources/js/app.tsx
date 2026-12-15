import '../css/app.css';

import { createInertiaApp, router } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import type { ComponentType } from 'react';
import ErrorBoundary from './Components/ErrorBoundary';
import { enterEndsTypingOnTouch } from './lib/enter-key';
import { setLocale } from './lib/locale';
import { watchOnScreenKeyboard } from './lib/keyboard';
import { markTouchDevice } from './lib/touch';
import { startStaffApp } from './lib/staff-app';

const pages = import.meta.glob<{ default: ComponentType }>('./Pages/**/*.tsx');

/** Apply the club's brand colours on every navigation (they come with the shared `tenant` prop). */
function applyBrand(props: Record<string, unknown>) {
    const tenant = props.tenant as { primary_color?: string; secondary_color?: string } | null;
    const root = document.documentElement;
    if (tenant?.primary_color) root.style.setProperty('--brand', tenant.primary_color);
    if (tenant?.secondary_color) root.style.setProperty('--brand-soft', tenant.secondary_color);
}

/** After a failed submit, bring the first invalid field into view (long forms on phones would otherwise hide it). */
function revealFirstError() {
    setTimeout(() => {
        const field = document.querySelector<HTMLElement>('[aria-invalid="true"]');
        if (!field) return;
        const r = field.getBoundingClientRect();
        // Under a sticky header (the website's, on a phone) counts as out of view: a checkbox there could not be seen.
        const covered = document.querySelector('header.sticky')?.getBoundingClientRect().bottom ?? 0;
        if (r.top < covered || r.bottom > window.innerHeight) field.scrollIntoView({ block: 'center', behavior: 'smooth' });
        field.focus({ preventScroll: true });
    }, 50);
}

createInertiaApp({
    title: (title) => title || 'Alopera Gym',
    resolve: async (name) => {
        const page = pages[`./Pages/${name}.tsx`];
        if (!page) throw new Error(`Page not found: ${name}`);
        return (await page()).default;
    },
    setup({ el, App, props }) {
        applyBrand(props.initialPage.props as Record<string, unknown>);
        // The page's language (Arabic, or English on /en/...) for the formatting helpers and <html lang dir>.
        setLocale((props.initialPage.props as Record<string, unknown>).locale);
        markTouchDevice();
        enterEndsTypingOnTouch();
        watchOnScreenKeyboard();
        startStaffApp();
        router.on('navigate', (event) => {
            applyBrand(event.detail.page.props as Record<string, unknown>);
            setLocale((event.detail.page.props as Record<string, unknown>).locale);
        });
        router.on('error', revealFirstError);
        createRoot(el).render(
            <ErrorBoundary>
                <App {...props} />
            </ErrorBoundary>,
        );
    },
    progress: { color: '#111111', showSpinner: false },
});
