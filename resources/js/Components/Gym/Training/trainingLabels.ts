/** The training file's words, shapes and small helpers (2026-12-10). Keys as the server stores them, Arabic as she reads them. */

export type Exercise = { name: string; sets: number | null; reps: string | null; weight: string | null; rest?: string | null; notes: string | null };

export type ProgramDay = { name: string; focus: string | null; exercises: Exercise[] };

export type Program = {
    id: number;
    version: number;
    title: string | null;
    goal: string | null;
    days: ProgramDay[];
    instructions: string | null;
    starts_on: string | null;
    ends_on: string | null;
    created_at: string | null;
    author: string | null;
};

export type Measurement = {
    id: number;
    measured_on: string;
    weight_kg: number | null;
    body_fat_pct: number | null;
    muscle_kg: number | null;
    chest_cm: number | null;
    waist_cm: number | null;
    hip_cm: number | null;
    arm_cm: number | null;
    thigh_cm: number | null;
    resting_hr: number | null;
    pushups: number | null;
    plank_seconds: number | null;
    squats: number | null;
    cardio_minutes: number | null;
    note: string | null;
    bmi: number | null;
};

export type Profile = {
    goal: string;
    goal_note: string | null;
    fitness_level: string | null;
    experience: string | null;
    injuries: string | null;
    surgeries: string | null;
    conditions: string[] | null;
    conditions_other: string | null;
    medications: string | null;
    doctor_clearance: boolean | null;
    clearance_note: string | null;
    days_per_week: number | null;
    preferred_times: string | null;
    limitations: string | null;
    notes: string | null;
    height_cm: number | null;
    updated_at: string | null;
};

export type Log = {
    id: number;
    logged_on: string;
    pt_session_id: number | null;
    program_version: number | null;
    exercises: Exercise[];
    effort: number | null;
    notes: string | null;
    recorder: string | null;
    created_at: string | null;
};

export const GOALS: Record<string, string> = {
    weight_loss: 'إنقاص الوزن',
    muscle_gain: 'بناء العضل',
    fitness: 'لياقة عامة',
    strength: 'القوة',
    flexibility: 'المرونة',
    rehab: 'تأهيل بعد إصابة',
    other: 'أخرى',
};

export const LEVELS: Record<string, string> = { beginner: 'مبتدئة', intermediate: 'متوسطة', advanced: 'متقدمة' };

export const CONDITIONS: Record<string, string> = {
    heart: 'القلب',
    blood_pressure: 'الضغط',
    diabetes: 'السكري',
    asthma: 'الربو',
    joints: 'المفاصل',
    back: 'الظهر',
    pregnancy: 'حمل',
    postpartum: 'بعد الولادة',
    other: 'أخرى',
};

export const GENDERS: Record<string, string> = { female: 'أنثى', male: 'ذكر' };

/** The measured values in the order the screens show them, with their units; the fitness tests after the body. */
export const MEASURES: { key: keyof Measurement & string; label: string; unit: string; test?: boolean; step?: string }[] = [
    { key: 'weight_kg', label: 'الوزن', unit: 'كجم' },
    { key: 'body_fat_pct', label: 'نسبة الدهون', unit: '%' },
    { key: 'muscle_kg', label: 'كتلة العضل', unit: 'كجم' },
    { key: 'chest_cm', label: 'محيط الصدر', unit: 'سم' },
    { key: 'waist_cm', label: 'محيط الخصر', unit: 'سم' },
    { key: 'hip_cm', label: 'محيط الورك', unit: 'سم' },
    { key: 'arm_cm', label: 'محيط الذراع', unit: 'سم' },
    { key: 'thigh_cm', label: 'محيط الفخذ', unit: 'سم' },
    { key: 'resting_hr', label: 'نبض الراحة', unit: 'نبضة/د', test: true, step: '1' },
    { key: 'pushups', label: 'الضغط', unit: 'مرة', test: true, step: '1' },
    { key: 'plank_seconds', label: 'البلانك', unit: 'ث', test: true, step: '1' },
    { key: 'squats', label: 'السكوات', unit: 'مرة', test: true, step: '1' },
    { key: 'cardio_minutes', label: 'تحمّل الكارديو', unit: 'د', test: true, step: '1' },
];

/** The change from the previous measurement, rounded to one decimal; nothing when either is missing. */
export function changeSince(prev: number | null | undefined, cur: number | null | undefined): number | null {
    if (prev === null || prev === undefined || cur === null || cur === undefined) return null;
    return Math.round((cur - prev) * 10) / 10;
}

/** The program editor's form: numbers as text while she types. */
export type ExerciseForm = { name: string; sets: string; reps: string; weight: string; rest: string; notes: string };
export type DayForm = { name: string; focus: string; exercises: ExerciseForm[] };
export type ProgramForm = { title: string; goal: string; starts_on: string; ends_on: string; days: DayForm[]; instructions: string };

export const emptyExercise = (): ExerciseForm => ({ name: '', sets: '', reps: '', weight: '', rest: '', notes: '' });

export function emptyProgram(today = '', goal = ''): ProgramForm {
    return {
        title: '',
        goal,
        starts_on: today,
        ends_on: '',
        days: [
            { name: 'اليوم الأول', focus: '', exercises: [emptyExercise()] },
            { name: 'اليوم الثاني', focus: '', exercises: [emptyExercise()] },
        ],
        instructions: '',
    };
}

/** «انسخي من البرنامج الحالي»: the latest version in the editor, to change and save as the next one. */
export function programFrom(program: Program, today = ''): ProgramForm {
    const text = (v: string | number | null | undefined) => (v === null || v === undefined ? '' : String(v));
    return {
        title: program.title ?? '',
        goal: program.goal ?? '',
        starts_on: today || program.starts_on || '',
        ends_on: '',
        days: program.days.map((d) => ({
            name: d.name,
            focus: d.focus ?? '',
            exercises: d.exercises.length
                ? d.exercises.map((e) => ({ name: e.name, sets: text(e.sets), reps: text(e.reps), weight: text(e.weight), rest: text(e.rest), notes: text(e.notes) }))
                : [emptyExercise()],
        })),
        instructions: program.instructions ?? '',
    };
}

/** A log's exercise rows from a program day: what was planned, to correct to what was done. */
export function logRowsFrom(day: ProgramDay | undefined): ExerciseForm[] {
    if (!day || day.exercises.length === 0) return [emptyExercise()];
    return day.exercises.map((e) => ({ name: e.name, sets: e.sets === null ? '' : String(e.sets), reps: e.reps ?? '', weight: e.weight ?? '', rest: '', notes: '' }));
}

/** «3 × 10-12 · 20 كجم · راحة 60ث»: an exercise's prescription in one line. */
export function prescription(e: Exercise): string {
    return [
        e.sets || e.reps ? [e.sets, e.reps].filter((x) => x !== null && x !== '').join(' × ') : null,
        e.weight,
        e.rest ? `راحة ${e.rest}` : null,
    ].filter(Boolean).join(' · ');
}
