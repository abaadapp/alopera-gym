<?php

namespace App\Modules\Gym\Events;

use App\Modules\Gym\Models\PtSession;
use Illuminate\Foundation\Events\Dispatchable;

/** A session with a coach or a nutritionist booked on a package (PtService::schedule). */
class PtSessionBooked
{
    use Dispatchable;

    public function __construct(public readonly PtSession $session) {}
}
