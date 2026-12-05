<?php

namespace App\Modules\Payroll\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Notifications\StaffNotifier;
use App\Core\Support\BusinessRuleException;
use App\Core\Support\Files\SafeFiles;
use App\Core\Support\Money;
use App\Core\Support\NumberSequence;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\AccountFunds;
use App\Modules\Accounting\Services\AccountingPeriods;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Accounting\Services\Ledger;
use App\Modules\Finance\Models\CashShift;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\InvoiceItem;
use App\Modules\Gym\Models\GiftMembership;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Payroll\Models\PayrollCommission;
use App\Modules\Payroll\Models\PayrollItem;
use App\Modules\Payroll\Models\PayrollPayout;
use App\Modules\Payroll\Models\PayrollRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The payroll cycle:
 *
 *   open a month   active staff and their salaries are copied into lines (a later raise leaves this run alone)
 *   draft          overtime, bonuses and deductions are entered; commission is her rate of the training and
 *                  nutrition packages sold to her and paid in the month (each package once, ever);
 *                  net = basic + allowances + overtime + commission + bonuses − deductions (3 dp)
 *   approve        posts once: Dr salaries & wages (earnings), Cr salary deductions, Cr salaries payable (net);
 *                  the run is locked from then on
 *   pay            any lines, from a cash or bank account: Dr salaries payable, Cr that account. Lines are
 *                  locked and re-read, so a repeated request pays nobody twice. When every line is paid the run
 *                  is «مصروفة».
 */
final class PayrollService
{
    public function __construct(private readonly Ledger $ledger, private readonly ChartOfAccounts $chart, private readonly AuditLogger $audit) {}

    public function open(string $month): PayrollRun
    {
        $period = CarbonImmutable::createFromFormat('!Y-m', $month);
        if (! $period || $period->format('Y-m') !== $month) {
            throw new BusinessRuleException('payroll.month', 'اختر شهرًا صحيحًا.', 'month');
        }
        if (PayrollRun::where('period', $period->toDateString())->exists()) {
            throw self::monthTaken();
        }
        // A closed month takes no salaries: a run opened for it could never be approved.
        app(AccountingPeriods::class)->assertOpen($period->endOfMonth(), 'month', 'هذا الشهر مقفل محاسبيًا؛ لا تُفتح له مسيرة رواتب.');

        $end = $period->endOfMonth();
        $employees = Employee::with('jobTitle')->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('hired_at')->orWhere('hired_at', '<=', $end->toDateString()))
            ->orderBy('name')->get()
            ->filter(fn (Employee $e) => Money::cmp($e->basic_salary, 0) > 0 || Money::cmp($e->allowancesTotal(), 0) > 0 || $e->earnsCommission());

        if ($employees->isEmpty()) {
            throw new BusinessRuleException('payroll.no_staff', 'لا يوجد موظفون على رأس العمل برواتب مسجّلة. أضف الرواتب في ملفات الموظفين أولًا.', 'month');
        }

        $attendance = $this->attendance($employees, $period, $end);

