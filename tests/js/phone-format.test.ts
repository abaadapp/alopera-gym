import { describe, expect, it } from 'vitest';
import { phone } from '@/lib/format';

describe('a phone number shown', () => {
    it('groups an Omani number stored as digits', () => {
        expect(phone('96891234567')).toBe('+968 9123 4567');
    });

    it('has one plus for a number stored with its own plus (an employee saved before normalizing, ADM-06)', () => {
        expect(phone('+96891234567')).toBe('+968 9123 4567');
        expect(phone('+447700900123')).toBe('+447700900123');
        expect(phone('+968 9123 4567')).toBe('+968 9123 4567');
    });

    it('puts a plus before another country number', () => {
        expect(phone('447700900123')).toBe('+447700900123');
    });

    it('shows nothing for no number, and no lone plus for a number without digits', () => {
        expect(phone(null)).toBe('');
        expect(phone('')).toBe('');
        expect(phone('---')).toBe('---');
    });
});
