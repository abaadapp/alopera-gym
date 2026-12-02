import { describe, expect, it } from 'vitest';
import { roleForService, teamFor } from '@/lib/team';

const people = [
    { id: 1, name: 'Old record', role: null },
    { id: 2, name: 'Trainer', role: 'trainer' },
    { id: 3, name: 'Nutritionist', role: 'nutritionist' },
];

describe('team lists by role', () => {
    it('offers nutritionists for nutrition packages and trainers for the rest', () => {
        expect(roleForService('nutrition')).toBe('nutritionist');
        expect(roleForService('training')).toBe('trainer');
        expect(roleForService(undefined)).toBe('trainer');
        expect(teamFor(people, 'nutritionist').map((p) => p.id)).toEqual([3]);
        // A record without a role is a trainer, the default.
        expect(teamFor(people, 'trainer').map((p) => p.id)).toEqual([1, 2]);
    });

    it('keeps the person already chosen, whatever her role', () => {
        expect(teamFor(people, 'trainer', 3).map((p) => p.id)).toEqual([1, 2, 3]);
        expect(teamFor(people, 'nutritionist', '2').map((p) => p.id)).toEqual([2, 3]);
        expect(teamFor(people, 'nutritionist', '').map((p) => p.id)).toEqual([3]);
    });
});