        // Two people opening the same month at once both find it free; the month's unique index lets one run in and the
        // other is told the month has its run, as if it had come a moment later.
        try {
            return $this->createRun($period, $employees, $attendance);
        } catch (UniqueConstraintViolationException $e) {
            throw PayrollRun::where('period', $period->toDateString())->exists() ? self::monthTaken() : $e;
        }
    }

    private static function monthTaken(): BusinessRuleException
    {
        return new BusinessRuleException('payroll.exists', 'توجد مسيرة لهذا الشهر بالفعل.', 'month');
    }

    /** @param  Collection<int, Employee>  $employees */
    private function createRun(CarbonImmutable $period, Collection $employees, array $attendance): PayrollRun
    {
        return DB::transaction(function () use ($period, $employees, $attendance) {
            $run = PayrollRun::create([
                'number' => NumberSequence::next('payroll_run'),
                'period' => $period->toDateString(),
                'status' => PayrollRun::DRAFT,
                'created_by' => Auth::guard('web')->id(),
            ]);

            foreach ($employees as $employee) {
                $allowances = $employee->allowancesTotal();
                $item = $run->items()->create([
                    'employee_id' => $employee->id,
                    'employee_name' => $employee->name,
                    'job_title' => $employee->jobTitle?->name,
                    'basic' => $employee->basic_salary,
                    'allowances' => $allowances,
                    'allowance_lines' => $employee->allowances ?? [],
                    'net' => Money::add($employee->basic_salary, $allowances),
                    'payment_method' => $employee->payment_method,
                    'attendance_days' => $attendance[$employee->id]['days'] ?? null,
                    'attendance_hours' => $attendance[$employee->id]['hours'] ?? null,
                ]);
                $this->attachCommissions($item, $employee, $period);
            }

            $this->recalculate($run);
            $this->audit->log('payroll.opened', $run, ['period' => $run->period->format('Y-m'), 'lines' => $employees->count()]);

            return $run;
        });
    }

    /** @param  array{overtime_hours?: mixed, overtime?: mixed, allowances?: mixed, bonuses?: mixed, bonus_notes?: string|null, deductions?: mixed, deduction_notes?: string|null, notes?: string|null}  $data */
    public function updateItem(PayrollItem $item, array $data): PayrollItem
    {
        return DB::transaction(function () use ($item, $data) {
            $run = $this->lockDraft($item->payroll_run_id);
            $item = PayrollItem::whereKey($item->id)->where('payroll_run_id', $run->id)->lockForUpdate()->firstOrFail();

            // A field sent empty is emptied (zero); only a field not sent keeps its value.
            $amount = fn (string $key) => array_key_exists($key, $data) ? ($data[$key] ?? 0) : $item->{$key};
            $item->fill([
                'overtime_hours' => $amount('overtime_hours'),
                'overtime' => Money::normalize($amount('overtime')),
                'allowances' => Money::normalize($amount('allowances')),
                'bonuses' => Money::normalize($amount('bonuses')),
                'bonus_notes' => array_key_exists('bonus_notes', $data) ? $data['bonus_notes'] : $item->bonus_notes,
                'deductions' => Money::normalize($amount('deductions')),
                'deduction_notes' => array_key_exists('deduction_notes', $data) ? $data['deduction_notes'] : $item->deduction_notes,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $item->notes,
            ]);
            $this->guardDeductions($item);
            $item->net = Money::sub($item->earnings(), $item->deductions);
            $item->save();
            $this->recalculate($run);

            return $item;
        });
    }

    /**
     * Work the draft's commissions out again: a package paid since the run was opened, or a rate corrected in her
     * file, shows in her line. Lines whose employee earns none are left as they are.
     */
    public function refreshCommissions(PayrollRun $run): PayrollRun
    {
        return DB::transaction(function () use ($run) {
            $run = $this->lockDraft($run->id);
            $items = PayrollItem::with('employee')->where('payroll_run_id', $run->id)->lockForUpdate()->get();
            foreach ($items as $item) {
                if ($item->employee) {
                    $this->attachCommissions($item, $item->employee, $run->period);
                }
            }
            $this->recalculate($run);
            $this->audit->log('payroll.commissions_refreshed', $run, ['commission' => Money::add('0', ...$items->map(fn (PayrollItem $i) => $i->commission)->all())]);

            return $run->refresh();
        });
    }

    /**
     * Her share of each training or nutrition package sold to her (its coach) and paid in full by the end of the run's
     * month (from the club's first payroll month), at her rate for that service, on what the invoice charged for it. A
     * package already in another line, of this run or an earlier one, is not counted again.
     */
    private function attachCommissions(PayrollItem $item, Employee $employee, CarbonImmutable $period): void
    {
        $item->commissions()->delete();
        $total = '0';
        if ($employee->earnsCommission()) {
            // Paid in the run's month, or earlier and never counted: a package paid after its month's run was approved
            // is counted in the next run, not lost. Not before the club's first payroll month (commission began then).
            $first = PayrollRun::query()->min('period');
            $from = CarbonImmutable::parse(min((string) $first, $period->toDateString()))->startOfMonth()->startOfDay();
            $to = $period->copy()->endOfMonth()->endOfDay();
            $subscriptions = PtSubscription::with(['package' => fn ($q) => $q->withTrashed(), 'member:id,full_name', 'invoice:id,number,status,paid_at'])
                ->where('trainer_id', $employee->trainer_id)
                ->whereHas('invoice', fn ($q) => $q->where('status', Invoice::PAID)->whereBetween('paid_at', [$from, $to]))
                ->whereNotIn('id', PayrollCommission::where('payroll_item_id', '!=', $item->id)->select('pt_subscription_id'))
                ->orderBy('id')->get();
            $charged = InvoiceItem::where('itemable_type', 'pt_subscription')->whereIn('itemable_id', $subscriptions->pluck('id'))
                ->get()->groupBy('itemable_id')->map(fn ($lines) => Money::add('0', ...$lines->pluck('line_total')->all()));
            // A package redeemed from a gift (#192) is on a zero invoice: what was paid for it is the gift's line on the
            // gift's invoice (paid once, by the giver). Her share is on that, counted in the month the recipient took the
            // package (its zero invoice paid), once — the package's own line counts nothing.
            $gifts = GiftMembership::whereIn('pt_subscription_id', $subscriptions->pluck('id'))->get(['id', 'pt_subscription_id']);
            $giftCharged = InvoiceItem::where('itemable_type', 'gift_membership')->whereIn('itemable_id', $gifts->pluck('id'))
                ->get()->groupBy('itemable_id')->map(fn ($lines) => Money::add('0', ...$lines->pluck('line_total')->all()));
            foreach ($gifts as $gift) {
                $charged[$gift->pt_subscription_id] = $giftCharged[$gift->id] ?? '0';
            }

            foreach ($subscriptions as $subscription) {
                $service = $subscription->package?->service === 'nutrition' ? 'nutrition' : 'training';
                $rate = $employee->commissionRate($service);
                $base = $charged[$subscription->id] ?? $subscription->price;
                if ((float) $rate <= 0 || Money::cmp($base, 0) <= 0) {
                    continue;
                }
                $amount = Money::percent($base, (float) $rate);
                $item->commissions()->create([
                    'pt_subscription_id' => $subscription->id,
                    'invoice_id' => $subscription->invoice_id,
                    'service' => $service,
                    'description' => trim(($subscription->package?->name ?? 'باقة').' — '.($subscription->member?->full_name ?? ''), ' —'),
                    'paid_on' => $subscription->invoice->paid_at->toDateString(),
                    'base' => $base,
                    'rate' => $rate,
                    'amount' => $amount,
                ]);
                $total = Money::add($total, $amount);
            }
        }
        $item->commission = $total;
        $item->net = Money::sub($item->earnings(), $item->deductions);
        $item->save();
    }

    public function removeItem(PayrollItem $item): void
    {
        DB::transaction(function () use ($item) {
            $run = $this->lockDraft($item->payroll_run_id);
            PayrollItem::whereKey($item->id)->where('payroll_run_id', $run->id)->delete();
            $this->recalculate($run);
        });
    }

    public function discard(PayrollRun $run): void
    {
        DB::transaction(function () use ($run) {
            $run = $this->lockDraft($run->id);
            $run->items()->delete();
            $run->delete();
            $this->audit->log('payroll.discarded', null, ['number' => $run->number, 'period' => $run->period->format('Y-m')]);
        });
    }

    public function approve(PayrollRun $run): PayrollRun
    {
        return DB::transaction(function () use ($run) {
            $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! $run->isDraft()) {
                throw new BusinessRuleException('payroll.not_draft', 'هذه المسيرة معتمدة مسبقًا.');
            }
            $this->guardMonthBegun($run);
            $items = $run->items()->orderBy('employee_name')->get();
            if ($items->isEmpty() || Money::cmp($run->net, 0) <= 0) {
                throw new BusinessRuleException('payroll.empty', 'لا تُعتمد مسيرة بلا رواتب.');
            }
            $items->each(fn (PayrollItem $item) => $this->guardDeductions($item));

            $lines = $items->map(fn (PayrollItem $item) => ['account' => $this->chart->account('salaries_expense'), 'debit' => $item->earnings(), 'memo' => $item->employee_name])->all();
            $lines[] = ['account' => $this->chart->account('salary_deductions'), 'credit' => $run->deductions];
            $lines[] = ['account' => $this->chart->account('salaries_payable'), 'credit' => $run->net];

            // The month's salaries belong to that month: dated at its end, or today if it is not over yet.
            $date = $run->period->endOfMonth()->min(today());
            app(AccountingPeriods::class)->assertOpen($date, 'error', 'شهر المسيرة مقفل محاسبيًا؛ لا تُعتمد رواتبه بتاريخه. أعد فتح الفترة أولًا، أو أدرج التصحيح في مسيرة شهر مفتوح.');
            $this->ledger->post([
                'date' => $date,
                'description' => "رواتب {$run->label()} — {$run->number}",
                'source_type' => 'payroll_run', 'source_id' => $run->id, 'event' => 'approve',
            ], $lines);

            $run->forceFill(['status' => PayrollRun::APPROVED, 'approved_by' => Auth::guard('web')->id(), 'approved_at' => now()])->save();
            $this->audit->log('payroll.approved', $run, ['net' => $run->net, 'lines' => $items->count()]);

            return $run;
        });
    }

    /** A month still to come is prepared as a draft only: approved and paid once it has begun. */
    private function guardMonthBegun(PayrollRun $run): void
    {
        $start = $run->period->copy()->startOfMonth();
        if ($start->gt(today())) {
            throw new BusinessRuleException('payroll.future_month', "لم يبدأ شهر {$run->label()} بعد؛ تُعتمد مسيرته وتُصرف ابتداءً من {$start->toDateString()}.");
        }
    }

    /**
     * From a cash box the salaries are paid there and then. From a bank account the payout is only a request until
     * the transfer is proved (owner's decision, 2026-12-01): its lines are held for it, nothing is posted, and it waits
     * for the transfer receipt and then for approval (approvePayout).
     *
     * @param  list<int>  $itemIds
     * @param  array{path: string, name: string}|null  $receipt  the transfer receipt, stored already
     * @return array{payout: PayrollPayout, paid: int, pending: bool}
     */
    public function pay(PayrollRun $run, array $itemIds, Account $account, string $date, ?string $reference = null, ?array $receipt = null): array
    {
        if (! $account->isPostable() || ! in_array($account->kind, Account::PAYING_KINDS, true)) {
            throw new BusinessRuleException('payroll.account', 'تُصرف الرواتب من الصندوق أو من حساب بنكي فقط.', 'account_id');
        }
        $byTransfer = $account->kind === 'bank';

        return app(AccountFunds::class)->exclusive($account, fn () => DB::transaction(function () use ($run, $itemIds, $account, $date, $reference, $receipt, $byTransfer) {
            $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($run->status === PayrollRun::DRAFT) {
                throw new BusinessRuleException('payroll.not_approved', 'اعتمد المسيرة قبل صرف رواتبها.');
            }
            $this->guardMonthBegun($run);
            if (CarbonImmutable::parse($date)->lt($run->period->copy()->startOfMonth())) {
                throw new BusinessRuleException('payroll.paid_before_month', 'تاريخ الصرف قبل بداية شهر المسيرة.', 'paid_on');
            }

            $items = PayrollItem::where('payroll_run_id', $run->id)->whereIn('id', $itemIds)->whereNull('paid_at')->whereNull('payroll_payout_id')
                ->orderBy('employee_name')->lockForUpdate()->get();
            if ($items->isEmpty()) {
                // Sent twice (a double click, a second tab): the first request paid them a moment ago — said so, with
                // the payout, so it does not read as a payment that failed.
                $paidIn = PayrollItem::with('payout:id,number')->where('payroll_run_id', $run->id)->whereIn('id', $itemIds)->whereNotNull('payroll_payout_id')->get()
                    ->pluck('payout.number')->filter()->unique();
                throw new BusinessRuleException('payroll.nothing_to_pay', $paidIn->isNotEmpty()
                    ? 'صُرفت هذه الرواتب مسبقًا في سند الصرف '.$paidIn->implode('، ').'؛ لم يُصرف شيء مرة ثانية.'
                    : 'لا توجد رواتب مستحقة في الاختيار.');
            }

            $total = Money::add('0', ...$items->pluck('net')->all());
            // Checked now and again at approval: a transfer the account cannot cover is not asked for.
            app(AccountFunds::class)->covers($account, $total);
            $payout = PayrollPayout::create([
                'payroll_run_id' => $run->id,
                'number' => NumberSequence::next('payroll_payout'),
                'paid_on' => $date,
                'account_id' => $account->id,
                'total' => $total,
                'reference' => $reference,
                'created_by' => Auth::guard('web')->id(),
                'status' => $byTransfer ? ($receipt ? PayrollPayout::PENDING_APPROVAL : PayrollPayout::AWAITING_RECEIPT) : PayrollPayout::APPROVED,
                'receipt_path' => $receipt['path'] ?? null,
                'receipt_name' => $receipt['name'] ?? null,
                'approved_by' => $byTransfer ? null : Auth::guard('web')->id(),
                'approved_at' => $byTransfer ? null : now(),
            ]);

            if ($byTransfer) {
                // Held for this transfer, so no other payout takes them; paid only when it is approved.
                PayrollItem::whereIn('id', $items->pluck('id'))->update(['payroll_payout_id' => $payout->id]);
                app(StaffNotifier::class)->notify('payroll.approve', 'payout-pending:'.$payout->id, 'payroll',
                    "صرف رواتب {$run->label()} بتحويل بنكي ({$payout->number}، {$total}) ينتظر ".($receipt ? 'الاعتماد' : 'إيصال التحويل ثم الاعتماد').'.', route('club.payroll.payouts'));
                $this->audit->log('payroll.payout_requested', $run, ['payout' => $payout->number, 'lines' => $items->count(), 'total' => $total, 'account' => $account->name, 'receipt' => (bool) $receipt]);

                return ['payout' => $payout, 'paid' => $items->count(), 'pending' => true];
            }

            $this->settle($run, $payout, $items, $account);
            $this->audit->log('payroll.paid', $run, ['payout' => $payout->number, 'lines' => $items->count(), 'total' => $total, 'account' => $account->name]);

            return ['payout' => $payout, 'paid' => $items->count(), 'pending' => false];
        }));
    }

    /** The transfer receipt of a payout still waiting: it then waits for approval. A new one replaces the old. */
    public function attachReceipt(PayrollPayout $payout, array $receipt): PayrollPayout
    {
        return DB::transaction(function () use ($payout, $receipt) {
            $payout = PayrollPayout::whereKey($payout->id)->lockForUpdate()->firstOrFail();
            if ($payout->voided_at !== null || $payout->isApproved()) {
                throw new BusinessRuleException('payroll.receipt_closed', 'هذا الصرف '.($payout->voided_at ? 'ملغى' : 'معتمد').'؛ لا يتغير إيصاله.');
            }
            $old = $payout->receipt_path;
            $payout->forceFill(['receipt_path' => $receipt['path'], 'receipt_name' => $receipt['name'], 'status' => PayrollPayout::PENDING_APPROVAL])->save();
            if ($old && $old !== $receipt['path']) {
                SafeFiles::deleteAfterCommit($old);
            }
            $this->audit->log('payroll.receipt_attached', $payout, ['payout' => $payout->number]);

            return $payout;
        });
    }

    /** Approve a transfer whose receipt is attached: posted at its date, and its salaries are paid. */
    public function approvePayout(PayrollPayout $payout): PayrollPayout
    {
        $account = Account::findOrFail($payout->account_id);

        return app(AccountFunds::class)->exclusive($account, fn () => DB::transaction(function () use ($payout, $account) {
            $payout = PayrollPayout::whereKey($payout->id)->lockForUpdate()->firstOrFail();
            if ($payout->voided_at !== null || $payout->isApproved()) {
                throw new BusinessRuleException('payroll.payout_closed', 'هذا الصرف '.($payout->voided_at ? 'ملغى' : 'معتمد مسبقًا').'.');
            }
            if (! $payout->receipt_path) {
                throw new BusinessRuleException('payroll.receipt_missing', 'ارفع إيصال التحويل البنكي أولًا، ثم اعتمد الصرف.', 'receipt');
            }
            app(AccountingPeriods::class)->assertOpen($payout->paid_on, 'error', 'تاريخ هذا الصرف في فترة مقفلة محاسبيًا.');
            $run = PayrollRun::whereKey($payout->payroll_run_id)->lockForUpdate()->firstOrFail();
            $items = PayrollItem::where('payroll_payout_id', $payout->id)->whereNull('paid_at')->orderBy('employee_name')->lockForUpdate()->get();
            app(AccountFunds::class)->covers($account, $payout->total);

            $this->settle($run, $payout, $items, $account);
            app(StaffNotifier::class)->resolve('payout-pending:'.$payout->id);
            $payout->forceFill(['status' => PayrollPayout::APPROVED, 'approved_by' => Auth::guard('web')->id(), 'approved_at' => now()])->save();
            $this->audit->log('payroll.paid', $run, ['payout' => $payout->number, 'lines' => $items->count(), 'total' => $payout->total, 'account' => $account->name, 'approved' => true]);

            return $payout;
        }));
    }

    /** Post the payout and mark its lines paid (the run too, once every line is). */
    private function settle(PayrollRun $run, PayrollPayout $payout, Collection $items, Account $account): void
    {
        $date = $payout->paid_on->toDateString();
        $lines = $items->filter(fn ($i) => Money::cmp($i->net, 0) > 0)
            ->map(fn (PayrollItem $item) => ['account' => $this->chart->account('salaries_payable'), 'debit' => $item->net, 'memo' => $item->employee_name])->values()->all();
        if ($lines !== []) {
            $lines[] = ['account' => $account, 'credit' => $payout->total];
            $this->ledger->post([
                'date' => $date,
                'description' => "صرف رواتب {$run->label()} — {$payout->number}",
                'source_type' => 'payroll_payout', 'source_id' => $payout->id, 'event' => 'pay',
            ], $lines);
        }

        // The branch and bank each line is paid with, frozen: a payslip reprinted later shows them as they were.
        $items->load('employee.branch:id,name');
        foreach ($items as $item) {
            $employee = $item->employee;
            $item->forceFill(['paid_at' => now(), 'payroll_payout_id' => $payout->id, 'paid_snapshot' => [
                'employee_id' => $item->employee_id, 'branch_id' => $employee?->branch_id, 'branch' => $employee?->branch?->name,
                'bank_name' => $employee?->bank_name, 'account' => $employee?->iban ?: $employee?->account_number,
                'method' => $item->payment_method, 'paid_on' => $date,
            ]])->save();
        }
        if (! PayrollItem::where('payroll_run_id', $run->id)->whereNull('paid_at')->exists()) {
            $run->forceFill(['status' => PayrollRun::PAID])->save();
        }
    }

    /**
     * Void a salary payout made by mistake: its entry is reversed by an entry of its own (the original stays, marked
     * reversed), its lines are to be paid again and the run with them. Once only, and never in a closed period.
     */
    public function voidPayout(PayrollPayout $payout, string $reason): PayrollPayout
    {
        return DB::transaction(function () use ($payout, $reason) {
            $payout = PayrollPayout::whereKey($payout->id)->lockForUpdate()->firstOrFail();
            if ($payout->voided_at !== null) {
                throw new BusinessRuleException('payroll.payout_voided', 'هذا الصرف ملغى مسبقًا.');
            }
            app(AccountingPeriods::class)->assertEditable($payout->paid_on, 'صرف الرواتب');
            $run = PayrollRun::whereKey($payout->payroll_run_id)->lockForUpdate()->firstOrFail();

            $entry = JournalEntry::where(['source_type' => 'payroll_payout', 'source_id' => $payout->id, 'source_event' => 'pay'])->whereNull('reversed_at')->first();
            // Paid out of a cash box while one of its shifts was open, and that shift is closed: its count already put
            // the drawer right, so reversing would put the cash back a second time (and into the shift open now).
            $at = $entry?->created_at ?? $payout->created_at;
            $shift = CashShift::where('account_id', $payout->account_id)->whereNotNull('closed_at')
                ->where('opened_at', '<=', $at)->where('closed_at', '>=', $at)->first();
            if ($shift) {
                throw new BusinessRuleException('payroll.shift_closed', "صُرف هذا من الصندوق في الوردية {$shift->number} وقد أُقفلت وحُسب فرقها؛ لا يُلغى الصرف. صحّح بقيد يومية.");
            }
            if ($entry) {
                $this->ledger->reverse($entry, "إلغاء صرف رواتب {$run->label()} — {$payout->number}: {$reason}",
                    ['source_type' => 'payroll_payout', 'source_id' => $payout->id, 'event' => 'void'], $payout->paid_on);
            }

            $lines = PayrollItem::where('payroll_payout_id', $payout->id)->update(['paid_at' => null, 'payroll_payout_id' => null, 'paid_snapshot' => null]);
            app(StaffNotifier::class)->resolve('payout-pending:'.$payout->id);
            $payout->forceFill(['voided_at' => now(), 'voided_by' => Auth::guard('web')->id(), 'void_reason' => $reason])->save();
            if ($run->status === PayrollRun::PAID) {
                $run->forceFill(['status' => PayrollRun::APPROVED])->save();
            }
            $this->audit->log('payroll.payout_voided', $run, ['payout' => $payout->number, 'lines' => $lines, 'total' => $payout->total, 'reason' => $reason]);

            return $payout;
        });
    }

    private function lockDraft(int $runId): PayrollRun
    {
        $run = PayrollRun::whereKey($runId)->lockForUpdate()->firstOrFail();
        if (! $run->isDraft()) {
            throw new BusinessRuleException('payroll.locked', 'المسيرة معتمدة ولا تُعدَّل. التصحيح يكون في مسيرة الشهر التالي أو بقيد محاسبي.');
        }

        return $run;
    }

    private function guardDeductions(PayrollItem $item): void
    {
        foreach (['overtime', 'allowances', 'bonuses', 'deductions'] as $field) {
            if (Money::cmp($item->{$field}, 0) < 0) {
                throw new BusinessRuleException('payroll.negative', 'المبالغ لا تكون سالبة.', $field);
            }
        }
        if (Money::cmp($item->deductions, $item->earnings()) > 0) {
            throw new BusinessRuleException('payroll.deductions', "خصومات {$item->employee_name} أكبر من إجمالي المستحقات.", 'deductions');
        }
    }

    private function recalculate(PayrollRun $run): void
    {
        $items = PayrollItem::where('payroll_run_id', $run->id)->get();
        $run->forceFill([
            'gross' => Money::add('0', ...$items->map(fn (PayrollItem $i) => $i->earnings())->all()),
            'deductions' => Money::add('0', ...$items->pluck('deductions')->all()),
            'net' => Money::add('0', ...$items->pluck('net')->all()),
        ])->save();
    }

    /** Days present and hours worked in the month, from staff attendance of each employee's sign-in account. */
    private function attendance(Collection $employees, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $byUser = $employees->filter(fn (Employee $e) => $e->user_id)->keyBy('user_id');
        if ($byUser->isEmpty()) {
            return [];
        }

        $out = [];
        StaffAttendance::whereIn('user_id', $byUser->keys())->whereBetween('clock_in_at', [$from->startOfDay(), $to->endOfDay()])->get()
            ->groupBy('user_id')
            ->each(function ($rows, $userId) use ($byUser, &$out) {
                $out[$byUser[$userId]->id] = [
                    'days' => $rows->map(fn ($r) => $r->clock_in_at->toDateString())->unique()->count(),
                    'hours' => round($rows->sum(fn ($r) => $r->clock_out_at ? $r->clock_in_at->diffInMinutes($r->clock_out_at) : 0) / 60, 2),
                ];
            });

        return $out;
    }
}
