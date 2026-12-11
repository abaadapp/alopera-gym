<?php

namespace App\Modules\Finance\Models;

use App\Core\Audit\Auditable;
use App\Core\Tenancy\BelongsToTenant;
use App\Core\Tenancy\BranchOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One date a recurring bill falls due (unique per bill and date): pending until it is paid by a normal expense
 * («دُفع») or skipped with a reason. Each alert is sent once: reminded_at, due_alerted_at, overdue_alerted_at.
 */
class RecurringExpenseDue extends Model implements BranchOwned
{
    use Auditable, BelongsToTenant;

    public const PENDING = 'pending';

    public const PAID = 'paid';

    public const SKIPPED = 'skipped';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'due_on' => 'immutable_date', 'expected_amount' => 'decimal:3', 'paid_at' => 'datetime', 'skipped_at' => 'datetime',
            'reminded_at' => 'datetime', 'due_alerted_at' => 'datetime', 'overdue_alerted_at' => 'datetime',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(RecurringExpense::class, 'recurring_expense_id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class)->withTrashed();
    }

    /** The bill's branch. */
    public function owningBranchId(): ?int
    {
        $branch = $this->item?->branch_id;

        return $branch ? (int) $branch : null;
    }
}
