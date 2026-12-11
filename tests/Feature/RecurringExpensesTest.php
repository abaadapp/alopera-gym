<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\StaffNotification;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Finance\Models\CashShift;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\ExpenseCategory;
use App\Modules\Finance\Models\RecurringExpense;
use App\Modules\Finance\Models\RecurringExpenseDue;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * «المصاريف الثابتة» (2026-12-11): a bill the club pays on a schedule. The daily job opens each due when its reminder
 * window starts and tells whoever manages expenses, once per stage (coming, today, late), in its branch. Nothing is
 * recorded by itself: «دُفع» records a normal expense through the same code as «المصروفات», once per due.
 */
class RecurringExpensesTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function key(): string
    {
        return (string) Str::uuid();
    }

    private function at(string $date): void
    {
        $this->travelTo(CarbonImmutable::parse($date.' 09:00'));
    }

    /** @param array<string, mixed> $overrides */
    private function item(Tenant $club, User $by, array $overrides = []): RecurringExpense
    {
        $this->actingAs($by)->post(route('club.recurring-expenses.store'), $overrides + [
            'name' => 'الإيجار', 'payee' => 'مالك المبنى', 'expected_amount' => '450', 'amount_varies' => false,
            'day_of_month' => 10, 'interval_months' => 1, 'starts_on' => now()->toDateString(), 'payment_method' => 'cash',
            'remind_days_before' => 3,
        ])->assertSessionHasNoErrors();

        return $this->asTenant($club, fn () => RecurringExpense::latest('id')->firstOrFail());
    }

    /** @return list<string> */
    private function dueDates(Tenant $club): array
    {
        return $this->asTenant($club, fn () => RecurringExpenseDue::orderBy('due_on')->get()->map(fn ($d) => $d->due_on->toDateString())->all());
    }

    /** @return list<string> the keys of the expense alerts the user has */
    private function alerts(Tenant $club, User $user): array
    {
        return $this->asTenant($club, fn () => StaffNotification::where('user_id', $user->id)->where('kind', 'expense')->orderBy('id')->pluck('key')->all());
    }

    private function job(): void
    {
        Artisan::call('finance:recurring-expenses');
    }

    private function pdf(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($path, "%PDF-1.4\n".random_bytes(2048)."\n%%EOF\n");

        return new UploadedFile($path, 'receipt.pdf', 'application/pdf', null, true);
    }

    public function test_the_schedule_falls_on_its_day_the_last_day_of_the_month_and_every_n_months(): void
    {
        $dates = fn (array $attributes, string $from, string $to) => array_map(
            fn (CarbonImmutable $d) => $d->toDateString(),
            (new RecurringExpense($attributes))->dueDatesBetween(CarbonImmutable::parse($from), CarbonImmutable::parse($to)),
        );

        // Monthly on the 10th, from the 12th: the first is next month's.
        $this->assertSame(['2027-02-10', '2027-03-10', '2027-04-10'], $dates(['day_of_month' => 10, 'interval_months' => 1, 'starts_on' => '2027-01-12'], '2027-01-01', '2027-04-30'));
        // The last day: 31, 28 (29 in a leap year), 31, 30.
        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'], $dates(['day_of_month' => RecurringExpense::LAST_DAY, 'interval_months' => 1, 'starts_on' => '2027-01-20'], '2027-01-01', '2027-04-30'));
        $this->assertSame(['2028-02-29'], $dates(['day_of_month' => RecurringExpense::LAST_DAY, 'interval_months' => 1, 'starts_on' => '2027-01-01'], '2028-02-01', '2028-02-29'));
        // Every three months, every six, every year: counted from the first due.
        $this->assertSame(['2027-01-15', '2027-04-15', '2027-07-15', '2027-10-15', '2028-01-15'], $dates(['day_of_month' => 15, 'interval_months' => 3, 'starts_on' => '2027-01-01'], '2027-01-01', '2028-01-31'));
        $this->assertSame(['2027-08-28', '2028-02-28'], $dates(['day_of_month' => 28, 'interval_months' => 6, 'starts_on' => '2027-08-01'], '2027-01-01', '2028-06-30'));
        $this->assertSame(['2028-01-01', '2029-01-01'], $dates(['day_of_month' => 1, 'interval_months' => 12, 'starts_on' => '2027-12-15'], '2027-01-01', '2029-12-31'));
        // Nothing after it ends.
        $this->assertSame(['2027-01-10', '2027-02-10'], $dates(['day_of_month' => 10, 'interval_months' => 1, 'starts_on' => '2027-01-01', 'ends_on' => '2027-03-09'], '2027-01-01', '2027-12-31'));
    }

    public function test_the_daily_job_opens_each_due_when_its_reminder_window_starts_and_never_twice(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->at('2027-01-05');
        $this->item($club, $owner, ['day_of_month' => RecurringExpense::LAST_DAY, 'interval_months' => 2, 'remind_days_before' => 3]);

        $this->job();
        $this->assertSame([], $this->dueDates($club));
        // Not open yet, its next date is known.
        $this->actingAs($owner)->get(route('club.recurring-expenses.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->has('dues', 0)->where('items.0.next_due_on', '2027-01-31'));

        $this->at('2027-01-28');
        $this->job();
        $this->job();
        $this->assertSame(['2027-01-31'], $this->dueDates($club));
        $this->assertSame('450.000', $this->asTenant($club, fn () => RecurringExpenseDue::sole()->expected_amount));

        // February is not one of its months; March's last day is.
        $this->at('2027-02-25');
        $this->job();
        $this->assertSame(['2027-01-31'], $this->dueDates($club));
        $this->at('2027-03-28');
        $this->job();
        $this->assertSame(['2027-01-31', '2027-03-31'], $this->dueDates($club));

        // A missed morning is caught up the next day.
        $this->at('2027-06-02');
        $this->job();
        $this->assertSame(['2027-01-31', '2027-03-31', '2027-05-31'], $this->dueDates($club));
    }

    public function test_a_bill_added_after_its_start_date_opens_no_dues_before_the_day_it_was_added(): void
    {
        $club = $this->club();
        $this->at('2027-03-20');
        $this->item($club, $this->owner($club), ['starts_on' => '2026-01-01', 'day_of_month' => 22]);

        // Saved inside the reminder window: its due is open at once (no backlog of the months before it was added).
        $this->assertSame(['2027-03-22'], $this->dueDates($club));
    }

    public function test_whoever_manages_expenses_is_told_once_at_each_stage(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $finance = $this->staff($club, 'finance');
        $reception = $this->staff($club, 'reception');
        $this->at('2027-01-05');
        $this->item($club, $owner);

        $this->at('2027-01-07');
        $this->job();
        $this->job();
        $due = $this->asTenant($club, fn () => RecurringExpenseDue::sole());
        $this->assertSame(['recurring-expense:'.$due->id.':soon'], $this->alerts($club, $finance));
        $text = $this->asTenant($club, fn () => StaffNotification::where('user_id', $finance->id)->value('text'));
        $this->assertStringContainsString('«الإيجار»', $text);
        $this->assertStringContainsString('بعد 3 أيام', $text);
        $this->assertStringContainsString('450.000', $text);
        $this->assertSame([], $this->alerts($club, $reception));
        $this->assertNotNull($this->asTenant($club, fn () => $due->fresh()->reminded_at));

        $this->at('2027-01-08');
        $this->job();
        $this->assertCount(1, $this->alerts($club, $finance));

        $this->at('2027-01-10');
        $this->job();
        $this->job();
        $this->assertSame(['recurring-expense:'.$due->id.':soon', 'recurring-expense:'.$due->id.':today'], $this->alerts($club, $finance));

        $this->at('2027-01-11');
        $this->job();
        $this->at('2027-01-12');
        $this->job();
        $this->assertSame(['recurring-expense:'.$due->id.':soon', 'recurring-expense:'.$due->id.':today', 'recurring-expense:'.$due->id.':overdue'], $this->alerts($club, $finance));
        $this->assertCount(3, $this->alerts($club, $owner));
        $fresh = $this->asTenant($club, fn () => $due->fresh());
        $this->assertNotNull($fresh->due_alerted_at);
        $this->assertNotNull($fresh->overdue_alerted_at);
        $this->assertStringContainsString('متأخر', $this->asTenant($club, fn () => StaffNotification::where('user_id', $finance->id)->where('key', 'like', '%:overdue')->value('text')));

        // Its alerts are put away once it is handled.
        $this->fundAccounts($club);
        $this->actingAs($finance)->post(route('club.recurring-expenses.pay', $due), ['amount' => '450', 'expense_date' => '2027-01-12', 'payment_method' => 'cash', 'client_key' => $this->key()])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->asTenant($club, fn () => StaffNotification::where('kind', 'expense')->whereNull('read_at')->count()));
    }

    public function test_alerts_and_the_page_follow_the_bills_branch(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        [$main, $khoud] = $this->asTenant($club, fn () => [Branch::orderByDesc('is_main')->orderBy('id')->firstOrFail(), Branch::create(['name' => 'فرع الخوض', 'is_active' => true])]);
        $here = $this->staff($club, 'finance', ['branch_id' => $khoud->id]);
        $there = $this->staff($club, 'finance', ['branch_id' => $main->id]);
        $this->at('2027-01-05');
        $item = $this->item($club, $owner, ['branch_id' => $khoud->id, 'name' => 'إيجار الخوض']);
        $this->assertSame($khoud->id, $item->branch_id);

        $this->at('2027-01-07');
        $this->job();
        $due = $this->asTenant($club, fn () => RecurringExpenseDue::sole());
        $this->assertCount(1, $this->alerts($club, $here));
        $this->assertSame([], $this->alerts($club, $there));

        $this->actingAs($here)->get(route('club.recurring-expenses.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->has('dues', 1)->has('items', 1)->where('items.0.next_due_on', '2027-01-10')->where('dues.0.state', 'soon')->where('dues.0.days', 3));
        $this->actingAs($there)->get(route('club.recurring-expenses.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->has('dues', 0)->has('items', 0));

        // Another branch's due and bill are not hers to pay, skip or change.
        $this->fundAccounts($club);
        $this->actingAs($there)->post(route('club.recurring-expenses.pay', $due), ['amount' => '450', 'expense_date' => '2027-01-07', 'payment_method' => 'cash', 'client_key' => $this->key()])->assertNotFound();
        $this->actingAs($there)->post(route('club.recurring-expenses.skip', $due), ['reason' => 'لا'])->assertNotFound();
        $this->actingAs($there)->post(route('club.recurring-expenses.active', $item), ['active' => false])->assertNotFound();

        // Paid in its branch, the expense is that branch's.
        $this->actingAs($here)->post(route('club.recurring-expenses.pay', $due), ['amount' => '450', 'expense_date' => '2027-01-07', 'payment_method' => 'cash', 'client_key' => $this->key()])->assertSessionHasNoErrors();
        $this->assertSame($khoud->id, $this->asTenant($club, fn () => Expense::sole()->branch_id));
    }

    public function test_paying_a_due_records_the_same_expense_as_a_manual_one(): void
    {
        Storage::fake('local');
        $club = $this->club();
        $owner = $this->owner($club);
        $this->fundAccounts($club);
        $category = $this->asTenant($club, fn () => ExpenseCategory::create(['name' => 'إيجارات']));
        $drawer = $this->asTenant($club, fn () => app(ChartOfAccounts::class)->account('cash'));
        $this->at('2027-01-08');
        $this->actingAs($owner)->post(route('club.cash-shifts.store'), ['account_id' => $drawer->id, 'opening_float' => '20', 'client_key' => $this->key()])->assertSessionHasNoErrors();
        $shift = $this->asTenant($club, fn () => CashShift::sole());
        $this->item($club, $owner, ['expense_category_id' => $category->id, 'expected_amount' => '450']);
        $due = $this->asTenant($club, fn () => RecurringExpenseDue::sole());

        // By hand, in «المصروفات».
        $this->actingAs($owner)->post(route('club.expenses.store'), [
            'description' => 'الإيجار', 'amount' => '440', 'expense_date' => '2027-01-08', 'expense_category_id' => $category->id,
            'payment_method' => 'cash', 'payee' => 'مالك المبنى', 'reference' => 'R-1', 'attachment' => $this->pdf(), 'client_key' => $this->key(),
        ])->assertSessionHasNoErrors();
        // From the due, with another amount than expected.
        $this->actingAs($owner)->post(route('club.recurring-expenses.pay', $due), [
            'amount' => '440', 'expense_date' => '2027-01-08', 'payment_method' => 'cash', 'reference' => 'R-1', 'attachment' => $this->pdf(), 'client_key' => $this->key(),
        ])->assertSessionHasNoErrors();

        $this->asTenant($club, function () use ($due, $shift, $owner, $category) {
            [$manual, $paid] = Expense::orderBy('id')->get()->all();
            $this->assertMatchesRegularExpression('/^EX-/', $paid->number);
            $this->assertNotSame($manual->number, $paid->number);
            $same = ['amount', 'expense_date', 'expense_category_id', 'payment_method', 'payee', 'reference', 'account_id', 'cash_shift_id', 'branch_id', 'created_by', 'supplier_id'];
            $this->assertEquals($manual->only($same), $paid->only($same));
            $this->assertSame([$shift->id, $owner->id, $category->id], [$paid->cash_shift_id, $paid->created_by, $paid->expense_category_id]);
            $this->assertStringContainsString('الإيجار', $paid->description);
            $this->assertNotNull($paid->attachment_path);
            Storage::disk('local')->assertExists($paid->attachment_path);

            // The same entry in the books.
            $lines = fn (Expense $e) => JournalEntry::where(['source_type' => 'expense', 'source_id' => $e->id])->sole()
                ->lines()->orderBy('id')->get(['account_id', 'debit', 'credit'])->map->only('account_id', 'debit', 'credit')->all();
            $this->assertNotEmpty($lines($paid));
            $this->assertEquals($lines($manual), $lines($paid));

            $due = $due->fresh();
            $this->assertSame([RecurringExpenseDue::PAID, $paid->id, $owner->id], [$due->status, $due->expense_id, $due->paid_by]);
            $this->assertNotNull($due->paid_at);
        });

        // The page links the paid due to its expense.
        $this->actingAs($owner)->get(route('club.recurring-expenses.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->has('dues', 0)->where('history.0.expense_number', $this->asTenant($club, fn () => Expense::orderByDesc('id')->value('number'))));
    }

    public function test_paying_spends_only_what_the_account_holds_as_a_manual_expense_does(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->at('2027-01-08');
        $this->item($club, $owner);
        $due = $this->asTenant($club, fn () => RecurringExpenseDue::sole());

        $this->actingAs($owner)->post(route('club.recurring-expenses.pay', $due), ['amount' => '450', 'expense_date' => '2027-01-08', 'payment_method' => 'cash', 'client_key' => $this->key()])
            ->assertSessionHasErrors('account_id');
        $this->assertSame([0, RecurringExpenseDue::PENDING], $this->asTenant($club, fn () => [Expense::count(), $due->fresh()->status]));
    }

    public function test_a_due_is_paid_once(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->fundAccounts($club);
        $this->at('2027-01-08');
        $this->item($club, $owner);
        $due = $this->asTenant($club, fn () => RecurringExpenseDue::sole());
        $pay = fn (string $key) => $this->actingAs($owner)->post(route('club.recurring-expenses.pay', $due), ['amount' => '450', 'expense_date' => '2027-01-08', 'payment_method' => 'cash', 'client_key' => $key]);

        // The same form twice: the first expense back.
        $key = $this->key();
        $pay($key)->assertSessionHasNoErrors();
        $pay($key)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->asTenant($club, fn () => Expense::count()));

        // Another form for the same due: refused.
        $pay($this->key())->assertSessionHasErrors();
        $this->actingAs($owner)->post(route('club.recurring-expenses.skip', $due), ['reason' => 'خطأ'])->assertSessionHasErrors();
        $this->assertSame([1, RecurringExpenseDue::PAID], $this->asTenant($club, fn () => [Expense::count(), $due->fresh()->status]));
    }

    public function test_a_due_is_skipped_with_a_reason_and_is_then_neither_paid_nor_alerted(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->fundAccounts($club);
        $this->at('2027-01-08');
        $this->item($club, $owner);
        $due = $this->asTenant($club, fn () => RecurringExpenseDue::sole());

        $this->actingAs($owner)->post(route('club.recurring-expenses.skip', $due), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($owner)->post(route('club.recurring-expenses.skip', $due), ['reason' => 'أُعفينا من إيجار هذا الشهر'])->assertSessionHasNoErrors();
        $due = $this->asTenant($club, fn () => $due->fresh());
        $this->assertSame([RecurringExpenseDue::SKIPPED, 'أُعفينا من إيجار هذا الشهر', $owner->id], [$due->status, $due->skipped_reason, $due->skipped_by]);

        $this->actingAs($owner)->post(route('club.recurring-expenses.pay', $due), ['amount' => '450', 'expense_date' => '2027-01-08', 'payment_method' => 'cash', 'client_key' => $this->key()])->assertSessionHasErrors();
        $this->at('2027-01-10');
        $this->job();
        $this->at('2027-01-11');
        $this->job();
        $this->assertSame([], $this->alerts($club, $owner));
        $this->assertSame(0, $this->asTenant($club, fn () => Expense::count()));
    }

    public function test_deleting_the_expense_that_paid_a_due_opens_the_due_again(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->fundAccounts($club);
        $this->at('2027-01-08');
        $this->item($club, $owner);
        $due = $this->asTenant($club, fn () => RecurringExpenseDue::sole());
        $this->actingAs($owner)->post(route('club.recurring-expenses.pay', $due), ['amount' => '450', 'expense_date' => '2027-01-08', 'payment_method' => 'cash', 'client_key' => $this->key()])->assertSessionHasNoErrors();

        $this->actingAs($owner)->delete(route('club.expenses.destroy', $this->asTenant($club, fn () => Expense::sole())))->assertSessionHasNoErrors();
        $due = $this->asTenant($club, fn () => $due->fresh());
        $this->assertSame([RecurringExpenseDue::PENDING, null, null], [$due->status, $due->expense_id, $due->paid_at]);
    }

    public function test_a_bill_is_edited_and_stopped(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->at('2027-01-08');
        $item = $this->item($club, $owner);
        $this->assertSame(['2027-01-10'], $this->dueDates($club));

        // A new day and amount: the open due that has not come yet follows them.
        $this->actingAs($owner)->put(route('club.recurring-expenses.update', $item), [
            'name' => 'الإيجار', 'expected_amount' => '475', 'amount_varies' => false, 'day_of_month' => 9, 'interval_months' => 1,
            'starts_on' => '2027-01-08', 'payment_method' => 'bank_transfer', 'remind_days_before' => 5,
        ])->assertSessionHasNoErrors();
        $this->assertSame(['2027-01-09'], $this->dueDates($club));
        $this->assertSame('475.000', $this->asTenant($club, fn () => RecurringExpenseDue::sole()->expected_amount));

        // Stopped: its coming dues go, and no new ones open.
        $this->actingAs($owner)->post(route('club.recurring-expenses.active', $item), ['active' => false])->assertSessionHasNoErrors();
        $this->assertSame([], $this->dueDates($club));
        $this->at('2027-02-07');
        $this->job();
        $this->assertSame([], $this->dueDates($club));
        $this->assertFalse($this->asTenant($club, fn () => $item->fresh()->is_active));
    }

    public function test_the_forms_check_their_ids_belong_to_the_club(): void
    {
        $club = $this->club();
        $other = $this->club('Other');
        $foreign = $this->asTenant($other, fn () => ExpenseCategory::create(['name' => 'غريب']));
        $this->actingAs($this->owner($club))->post(route('club.recurring-expenses.store'), [
            'name' => 'الإيجار', 'expected_amount' => '450', 'day_of_month' => 10, 'interval_months' => 1, 'starts_on' => '2027-01-01',
            'payment_method' => 'cash', 'remind_days_before' => 3, 'expense_category_id' => $foreign->id,
        ])->assertSessionHasErrors('expense_category_id');
        $this->actingAs($this->owner($club))->post(route('club.recurring-expenses.store'), [
            'name' => 'الإيجار', 'expected_amount' => '450', 'day_of_month' => 29, 'interval_months' => 4, 'starts_on' => '2027-01-01',
            'payment_method' => 'cash', 'remind_days_before' => 3,
        ])->assertSessionHasErrors(['day_of_month', 'interval_months']);
        $this->assertSame(0, $this->asTenant($club, fn () => RecurringExpense::count()));
    }

    public function test_a_cashier_without_expenses_manage_is_refused(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $cashier = $this->staff($club, 'cashier');
        $this->at('2027-01-08');
        $item = $this->item($club, $owner);
        $due = $this->asTenant($club, fn () => RecurringExpenseDue::sole());

        $this->actingAs($cashier)->get(route('club.recurring-expenses.index'))->assertForbidden();
        $this->actingAs($cashier)->post(route('club.recurring-expenses.store'), ['name' => 'x'])->assertForbidden();
        $this->actingAs($cashier)->put(route('club.recurring-expenses.update', $item), ['name' => 'x'])->assertForbidden();
        $this->actingAs($cashier)->post(route('club.recurring-expenses.active', $item), ['active' => false])->assertForbidden();
        $this->actingAs($cashier)->post(route('club.recurring-expenses.pay', $due), ['amount' => '450', 'expense_date' => '2027-01-08', 'payment_method' => 'cash'])->assertForbidden();
        $this->actingAs($cashier)->post(route('club.recurring-expenses.skip', $due), ['reason' => 'x'])->assertForbidden();
        $this->assertSame(0, $this->asTenant($club, fn () => Expense::count()));
        $this->assertSame(0, DB::table('recurring_expense_dues')->where('status', '!=', 'pending')->count());
    }
}
