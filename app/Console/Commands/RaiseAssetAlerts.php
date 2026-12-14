<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Modules\Finance\Services\FixedAssetAlerts;

/** The fixed assets' warranty and maintenance alerts (2026-12-11), daily. Safe to run again: none is sent twice. */
class RaiseAssetAlerts extends ForEachTenant
{
    protected $signature = 'finance:asset-alerts {--tenant=}';

    protected $description = 'Alert whoever manages assets of warranties ending and maintenance due (once per threshold)';

    protected function handleTenant(Tenant $tenant): string
    {
        return 'alerts='.app(FixedAssetAlerts::class)->raise();
    }
}
