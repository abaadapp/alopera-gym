<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Accounting\Http\Controllers\JournalController;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Accounting\Services\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * A transfer between two of the club's money accounts is its own kind of entry (QA ADM-01): labelled and filtered as a
 * transfer, never a manual entry, and not reversed from the journal — where nothing checks that the receiving account
 * still holds the money. An opposite transfer, which checks it, undoes one.
 */
class MoneyTransferEntryTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const MIGRATION = 'app/Modules/Accounting/Database/migrations/2026_12_08_000200_tag_money_transfers_in_the_journal.php';

    /** @return array{Tenant, User, Account, Account} */
    private function funded(): array
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->fundAccounts($club, '100.000');
        [$cash, $bank] = $this->asTenant($club, fn () => [app(ChartOfAccounts::class)->account('cash'), app(ChartOfAccounts::class)->account('bank')]);

        return [$club, $owner, $cash, $bank];
    }

    private function transfer(User $owner, Account $from, Account $to, string $amount, ?string $note = null): void
    {
        $this->actingAs($owner)->post(route('club.finance.transfers.store'), [
            'client_key' => (string) Str::uuid(), 'from_id' => $from->id, 'to_id' => $to->id, 'amount' => $amount, 'date' => today()->toDateString(), 'note' => $note,
        ])->assertSessionHasNoErrors();
    }

    public function test_a_transfer_is_labelled_and_filtered_as_a_transfer_not_a_manual_entry(): void
    {
        [$club, $owner, $cash, $bank] = $this->funded();
        $this->transfer($owner, $cash, $bank, '30');

        $entry = $this->asTenant($club, fn () => JournalEntry::where('description', 'like', 'تحويل من%')->sole());
        $this->assertSame('transfer', $entry->source_type);
        $this->assertFalse($entry->isManual());
        $this->assertSame('تحويل بين الحسابات', $entry->sourceLabel());

        $this->actingAs($owner)->get(route('club.finance.journal', ['source' => 'transfer']))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('entries.data', 1)->where('entries.data.0.id', $entry->id)->where('entries.data.0.manual', false)->where('entries.data.0.source', 'تحويل بين الحسابات'));
        $this->actingAs($owner)->get(route('club.finance.journal', ['source' => 'manual']))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('entries.data', fn ($rows) => collect($rows)->doesntContain('id', $entry->id)));

        // Not a manual adjustment either.
        $this->actingAs($owner)->get(route('club.reports.show', ['report' => 'adjustments']))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('data.tables.0.rows', fn ($rows) => collect($rows)->doesntContain(fn ($r) => $r[2] === $entry->number)));
    }

    public function test_a_transfer_is_not_reversed_from_the_journal_an_opposite_transfer_checks_the_funds(): void
    {
        [$club, $owner, $cash, $bank] = $this->funded();
        $this->transfer($owner, $cash, $bank, '30');
        $entry = $this->asTenant($club, fn () => JournalEntry::where('source_type', 'transfer')->sole());

        // The bank then pays most of it out: undoing the transfer would leave it below zero.
        $expense = $this->asTenant($club, fn () => app(ChartOfAccounts::class)->account('general_expense'));
        $this->actingAs($owner)->post(route('club.finance.journal.store'), ['client_key' => (string) Str::uuid(), 'date' => today()->toDateString(), 'description' => 'رسوم',
            'lines' => [['account_id' => $expense->id, 'debit' => 120], ['account_id' => $bank->id, 'credit' => 120]]])->assertSessionHasNoErrors();

        $this->actingAs($owner)->post(route('club.finance.journal.reverse', $entry))
            ->assertSessionHasErrors(['error' => JournalController::TRANSFER_REFUSED]);
        $this->asTenant($club, function () use ($entry) {
            $this->assertNull($entry->fresh()->reversed_at);
            $this->assertSame(0, JournalEntry::whereNotNull('reverses_id')->count());
        });

        // The opposite transfer is refused while the bank holds less than it.
        $this->actingAs($owner)->post(route('club.finance.transfers.store'), ['client_key' => (string) Str::uuid(), 'from_id' => $bank->id, 'to_id' => $cash->id, 'amount' => '30', 'date' => today()->toDateString()])
            ->assertSessionHasErrors('amount');
    }

    public function test_the_migration_tags_past_transfers_and_leaves_manual_entries_alone(): void
    {
        [$club, $owner, $cash, $bank] = $this->funded();
        // A transfer posted before this change (the audit trail names its entry)…
        $this->transfer($owner, $cash, $bank, '10', 'إيداع');
        $logged = $this->asTenant($club, fn () => JournalEntry::where('source_type', 'transfer')->sole());
        DB::table('gym_journal_entries')->where('id', $logged->id)->update(['source_type' => null]);
        // …the box renamed since, so its description no longer names it: the trail alone tells.
        DB::table('gym_accounts')->where('id', $cash->id)->update(['name' => 'صندوق الاستقبال']);
        $cash->refresh();

        [$older, $manual, $lookalike] = $this->asTenant($club, function () use ($cash, $bank) {
            $ledger = app(Ledger::class);
            $expense = app(ChartOfAccounts::class)->account('general_expense');

            return [
                // …one from before transfers left a trail: its description names its two money accounts…
                $ledger->post(['date' => today()->toDateString(), 'description' => "تحويل من {$bank->name} إلى {$cash->name}"], [['account' => $cash, 'debit' => 5], ['account' => $bank, 'credit' => 5]]),
                // …and entries someone wrote by hand.
                $ledger->post(['date' => today()->toDateString(), 'description' => 'تسوية'], [['account' => $expense, 'debit' => 1], ['account' => $cash, 'credit' => 1]]),
                $ledger->post(['date' => today()->toDateString(), 'description' => "تحويل من {$cash->name} إلى {$bank->name}"], [['account' => $expense, 'debit' => 2], ['account' => $cash, 'credit' => 2]]),
            ];
        });

        (require base_path(self::MIGRATION))->up();

        $this->asTenant($club, function () use ($logged, $older, $manual, $lookalike) {
            $this->assertSame(['transfer', 'transfer', null, null], [$logged->fresh()->source_type, $older->fresh()->source_type, $manual->fresh()->source_type, $lookalike->fresh()->source_type]);
            // The opening balances keep theirs.
            $this->assertSame(0, JournalEntry::where('source_type', 'transfer')->where('description', 'not like', 'تحويل من%')->count());
        });
        // Run again: nothing more changes.
        (require base_path(self::MIGRATION))->up();
        $this->asTenant($club, fn () => $this->assertSame(2, JournalEntry::where('source_type', 'transfer')->count()));
    }
}
