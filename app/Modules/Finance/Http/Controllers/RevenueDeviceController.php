<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Core\Support\Money;
use App\Core\Support\Period;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\RevenueDevice;
use App\Modules\Finance\Models\RevenueDeviceDeposit as Deposit;
use App\Modules\Finance\Services\BankStatement;
use App\Modules\Finance\Services\DeviceDeposits;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «الأجهزة». Who only checks (revenue_devices.check) is sent the machines' own deposits and nothing else of the
 * account: no balance (it is never stored), no unknown amounts, no bank text or numbers, no totals.
 */
class RevenueDeviceController extends Controller
{
    public function __construct(private readonly DeviceDeposits $deposits) {}

    public function index(Request $request): Response
    {
        $period = Period::fromRequest($request, 'month');
        $manage = $request->user()->hasPermission('revenue_devices.manage');
        $devices = RevenueDevice::orderBy('id')->get();
        $sums = $manage ? $period->apply(Deposit::whereNotNull('revenue_device_id'), 'posted_on')->groupBy('revenue_device_id', 'status')
            ->selectRaw('revenue_device_id, status, sum(amount) as amount')->toBase()->get()->groupBy('revenue_device_id') : collect();

        return Inertia::render('Finance/RevenueDevices', [
            'deposits' => $period->apply(Deposit::with('device', 'checker:id,name')->whereNotNull('revenue_device_id'), 'posted_on')
                ->orderByRaw("case status when 'disputed' then 0 when 'pending' then 1 else 2 end")->orderByDesc('posted_on')->orderBy('id')
                ->paginate(30)->withQueryString()->through(fn (Deposit $d) => $this->row($d, $manage)),
            'waiting' => Deposit::whereNotNull('revenue_device_id')->where('status', Deposit::PENDING)->count(),
            'disputed' => Deposit::whereNotNull('revenue_device_id')->where('status', Deposit::DISPUTED)->count(),
            'lastDeposit' => Deposit::max('posted_on'),
            'period' => $period->toArray(),
            'canManage' => $manage,
            'devices' => $manage ? $devices->map(fn (RevenueDevice $d) => [
                'id' => $d->id, 'name' => $d->name, 'kind' => $d->kind, 'merchant_account' => $d->merchant_account, 'is_active' => $d->is_active,
                'confirmed' => Money::normalize($sums->get($d->id)?->firstWhere('status', Deposit::CONFIRMED)?->amount),
                'total' => Money::add('0', ...($sums->get($d->id)?->pluck('amount')->all() ?? [])),
            ]) : [],
            'unknown' => $manage ? Deposit::whereNull('revenue_device_id')->where('status', Deposit::PENDING)->orderByDesc('posted_on')->orderBy('id')->limit(100)->get()
                ->map(fn (Deposit $d) => ['id' => $d->id, 'posted_on' => $d->posted_on->toDateString(), 'amount' => $d->amount, 'description' => $d->description, 'merchant_account' => $d->merchant_account]) : [],
            'kinds' => RevenueDevice::KINDS,
        ]);
    }

    public function statement(Request $request, BankStatement $statement): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimetypes:application/pdf', 'max:5120']], [], ['file' => 'كشف البنك']);
        // Read where PHP received it and dropped with the request: the file itself is not kept.
        $result = $this->deposits->import($statement->credits($statement->text($request->file('file')->getRealPath())));

        $unknown = $result['added'] - $result['known'];

        return back()->with('success', $result['added'] === 0
            ? 'كل مبالغ هذا الكشف محفوظة من قبل، فلم يُضف شيء.'
            : "قُرئ الكشف: أُضيف {$result['added']}، منها {$result['known']} لأجهزتك".($unknown ? " و{$unknown} تحتاج تحديدًا" : '').($result['repeated'] ? "، و{$result['repeated']} محفوظة من قبل" : '').'.');
    }

    public function store(Request $request): RedirectResponse
    {
        $device = RevenueDevice::create($this->validated($request));
        $this->deposits->claim($device);

        return back()->with('success', "أُضيف «{$device->name}».");
    }

    public function update(Request $request, RevenueDevice $device): RedirectResponse
    {
        $data = $this->validated($request, $device);
        if ($data['kind'] !== $device->kind && $device->deposits()->where('status', Deposit::CONFIRMED)->exists()) {
            throw ValidationException::withMessages(['kind' => 'للجهاز مبالغ مؤكدة في الدفاتر، فلا يتغير نوعه.']);
        }
        $device->update($data);
        $this->deposits->claim($device);

        return back()->with('success', 'حُفظ الجهاز.');
    }

    public function check(Request $request, Deposit $deposit): RedirectResponse
    {
        $data = $request->validate([
            'correct' => ['required', 'boolean'],
            'note' => [Rule::requiredIf(! $request->boolean('correct')), 'nullable', 'string', 'max:500'],
        ], [], ['note' => 'سبب الفرق']);
        $request->boolean('correct')
            ? $this->deposits->confirm($deposit, $request->user(), $data['note'] ?? null)
            : $this->deposits->dispute($deposit, $request->user(), $data['note']);

        return back()->with('success', $request->boolean('correct') ? 'أُكّد المبلغ.' : 'سُجّل الفرق.');
    }

    public function ignore(Request $request, Deposit $deposit): RedirectResponse
    {
        $this->deposits->ignore($deposit, $request->user());

        return back()->with('success', 'استُبعد المبلغ من قائمة الأجهزة.');
    }

    public function reopen(Request $request, Deposit $deposit): RedirectResponse
    {
        $this->deposits->reopen($deposit, $request->user());

        return back()->with('success', 'عاد المبلغ بانتظار المطابقة، وعُكس قيده.');
    }

    private function row(Deposit $d, bool $manage): array
    {
        return [
            'id' => $d->id, 'device' => $d->device->name, 'kind' => $d->device->kind, 'posted_on' => $d->posted_on->toDateString(), 'amount' => $d->amount,
            'status' => $d->status, 'note' => $d->note, 'by' => $d->checker?->name, 'compare' => $compare = $this->deposits->compare($d),
            'can_confirm' => $manage || ! $compare || $compare['matched'],
        ];
    }

    private function validated(Request $request, ?RevenueDevice $device = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'kind' => ['required', Rule::in(array_keys(RevenueDevice::KINDS))],
            'merchant_account' => ['required', 'string', 'regex:/^\d{6,30}$/', TenantRule::unique('revenue_devices', 'merchant_account')->ignore($device?->id)],
            'is_active' => ['sometimes', 'boolean'],
        ], ['merchant_account.regex' => 'اكتب رقم الجهاز كما يظهر أول البيان في كشف البنك، أرقامًا فقط.'], ['name' => 'اسم الجهاز', 'kind' => 'النوع', 'merchant_account' => 'رقم الجهاز في الكشف']);
        // The card payments are not kept by terminal, so two terminals could not be told apart.
        if ($data['kind'] === RevenueDevice::TERMINAL && RevenueDevice::where('kind', RevenueDevice::TERMINAL)->when($device, fn ($q) => $q->whereKeyNot($device->id))->exists()) {
            throw ValidationException::withMessages(['kind' => 'جهاز الدفع مضاف من قبل. دفعات البطاقة تُقارن بجهاز دفع واحد.']);
        }

        return $data;
    }
}
