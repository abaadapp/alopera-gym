<?php

namespace App\Modules\Accounting\Services;

use App\Core\Support\Money;
use App\Core\Support\Period;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «الإيرادات»: where each revenue came from. A row is a journal line on a revenue account, so the rows of a period add
 * up to the revenue of the financial summary to the baisa; the invoice behind the line (its own, the one a credit note
 * lowers, or the one a redeemed gift was sold on) says who, for what, and how it was paid. Cancellations and returns
 * are rows of their own, with a minus.
 */
final class RevenueSources
{
    /** How a row's invoice was paid. Every row falls in exactly one, so these too add up to the total. */
    public const PAID_BY = Payment::METHOD_LABELS + [
        'mixed' => 'أكثر من طريقة',
        'partial' => 'مدفوعة جزئيًا',
        'unpaid' => 'لم تُدفع بعد',
        'void' => 'فاتورة ملغاة أو مردودة',
        'device' => 'قارئ الجهاز',
        'none' => 'قيد بلا فاتورة',
    ];

    /** @param  array{account_id?: int|null, paid_by?: string|null, q?: string|null}  $filters */
    public function rows(Period $period, array $filters = []): LengthAwarePaginator
    {
        $page = $this->query($period, $filters)->orderByDesc('entry_date')->orderByDesc('entry_id')->orderBy('line_id')->paginate(30)->withQueryString();
        $invoices = Invoice::with(['items', 'creator:id,name'])->whereIn('id', $page->pluck('invoice_id')->filter()->unique())->get()->keyBy('id');
        $receipts = $this->receipts($invoices->keys());

        return $page->through(function ($r) use ($invoices, $receipts) {
            /** @var Invoice|null $invoice */
            $invoice = $r->invoice_id ? $invoices->get($r->invoice_id) : null;

            return [
                'id' => $r->line_id,
                'date' => $r->entry_date,
                'entry' => $r->entry_number,
                'description' => $r->description,
                'type' => $r->account_name,
                'amount' => Money::normalize($r->amount),
                'customer' => $invoice?->customer_name ?? $r->device_name,
                'items' => $invoice ? $this->items($invoice, $r->system_key) : [],
                'invoice' => $invoice ? ['id' => $invoice->id, 'number' => $invoice->number] : null,
                'receipts' => $invoice ? $receipts->get($invoice->id, collect())->unique()->values()->all() : [],
                'paid_by' => $r->paid_by,
                'paid_by_label' => self::PAID_BY[$r->paid_by] ?? $r->paid_by,
                // Paid in part or in more ways than one: which ways.
                'methods' => in_array($r->paid_by, ['mixed', 'partial'], true) ? array_map(fn ($m) => Payment::METHOD_LABELS[$m] ?? $m, explode(',', $r->methods)) : [],
                // No one at the desk made it and Paymob took the money: the member paid on the website or the portal.
                'by' => $invoice?->creator?->name ?? ($invoice && $r->paid_by === 'paymob' ? 'أونلاين' : $r->author),
            ];
        });
    }

    /** The sum of the rows the filters leave. */
    public function total(Period $period, array $filters = []): string
    {
        return Money::normalize($this->query($period, $filters)->sum('amount'));
    }

    /** @return list<array{id: int, name: string, amount: string, count: int}> */
    public function byType(Period $period): array
    {
        return $this->query($period)->groupBy('account_id', 'account_name', 'account_code')->orderBy('account_code')
            ->selectRaw('account_id, account_name, sum(amount) as amount, count(*) as count')->get()
            ->map(fn ($r) => ['id' => $r->account_id, 'name' => $r->account_name, 'amount' => Money::normalize($r->amount), 'count' => $r->count])->all();
    }

    /** @return list<array{key: string, name: string, amount: string, count: int}> */
    public function byPayment(Period $period): array
    {
        $sums = $this->query($period)->groupBy('paid_by')->selectRaw('paid_by, sum(amount) as amount, count(*) as count')->get()->keyBy('paid_by');

        return collect(self::PAID_BY)->filter(fn ($name, $key) => $sums->has($key))
            ->map(fn ($name, $key) => ['key' => $key, 'name' => $name, 'amount' => Money::normalize($sums[$key]->amount), 'count' => $sums[$key]->count])->values()->all();
    }

