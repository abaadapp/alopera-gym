<?php

namespace App\Modules\Accounting\Services;

use App\Core\Support\BusinessRuleException;
use App\Core\Support\Money;
use App\Core\Tenancy\TenantContext;
use App\Models\Tenant;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Finance\Models\CreditNote;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Gym\Models\GiftMembership;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Turns the club's finance records into journal entries, without touching the services that issue invoices or
 * take payments: it runs after they commit, and posting the same record again changes nothing (source keys).
 * So the books can also be built for records from before the books existed (accounting:sync).
 *
 *   invoice issued       Dr receivable (total)          Cr revenue of its type (net of tax), Cr VAT payable
 *                        (an invoice of the editor, «other», since 2026-11-21: Cr each line's revenue — memberships,
 *                        personal training, store products, other services — net of its discount)
 *   invoice voided       the issue entry is reversed
 *   payment completed    Dr the money account it went into          Cr receivable (Cr customer credits for what was not applied)
 *   payment cancelled    the receipt entry is reversed (in an open period)
 *   refund paid          Dr receivable (customer credits if from credit) Cr the money account it left from
 *   credit note          Dr returns & allowances, Dr VAT payable    Cr receivable
 *                        (on a gift still owed: Dr gifts not yet used instead of returns)
 *   gift invoice         Dr receivable   Cr gifts not yet used (a liability: deferred revenue), Cr VAT payable
 *   gift redeemed        Dr gifts not yet used                     Cr membership revenue (what is left of it; a package: PT revenue)
 *   gift closed unused   Dr gifts not yet used                     Cr expired gifts revenue (expired, or refunded in part)
 *   expense              Dr the category's account                  Cr the cash or bank account that paid it (edits and deletes reverse)
 *
 * The money account is the one kept with the payment or expense; older records without one take the account the
 * finance settings give their method.
 */
final class LedgerProjector
{
    /** The revenue account of an editor invoice's line, by what it sells (the rest: other revenue). */
    private const LINE_REVENUE = [
        'membership' => 'revenue_membership',
        'pt_subscription' => 'revenue_pt',
        'product' => 'revenue_pos',
        'product_addon' => 'revenue_pos',
    ];

    /**
     * Editor invoices made from this day are credited line by line (owner's decision); one made before keeps the account
     * of its kind even if the books reach it only now (accounting:sync), so nothing booked before is booked otherwise.
     */
    public const LINE_REVENUE_FROM = '2026-11-21';

    public function __construct(private readonly Ledger $ledger, private readonly ChartOfAccounts $chart, private readonly TenantContext $tenants) {}

    public function project(Model $record, bool $deleted = false): void
    {
        $this->within($record, function () use ($record, $deleted) {
            match (true) {
                $record instanceof Invoice => $this->invoice($record),
                $record instanceof Payment => $this->payment($record),
                $record instanceof CreditNote => $this->creditNote($record),
                $record instanceof Expense => $this->expense($record, $deleted || $record->trashed()),
                $record instanceof GiftMembership => $this->gift($record),
                default => null,
            };
        });
    }

    public function invoice(Invoice $invoice): void
    {
        if ($invoice->status === Invoice::DRAFT) {
            return;
        }

        $issue = $this->entry('invoice', $invoice->id, 'issue');
        if ($invoice->status === Invoice::VOID) {
            if ($issue && $issue->reversed_at === null) {
                $this->ledger->reverse($issue, 'إلغاء الفاتورة '.$invoice->number, $this->key('invoice', $invoice->id, 'void'), $invoice->voided_at ?? now());
            }

            return;
        }
        if ($issue || Money::isZero($invoice->total)) {
            return;
        }

        $tax = Money::normalize($invoice->tax_total);
        $this->ledger->post([
            'date' => $invoice->issue_date,
            'description' => "فاتورة {$invoice->number} — {$invoice->customer_name}",
            'branch_id' => $invoice->branch_id,
            ...$this->key('invoice', $invoice->id, 'issue'),
        ], [
            ['account' => $this->chart->account('receivable'), 'debit' => $invoice->total],
            ...$this->revenue($invoice, Money::sub($invoice->total, $tax)),
            ['account' => $this->chart->account('vat_payable'), 'credit' => $tax],
        ]);
    }

