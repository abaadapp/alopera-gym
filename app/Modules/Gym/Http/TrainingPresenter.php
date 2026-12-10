<?php

namespace App\Modules\Gym\Http;

use App\Modules\Gym\Models\TrainingLog;
use App\Modules\Gym\Models\TrainingMeasurement;
use App\Modules\Gym\Models\TrainingProgram;

/** The training file's rows as the panel's screens show them (2026-12-10). The portal picks fewer fields. */
final class TrainingPresenter
{
    /** @return array<string, mixed> */
    public static function program(TrainingProgram $program): array
    {
        return $program->only('id', 'version', 'title', 'goal', 'days', 'instructions') + [
            'starts_on' => $program->starts_on?->toDateString(),
            'ends_on' => $program->ends_on?->toDateString(),
            'created_at' => $program->created_at?->format('Y-m-d H:i'),
            'author' => $program->relationLoaded('author') ? $program->author?->name : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function measurement(TrainingMeasurement $m, ?float $heightCm): array
    {
        return ['id' => $m->id, 'measured_on' => $m->measured_on->toDateString()] + $m->only(TrainingMeasurement::VALUES)
            + ['note' => $m->note, 'bmi' => $m->bmi($heightCm)];
    }

    /** @return array<string, mixed> */
    public static function log(TrainingLog $log): array
    {
        return [
            'id' => $log->id,
            'logged_on' => $log->logged_on->toDateString(),
            'pt_session_id' => $log->pt_session_id,
            'program_version' => $log->relationLoaded('program') ? $log->program?->version : null,
            'exercises' => $log->exercises ?? [],
            'effort' => $log->effort,
            'notes' => $log->notes,
            'recorder' => $log->relationLoaded('recorder') ? $log->recorder?->name : null,
            'created_at' => $log->created_at?->format('Y-m-d H:i'),
        ];
    }
}
