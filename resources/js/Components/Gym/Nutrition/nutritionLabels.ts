/** The nutrition file's words, shapes and small sums (#290). Keys as the server stores them, Arabic as she reads them. */

export type Meal = { name: string; time: string | null; options: string[] };

export type Plan = {
    id: number;
    version: number;
    calories: number | null;
    protein_g: number | null;
    carbs_g: number | null;
    fat_g: number | null;
    water_liters: number | null;
    meals: Meal[];
    instructions: string | null;
    starts_on: string | null;
    created_at: string | null;
    author: string | null;
};

export type Measurement = {
    id: number;
    measured_on: string;
    weight_kg: number | null;
    body_fat_pct: number | null;
    muscle_kg: number | null;
    water_pct: number | null;
    visceral_fat: number | null;
    waist_cm: number | null;
    hip_cm: number | null;
    arm_cm: number | null;
    thigh_cm: number | null;
    note: string | null;
    bmi: number | null;
};

export type Profile = {
    goal: string;
    goal_note: string | null;
    conditions: string[] | null;
    conditions_other: string | null;
    medications: string | null;
    supplements: string | null;
    allergies: string | null;
    avoided_foods: string | null;
    sleep_hours: number | null;
    water_liters: number | null;
    activity_level: string | null;
    work_pattern: string | null;
    meals_per_day: number | null;
    eating_out: string | null;
    sugars: string | null;
    notes: string | null;
    height_cm: number | null;
    updated_at: string | null;
};

export const GOALS: Record<string, string> = {
    lose: 'إنقاص الوزن',
    gain: 'زيادة الوزن',
    muscle: 'بناء العضل',
    health: 'صحة عامة',
    medical: 'حالة صحية',
    pregnancy: 'حمل أو رضاعة',
};

export const CONDITIONS: Record<string, string> = {
    diabetes: 'سكري',
    blood_pressure: 'ضغط',
    thyroid: 'الغدة الدرقية',
    pcos: 'تكيّس المبايض',
    anemia: 'أنيميا',
    cholesterol: 'كوليسترول',
    colon: 'القولون',
    other: 'أخرى',
};

export const ACTIVITY: Record<string, string> = { sedentary: 'خامل', light: 'خفيف', moderate: 'متوسط', high: 'عالٍ' };

export const EATING_OUT: Record<string, string> = { rarely: 'نادرًا', weekly: 'أسبوعيًا', daily: 'يوميًا' };

/** The measured values in the order the screens show them, with their units. */
export const MEASURES: { key: keyof Measurement & string; label: string; unit: string; lowerIsBetter?: boolean }[] = [
    { key: 'weight_kg', label: 'الوزن', unit: 'كجم' },
    { key: 'body_fat_pct', label: 'نسبة الدهون', unit: '%', lowerIsBetter: true },
    { key: 'muscle_kg', label: 'كتلة العضل', unit: 'كجم' },
    { key: 'water_pct', label: 'نسبة الماء', unit: '%' },
    { key: 'visceral_fat', label: 'الدهون الحشوية', unit: '', lowerIsBetter: true },
    { key: 'waist_cm', label: 'محيط الخصر', unit: 'سم', lowerIsBetter: true },
    { key: 'hip_cm', label: 'محيط الورك', unit: 'سم' },
    { key: 'arm_cm', label: 'محيط الذراع', unit: 'سم' },
    { key: 'thigh_cm', label: 'محيط الفخذ', unit: 'سم' },
];

export const DEFAULT_MEALS = ['الفطور', 'سناك', 'الغداء', 'سناك', 'العشاء'];

/** Body mass index, as the server works it out: weight over height in metres squared, one decimal. */
export function bmiOf(weight: number | null, heightCm: number | null): number | null {
    if (!weight || !heightCm) return null;
    return Math.round((weight / (heightCm / 100) ** 2) * 10) / 10;
}

/** The change from the previous measurement, rounded to one decimal; nothing when either is missing. */
export function changeSince(prev: number | null, cur: number | null): number | null {
    if (prev === null || prev === undefined || cur === null || cur === undefined) return null;
    return Math.round((cur - prev) * 10) / 10;
}

/** The plan editor's form: numbers as text while she types. */
export type PlanForm = {
    starts_on: string;
    calories: string;
    protein_g: string;
    carbs_g: string;
    fat_g: string;
    water_liters: string;
    meals: Meal[];
    instructions: string;
};

export function emptyPlan(today = ''): PlanForm {
    return {
        starts_on: today,
        calories: '',
        protein_g: '',
        carbs_g: '',
        fat_g: '',
        water_liters: '',
        meals: DEFAULT_MEALS.map((name) => ({ name, time: null, options: [''] })),
        instructions: '',
    };
}

/** «انسخي من الخطة الحالية»: the latest version in the editor, to change and save as the next one. */
export function planFrom(plan: Plan, today = ''): PlanForm {
    const text = (v: number | null) => (v === null || v === undefined ? '' : String(v));
    return {
        starts_on: today || plan.starts_on || '',
        calories: text(plan.calories),
        protein_g: text(plan.protein_g),
        carbs_g: text(plan.carbs_g),
        fat_g: text(plan.fat_g),
        water_liters: text(plan.water_liters),
        meals: plan.meals.map((m) => ({ name: m.name, time: m.time, options: m.options.length ? [...m.options] : [''] })),
        instructions: plan.instructions ?? '',
    };
}