    /**
     * Where an invoice's revenue (net of tax) is credited. An invoice of one kind (a membership, a package, a till sale,
     * a gift) to its kind's account, as always. An invoice of the editor («other») may carry several (owner's decision,
     * 2026-11-21): each line's net (its total after its own discount, which is what the revenue is the sum of) to its
     * kind's account — memberships, personal training, store products and their add-ons — and the rest (programs,
     * lines typed in) to other revenue. Only an entry not posted yet is built so (one posted stays as it is), and only
     * for an invoice made from LINE_REVENUE_FROM on. Tax and discounts are as before: the VAT on its own line, each
     * line's discount inside its net; a void reverses the entry as posted, a credit note goes to returns as any does.
     *
     * @return list<array{account: Account, credit: string}>
     */
    private function revenue(Invoice $invoice, string $net): array
    {
        $single = [['account' => $this->chart->forInvoiceType($invoice->type), 'credit' => $net]];
        if ($invoice->type !== 'other' || ($invoice->created_at && $invoice->created_at->lt(self::LINE_REVENUE_FROM))) {
            return $single;
        }

        $by = [];
        foreach ($invoice->items()->get(['itemable_type', 'line_total']) as $item) {
            $key = self::LINE_REVENUE[$item->itemable_type] ?? 'revenue_other';
            $by[$key] = Money::add($by[$key] ?? '0', $item->line_total);
        }
        // The lines are the revenue to the baisa (InvoiceService); were they ever not, the whole goes to other revenue.
        if (Money::cmp(array_reduce($by, fn ($t, $v) => Money::add($t, $v), '0'), $net) !== 0) {
            return $single;
        }

        $lines = [];
        foreach (['revenue_membership', 'revenue_pt', 'revenue_pos', 'revenue_other'] as $key) {
            if (isset($by[$key]) && ! Money::isZero($by[$key])) {
                $lines[] = ['account' => $this->chart->account($key), 'credit' => $by[$key]];
            }
        }

        return $lines ?: $single;
    }

    public function payment(Payment $payment): void
    {
        if (Money::isZero($payment->amount)) {
            return;
        }
        $refund = $payment->kind === Payment::KIND_REFUND;
        $label = $payment->receipt_number ?? '#'.$payment->id;

        if ($payment->status === Payment::CANCELLED) {
            $receipt = $this->entry('payment', $payment->id, 'receive');
            if ($receipt && $receipt->reversed_at === null) {
                $this->ledger->reverse($receipt, 'إلغاء الدفعة '.$label.': '.$payment->cancel_reason, $this->key('payment', $payment->id, 'cancel'), $payment->cancelled_at ?? now());
            }

            return;
        }
        if ($payment->status !== Payment::COMPLETED) {
            return;
        }

        $money = ($payment->account_id ? Account::find($payment->account_id) : null) ?? $this->chart->moneyFor($payment->method, 'receipt');
        $receivable = $this->chart->account('receivable');
        $credit = Money::normalize($payment->credit_amount ?? 0);
        $receipt = $this->entry('payment', $payment->id, 'receive');

        // Recorded before customer credit had its own account (the whole amount against the receivable): moved once.
        if (! $refund && $receipt && ! Money::isZero($credit) && ! $receipt->lines()->where('account_id', $this->chart->account('customer_credits')->id)->exists()) {
            $this->ledger->post([
                'date' => app(AccountingPeriods::class)->postingDate($payment->paid_at),
                'description' => 'رصيد دائن للعميل من الدفعة '.$label,
                'branch_id' => $payment->branch_id,
                ...$this->key('payment', $payment->id, 'credit'),
            ], [['account' => $receivable, 'debit' => $credit], ['account' => $this->chart->account('customer_credits'), 'credit' => $credit]]);
        }

        $this->ledger->post([
            'date' => $payment->confirmed_at ?? $payment->paid_at ?? $payment->created_at,
            'description' => ($refund ? 'رد مبلغ ' : 'تحصيل ').$label.' — '.(Payment::METHOD_LABELS[$payment->method] ?? $payment->method),
            'branch_id' => $payment->branch_id,
            ...$this->key('payment', $payment->id, $refund ? 'refund' : 'receive'),
        ], $refund
            ? [['account' => $payment->from_credit ? $this->chart->account('customer_credits') : $receivable, 'debit' => $payment->amount], ['account' => $money, 'credit' => $payment->amount]]
            : [
                ['account' => $money, 'debit' => $payment->amount],
                ['account' => $receivable, 'credit' => Money::sub($payment->amount, $credit)],
                ['account' => $this->chart->account('customer_credits'), 'credit' => $credit],
            ], allowClosedAccounts: true);
    }

