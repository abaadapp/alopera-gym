<?php

namespace App\Core\Support;

use App\Core\Tenancy\TenantContext;
use Carbon\CarbonInterface;

/**
 * A class's day and time as the club's messages write them, in Arabic and in the club's own time zone: «الأربعاء 16
 * ديسمبر» and «7:00 م» (ص before noon, م from noon; 12:30 ص just after midnight) — the way the panel shows a time
 * (resources/js/lib/format.ts `time`), never «7:00 PM».
 */
final class ClubTime
{
    /** «7:00 م» */
    public static function clock(CarbonInterface $at): string
    {
        return self::local($at)->translatedFormat('g:i A');
    }

    /** «الأربعاء 16 ديسمبر» */
    public static function day(CarbonInterface $at): string
    {
        return self::local($at)->translatedFormat('l j F');
    }

    /** The club's time zone (Asia/Muscat): the club's day starts and ends by it. */
    public static function zone(): string
    {
        return app(TenantContext::class)->get()?->timezone ?: config('app.timezone');
    }

    private static function local(CarbonInterface $at): CarbonInterface
    {
        return $at->toImmutable()->setTimezone(self::zone())->locale('ar');
    }
}
