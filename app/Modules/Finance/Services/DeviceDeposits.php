<?php

namespace App\Modules\Finance\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Support\BusinessRuleException;
use App\Core\Support\Money;
use App\Models\User;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Accounting\Services\Ledger;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\RevenueDevice;
use App\Modules\Finance\Models\RevenueDeviceDeposit as Deposit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What the bank paid in for each machine, from the statement to the books. Nothing reaches the books before someone
 * checks it:
 *
 *   vending machine   Dr bank (what arrived)                    Cr machines' revenue
 *   card terminal     Dr bank (what arrived), Dr bank fees      Cr card money awaiting settlement (already revenue)
 *
 * The terminal's deposit is the card payments of the days before it, less the bank's fee.
 */
final class DeviceDeposits
{
    /** The most a bank fee can be, in percent, for a terminal's deposit to agree with the payments recorded. */
    public const MAX_FEE_PERCENT = 3;

    public function __construct(
        private readonly Ledger $ledger,
        private readonly ChartOfAccounts $chart,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Keep a statement's credits; a line already kept (from an overlapping statement) is left as it is.
     *
     * @param  list<array{posted_on: string, amount: string, description: string, merchant_account: string|null, fingerprint: string}>  $credits
     * @return array{added: int, known: int, repeated: int}
     */
    public function import(array $credits): array
    {
        return DB::transaction(function () use ($credits) {
            $devices = RevenueDevice::pluck('id', 'merchant_account');
            $added = $known = 0;
            foreach ($credits as $credit) {
                $device = $credit['merchant_account'] ? $devices->get($credit['merchant_account']) : null;
                $deposit = Deposit::createOrFirst(['fingerprint' => $credit['fingerprint']], ['revenue_device_id' => $device] + $credit);
                if ($deposit->wasRecentlyCreated) {
                    $added++;
                    $known += (int) ($device !== null);
                }
            }
            $dates = array_column($credits, 'posted_on');
            $this->audit->log('bank_statement.uploaded', null, ['from' => $dates ? min($dates) : null, 'to' => $dates ? max($dates) : null, 'added' => $added, 'repeated' => count($credits) - $added]);

            return ['added' => $added, 'known' => $known, 'repeated' => count($credits) - $added];
        });
    }

    /** A machine added or renumbered takes the deposits that were waiting for it. */
    public function claim(RevenueDevice $device): void
    {
        Deposit::whereNull('revenue_device_id')->where('merchant_account', $device->merchant_account)
            ->update(['revenue_device_id' => $device->id, 'status' => Deposit::PENDING]);
    }

    /**
     * A terminal's deposit beside the card payments it should be: those from its previous deposit's day to the day
     * before it (its first deposit: the day before). Null for a machine with revenue of its own.
     *
     * @return array{from: string, to: string, recorded: string, difference: string, matched: bool}|null
     */
    public function compare(Deposit $deposit): ?array
    {
        if ($deposit->device?->kind !== RevenueDevice::TERMINAL) {
            return null;
        }
        $previous = Deposit::where('revenue_device_id', $deposit->revenue_device_id)->where('posted_on', '<', $deposit->posted_on)->max('posted_on');
        $to = $deposit->posted_on->subDay();
        $from = $previous ? CarbonImmutable::parse($previous) : $to;

        $paid = fn (string $kind) => Payment::completed()->where('method', 'card')->where('kind', $kind)
            ->where('paid_at', '>=', $from->startOfDay())->where('paid_at', '<', $deposit->posted_on->startOfDay())->sum('amount');
        $recorded = Money::sub($paid(Payment::KIND_PAYMENT), $paid(Payment::KIND_REFUND));
        $difference = Money::sub($recorded, $deposit->amount);
        $matched = Money::cmp($difference, 0) >= 0 && Money::cmp($difference, Money::percent($recorded, self::MAX_FEE_PERCENT)) <= 0;

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'recorded' => $recorded, 'difference' => $difference, 'matched' => $matched];
    }

