import { useEffect, useState } from 'react';

/**
 * The staff app: the panel saved to a phone's home screen (the manifest is linked from the staff pages only, see
 * app.blade.php). Android's browser offers to install it through an event that fires once, early, so it is kept
 * here from the first load; an iPhone has no such event and is shown the steps instead.
 */
type InstallPrompt = Event & { prompt: () => Promise<void>; userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }> };

let deferred: InstallPrompt | null = null;
const listeners = new Set<() => void>();
const notify = () => listeners.forEach((listener) => listener());

export function startStaffApp(): void {
    if (typeof window === 'undefined' || !document.querySelector('link[rel="manifest"]')) return;

    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        deferred = event as InstallPrompt;
        notify();
    });
    window.addEventListener('appinstalled', () => {
        deferred = null;
        notify();
    });

    // Only the built app registers it: on a developer's machine the site and the panel share one address.
    if (import.meta.env.PROD && 'serviceWorker' in navigator) {
        const register = () => navigator.serviceWorker.register('/staff-sw.js', { scope: '/' }).catch(() => undefined);
        if (document.readyState === 'complete') register();
        else window.addEventListener('load', register, { once: true });
    }
}

/** Opened from the home-screen icon, not in a browser tab. */
export function isStandalone(): boolean {
    if (typeof window === 'undefined') return false;
    return window.matchMedia('(display-mode: standalone)').matches || (navigator as Navigator & { standalone?: boolean }).standalone === true;
}

/** An iPhone or iPad (an iPad says it is a Mac; its touch points tell). */
export function isAppleMobile(): boolean {
    if (typeof navigator === 'undefined') return false;
    return /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.userAgent.includes('Macintosh') && navigator.maxTouchPoints > 1);
}

/** Whether the browser can install right now, and the call that asks it to. */
export function useInstallPrompt(): { canPrompt: boolean; install: () => Promise<boolean> } {
    const [, rerender] = useState(0);
    useEffect(() => {
        const listener = () => rerender((n) => n + 1);
        listeners.add(listener);
        return () => {
            listeners.delete(listener);
        };
    }, []);

    return {
        canPrompt: deferred !== null,
        install: async () => {
            if (!deferred) return false;
            const prompt = deferred;
            await prompt.prompt();
            const { outcome } = await prompt.userChoice;
            deferred = null;
            notify();
            return outcome === 'accepted';
        },
    };
}