    private function query(Period $period, array $filters = []): Builder
    {
        $lines = $period->apply(JournalLine::query(), 'e.entry_date')
            ->join('gym_journal_entries as e', 'e.id', '=', 'gym_journal_lines.journal_entry_id')
            ->join('gym_accounts as a', 'a.id', '=', 'gym_journal_lines.account_id')
            ->leftJoin('users as u', 'u.id', '=', 'e.created_by')
            ->leftJoin('credit_notes as cn', fn ($j) => $j->on('cn.id', '=', 'e.source_id')->on('cn.tenant_id', '=', 'e.tenant_id')->where('e.source_type', 'credit_note'))
            ->leftJoin('gym_gift_memberships as g', fn ($j) => $j->on('g.id', '=', 'e.source_id')->on('g.tenant_id', '=', 'e.tenant_id')->where('e.source_type', 'gift'))
            ->leftJoin('revenue_device_deposits as dd', fn ($j) => $j->on('dd.id', '=', 'e.source_id')->on('dd.tenant_id', '=', 'e.tenant_id')->where('e.source_type', 'device_deposit'))
            ->leftJoin('revenue_devices as d', 'd.id', '=', 'dd.revenue_device_id')
            ->leftJoin('invoices as i', fn ($j) => $j->on('i.tenant_id', '=', 'e.tenant_id')
                ->whereRaw("i.id = case e.source_type when 'invoice' then e.source_id when 'credit_note' then cn.invoice_id when 'gift' then g.invoice_id end"))
            ->where('a.type', 'revenue')
            ->selectRaw('gym_journal_lines.id as line_id, gym_journal_lines.credit - gym_journal_lines.debit as amount,
                e.id as entry_id, e.number as entry_number, e.entry_date, e.description, u.name as author,
                a.id as account_id, a.code as account_code, a.name as account_name, a.system_key,
                i.id as invoice_id, i.status as invoice_status, i.number as invoice_number, i.customer_name, d.name as device_name')
            // What was applied to the invoice: its payments less what they left as credit, and credit moved to it.
            ->selectRaw("(select string_agg(distinct m.method, ',') from (
                select p.method from payments p where p.invoice_id = i.id and p.kind = 'payment' and p.status = 'completed' and p.amount > p.credit_amount
                union select p.method from payment_allocations pa join payments p on p.id = pa.payment_id where pa.invoice_id = i.id and p.status = 'completed'
            ) m) as methods");

        $rows = DB::query()->fromSub($lines, 'l')->selectRaw("l.*, case
            when device_name is not null then 'device'
            when invoice_id is null then 'none'
            when invoice_status = 'void' or (invoice_status = 'credited' and methods is null) then 'void'
            when methods is null then 'unpaid'
            when invoice_status = 'partially_paid' then 'partial'
            when methods like '%,%' then 'mixed'
            else methods end as paid_by");

        return DB::query()->fromSub($rows, 'r')
            ->when($filters['account_id'] ?? null, fn ($q, $id) => $q->where('account_id', $id))
            ->when($filters['paid_by'] ?? null, fn ($q, $key) => $q->where('paid_by', $key))
            ->when($filters['q'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('customer_name', 'ilike', "%{$s}%")->orWhere('device_name', 'ilike', "%{$s}%")
                ->orWhere('invoice_number', 'ilike', "%{$s}%")->orWhere('entry_number', 'ilike', "%{$s}%")->orWhere('description', 'ilike', "%{$s}%")));
    }

    /**
     * What was sold: the invoice's lines. An editor invoice may be split over several accounts; each row then names
     * the lines that went to its own.
     *
     * @return list<string>
     */
    private function items(Invoice $invoice, ?string $account): array
    {
        $own = $invoice->type === 'other'
            ? $invoice->items->filter(fn ($i) => (LedgerProjector::LINE_REVENUE[$i->itemable_type] ?? 'revenue_other') === $account)
            : collect();

        return ($own->isEmpty() ? $invoice->items : $own)->pluck('description')->values()->all();
    }

    /** Receipt numbers by invoice: its own payments' and those of the credit moved to it. */
    private function receipts(Collection $ids): Collection
    {
        $own = Payment::completed()->where('kind', Payment::KIND_PAYMENT)->whereColumn('amount', '>', 'credit_amount')->whereIn('invoice_id', $ids)->toBase()->get(['invoice_id', 'receipt_number']);
        $moved = Payment::completed()->join('payment_allocations as pa', 'pa.payment_id', '=', 'payments.id')->whereIn('pa.invoice_id', $ids)->toBase()->get(['pa.invoice_id', 'payments.receipt_number']);

        return $own->concat($moved)->filter(fn ($p) => $p->receipt_number)->groupBy('invoice_id')->map(fn ($p) => $p->pluck('receipt_number'));
    }
}
