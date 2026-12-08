<?php

namespace App\Modules\Gym\Http;

use App\Modules\Gym\Models\NutritionMeasurement;
use App\Modules\Gym\Models\NutritionPlan;

/** The nutrition file's rows as the panel's screens show them (#290). The portal picks fewer fields. */
final class NutritionPresenter
{
    /** @return array<string, mixed> */
    public static function plan(NutritionPlan $plan): array
    {
        return $plan->only('id', 'version', 'calories', 'protein_g', 'carbs_g', 'fat_g', 'water_liters', 'meals', 'instructions') + [
            'starts_on' => $plan->starts_on?->toDateString(),
            'created_at' => $plan->created_at?->format('Y-m-d H:i'),
            'author' => $plan->relationLoaded('author') ? $plan->author?->name : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function measurement(NutritionMeasurement $m, ?float $heightCm): array
    {
        return ['id' => $m->id, 'measured_on' => $m->measured_on->toDateString()] + $m->only(NutritionMeasurement::VALUES)
            + ['note' => $m->note, 'bmi' => $m->bmi($heightCm)];
    }
}
