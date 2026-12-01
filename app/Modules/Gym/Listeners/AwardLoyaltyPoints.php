<?php

namespace App\Modules\Gym\Listeners;

use App\Modules\Finance\Events\InvoicePaid;
use App\Modules\Finance\Events\InvoiceVoided;
use App\Modules\Gym\Services\LoyaltyService;
use Throwable;

/** Loyalty points earned when an invoice is paid in full, and taken back if it is voided. Never stops the payment. */
final class AwardLoyaltyPoints
{
    public function __construct(private readonly LoyaltyService $loyalty) {}

    public function handlePaid(InvoicePaid $event): void
    {
        try {
            $this->loyalty->earn($event->invoice);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function handleVoided(InvoiceVoided $event): void
    {
        try {
            $this->loyalty->reverse($event->invoice);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
