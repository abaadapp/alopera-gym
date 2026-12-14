<?php

namespace App\Modules\Finance\Services;

use App\Core\Notifications\StaffAlerts;
use App\Core\Notifications\StaffNotifier;
use App\Core\Support\BusinessRuleException;
use App\Models\User;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\RecurringExpense;
use App\Modules\Finance\Models\RecurringExpenseDue;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * «المصاريف الثابتة» (2026-12-11). The daily job (finance:recurring-expenses) opens each bill's dues when their reminder
 * window starts and tells whoever manages expenses once per stage: coming, today, late. «دُفع» records a normal expense
 * through ExpenseRecorder, the same code as «المصروفات», and the due is paid once (its row locked); «تخطي» closes it
 * with a reason. Nothing is ever recorded by itself.
 */
final class RecurringExpenses
{
    public function __construct(private readonly ExpenseRecorder $recorder, private readonly StaffAlerts $alerts, private readonly StaffNotifier $notifier) {}

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::today();
    }

    /** The morning's work for the club: open what is coming, then tell. Running it again the same day changes nothing. */
    public function run(?CarbonImmutable $today = null): array
    {
        $today ??= self::today();
        $opened = 0;
        RecurringExpense::where('is_active', true)->orderBy('id')->each(function (RecurringExpense $item) use ($today, &$opened) {
            $opened += $this->open($item, $today);
        });

        return ['opened' => $opened, 'alerts' => $this->alert($today)];
    }

    /** The dues whose reminder window has started, from the day it was added (or resumed), each once. */
    public function open(RecurringExpense $item, ?CarbonImmutable $today = null): int
    {
        $today ??= self::today();
        if (! $item->is_active) {
            return 0;
        }
        $from = $item->dues_from->max($item->starts_on);
        $now = now();
        $rows = array_map(fn (CarbonImmutable $date) => [
            'tenant_id' => $item->tenant_id, 'recurring_expense_id' => $item->id, 'due_on' => $date->toDateString(),
            'expected_amount' => $item->expected_amount, 'status' => RecurringExpenseDue::PENDING, 'created_at' => $now, 'updated_at' => $now,
        ], $item->dueDatesBetween($from, $today->addDays($item->remind_days_before)));

        return $rows === [] ? 0 : RecurringExpenseDue::query()->insertOrIgnore($rows);
    }

    /**
     * The bill was changed or stopped: its open dues still to come follow it — moved off its schedule, or stopped, they
     * go (with their alerts); otherwise they take its new amount. Then what is now in its window is opened.
     */
    public function reschedule(RecurringExpense $item, ?CarbonImmutable $today = null): void
    {
        $today ??= self::today();
        $keep = $item->is_active
            ? array_map(fn (CarbonImmutable $d) => $d->toDateString(), $item->dueDatesBetween($today->addDay(), $today->addYears(2)))
            : [];
        foreach ($item->dues()->where('status', RecurringExpenseDue::PENDING)->where('due_on', '>', $today->toDateString())->get() as $due) {
            if (in_array($due->due_on->toDateString(), $keep, true)) {
                $due->update(['expected_amount' => $item->expected_amount]);
            } else {
                $due->delete();
                $this->notifier->resolve('recurring-expense:'.$due->id.':*');
            }
        }
        $this->open($item, $today);
    }

    /** Each open due's alert for today's stage, once (the stage's time is kept on the due). */
    public function alert(?CarbonImmutable $today = null): int
    {
        $today ??= self::today();
        $sent = 0;
        RecurringExpenseDue::with('item')->where('status', RecurringExpenseDue::PENDING)->where('due_on', '<=', $today->addDays(30)->toDateString())
            ->orderBy('due_on')->orderBy('id')->each(function (RecurringExpenseDue $due) use ($today, &$sent) {
                [$stage, $column] = match (true) {
                    $due->due_on->lt($today) => ['overdue', 'overdue_alerted_at'],
                    $due->due_on->eq($today) => ['today', 'due_alerted_at'],
                    $today->gte($due->due_on->subDays($due->item->remind_days_before)) => ['soon', 'reminded_at'],
                    default => [null, null],
                };
                if (! $stage || $due->{$column} !== null) {
                    return;
                }
                $this->alerts->recurringExpenseDue($due, $stage, $today);
                $due->forceFill([$column => now()])->save();
                $sent++;
            });

        return $sent;
    }

    /**
     * «دُفع»: a normal expense for the bill — its name, category, payee and branch — with what the form says was paid.
     *
     * @param  array<string, mixed>  $data  amount, expense_date, payment_method, reference, account_id
     */
    public function pay(RecurringExpenseDue $due, array $data, User $by, ?UploadedFile $attachment = null): Expense
    {
        $this->assertPending($due);
        $item = $due->item;

        return $this->recorder->record([
            'description' => $item->name.' — استحقاق '.$due->due_on->toDateString(),
            'expense_category_id' => $item->expense_category_id,
            'supplier_id' => null,
            'payee' => $item->payee,
            'branch_id' => $item->branch_id,
        ] + collect($data)->only('amount', 'expense_date', 'payment_method', 'reference', 'account_id')->all(), $by, $attachment, function (Expense $expense) use ($due, $by) {
            // Held until the expense commits: a second «دُفع» waits here, then finds it paid.
            $locked = RecurringExpenseDue::whereKey($due->id)->lockForUpdate()->firstOrFail();
            $this->assertPending($locked);
            $locked->forceFill(['status' => RecurringExpenseDue::PAID, 'expense_id' => $expense->id, 'paid_at' => now(), 'paid_by' => $by->id])->save();
            $this->notifier->resolve('recurring-expense:'.$due->id.':*');
        });
    }

    /** «تخطي هذا الموعد», with the reason. */
    public function skip(RecurringExpenseDue $due, string $reason, User $by): void
    {
        DB::transaction(function () use ($due, $reason, $by) {
            $locked = RecurringExpenseDue::whereKey($due->id)->lockForUpdate()->firstOrFail();
            $this->assertPending($locked);
            $locked->forceFill(['status' => RecurringExpenseDue::SKIPPED, 'skipped_reason' => $reason, 'skipped_at' => now(), 'skipped_by' => $by->id])->save();
            $this->notifier->resolve('recurring-expense:'.$due->id.':*');
        });
    }

    /**
     * When it falls due next: its earliest open due, else its next date after the dues already opened.
     */
    public function nextDueOn(RecurringExpense $item, ?CarbonImmutable $today = null): ?CarbonImmutable
    {
        $today ??= self::today();
        $open = $item->dues->where('status', RecurringExpenseDue::PENDING)->sortBy('due_on')->first();
        if ($open) {
            return $open->due_on;
        }
        if (! $item->is_active) {
            return null;
        }
        $last = $item->dues->max('due_on');
        $from = collect([$today, $item->dues_from, $item->starts_on, $last?->addDay()])->filter()->max();

        return $item->dueDatesBetween($from, $from->addMonths(13))[0] ?? null;
    }

    private function assertPending(RecurringExpenseDue $due): void
    {
        if ($due->status !== RecurringExpenseDue::PENDING) {
            throw new BusinessRuleException('recurring_expense.handled', $due->status === RecurringExpenseDue::PAID ? 'سُجّل دفع هذا الموعد من قبل.' : 'تُخطّي هذا الموعد من قبل.');
        }
    }
}
