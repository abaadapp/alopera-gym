<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Modules\Gym\Services\Shifts\RosterService;

/** The staff roster's days (2026-12-09): from today to the end of next month, from the weekly roster; never twice. */
class GenerateShiftDays extends ForEachTenant
{
    protected $signature = 'gym:shift-days {--tenant=}';

    protected $description = 'Create the coming days of the staff roster from the weekly roster that repeats';

    protected function handleTenant(Tenant $tenant): string
    {
        $roster = app(RosterService::class);
        $today = RosterService::today();

        return 'created='.$roster->generate($today, $roster->horizonEnd($today));
    }
}
