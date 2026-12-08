<?php

namespace App\Modules\Gym\Http\Requests;

use App\Modules\Gym\Models\NutritionProfile;
use Illuminate\Validation\Rule;

/**
 * The nutrition file's validation (#290), one source for its own forms and for the visit, which nests a measurement
 * and a plan ($prefix 'measurement.' / 'plan.'). The ranges are the sensible bounds of each measure, so a slip of the
 * finger (800 kg) is caught.
 */
final class NutritionRules
{
    private const TEXT = ['nullable', 'string', 'max:2000'];

    /** @return array<string, mixed> */
    public static function profile(): array
    {
        return [
            'goal' => ['required', Rule::in(NutritionProfile::GOALS)],
            'goal_note' => self::TEXT,
            'conditions' => ['nullable', 'array', 'max:'.count(NutritionProfile::CONDITIONS)],
            'conditions.*' => ['distinct', Rule::in(NutritionProfile::CONDITIONS)],
            'conditions_other' => self::TEXT,
            'medications' => self::TEXT,
            'supplements' => self::TEXT,
            'allergies' => self::TEXT,
            'avoided_foods' => self::TEXT,
            'sleep_hours' => ['nullable', 'numeric', 'between:0,24'],
            'water_liters' => ['nullable', 'numeric', 'between:0,10'],
            'activity_level' => ['nullable', Rule::in(NutritionProfile::ACTIVITY)],
            'work_pattern' => self::TEXT,
            'meals_per_day' => ['nullable', 'integer', 'between:1,10'],
            'eating_out' => ['nullable', Rule::in(NutritionProfile::EATING_OUT)],
            'sugars' => self::TEXT,
            'notes' => self::TEXT,
            'height_cm' => ['nullable', 'numeric', 'between:100,230'],
        ];
    }

    /** @return array<string, mixed> */
    public static function measurement(string $prefix = ''): array
    {
        $number = fn (int $min, int $max) => ['nullable', 'numeric', "between:{$min},{$max}"];

        return [
            $prefix.'measured_on' => ['nullable', 'date', 'before_or_equal:today'],
            $prefix.'weight_kg' => $number(20, 300),
            $prefix.'body_fat_pct' => $number(2, 75),
            $prefix.'muscle_kg' => $number(5, 150),
            $prefix.'water_pct' => $number(20, 80),
            $prefix.'visceral_fat' => $number(1, 60),
            $prefix.'waist_cm' => $number(10, 250),
            $prefix.'hip_cm' => $number(10, 250),
            $prefix.'arm_cm' => $number(10, 250),
            $prefix.'thigh_cm' => $number(10, 250),
            $prefix.'note' => self::TEXT,
        ];
    }

    /** @return array<string, mixed> */
    public static function plan(string $prefix = ''): array
    {
        return [
            $prefix.'starts_on' => ['nullable', 'date'],
            $prefix.'calories' => ['nullable', 'integer', 'between:500,6000'],
            $prefix.'protein_g' => ['nullable', 'integer', 'between:0,1000'],
            $prefix.'carbs_g' => ['nullable', 'integer', 'between:0,1000'],
            $prefix.'fat_g' => ['nullable', 'integer', 'between:0,1000'],
            $prefix.'water_liters' => ['nullable', 'numeric', 'between:0,10'],
            // Inside the visit the plan is optional (null when she did not edit it): its meals are needed only with it.
            $prefix.'meals' => [$prefix === '' ? 'required' : 'required_with:'.rtrim($prefix, '.'), 'array', 'min:1', 'max:10'],
            $prefix.'meals.*.name' => ['nullable', 'string', 'max:60'],
            $prefix.'meals.*.time' => ['nullable', 'date_format:H:i'],
            $prefix.'meals.*.options' => ['nullable', 'array', 'max:10'],
            $prefix.'meals.*.options.*' => ['nullable', 'string', 'max:300'],
            $prefix.'instructions' => self::TEXT,
        ];
    }
}
