import { usePoll } from '@inertiajs/react';
import { useEffect, useState } from 'react';

/**
 * Keep some of the page's props fresh without reloading it (Inertia's poll): every `ms` while the page is in view,
 * paused while it is hidden and resumed when it comes back, one request at a time. Off while `enabled` is false
 * (another page of a list). Returns when the props were last brought up to date, for a quiet «updated at» line.
 */
export function useLiveReload(only: string[], ms = 5000, enabled = true): Date | null {
    const [updatedAt, setUpdatedAt] = useState<Date | null>(null);
    const { start, stop } = usePoll(ms, () => ({ only, onSuccess: () => setUpdatedAt(new Date()) }), {
        autoStart: false,
        background: 'pause',
        mode: 'rest',
    });

    useEffect(() => {
        if (!enabled) return;
        start();
        return () => stop();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [enabled]);

    return updatedAt;
}