    public function creditNote(CreditNote $note): void
    {
        if (Money::isZero($note->amount)) {
            return;
        }

        // The note gives back revenue and, with it, its share of the tax: the VAT owed falls as the revenue does.
        $tax = Money::normalize($note->tax_amount ?? 0);
        $vat = $this->chart->account('vat_payable');
        $issued = $this->entry('credit_note', $note->id, 'issue');
        if (! $issued) {
            $this->ledger->post([
                'date' => $note->created_at ?? now(),
                'description' => "إشعار دائن {$note->number} — {$note->reason}",
                'branch_id' => $note->branch_id,
                ...$this->key('credit_note', $note->id, 'issue'),
            ], array_values(array_filter([
                ['account' => $this->chart->account($this->giftOwedAt($note) ? 'gift_liability' : 'sales_returns'), 'debit' => Money::sub($note->amount, $tax)],
                Money::isZero($tax) ? null : ['account' => $vat, 'debit' => $tax],
                ['account' => $this->chart->account('receivable'), 'credit' => $note->amount],
            ])));

            return;
        }

        // Posted before the tax was split out (the whole amount to returns): the tax is moved to the VAT payable once.
        if (! Money::isZero($tax) && ! $issued->lines()->where('account_id', $vat->id)->exists()) {
            $this->ledger->post([
                'date' => app(AccountingPeriods::class)->postingDate($note->created_at),
                'description' => "ضريبة الإشعار الدائن {$note->number} — تصحيح",
                'branch_id' => $note->branch_id,
                ...$this->key('credit_note', $note->id, 'tax'),
            ], [
                ['account' => $vat, 'debit' => $tax],
                ['account' => $this->chart->account('sales_returns'), 'credit' => $tax],
            ]);
        }
    }

    public function expense(Expense $expense, bool $deleted = false): void
    {
        DB::transaction(function () use ($expense, $deleted) {
            // Edited by two hands at once, each request posts after its own commit with the amount it saved: the books
            // follow the record as it stands now, read under a lock, whichever posting comes in last.
            $now = Expense::withTrashed()->whereKey($expense->id)->lockForUpdate()->first();
            $now ? $this->postExpense($now, $now->trashed()) : $this->postExpense($expense, $deleted);
        });
    }

    private function postExpense(Expense $expense, bool $deleted): void
    {
        $current = JournalEntry::with('lines')->where(['source_type' => 'expense', 'source_id' => $expense->id, 'source_event' => 'record'])
            ->whereNull('reversed_at')->latest('revision')->first();
        $lastRevision = (int) JournalEntry::where(['source_type' => 'expense', 'source_id' => $expense->id, 'source_event' => 'record'])->max('revision');

        if ($deleted) {
            if ($current) {
                $this->ledger->reverse($current, "حذف المصروف {$expense->number}", $this->key('expense', $expense->id, 'delete', $current->revision), $current->entry_date);
            }

            return;
        }

        $account = $this->chart->forCategory($expense->category);
        $money = ($expense->account_id ? Account::find($expense->account_id) : null) ?? $this->chart->moneyFor($expense->payment_method, 'spending');
        if ($current) {
            $debit = $current->lines->firstWhere('debit', '>', 0);
            $credit = $current->lines->firstWhere('credit', '>', 0);
            $same = $debit?->account_id === $account->id && $credit?->account_id === $money->id
                && Money::cmp($current->total, $expense->amount) === 0 && $current->entry_date->isSameDay($expense->expense_date);
            if ($same) {
                return;
            }
            // Edited: the old posting is reversed on its own date (today if that month is closed) and the record posted
            // again as it now stands, so each month carries the expense once.
            $this->ledger->reverse($current, "تعديل المصروف {$expense->number}", $this->key('expense', $expense->id, 'adjust', $current->revision), $current->entry_date);
        }

        $this->ledger->post([
            'date' => $expense->expense_date,
            'description' => "مصروف {$expense->number} — {$expense->description}",
            'branch_id' => $expense->branch_id,
            ...$this->key('expense', $expense->id, 'record', $lastRevision + 1),
        ], [
            ['account' => $account, 'debit' => $expense->amount],
            ['account' => $money, 'credit' => $expense->amount],
        ]);
    }

