<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Core\Support\SubmittedOnce;
use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Accounting\Models\Account;
use App\Modules\Finance\Models\ExpenseCategory;
use App\Modules\Finance\Models\RecurringExpense;
use App\Modules\Finance\Models\RecurringExpenseDue;
use App\Modules\Finance\Services\ExpenseRecorder;
use App\Modules\Finance\Services\RecurringExpenses;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «المصاريف الثابتة» (2026-12-11, expenses.manage): the dues to pay at the top (late, today, coming) with «دُفع» and
 * «تخطي», the bills below with their next date. Every list follows the branch the panel shows.
 */
class RecurringExpenseController extends Controller
{
    public function __construct(private readonly RecurringExpenses $recurring) {}

    public function index(): Response
    {
        $today = RecurringExpenses::today();
        $inBranch = fn ($q) => BranchContext::scope($q);
        $describe = fn (RecurringExpense $i) => [
            'id' => $i->id, 'name' => $i->name, 'payee' => $i->payee, 'category' => $i->category?->name,
            'branch' => $i->branch?->name, 'amount_varies' => $i->amount_varies, 'payment_method' => $i->payment_method,
        ];

        $dues = RecurringExpenseDue::with('item.category:id,name', 'item.branch:id,name')->whereHas('item', $inBranch)
            ->where('status', RecurringExpenseDue::PENDING)->orderBy('due_on')->orderBy('id')->get()
            ->map(fn (RecurringExpenseDue $d) => [
                'id' => $d->id, 'due_on' => $d->due_on->toDateString(), 'expected_amount' => $d->expected_amount,
                'state' => $d->due_on->lt($today) ? 'overdue' : ($d->due_on->eq($today) ? 'today' : 'soon'),
                'days' => (int) $today->diffInDays($d->due_on),
                'item' => $describe($d->item),
            ]);

        $history = RecurringExpenseDue::with('item:id,name', 'expense:id,number,amount,expense_date')->whereHas('item', $inBranch)
            ->where('status', '!=', RecurringExpenseDue::PENDING)->orderByDesc('updated_at')->orderByDesc('id')->limit(30)->get()
            ->map(fn (RecurringExpenseDue $d) => [
                'id' => $d->id, 'due_on' => $d->due_on->toDateString(), 'status' => $d->status, 'name' => $d->item->name,
                'expense_number' => $d->expense?->number, 'amount' => $d->expense?->amount, 'skipped_reason' => $d->skipped_reason,
                'expense_url' => $d->expense ? route('club.expenses.index', ['q' => $d->expense->number]) : null,
            ]);

        $items = BranchContext::scope(RecurringExpense::query())->with('category:id,name', 'branch:id,name', 'dues:id,recurring_expense_id,due_on,status')
            ->orderByDesc('is_active')->orderBy('name')->get()
            ->map(fn (RecurringExpense $i) => $describe($i) + $i->only('expense_category_id', 'branch_id', 'expected_amount', 'day_of_month', 'interval_months', 'remind_days_before', 'is_active', 'notes') + [
                'starts_on' => $i->starts_on->toDateString(), 'ends_on' => $i->ends_on?->toDateString(),
                'next_due_on' => $this->recurring->nextDueOn($i, $today)?->toDateString(),
            ]);

        return Inertia::render('Finance/RecurringExpenses/Index', [
            'dues' => $dues,
            'history' => $history,
            'items' => $items,
            'categories' => ExpenseCategory::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'branches' => app(BranchContext::class)->choices(),
            'moneyAccounts' => Account::money()->postable()->whereIn('kind', Account::PAYING_KINDS)->orderBy('code')->get(['id', 'name', 'kind']),
            'today' => $today->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $item = new RecurringExpense($data);
        $item->branch_id = app(BranchContext::class)->assign($data['branch_id'] ?? null);
        $item->is_active = true;
        $item->dues_from = RecurringExpenses::today();
        $item->created_by = $request->user()->id;
        $item->save();
        $this->recurring->open($item);

        return back()->with('success', 'تمت إضافة «'.$item->name.'» إلى المصاريف الثابتة.');
    }

    public function update(Request $request, RecurringExpense $recurringExpense): RedirectResponse
    {
        $data = $this->validated($request, $recurringExpense);
        $recurringExpense->fill($data);
        if (array_key_exists('branch_id', $data)) {
            $recurringExpense->branch_id = $data['branch_id'];
        }
        $recurringExpense->save();
        $this->recurring->reschedule($recurringExpense);

        return back()->with('success', 'تم حفظ «'.$recurringExpense->name.'».');
    }

    /** Stopped: its coming dues go and no new ones open. Resumed: dues open again from today. */
    public function setActive(Request $request, RecurringExpense $recurringExpense): RedirectResponse
    {
        $active = $request->validate(['active' => ['required', 'boolean']])['active'];
        $recurringExpense->is_active = (bool) $active;
        if ($recurringExpense->is_active && $recurringExpense->isDirty('is_active')) {
            $recurringExpense->dues_from = RecurringExpenses::today();
        }
        $recurringExpense->save();
        $this->recurring->reschedule($recurringExpense);

        return back()->with('success', $recurringExpense->is_active ? 'استُؤنف «'.$recurringExpense->name.'».' : 'أُوقف «'.$recurringExpense->name.'».');
    }

    /** «دُفع»: a normal expense, as «المصروفات» records it; one form, one expense; the due paid once. */
    public function pay(Request $request, RecurringExpenseDue $due): RedirectResponse
    {
        $data = $request->validate(ExpenseRecorder::paymentRules());
        $number = SubmittedOnce::run($data['client_key'] ?? null, 'recurring-expense-pay', fn () => $this->recurring->pay($due, $data, $request->user(), $request->file('attachment'))->number);

        return back()->with('success', 'تم تسجيل المصروف '.$number);
    }

    public function skip(Request $request, RecurringExpenseDue $due): RedirectResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'max:255']])['reason'];
        $this->recurring->skip($due, $reason, $request->user());

        return back()->with('success', 'تم تخطي هذا الموعد.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?RecurringExpense $item = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'payee' => ['nullable', 'string', 'max:160'],
            'expense_category_id' => ['nullable', TenantRule::exists('expense_categories')],
            'branch_id' => ['sometimes', 'nullable', ...app(BranchContext::class)->rule($item?->branch_id)],
            'expected_amount' => ['required', 'numeric', 'min:0.001', 'max:9999999'],
            'amount_varies' => ['boolean'],
            'day_of_month' => ['required', 'integer', 'between:0,28'],
            'interval_months' => ['required', 'integer', Rule::in(RecurringExpense::INTERVALS)],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'payment_method' => ['required', 'in:cash,bank_transfer,card,other'],
            'remind_days_before' => ['required', 'integer', 'between:0,30'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
    }
}
