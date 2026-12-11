<?php

namespace App\Modules\Finance\Services;

use App\Core\Support\BusinessRuleException;
use App\Core\Support\Files\SafeFiles;
use App\Core\Support\NumberSequence;
use App\Core\Support\SubmittedOnce;
use App\Core\Tenancy\TenantContext;
use App\Core\Tenancy\TenantRule;
use App\Models\User;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Rules\OpenPeriod;
use App\Modules\Accounting\Services\AccountFunds;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Finance\Models\Expense;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Records an expense: the one way money is spent from «المصروفات» and from a recurring bill's «دُفع» (2026-12-11),
 * so the two cannot drift. Its number, the cash box or bank account that pays it (only while it holds the amount), the
 * drawer's open shift, the receipt and the expense itself are saved whole or not at all; the books follow on commit
 * (PostToLedger).
 */
final class ExpenseRecorder
{
    /** What an expense takes from a form. */
    public const FIELDS = ['description', 'amount', 'expense_date', 'expense_category_id', 'supplier_id', 'payment_method', 'payee', 'reference'];

    public function __construct(private readonly TenantContext $tenants) {}

    /**
     * How the money was paid, checked the same on both forms: the amount, the date (not ahead, not in a closed period),
     * the method, the account, the reference, the receipt and the form's key.
     *
     * @return array<string, list<mixed>>
     */
    public static function paymentRules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'min:0.001', 'max:9999999'],
            'expense_date' => ['required', 'date', 'before_or_equal:today', new OpenPeriod],
            'payment_method' => ['required', 'in:cash,bank_transfer,card,other'],
            'reference' => ['nullable', 'string', 'max:120'],
            'attachment' => ['nullable', 'file', 'max:'.config('gym.max_document_kb'), 'mimes:pdf,jpg,jpeg,png,webp'],
            'account_id' => ['nullable', 'integer', TenantRule::exists('gym_accounts')],
            'client_key' => SubmittedOnce::RULE,
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated: FIELDS, account_id (optional), branch_id (the branch it is saved under)
     * @param  (Closure(Expense): void)|null  $then  more work in the same transaction, after the expense is saved
     */
    public function record(array $data, User $by, ?UploadedFile $attachment = null, ?Closure $then = null): Expense
    {
        $accountId = $this->moneyAccount($data);

        return $this->spending(Account::find($accountId), $data['amount'], function () use ($data, $by, $attachment, $then, $accountId) {
            $expense = new Expense(collect($data)->only(self::FIELDS)->all());
            $expense->number = NumberSequence::next('expense');
            $expense->branch_id = $data['branch_id'] ?? null;
            $expense->created_by = $by->id;
            $expense->account_id = $accountId;
            // Paid from a drawer during its shift: the shift's closing counts it.
            $expense->cash_shift_id = app(CashShifts::class)->current(Account::find($accountId), $expense->branch_id);
            if ($attachment) {
                $expense->attachment_path = $this->store($attachment);
            }
            $expense->save();
            if ($then) {
                $then($expense);
            }

            return $expense;
        });
    }

    /** The receipt on the private disk, under the club's expenses. */
    public function store(UploadedFile $attachment): string
    {
        return SafeFiles::putUpload($attachment, 'tenants/'.$this->tenants->require()->id.'/expenses', 'attachment');
    }

    /** Paid out of a cash box or bank account only while it holds the amount, one payment at a time (AccountFunds). */
    public function spending(?Account $account, string|float $amount, callable $save): mixed
    {
        $funds = app(AccountFunds::class);

        return $funds->exclusive($account, function () use ($funds, $account, $amount, $save) {
            $funds->covers($account, $amount);

            // The expense and its number are saved whole or not at all: a request that breaks after the insert must not
            // leave an expense the nightly accounting:sync would post later, below what the account held.
            return DB::transaction(fn () => $save());
        });
    }

    /**
     * The cash box or bank account that paid it, kept with the expense: the one chosen (an active cash box or bank account
     * suiting the method), else the finance settings' account for the method.
     *
     * @param  array<string, mixed>  $data
     */
    public function moneyAccount(array $data): int
    {
        $chart = app(ChartOfAccounts::class);
        if (empty($data['account_id'])) {
            return $chart->moneyFor($data['payment_method'], 'spending')->id;
        }
        $account = Account::money()->postable()->whereIn('kind', Account::PAYING_KINDS)->find($data['account_id']);
        $suits = $account && ($data['payment_method'] !== 'cash' || $account->kind === 'cash') && ($data['payment_method'] !== 'bank_transfer' || $account->kind === 'bank');
        if (! $suits) {
            throw new BusinessRuleException('expense.account', 'الحساب المختار لا يناسب طريقة الدفع: النقد من صندوق، والتحويل من حساب بنكي.', 'account_id');
        }

        return $account->id;
    }
}