    /**
     * Post everything of the current club that is not in the books yet (records from before the books existed, or
     * whose live posting failed). A record dated in a closed period is skipped and counted (the period's checks keep
     * that from happening). A record that cannot be posted is reported, handed to `$failed` and counted, and the
     * rest still go in: one bad record does not keep the others out of the books.
     *
     * @param  (callable(Model): void)|null  $failed
     */
    public function syncClub(?callable $failed = null): array
    {
        $this->chart->ensure();
        $counts = ['invoices' => 0, 'payments' => 0, 'credit_notes' => 0, 'expenses' => 0, 'gifts' => 0, 'skipped_closed' => 0, 'failed' => 0];
        $before = JournalEntry::count();
        $each = function (Model $record, callable $post) use (&$counts, $failed) {
            try {
                $post();
            } catch (Throwable $e) {
                if ($e instanceof BusinessRuleException && $e->rule === 'period.closed') {
                    $counts['skipped_closed']++;

                    return;
                }
                report($e);
                $counts['failed']++;
                $failed && $failed($record);
            }
        };

        Invoice::query()->orderBy('id')->each(function (Invoice $i) use (&$counts, $each) {
            $each($i, fn () => $this->invoice($i));
            $counts['invoices']++;
        });
        CreditNote::query()->orderBy('id')->each(function (CreditNote $n) use (&$counts, $each) {
            $each($n, fn () => $this->creditNote($n));
            $counts['credit_notes']++;
        });
        Payment::query()->orderBy('id')->each(function (Payment $p) use (&$counts, $each) {
            $each($p, fn () => $this->payment($p));
            $counts['payments']++;
        });
        Expense::withTrashed()->with('category')->orderBy('id')->each(function (Expense $e) use (&$counts, $each) {
            // A record deleted before the books existed never reached them: nothing to post or reverse.
            if ($e->trashed() && ! $this->entry('expense', $e->id, 'record')) {
                return;
            }
            $each($e, fn () => $this->expense($e, $e->trashed()));
            $counts['expenses']++;
        });
        // After the invoices and credit notes whose amounts they move out of the gifts' liability.
        GiftMembership::query()->whereIn('status', [GiftMembership::REDEEMED, GiftMembership::EXPIRED, GiftMembership::REFUNDED])
            ->orderBy('id')->each(function (GiftMembership $g) use (&$counts, $each) {
                $each($g, fn () => $this->gift($g));
                $counts['gifts']++;
            });

        return $counts + ['entries_added' => JournalEntry::count() - $before];
    }

    /**
     * A gift leaves the liability once (#192): redeemed, it becomes membership revenue (a package gift: personal-training
     * revenue); closed unused (its window
     * passed, or finance refunded it in part), what is left of it is income. The amount is what its invoice put there
     * (net of tax) less the credit notes issued while it was still owed; what is credited later comes out of revenue.
     * VAT was charged on the gift's invoice when it was sold, so neither move carries tax.
     */
    public function gift(GiftMembership $gift): void
    {
        $move = $this->giftMove($gift);
        if (! $move || $this->entry('gift', $gift->id, $move['event'])) {
            return;
        }

        $this->ledger->post([
            'date' => app(AccountingPeriods::class)->postingDate($move['at']),
            'description' => "{$move['label']} {$gift->number} — الفاتورة {$move['invoice']->number}",
            'branch_id' => $gift->branch_id ?? $move['invoice']->branch_id,
            ...$this->key('gift', $gift->id, $move['event']),
        ], [
            ['account' => $this->chart->account('gift_liability'), 'debit' => $move['amount']],
            ['account' => $this->chart->account($move['to']), 'credit' => $move['amount']],
        ]);
    }

