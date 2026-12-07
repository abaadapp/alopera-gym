import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';

const { postJson } = vi.hoisted(() => ({ postJson: vi.fn() }));
vi.mock('@/lib/http', () => ({ postJson }));

import DeviceReset, { type DeviceResetStep } from '@/Components/Devices/DeviceReset';

afterEach(() => {
    cleanup();
    postJson.mockReset();
});

const devices = [{ id: 7, name: 'جهاز البوابة', online: true }];
const step = (over: Partial<DeviceResetStep>): DeviceResetStep => ({ id: 1, kind: 'enroll_finger', label: 'إعادة تسجيل بصمة الإصبع', status: 'queued', status_label: 'بالانتظار', return_code: null, device: null, ...over });

describe('«إعادة تعيين البصمة»', () => {
    it('opens from its button and sends the part chosen, on the device', async () => {
        postJson.mockResolvedValue({ ok: true, json: async () => ({ steps: [] }) });
        const onState = vi.fn();
        render(<DeviceReset url="/reset" devices={devices} steps={[]} onState={onState} />);

        fireEvent.click(screen.getByRole('button', { name: /إعادة تعيين البصمة/ }));
        fireEvent.click(screen.getByRole('radio', { name: 'الوجه' }));
        fireEvent.click(screen.getByRole('button', { name: /^إعادة التعيين$/ }));

        await waitFor(() => expect(onState).toHaveBeenCalledWith({ steps: [] }));
        expect(postJson).toHaveBeenCalledWith('/reset', { device_id: 7, part: 'face' });
    });

    it('follows only the reset steps, never the first enrollment, and waits while one runs', () => {
        render(<DeviceReset url="/reset" devices={devices} steps={[step({ id: 1, kind: 'user', label: 'إضافة المشترك إلى الجهاز', status: 'done' }), step({ id: 2, reset: true })]} onState={() => {}} />);

        expect(screen.getByText('إعادة تسجيل بصمة الإصبع')).toBeTruthy();
        expect(screen.queryByText('إضافة المشترك إلى الجهاز')).toBeNull();
        expect((screen.getByRole('radio', { name: 'الوجه' }) as HTMLButtonElement).disabled).toBe(true);
    });

    it('shows the device’s refusal', async () => {
        postJson.mockResolvedValue({ ok: false, json: async () => ({ message: 'المشترك غير مسجّل على جهاز البوابة بعد: فعّله أولًا.' }) });
        render(<DeviceReset url="/reset" devices={devices} steps={[]} onState={() => {}} />);

        fireEvent.click(screen.getByRole('button', { name: /إعادة تعيين البصمة/ }));
        fireEvent.click(screen.getByRole('button', { name: /^إعادة التعيين$/ }));

        expect(await screen.findByText('المشترك غير مسجّل على جهاز البوابة بعد: فعّله أولًا.')).toBeTruthy();
    });
});
