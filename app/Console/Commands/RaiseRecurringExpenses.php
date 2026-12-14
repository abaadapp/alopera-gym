<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Modules\Finance\Services\RecurringExpenses;

/**
 * «المصاريف الثابتة» (2026-12-11), each morning: opens the recurring bills' dues whose reminder window has started and
 * tells whoever manages expenses once per stage. Records nothing; safe to run again the same day.
 */
class RaiseRecurringExpenses extends ForEachTenant
{
    protected $signature = 'finance:recurring-expenses {--tenant=}';

    protected $description = 'Open the recurring bills that fall due and alert who manages expenses (once per stage)';

    protected function handleTenant(Tenant $tenant): string
    {
        $done = app(RecurringExpenses::class)->run();

        return 'opened='.$done['opened'].' alerts='.$done['alerts'];
    }
}
