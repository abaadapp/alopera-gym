<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Core\Audit\AuditLogger;
use App\Core\Support\BusinessRuleException;
use App\Core\Support\Period;
use App\Core\Support\SubmittedOnce;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Rules\OpenPeriod;
use App\Modules\Accounting\Services\AccountFunds;
use App\Modules\Accounting\Services\Ledger;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * القيود اليومية. Entries posted by invoices, payments, expenses and payroll are corrected at their source; manual
 * entries are reversed here. Nothing is edited or deleted.
 */
class JournalController extends Controller
{
    /**
     * A transfer is undone by an opposite one, which checks that the account it leaves still holds the money (the
     * money may have been paid out of the receiving account since); reversing its entry here would not.
     */
    public const TRANSFER_REFUSED = 'هذا تحويل بين حسابين، ولا يُعكس من القيود: سجّل تحويلًا معاكسًا من «الحسابات البنكية ← تحويل بين الحسابات»، فيُتحقق أن الحساب يملك المبلغ.';

    public function index(Request $request): Response
    {
        $period = Period::fromRequest($request, 'month');
        $source = $request->string('source')->toString();

        $viewer = $request->user();
        $entries = JournalEntry::with(['lines.account:id,code,name', 'author:id,name', 'reverses:id,source_type'])
            ->tap(fn ($q) => $period->apply($q, 'entry_date'))
            ->when($source === 'manual', fn ($q) => $q->whereNull('source_type')->whereNull('reverses_id'))
            ->when($source && $source !== 'manual', fn ($q) => $q->where('source_type', $source))
            ->when($request->string('q')->toString(), fn ($q, $s) => $q->where(fn ($w) => $w->where('description', 'ilike', "%{$s}%")->orWhere('number', 'ilike', "%{$s}%")))
            ->latest('entry_date')->latest('id')->paginate(30)->withQueryString()
            ->through(fn (JournalEntry $e) => [
                'id' => $e->id, 'number' => $e->number, 'date' => $e->entry_date->toDateString(), 'description' => $e->description, 'total' => $e->total,
                'source' => $e->sourceLabel(), 'source_type' => $e->source_type, 'manual' => $e->isManual(), 'reversed' => $e->reversed_at !== null, 'is_reversal' => $e->reverses_id !== null,
                'by' => $e->author?->name,
                // A payroll entry's line per employee is shown only to who may see salaries.
                'lines' => $e->shownLines($viewer),
            ]);

        return Inertia::render('Finance/Journal', [
            'entries' => $entries,
            'accounts' => Account::postable()->orderBy('code')->get(['id', 'code', 'name', 'type']),
            'sources' => ['manual' => 'قيد يدوي'] + JournalEntry::SOURCES,
            'period' => $period->toArray(),
            'filters' => ['source' => $source ?: null, 'q' => $request->string('q')->toString() ?: null],
            'canManage' => $request->user()->hasPermission('accounting.manage'),
        ]);
    }

    public function store(Request $request, Ledger $ledger, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'client_key' => SubmittedOnce::RULE,
            'date' => ['required', 'date', 'before_or_equal:today', new OpenPeriod],
            'description' => ['required', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:2', 'max:30'],
            'lines.*.account_id' => ['required', 'integer', TenantRule::exists('gym_accounts')],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'lines.*.memo' => ['nullable', 'string', 'max:255'],
        ], [], ['description' => 'البيان', 'lines' => 'سطور القيد']);

        // The form sent twice (a double click, a retry) posts one entry; who posted it and its lines stay on record.
        $number = SubmittedOnce::run($data['client_key'] ?? null, 'journal-entry', fn () => $this->holdingCashBoxes(array_column($data['lines'], 'account_id'), function () use ($ledger, $audit, $data) {
            $entry = $ledger->post(['date' => CarbonImmutable::parse($data['date']), 'description' => $data['description']], array_map(fn ($l) => [
                'account' => (int) $l['account_id'], 'debit' => $l['debit'] ?? 0, 'credit' => $l['credit'] ?? 0, 'memo' => $l['memo'] ?? null,
            ], $data['lines']));
            $audit->log('journal.posted', $entry, ['number' => $entry->number, 'date' => $entry->entry_date?->toDateString(), 'lines' => array_map(fn ($l) => array_filter(['account_id' => (int) $l['account_id'], 'debit' => $l['debit'] ?? null, 'credit' => $l['credit'] ?? null]), $data['lines'])]);

            return $entry->number;
        }));

        return back()->with('success', "رُحّل القيد {$number}.");
    }

    public function reverse(JournalEntry $entry, Ledger $ledger, AuditLogger $audit): RedirectResponse
    {
        if ($entry->source_type === 'transfer' && $entry->reverses_id === null) {
            throw new BusinessRuleException('ledger.transfer_entry', self::TRANSFER_REFUSED);
        }
        if (! $entry->isManual()) {
            throw new BusinessRuleException('ledger.source_entry', 'هذا القيد سجّله النظام من مستند (فاتورة، دفعة، مصروف، رواتب)؛ يُصحَّح من المستند نفسه.');
        }
        $mirror = $this->holdingCashBoxes($entry->lines()->pluck('account_id')->all(), fn () => $ledger->reverse($entry, "عكس القيد {$entry->number} — {$entry->description}"));
        $audit->log('journal.reversed', $entry, ['number' => $entry->number, 'reversal' => $mirror->number]);

        return back()->with('success', "عُكس القيد بالقيد {$mirror->number}.");
    }

    /**
     * A manual entry moves the cash boxes it names as any payment out of them does, so it holds them the same way
     * (AccountFunds), without a balance check: a shift's closing holds its drawer too, so an entry on the drawer is in
     * the count of the shift it was written in or, written once the closing has begun, in the next one — never left out
     * of one and in its records afterwards (#199). Held in order of id, so two entries never wait for each other.
     *
     * @template T
     *
     * @param  list<int|string>  $accountIds
     * @param  Closure(): T  $work
     * @return T
     */
    private function holdingCashBoxes(array $accountIds, Closure $work): mixed
    {
        $funds = app(AccountFunds::class);
        $boxes = Account::whereIn('id', array_unique(array_map('intval', $accountIds)))->where('kind', 'cash')->orderByDesc('id')->get();
        // Wrapped from the highest id outwards: the lowest is taken first.
        foreach ($boxes as $box) {
            $work = fn () => $funds->exclusive($box, $work);
        }

        return $work();
    }
}
