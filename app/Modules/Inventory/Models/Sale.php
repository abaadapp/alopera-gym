<?php

namespace App\Modules\Inventory\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Core\Tenancy\BranchOwned;
use App\Core\Tenancy\OwnedByBranch;
use App\Models\Branch;
use App\Models\User;
use App\Modules\Finance\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * One record per sale, from either source: the point of sale (completed on the spot) or an order placed on the
 * club's website (pending until handed over, or cancelled). The money side lives on the linked invoice and its
 * payments; the books are posted from those, never from the sale, so revenue is counted once.
 */
class Sale extends Model implements BranchOwned
{
    use BelongsToTenant, OwnedByBranch;

    public const POS = 'pos';

    public const WEBSITE = 'website';

    public const PENDING = 'pending';

    public const COMPLETED = 'completed';

    public const VOIDED = 'voided';

    public const CANCELLED = 'cancelled';

    /** Website order steps, in order. */
    public const FULFILLMENT = ['new', 'preparing', 'ready', 'delivered'];

    /**
     * When a completed sale was completed, as SQL: a website order when it was handed over, a till sale when it was
     * made (it has no handing over). What every report dates a sale by (تقرير المبيعات, مبيعات المنتجات).
     */
    public const COMPLETED_AT = 'coalesce(sales.delivered_at, sales.created_at)';

    /**
     * The lines of these sales, each with net_total: its amount after the discount on the whole sale, taken off the
     * lines in order, each at most down to zero — as PosService puts it on the invoice. The lines of a sale add up to
     * its total before tax.
     */
    public static function netLines(Builder $sales): QueryBuilder
    {
        return DB::table('sale_items as i')->join('sales as s', 's.id', '=', 'i.sale_id')
            ->whereIn('i.sale_id', (clone $sales)->select('sales.id'))
            ->selectRaw('i.*, i.line_total - least(i.line_total, greatest(0, s.discount - coalesce(sum(i.line_total) over (partition by i.sale_id order by i.id rows between unbounded preceding and 1 preceding), 0))) as net_total');
    }

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:3',
            'discount' => 'decimal:3',
            'tax' => 'decimal:3',
            'total' => 'decimal:3',
            'voided_at' => 'datetime',
            'reserved_until' => 'datetime',
            'paid_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class)->orderBy('id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function customer(): MorphTo
    {
        return $this->morphTo()->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function posDevice(): BelongsTo
    {
        return $this->belongsTo(PosDevice::class)->withTrashed();
    }

    public function deliveredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delivered_by');
    }

    public function isOrder(): bool
    {
        return $this->source === self::WEBSITE;
    }

    /** Name shown for the buyer: the member, the name typed at checkout, or a walk-in. */
    public function buyerName(): string
    {
        return $this->customer?->full_name ?? $this->customer?->name ?? $this->customer_name ?? 'عميل نقدي';
    }
}
