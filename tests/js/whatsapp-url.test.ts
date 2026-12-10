import { describe, expect, it } from 'vitest';
import { whatsappUrl } from '@/lib/format';

// wa.me is not reached on the club's network (its name does not resolve there): WhatsApp's own api.whatsapp.com is.
describe('whatsappUrl', () => {
    it('opens a chat with the number and the message ready, on api.whatsapp.com', () => {
        expect(whatsappUrl('96891234567', 'مرحبا')).toBe('https://api.whatsapp.com/send?phone=96891234567&text=%D9%85%D8%B1%D8%AD%D8%A8%D8%A7');
    });

    it('keeps the digits only, and lets the sender pick the chat when there is no number', () => {
        expect(whatsappUrl('+968 9123 4567')).toBe('https://api.whatsapp.com/send?phone=96891234567');
        expect(whatsappUrl(null, 'هدية')).toBe('https://api.whatsapp.com/send?text=%D9%87%D8%AF%D9%8A%D8%A9');
    });
});