    /**
     * The amount is right: it goes to the books. A terminal's deposit that does not agree with the payments is not the
     * desk's to confirm; who manages the machines may accept it, and only what arrived is settled.
     */
    public function confirm(Deposit $deposit, User $user, ?string $note = null): void
    {
        DB::transaction(function () use ($deposit, $user, $note) {
            $deposit = $this->locked($deposit, [Deposit::PENDING, Deposit::DISPUTED]);
            $device = $deposit->device;
            $compare = $this->compare($deposit);
            if ($compare && ! $compare['matched'] && ! $user->hasPermission('revenue_devices.manage')) {
                throw new BusinessRuleException('deposit.mismatch', 'المبلغ لا يطابق دفعات البطاقة المسجّلة. اختر «فيه فرق» واكتب السبب.');
            }

            $bank = ['account' => $this->chart->account('bank'), 'debit' => $deposit->amount];
            if ($compare) {
                $fee = $compare['matched'] ? $compare['difference'] : '0';
                $lines = [$bank, ['account' => $this->chart->moneyFor('card', 'receipt'), 'credit' => Money::add($deposit->amount, $fee)]];
                if (! Money::isZero($fee)) {
                    $lines[] = ['account' => $this->chart->account('bank_fees'), 'debit' => $fee];
                }
            } else {
                $lines = [$bank, ['account' => $this->chart->account('revenue_devices'), 'credit' => $deposit->amount]];
            }
            $this->ledger->post([
                'date' => $deposit->posted_on,
                'description' => ($compare ? 'تسوية ' : 'إيراد ').$device->name.' — نزل في البنك '.$deposit->posted_on->toDateString(),
                'source_type' => 'device_deposit', 'source_id' => $deposit->id, 'event' => 'confirm',
                'revision' => (int) $this->entries($deposit)->max('revision') + 1,
            ], $lines);
            $this->mark($deposit, Deposit::CONFIRMED, $user, $note);
        });
    }

    public function dispute(Deposit $deposit, User $user, string $note): void
    {
        DB::transaction(fn () => $this->mark($this->locked($deposit, [Deposit::PENDING, Deposit::DISPUTED]), Deposit::DISPUTED, $user, $note));
    }

    /** Money that came from no machine (a transfer, another settlement): out of the list, and not in the books. */
    public function ignore(Deposit $deposit, User $user): void
    {
        DB::transaction(function () use ($deposit, $user) {
            $deposit = Deposit::whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            if ($deposit->revenue_device_id !== null || $deposit->status !== Deposit::PENDING) {
                throw new BusinessRuleException('deposit.known', 'هذا المبلغ مرتبط بجهاز أو سبق استبعاده.');
            }
            $this->mark($deposit, Deposit::IGNORED, $user, null);
        });
    }

    /** Undo a check: the entry is reversed and the amount waits again. */
    public function reopen(Deposit $deposit, User $user): void
    {
        DB::transaction(function () use ($deposit) {
            $deposit = Deposit::whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            if (! in_array($deposit->status, [Deposit::CONFIRMED, Deposit::IGNORED], true)) {
                throw new BusinessRuleException('deposit.open', 'هذا المبلغ لم يُؤكَّد بعد.');
            }
            $entry = $this->entries($deposit)->whereNull('reversed_at')->latest('revision')->first();
            if ($entry) {
                $this->ledger->reverse($entry, 'تراجع عن: '.$entry->description, ['source_type' => 'device_deposit', 'source_id' => $deposit->id, 'event' => 'undo', 'revision' => $entry->revision], $entry->entry_date);
            }
            $deposit->forceFill(['status' => Deposit::PENDING, 'note' => null, 'checked_by' => null, 'checked_at' => null])->save();
            $this->audit->log('device_deposit.reopened', $deposit, ['amount' => $deposit->amount, 'posted_on' => $deposit->posted_on->toDateString()]);
        });
    }

    private function entries(Deposit $deposit)
    {
        return JournalEntry::where(['source_type' => 'device_deposit', 'source_id' => $deposit->id, 'source_event' => 'confirm']);
    }

    /** @param  list<string>  $statuses */
    private function locked(Deposit $deposit, array $statuses): Deposit
    {
        $deposit = Deposit::with('device')->whereKey($deposit->id)->lockForUpdate()->firstOrFail();
        if (! $deposit->device || ! in_array($deposit->status, $statuses, true)) {
            throw new BusinessRuleException('deposit.checked', 'سبق تأكيد هذا المبلغ. حدّث الصفحة.');
        }

        return $deposit;
    }

    private function mark(Deposit $deposit, string $status, User $user, ?string $note): void
    {
        $deposit->forceFill(['status' => $status, 'note' => $note, 'checked_by' => $user->id, 'checked_at' => now()])->save();
        $this->audit->log('device_deposit.'.$status, $deposit, array_filter(['device' => $deposit->device?->name, 'amount' => $deposit->amount, 'posted_on' => $deposit->posted_on->toDateString(), 'note' => $note]));
    }
}
