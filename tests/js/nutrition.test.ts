import { describe, expect, it } from 'vitest';
import { bmiOf, changeSince, DEFAULT_MEALS, emptyPlan, planFrom } from '@/Components/Gym/Nutrition/nutritionLabels';

describe('nutrition file helpers (#290)', () => {
    it('works out the BMI from weight and height, never without both', () => {
        expect(bmiOf(70, 165)).toBe(25.7);
        expect(bmiOf(80, 165)).toBe(29.4);
        expect(bmiOf(70, null)).toBeNull();
        expect(bmiOf(null, 165)).toBeNull();
    });

    it('gives the change since the previous measurement, rounded, or nothing', () => {
        expect(changeSince(82, 80)).toBe(-2);
        expect(changeSince(80.4, 80.9)).toBe(0.5);
        expect(changeSince(null, 80)).toBeNull();
        expect(changeSince(80, null)).toBeNull();
    });

    it('starts a new plan from the usual five meals', () => {
        expect(DEFAULT_MEALS).toEqual(['الفطور', 'سناك', 'الغداء', 'سناك', 'العشاء']);
        expect(emptyPlan().meals.map((m) => m.name)).toEqual(DEFAULT_MEALS);
        expect(emptyPlan().meals[0].options).toEqual(['']);
    });

    it('copies the current plan into the editor, as text the nutritionist edits', () => {
        const copy = planFrom({ id: 1, version: 3, calories: 1500, protein_g: null, carbs_g: null, fat_g: null, water_liters: 2.5, meals: [{ name: 'الفطور', time: '07:00', options: ['شوفان'] }], instructions: 'ماء', starts_on: '2026-12-01', created_at: null, author: null });
        expect(copy.calories).toBe('1500');
        expect(copy.protein_g).toBe('');
        expect(copy.water_liters).toBe('2.5');
        expect(copy.meals).toEqual([{ name: 'الفطور', time: '07:00', options: ['شوفان'] }]);
        expect(copy.instructions).toBe('ماء');
    });
});
