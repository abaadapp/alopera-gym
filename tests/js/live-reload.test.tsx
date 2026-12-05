import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, renderHook } from '@testing-library/react';

const start = vi.fn();
const stop = vi.fn();
const usePoll = vi.fn((_ms: number, _options: unknown, _settings: unknown) => ({ start, stop, polling: false }));
vi.mock('@inertiajs/react', () => ({ usePoll: (ms: number, options: unknown, settings: unknown) => usePoll(ms, options, settings) }));

import { useLiveReload } from '@/hooks/useLiveReload';

afterEach(() => {
    cleanup();
    vi.clearAllMocks();
});

describe('useLiveReload', () => {
    it('polls the named props, paused while the page is hidden, one request at a time', () => {
        const { unmount } = renderHook(() => useLiveReload(['checkins'], 5000));

        expect(usePoll).toHaveBeenCalled();
        const [ms, options, settings] = usePoll.mock.calls[0];
        expect(ms).toBe(5000);
        expect((options as () => { only: string[] })().only).toEqual(['checkins']);
        expect(settings).toMatchObject({ autoStart: false, background: 'pause', mode: 'rest' });
        expect(start).toHaveBeenCalledTimes(1);

        unmount();
        expect(stop).toHaveBeenCalledTimes(1);
    });

    it('does not poll another page of a list', () => {
        renderHook(() => useLiveReload(['checkins'], 5000, false));

        expect(start).not.toHaveBeenCalled();
    });
});
