import { describe, expect, it } from 'vitest';
import { changeSince, emptyProgram, logRowsFrom, prescription, programFrom, type Program } from '@/Components/Gym/Training/trainingLabels';

const program: Program = {
    id: 5, version: 2, title: 'تقسيم يومين', goal: 'strength', starts_on: '2026-12-01', ends_on: null, instructions: 'إحماء', created_at: null, author: null,
    days: [
        { name: 'اليوم الأول', focus: 'السفلي', exercises: [{ name: 'سكوات', sets: 3, reps: '10-12', weight: '20 كجم', rest: '60ث', notes: 'ظهر مستقيم' }] },
        { name: 'اليوم الثاني', focus: null, exercises: [] },
    ],
};

describe('training file helpers', () => {
    it('gives the change since the first measurement, rounded, or nothing', () => {
        expect(changeSince(5, 12)).toBe(7);
        expect(changeSince(82, 80.4)).toBe(-1.6);
        expect(changeSince(null, 12)).toBeNull();
    });

    it('starts a new program from two days, with her goal', () => {
        const form = emptyProgram('2026-12-10', 'fitness');
        expect(form.days).toHaveLength(2);
        expect(form.goal).toBe('fitness');
        expect(form.starts_on).toBe('2026-12-10');
    });

    it('copies the current program into the editor, numbers as text, a day without exercises gets an empty row', () => {
        const form = programFrom(program, '2026-12-10');
        expect(form.starts_on).toBe('2026-12-10');
        expect(form.days[0].exercises[0]).toEqual({ name: 'سكوات', sets: '3', reps: '10-12', weight: '20 كجم', rest: '60ث', notes: 'ظهر مستقيم' });
        expect(form.days[1].exercises).toHaveLength(1);
        expect(form.days[1].exercises[0].name).toBe('');
    });

    it('fills a log from a program day, without the planned rest or notes', () => {
        expect(logRowsFrom(program.days[0])).toEqual([{ name: 'سكوات', sets: '3', reps: '10-12', weight: '20 كجم', rest: '', notes: '' }]);
        expect(logRowsFrom(undefined)).toHaveLength(1);
    });

    it('reads an exercise in one line', () => {
        expect(prescription(program.days[0].exercises[0])).toBe('3 × 10-12 · 20 كجم · راحة 60ث');
        expect(prescription({ name: 'مشي', sets: null, reps: null, weight: null, notes: null })).toBe('');
    });
});
