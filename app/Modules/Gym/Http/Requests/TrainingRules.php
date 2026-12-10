<?php

namespace App\Modules\Gym\Http\Requests;

use App\Core\Tenancy\TenantRule;
use App\Modules\Gym\Models\TrainingProfile;
use Illuminate\Validation\Rule;

/**
 * The training file's validation (2026-12-10), one source for its forms. The ranges are the sensible bounds of each
 * measure and test, so a slip of the finger (800 kg, 5000 push-ups) is caught.
 */
final class TrainingRules
{
    private const TEXT = ['nullable', 'string', 'max:2000'];

    /** @return array<string, mixed> */
    public static function profile(): array
    {
        return [
            'goal' => ['required', Rule::in(TrainingProfile::GOALS)],
            'goal_note' => self::TEXT,
            'fitness_level' => ['nullable', Rule::in(TrainingProfile::LEVELS)],
            'experience' => self::TEXT,
            'injuries' => self::TEXT,
            'surgeries' => self::TEXT,
            'conditions' => ['nullable', 'array', 'max:'.count(TrainingProfile::CONDITIONS)],
            'conditions.*' => ['distinct', Rule::in(TrainingProfile::CONDITIONS)],
            'conditions_other' => self::TEXT,
            'medications' => self::TEXT,
            'doctor_clearance' => ['nullable', 'boolean'],
            'clearance_note' => self::TEXT,
            'days_per_week' => ['nullable', 'integer', 'between:1,7'],
            'preferred_times' => ['nullable', 'string', 'max:255'],
            'limitations' => self::TEXT,
            'notes' => self::TEXT,
            'height_cm' => ['nullable', 'numeric', 'between:100,230'],
        ];
    }

    /** @return array<string, mixed> */
    public static function measurement(): array
    {
        $number = fn (int $min, int $max) => ['nullable', 'numeric', "between:{$min},{$max}"];
        $count = fn (int $min, int $max) => ['nullable', 'integer', "between:{$min},{$max}"];

        return [
            'measured_on' => ['nullable', 'date', 'before_or_equal:today'],
            'weight_kg' => $number(20, 300),
            'body_fat_pct' => $number(2, 75),
            'muscle_kg' => $number(5, 150),
            'chest_cm' => $number(30, 250),
            'waist_cm' => $number(10, 250),
            'hip_cm' => $number(10, 250),
            'arm_cm' => $number(10, 250),
            'thigh_cm' => $number(10, 250),
            'resting_hr' => $count(30, 220),
            'pushups' => $count(0, 500),
            'plank_seconds' => $count(0, 3600),
            'squats' => $count(0, 1000),
            'cardio_minutes' => $count(0, 300),
            'note' => self::TEXT,
        ];
    }

    /** @return array<string, mixed> */
    public static function program(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:120'],
            'goal' => ['nullable', Rule::in(TrainingProfile::GOALS)],
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'days' => ['required', 'array', 'min:1', 'max:7'],
            'days.*.name' => ['nullable', 'string', 'max:60'],
            'days.*.focus' => ['nullable', 'string', 'max:120'],
            'days.*.exercises' => ['nullable', 'array', 'max:30'],
            ...self::exercise('days.*.exercises.*.'),
            'days.*.exercises.*.rest' => ['nullable', 'string', 'max:20'],
            'instructions' => self::TEXT,
        ];
    }

    /** @return array<string, mixed> */
    public static function log(): array
    {
        return [
            'logged_on' => ['nullable', 'date', 'before_or_equal:today'],
            'pt_session_id' => ['nullable', 'integer', TenantRule::exists('gym_pt_sessions')],
            'program_id' => ['nullable', 'integer', TenantRule::exists('gym_training_programs')],
            'exercises' => ['nullable', 'array', 'max:40'],
            ...self::exercise('exercises.*.'),
            'effort' => ['nullable', 'integer', 'between:1,10'],
            'notes' => self::TEXT,
            // Why a session is closed before its time (only with pt.close_early: PtService::close).
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, mixed> */
    private static function exercise(string $prefix): array
    {
        return [
            $prefix.'name' => ['nullable', 'string', 'max:120'],
            $prefix.'sets' => ['nullable', 'integer', 'between:1,20'],
            $prefix.'reps' => ['nullable', 'string', 'max:20'],
            $prefix.'weight' => ['nullable', 'string', 'max:30'],
            $prefix.'notes' => ['nullable', 'string', 'max:300'],
        ];
    }
}
