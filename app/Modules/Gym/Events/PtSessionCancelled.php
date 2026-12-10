<?php

namespace App\Modules\Gym\Events;

use App\Modules\Gym\Models\PtSession;
use Illuminate\Foundation\Events\Dispatchable;

/** A booked session with a coach or a nutritionist cancelled (PtService::close): it is not taken from the package. */
class PtSessionCancelled
{
    use Dispatchable;

    public function __construct(public readonly PtSession $session) {}
}