    /**
     * Has the gift a move out of the liability that the books do not have (its live posting failed, or has not run)?
     * The period's checks ask this, so a month does not close without the gifts redeemed, expired or closed in it.
     */
    public function giftUnposted(GiftMembership $gift): bool
    {
        $move = $this->giftMove($gift);

        return $move !== null && ! $this->entry('gift', $gift->id, $move['event']);
    }

    /**
     * What the gift's state moves out of the liability, if anything: the event, when it happened, the account it goes
     * to and the amount. Null when the state moves nothing (not redeemed, expired or closed; no invoice; its invoice
     * voided; or nothing left of it after the credit notes).
     *
     * @return array{event: string, at: \DateTimeInterface, to: string, label: string, amount: string, invoice: Invoice}|null
     */
    private function giftMove(GiftMembership $gift): ?array
    {
        [$event, $at, $to, $label] = match ($gift->status) {
            // A plan becomes membership revenue; a training or nutrition package, personal-training revenue (4102,
            // where every package sold is credited, ChartOfAccounts::forInvoiceType('pt')).
            GiftMembership::REDEEMED => ['redeem', $gift->redeemed_at, $gift->isPackage() ? 'revenue_pt' : 'revenue_membership', 'استخدام الهدية'],
            GiftMembership::EXPIRED => ['expire', $gift->expired_at, 'revenue_gift_breakage', 'انتهاء مهلة الهدية'],
            GiftMembership::REFUNDED => ['close', $gift->refunded_at, 'revenue_gift_breakage', 'ما بقي من الهدية بعد ردّ مبلغها'],
            default => [null, null, null, null],
        };
        if (! $event || ! $at || ! $gift->invoice_id) {
            return null;
        }
        $invoice = Invoice::find($gift->invoice_id);
        if (! $invoice || $invoice->status === Invoice::VOID) {
            return null;
        }

        $owed = Money::sub($invoice->total, $invoice->tax_total);
        CreditNote::where('invoice_id', $invoice->id)->get()->filter(fn (CreditNote $n) => $this->giftOwedAt($n, $gift))
            ->each(function (CreditNote $n) use (&$owed) {
                $owed = Money::sub($owed, Money::sub($n->amount, $n->tax_amount ?? 0));
            });

        return Money::cmp($owed, 0) > 0 ? ['event' => $event, 'at' => $at, 'to' => $to, 'label' => $label, 'amount' => $owed, 'invoice' => $invoice] : null;
    }

    /**
     * Was the gift on this note's invoice still owed when the note was issued (so the note takes back the liability,
     * not revenue)? A gift is owed until it is redeemed or expires, and up to and including the note that refunded it.
     */
    private function giftOwedAt(CreditNote $note, ?GiftMembership $gift = null): bool
    {
        $gift ??= GiftMembership::where('invoice_id', $note->invoice_id)->first();
        if (! $gift) {
            return false;
        }
        $at = $note->created_at;

        // A note before the gift was redeemed or expired would have closed it (a gift not used is refunded only in full,
        // GiftService::guardCredit), so it could not have been redeemed or expired after: a note of the same second came after.
        return match (true) {
            $gift->refund_note_id !== null && $note->id > $gift->refund_note_id => false,
            $gift->redeemed_at !== null && $at !== null && $gift->redeemed_at->lte($at) => false,
            $gift->expired_at !== null && $at !== null && $gift->expired_at->lte($at) => false,
            default => true,
        };
    }

    private function entry(string $type, int $id, string $event): ?JournalEntry
    {
        return JournalEntry::where(['source_type' => $type, 'source_id' => $id, 'source_event' => $event])->latest('revision')->first();
    }

    /** @return array{source_type: string, source_id: int, event: string, revision: int} */
    private function key(string $type, int $id, string $event, int $revision = 1): array
    {
        return ['source_type' => $type, 'source_id' => $id, 'event' => $event, 'revision' => $revision];
    }

    private function within(Model $record, callable $callback): void
    {
        if ($this->tenants->id() === (int) $record->tenant_id) {
            $callback();

            return;
        }

        $this->tenants->run(Tenant::findOrFail($record->tenant_id), $callback);
    }
}
