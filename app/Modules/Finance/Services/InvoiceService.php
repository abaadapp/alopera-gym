<?php

namespace App\Modules\Finance\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Papers\PaperIssuer;
use App\Core\Support\BusinessRuleException;
use App\Core\Support\Money;
use App\Core\Support\NumberSequence;
use App\Core\Tenancy\TenantContext;
use App\Modules\Finance\Contracts\Billable;
use App\Modules\Finance\Events\InvoicePaid;
use App\Modules\Finance\Events\InvoiceVoided;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\InvoiceItem;
use App\Modules\Finance\Models\Payment;
use App\Modules\Payments\Models\PaymentLink;
use App\Modules\Payments\Models\PaymentReview;
use App\Modules\Payments\Services\PaymentLinks;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class InvoiceService
{
    public function __construct(
        private readonly TenantContext $tenants,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Issue an invoice: the draft below, numbered and saved with its lines; one with nothing to collect is paid at once.
     *
     * @param  list<array{description: string, quantity?: int|float|string, unit_price: string|int|float, discount?: string|int|float|null, itemable?: Model|null}>  $lines
     * @param  array{type?: string, branch_id?: int|null, due_date?: string|null, notes?: string|null, tax_rate?: float|int|null, issue_date?: string|null}  $options
     */
    public function issue(?Billable $billable, array $lines, array $options = [], ?string $customerName = null): Invoice
    {
        $invoice = $this->draft($billable, $lines, $options, $customerName);

        return DB::transaction(function () use ($invoice) {
            $items = $invoice->getRelation('items');
            $invoice->unsetRelation('items');
            $invoice->fill([
                'number' => NumberSequence::next('invoice'),
                'public_token' => Str::random(48),
                'created_by' => Auth::guard('web')->id(),
            ])->save();
            self::keepItems($invoice, $items);

            // Nothing to collect (fully discounted, upgrade credit covers it): it is paid on issue.
            if (Money::isZero($invoice->total)) {
                $invoice->forceFill(['status' => Invoice::PAID, 'paid_at' => now()])->save();
                InvoicePaid::dispatch($invoice);
            }

            return $invoice;
        });
    }

    /**
     * The invoice as it would be issued — each line's total, the discounts, the tax and the total worked out, the club
     * stamped as it is today — but not numbered and not saved. Issuing saves exactly this; the invoice form's live
     * paper is drawn from it, so what is previewed is what is issued.
     *
     * @param  list<array{description: string, quantity?: int|float|string, unit_price: string|int|float, discount?: string|int|float|null, itemable?: Model|null}>  $lines
     * @param  array{type?: string, branch_id?: int|null, due_date?: string|null, notes?: string|null, tax_rate?: float|int|null, issue_date?: string|null, customer_phone?: string|null, customer_email?: string|null, payment_terms_days?: int|null, internal_notes?: string|null, paper_lang?: string|null}  $options
     */
    public function draft(?Billable $billable, array $lines, array $options = [], ?string $customerName = null): Invoice
    {
        if ($lines === []) {
            throw new BusinessRuleException('invoice.empty', 'لا يمكن إصدار فاتورة بدون بنود.');
        }

        return $this->compose($billable, $lines, $options, $customerName);
    }

    /**
     * The invoice editor's live paper: draft() as it stands, and before the first line too (a sheet with nothing on it
     * yet, totals at zero). Never saved or issued: issue() and the editor's drafts go through draft(), which refuses
     * an invoice without lines.
     *
     * @param  list<array{description: string, quantity?: int|float|string, unit_price: string|int|float, discount?: string|int|float|null, itemable?: Model|null}>  $lines
     * @param  array<string, mixed>  $options
     */
    public function preview(?Billable $billable, array $lines, array $options = [], ?string $customerName = null): Invoice
    {
        return $this->compose($billable, $lines, $options, $customerName);
    }

    /**
     * A line may name the earlier line it goes with (parent: its index in $lines) — an add-on under its product.
     *
     * @param  list<array{description: string, quantity?: int|float|string, unit_price: string|int|float, discount?: string|int|float|null, itemable?: Model|null, parent?: int|null}>  $lines
     * @param  array<string, mixed>  $options
     */
    private function compose(?Billable $billable, array $lines, array $options, ?string $customerName): Invoice
    {
        $tenant = $this->tenants->require();
        $subtotal = 0;
        $discount = 0;
        $items = [];

        foreach ($lines as $line) {
            $qty = (float) ($line['quantity'] ?? 1);
            $gross = Money::toMinor(Money::mul($line['unit_price'], $qty));
            $lineDiscount = Money::toMinor($line['discount'] ?? 0);

            if ($qty <= 0 || $gross < 0 || $lineDiscount < 0 || $lineDiscount > $gross) {
                throw new BusinessRuleException('invoice.line', 'بند غير صالح في الفاتورة.');
            }

            $subtotal += $gross;
            $discount += $lineDiscount;
            $itemable = $line['itemable'] ?? null;
            $item = new InvoiceItem([
                'description' => Str::limit($line['description'], 250),
                'quantity' => $qty,
                'unit_price' => Money::normalize($line['unit_price']),
                'discount' => Money::fromMinor($lineDiscount),
                'line_total' => Money::fromMinor($gross - $lineDiscount),
                'itemable_type' => $itemable?->getMorphClass(),
                'itemable_id' => $itemable?->getKey(),
            ]);
            if (isset($line['parent'])) {
                $item->setRelation('parent', $items[$line['parent']] ?? throw new BusinessRuleException('invoice.line', 'بند غير صالح في الفاتورة.'));
            }
            $items[] = $item;
        }

        $taxRate = (float) ($options['tax_rate'] ?? $tenant->setting('vat_rate', 0));
        $taxable = $subtotal - $discount;
        $tax = (int) round($taxable * $taxRate / 100);
        $total = $taxable + $tax;
        // What decimal(12,3) holds: a total past it is refused here, not left to fail in the database.
        if ($subtotal > Money::MAX_MINOR || $total > Money::MAX_MINOR) {
            throw new BusinessRuleException('invoice.too_large', 'قيمة الفاتورة أكبر مما يُسجَّل؛ قسّمها على أكثر من فاتورة.');
        }
        $issueDate = CarbonImmutable::parse($options['issue_date'] ?? today());
        $dueDays = (int) $tenant->setting('invoice_due_days', 0);

        $invoice = new Invoice([
            'branch_id' => $options['branch_id'] ?? null,
            'billable_type' => $billable instanceof Model ? $billable->getMorphClass() : null,
            'billable_id' => $billable instanceof Model ? $billable->getKey() : null,
            'customer_name' => $billable?->billingName() ?? ($customerName ?: 'عميل نقدي'),
            'customer_phone' => $billable?->billingPhone() ?? ($options['customer_phone'] ?? null),
            'customer_email' => $billable?->billingEmail() ?? ($options['customer_email'] ?? null),
            'type' => $options['type'] ?? 'other',
            'status' => Invoice::ISSUED,
            'issue_date' => $issueDate,
            'due_date' => $options['due_date'] ?? $issueDate->addDays($dueDays),
            'subtotal' => Money::fromMinor($subtotal),
            'discount_total' => Money::fromMinor($discount),
            'tax_rate' => $taxRate,
            'tax_total' => Money::fromMinor($tax),
            'total' => Money::fromMinor($total),
            'paid_total' => '0',
            'currency' => $tenant->currency,
            // The club as it is today, printed on this invoice from now on (PaperIssuer).
            'issuer' => PaperIssuer::stamp($tenant),
            'notes' => $options['notes'] ?? null,
            // The editor's: the terms the due date came from, and the team's note (never printed).
            'payment_terms_days' => $options['payment_terms_days'] ?? null,
            'internal_notes' => $options['internal_notes'] ?? null,
            // The face its paper prints in, chosen in the editor (none: the invoice template's).
            'paper_lang' => $options['paper_lang'] ?? null,
        ]);

        return $invoice->setRelation('items', new Collection($items));
    }

    /**
     * Save the lines of an invoice (or a draft) in their order, each add-on line under the product line it goes with.
     *
     * @param  iterable<InvoiceItem>  $items  from draft()
     */
    public static function keepItems(Invoice $invoice, iterable $items): void
    {
        foreach ($items as $item) {
            if ($item->relationLoaded('parent')) {
                $item->parent_id = $item->getRelation('parent')->getKey();
            }
            $invoice->items()->save($item);
        }
    }

    public function void(Invoice $invoice, string $reason): Invoice
    {
        return DB::transaction(function () use ($invoice, $reason) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($invoice->status === Invoice::VOID) {
                return $invoice;
            }

            // Paymob money under review on it (PaymentReview, open): not voided, from whichever path cancels it.
            PaymentReview::refuseVoidWhileOpen($invoice);

            // Net money counts: a fully refunded invoice can be voided; a transfer awaiting confirmation blocks it.
            $hasPending = Payment::where('invoice_id', $invoice->id)->where('status', Payment::PENDING)->exists();

            if (! Money::isZero($invoice->paid_total) || $hasPending) {
                throw new BusinessRuleException('invoice.has_payments', 'لا يمكن إلغاء فاتورة عليها دفعات. قم برد المبلغ أولًا.');
            }
            // A credit note already took back part of it in the books; voiding would take that part back a second time.
            if (! Money::isZero($invoice->credited_total)) {
                throw new BusinessRuleException('invoice.credited', 'على الفاتورة إشعار دائن، فلا تُلغى. أصدر إشعارًا دائنًا بما بقي منها بدل الإلغاء.');
            }
            // A payment link's invoice (#213): not while a payment on it is in progress or under review.
            if (PaymentLink::where('invoice_id', $invoice->id)->exists()) {
                PaymentLinks::refuseWhileMoneyIsUnsettled($invoice);
            }

            $invoice->forceFill([
                'status' => Invoice::VOID,
                'voided_at' => now(),
                'void_reason' => $reason,
                'voided_by' => Auth::guard('web')->id(),
            ])->save();

            $this->audit->log('invoice.voided', $invoice, ['reason' => $reason]);
            InvoiceVoided::dispatch($invoice);

            return $invoice;
        });
    }
}
