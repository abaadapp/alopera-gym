<?php

namespace App\Modules\Gym\Events;

use App\Modules\Gym\Models\ClassSession;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Time, trainer or room of a booked session changed; booked members are told. $session is already saved with the
 * change, so the time it had when they booked comes along as $previousStartsAt.
 */
class ClassSessionChanged
{
    use Dispatchable;

    public function __construct(public readonly ClassSession $session, public readonly string $change, public readonly ?CarbonImmutable $previousStartsAt = null) {}
}
