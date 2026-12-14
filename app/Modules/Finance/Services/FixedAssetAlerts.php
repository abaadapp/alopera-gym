<?php

namespace App\Modules\Finance\Services;

use App\Core\Notifications\StaffAlerts;
use App\Modules\Finance\Models\FixedAsset;
use App\Modules\Finance\Models\FixedAssetAlert;
use Carbon\CarbonImmutable;

/**
 * The fixed assets' daily alerts (finance:asset-alerts), in the bell of whoever manages assets, by branch:
 *   - the warranty ends in 30 days, and in 7 days;
 *   - maintenance is due in 7 days, today, or is overdue.
 * Each is sent once: the alert row (asset, kind, date, threshold) is unique, so a second run, or a run that finds an
 * asset already past a threshold, sends only the nearest one not yet sent. A maintenance recorded moves the date, and
 * the alerts start again for the new one. A retired asset is told of nothing; one under maintenance only of its
 * warranty (it is being maintained).
 */
final class FixedAssetAlerts
{
    public function __construct(private readonly StaffAlerts $alerts) {}

    public function raise(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();
        $raised = 0;

        $warrantyHorizon = $today->addDays(max(FixedAssetAlert::THRESHOLDS[FixedAssetAlert::WARRANTY]));
        FixedAsset::query()->where('status', '!=', FixedAsset::RETIRED)
            ->whereNotNull('warranty_until')->whereBetween('warranty_until', [$today->toDateString(), $warrantyHorizon->toDateString()])
            ->orderBy('id')
            ->each(function (FixedAsset $asset) use ($today, &$raised) {
                $raised += $this->send($asset, FixedAssetAlert::WARRANTY, $asset->warranty_until, $today);
            });

        $maintenanceHorizon = $today->addDays(max(FixedAssetAlert::THRESHOLDS[FixedAssetAlert::MAINTENANCE]));
        FixedAsset::query()->where('status', FixedAsset::IN_SERVICE)
            ->whereNotNull('next_maintenance_on')->where('next_maintenance_on', '<=', $maintenanceHorizon->toDateString())
            ->orderBy('id')
            ->each(function (FixedAsset $asset) use ($today, &$raised) {
                $raised += $this->send($asset, FixedAssetAlert::MAINTENANCE, $asset->next_maintenance_on, $today);
            });

        return $raised;
    }

    /** The nearest threshold reached for this date, sent unless it was already: 1 when sent. */
    private function send(FixedAsset $asset, string $kind, CarbonImmutable $due, CarbonImmutable $today): int
    {
        $left = (int) $today->diffInDays($due, false);
        // The smallest threshold the days left are within (overdue: the last one, -1).
        $threshold = collect(FixedAssetAlert::THRESHOLDS[$kind])->filter(fn (int $t) => $left <= $t)->min();
        if ($threshold === null || ($kind === FixedAssetAlert::WARRANTY && $left < 0)) {
            return 0;
        }

        $alert = FixedAssetAlert::firstOrCreate(
            ['fixed_asset_id' => $asset->id, 'kind' => $kind, 'due_on' => $due->toDateString(), 'threshold' => $threshold],
            ['days_left' => $left],
        );
        if (! $alert->wasRecentlyCreated) {
            return 0;
        }
        $this->alerts->assetAlert($alert->setRelation('asset', $asset));

        return 1;
    }
}
