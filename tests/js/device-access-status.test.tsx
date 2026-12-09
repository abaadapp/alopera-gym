import { afterEach, describe, expect, it } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import DeviceAccessStatus, { accessSending, accessWaiting } from '@/Components/Devices/DeviceAccessStatus';

afterEach(cleanup);

const offline = [{ online: false }];
const online = [{ online: true }];

describe('the member on the door device (RCP-04)', () => {
    it('says a suspend waiting for an offline device is waiting, not that she is blocked', () => {
        render(<DeviceAccessStatus suspended pin="100012" access={[{ status: 'queued' }]} devices={offline} />);

        expect(screen.getByText('الإيقاف بانتظار الجهاز')).toBeTruthy();
        expect(screen.getByText(/الجهاز غير متصل الآن/)).toBeTruthy();
        expect(screen.getByText(/يُرسل حين يتصل الجهاز/)).toBeTruthy();
        expect(screen.queryByText('موقوف مؤقتًا')).toBeNull();
        expect(screen.queryByText(/الجهاز لا يُدخله/)).toBeNull();
    });

    it('says a resume waiting for the device is waiting too', () => {
        render(<DeviceAccessStatus suspended={false} pin="100012" access={[{ status: 'queued' }]} devices={offline} />);

        expect(screen.getByText('إعادة التفعيل بانتظار الجهاز')).toBeTruthy();
        expect(screen.queryByText('يدخل')).toBeNull();
    });

    it('says blocked once the device took the suspend, and lets her in once it took the resume', () => {
        render(<DeviceAccessStatus suspended pin="100012" access={[{ status: 'done' }]} devices={online} />);
        expect(screen.getByText('موقوف مؤقتًا')).toBeTruthy();
        cleanup();

        render(<DeviceAccessStatus suspended={false} pin="100012" access={[{ status: 'done' }]} devices={online} />);
        expect(screen.getByText('يدخل')).toBeTruthy();
    });

    it('lets the next press replace a command still waiting, and waits only for one on the device now', () => {
        expect(accessWaiting([{ status: 'queued' }])).toBe(true);
        expect(accessSending([{ status: 'queued' }])).toBe(false);
        expect(accessSending([{ status: 'sent' }])).toBe(true);
        expect(accessSending([{ status: 'done' }, { status: 'cancelled' }])).toBe(false);
    });
});
