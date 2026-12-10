<?php

namespace App\Modules\Inventory\Events;

use App\Modules\Inventory\Models\Sale;
use Illuminate\Foundation\Events\Dispatchable;

/** A website order staff marked ready to collect (OrderService::advance). */
class OrderReadyForPickup
{
    use Dispatchable;

    public function __construct(public readonly Sale $sale) {}
}
