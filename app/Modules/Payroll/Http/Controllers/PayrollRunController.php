<?php

namespace App\Modules\Payroll\Http\Controllers;

use App\Core\Audit\AuditLogger;
use App\Core\Export\ExcelLimit;
use App\Core\Export\TableExporter;
use App\Core\Papers\Papers;
use App\Core\Support\Files\SafeFiles;
use App\Core\Support\Money;
use App\Http\Controllers\Controller;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Rules\OpenPeriod;
use App\Modules\Accounting\Services\AccountingPeriods;
use App\Modules\Accounting\Services\FinanceReports;
use App\Modules\Payroll\Models\PayrollCommission;
use App\Modules\Payroll\Models\PayrollItem;
use App\Modules\Payroll\Models\PayrollPayout;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Services\PayrollService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Payroll runs (مسيرات الرواتب) and their payouts (صرف الرواتب). Each action checks its own permission. */
class PayrollRunController extends Controller
{
    private const ANY = ['payroll.prepare', 'payroll.edit', 'payroll.approve', 'payroll.pay', 'payroll.payslips', 'payroll.reports'];

    public function __construct(private readonly PayrollService $payroll) {}

    public function index(Request $request): Response
    {
        $this->allowAny($request, self::ANY);
        // The approver is read for the selected run (detail()): loaded with the list, not one by one.
        $runs = PayrollRun::with('approver:id,name')->withCount(['items', 'items as paid_count' => fn ($q) => $q->whereNotNull('paid_at')])->orderByDesc('period')->get();
        $selected = $runs->firstWhere('id', $request->integer('run')) ?? $runs->first();
        $used = $runs->map(fn ($r) => $r->period->format('Y-m'));

        return Inertia::render('Payroll/Runs', [
            'runs' => $runs->map(fn (PayrollRun $r) => $this->summary($r)),
            'run' => $selected ? $this->detail($selected) : null,
            'months' => collect(range(0, 5))->map(fn ($i) => now()->startOfMonth()->subMonths($i))
                ->reject(fn ($m) => $used->contains($m->format('Y-m')) || app(AccountingPeriods::class)->isLocked($m->endOfMonth()))
                ->map(fn ($m) => ['value' => $m->format('Y-m'), 'label' => $m->locale('ar')->translatedFormat('F Y')])->values(),
            'can' => $this->abilities($request),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $run = $this->payroll->open($request->validate(['month' => ['required', 'date_format:Y-m']])['month']);

        return to_route('club.payroll.index', ['run' => $run->id])->with('success', "فُتحت مسيرة {$run->label()} لعدد {$run->items()->count()} من الموظفين.");
    }

    public function updateItem(Request $request, PayrollItem $item): RedirectResponse
    {
        $data = $request->validate([
            'overtime_hours' => ['nullable', 'numeric', 'min:0', 'max:999'],
            'overtime' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'allowances' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'bonuses' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'bonus_notes' => ['nullable', 'string', 'max:255'],
            'deductions' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'deduction_notes' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $this->guardOwnLine($request, $item);
        $this->payroll->updateItem($item, $data);

        return back()->with('success', "حُدّث سطر {$item->employee_name}.");
    }

    public function refreshCommissions(PayrollRun $run): RedirectResponse
    {
        $run = $this->payroll->refreshCommissions($run);

        return back()->with('success', 'حُسبت العمولات من جديد: '.Money::normalize($run->items()->sum('commission')).' للمسيرة كلها.');
    }

    public function destroyItem(Request $request, PayrollItem $item): RedirectResponse
    {
        $this->guardOwnLine($request, $item);
        $this->payroll->removeItem($item);

        return back()->with('success', "أُزيل سطر {$item->employee_name} من المسيرة.");
    }

    public function destroy(PayrollRun $run): RedirectResponse
    {
        $this->payroll->discard($run);

        return to_route('club.payroll.index')->with('success', 'حُذفت المسودة.');
    }

    public function approve(PayrollRun $run): RedirectResponse
    {
        $this->payroll->approve($run);

        return back()->with('success', 'اعتُمدت المسيرة وسُجّلت الرواتب المستحقة في الحسابات.');
    }

    /** The printed run sheet, or one employee's payslip (?item=) — drawn by the paper engine (payroll.payslips). */
    public function print(Request $request, PayrollRun $run): HttpResponse
    {
        if ($request->integer('item')) {
            $item = PayrollItem::where('payroll_run_id', $run->id)->findOrFail($request->integer('item'));

            return Papers::for('payslip', $item)->respond($request);
        }

        return Papers::for('payroll_sheet', $run)->respond($request);
    }

    public function export(Request $request, PayrollRun $run, AuditLogger $audit): StreamedResponse|JsonResponse
    {
        $format = $request->query('format') === 'xlsx' ? 'xlsx' : 'csv';
        $count = $run->items()->count();
        if ($format === 'xlsx' && ($refusal = ExcelLimit::check($count))) {
            return $refusal;
        }
        // Salaries leave the system: who took them, when, in what form, of which month (the run, not its figures).
        $audit->log('payroll.exported', $run, ['format' => $format, 'rows' => $count, 'period' => $run->period->format('Y-m')]);
        $rows = $run->items()->orderBy('employee_name')->orderBy('id')->get()->map(fn (PayrollItem $i) => [
            $i->employee_name, $i->job_title, $i->attendance_days, $i->basic, $i->allowances, $i->overtime_hours, $i->overtime, $i->commission, $i->bonuses, $i->deductions, $i->deduction_notes, $i->net,
            $i->paid_at ? 'مصروف '.$i->paid_at->toDateString() : 'غير مصروف',
        ]);

        return TableExporter::download("payroll-{$run->period->format('Y-m')}", ['الموظف', 'المسمى', 'أيام الحضور', 'الأساسي', 'البدلات', 'ساعات إضافية', 'الإضافي', 'العمولات', 'المكافآت', 'الخصومات', 'سبب الخصم', 'الصافي', 'الصرف'], $rows, $format,
            [2 => TableExporter::NUMBER, 3 => TableExporter::MONEY, 4 => TableExporter::MONEY, 5 => TableExporter::NUMBER, 6 => TableExporter::MONEY, 7 => TableExporter::MONEY, 8 => TableExporter::MONEY, 9 => TableExporter::MONEY, 11 => TableExporter::MONEY]);
    }

    /** صرف الرواتب: approved runs with what is still owed, payouts made, and the accounts to pay from. */
    public function payouts(Request $request, FinanceReports $reports): Response
    {
        $this->allowAny($request, ['payroll.pay', 'payroll.payslips', 'payroll.reports']);
        $runs = PayrollRun::with('approver:id,name')->whereIn('status', [PayrollRun::APPROVED, PayrollRun::PAID])
            ->withCount(['items', 'items as paid_count' => fn ($q) => $q->whereNotNull('paid_at')])
            ->withSum(['items as unpaid' => fn ($q) => $q->whereNull('paid_at')], 'net')
            ->orderByDesc('period')->get();
        $selected = $runs->firstWhere('id', $request->integer('run')) ?? $runs->firstWhere('status', PayrollRun::APPROVED) ?? $runs->first();

        return Inertia::render('Payroll/Payouts', [
            'runs' => $runs->map(fn (PayrollRun $r) => $this->summary($r) + ['unpaid' => Money::normalize($r->unpaid ?? 0)]),
            'run' => $selected ? $this->detail($selected) : null,
            'payouts' => PayrollPayout::with(['account:id,name', 'author:id,name', 'run:id,period'])->withCount('items')->latest('id')->limit(30)->get()
                ->map(fn (PayrollPayout $p) => ['id' => $p->id, 'number' => $p->number, 'status' => $p->status, 'status_label' => PayrollPayout::STATUSES[$p->status] ?? $p->status,
                    'receipt' => $p->receipt_path ? ['name' => $p->receipt_name, 'url' => route('club.payroll.payouts.receipt', $p->id)] : null, 'paid_on' => $p->paid_on->toDateString(), 'account' => $p->account?->name, 'total' => $p->total, 'reference' => $p->reference, 'items' => $p->items_count, 'by' => $p->author?->name, 'period' => $p->run?->label(),
                    // Voidable once, while its month is open; who may is the page's can.pay.
                    'voided' => $p->voided_at !== null, 'void_reason' => $p->void_reason, 'voidable' => $p->voided_at === null && ! app(AccountingPeriods::class)->isLocked($p->paid_on)]),
            'waiting' => Money::normalize(PayrollItem::whereNull('paid_at')->whereHas('run', fn ($q) => $q->where('status', PayrollRun::APPROVED))->sum('net')),
            // The accounts to pay from, for who pays; their balances only for who may see the books.
            'accounts' => $request->user()->hasPermission('payroll.pay') ? $reports->moneyAccounts()->filter(fn ($m) => in_array($m['account']->kind, Account::PAYING_KINDS, true))
                ->map(fn ($m) => ['id' => $m['account']->id, 'name' => $m['account']->name, 'kind' => $m['account']->kind, 'balance' => $request->user()->hasPermission('accounting.view') ? $m['balance'] : null])->values() : [],
            'defaultAccount' => $request->user()->tenant->settings['payroll']['payout_account_id'] ?? null,
            'can' => $this->abilities($request),
        ]);
    }

    public function pay(Request $request, PayrollRun $run): RedirectResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*' => ['integer'],
            'account_id' => ['required', 'integer'],
            'paid_on' => ['required', 'date', 'before_or_equal:today', new OpenPeriod],
            'reference' => ['nullable', 'string', 'max:120'],
            'receipt' => self::RECEIPT_RULE,
        ], [], ['items' => 'الموظفين', 'account_id' => 'حساب الصرف', 'paid_on' => 'تاريخ الصرف', 'receipt' => 'إيصال التحويل']);
        $account = Account::findOrFail($data['account_id']);

        $receipt = $this->storeReceipt($request);
        try {
            $result = $this->payroll->pay($run, $data['items'], $account, $data['paid_on'], $data['reference'] ?? null, $receipt);
        } catch (\Throwable $e) {
            $receipt && Storage::disk('local')->delete($receipt['path']);
            throw $e;
        }
        if ($result['pending']) {
            return back()->with('success', "سُجّل طلب صرف {$result['paid']} من الرواتب بتحويل بنكي ({$result['payout']->number}). "
                .($result['payout']->receipt_path ? 'يبقى اعتماده؛ بعده تُسجَّل الرواتب مدفوعة.' : 'ارفع إيصال التحويل ثم اعتمده؛ لا تُسجَّل الرواتب مدفوعة قبل ذلك.'));
        }

        return back()->with('success', "صُرفت الرواتب لعدد {$result['paid']} من الموظفين ({$result['payout']->number}) نقدًا من «{$account->name}».");
    }

    public function attachReceipt(Request $request, PayrollPayout $payout): RedirectResponse
    {
        $request->validate(['receipt' => ['required', ...array_slice(self::RECEIPT_RULE, 1)]], [], ['receipt' => 'إيصال التحويل']);
        $receipt = $this->storeReceipt($request);
        try {
            $this->payroll->attachReceipt($payout, $receipt);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($receipt['path']);
            throw $e;
        }

        return back()->with('success', "أُرفق إيصال التحويل للصرف {$payout->number}؛ يبقى اعتماده.");
    }

    public function approvePayout(PayrollPayout $payout): RedirectResponse
    {
        $payout = $this->payroll->approvePayout($payout);

        return back()->with('success', "اعتُمد الصرف {$payout->number}: سُجّلت الرواتب مدفوعة من الحساب البنكي.");
    }

    public function receipt(Request $request, PayrollPayout $payout): StreamedResponse
    {
        $this->allowAny($request, ['payroll.pay', 'payroll.approve', 'payroll.reports']);
        abort_unless($payout->receipt_path && Storage::disk('local')->exists($payout->receipt_path), 404);

        return Storage::disk('local')->response($payout->receipt_path, $payout->receipt_name ?: 'receipt');
    }

    private const RECEIPT_RULE = ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp,heic', 'max:10240'];

    /** @return array{path: string, name: string}|null */
    private function storeReceipt(Request $request): ?array
    {
        $file = $request->file('receipt');
        if (! $file) {
            return null;
        }

        return [
            'path' => SafeFiles::putUpload($file, 'tenants/'.$request->user()->tenant_id.'/payroll-receipts', 'receipt', name: Str::random(32).'.'.$file->guessExtension()),
            'name' => Str::limit($file->getClientOriginalName(), 200, ''),
        ];
    }

    public function voidPayout(Request $request, PayrollPayout $payout): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [], ['reason' => 'سبب الإلغاء']);
        $this->payroll->voidPayout($payout, $data['reason']);

        return back()->with('success', "أُلغي الصرف {$payout->number} بقيد عكسي، وعادت رواتبه مستحقة الصرف.");
    }

    /** Nobody but the owner changes their own pay, here as in the employee file. */
    private function guardOwnLine(Request $request, PayrollItem $item): void
    {
        $user = $request->user();
        abort_if(! $user->isOwner() && $item->employee?->user_id === $user->id, 403, 'لا تعدّل سطر راتبك في المسيرة بنفسك.');
    }

    private function allowAny(Request $request, array $permissions): void
    {
        abort_unless(collect($permissions)->contains(fn ($p) => $request->user()->hasPermission($p)), 403);
    }

    private function abilities(Request $request): array
    {
        $u = $request->user();

        return [
            'prepare' => $u->hasPermission('payroll.prepare'), 'edit' => $u->hasPermission('payroll.edit'), 'approve' => $u->hasPermission('payroll.approve'),
            'pay' => $u->hasPermission('payroll.pay'), 'payslips' => $u->hasPermission('payroll.payslips'), 'reports' => $u->hasPermission('payroll.reports'),
        ];
    }

    private function summary(PayrollRun $r): array
    {
        return [
            'id' => $r->id, 'number' => $r->number, 'period' => $r->period->format('Y-m'), 'label' => $r->label(), 'status' => $r->status,
            'gross' => $r->gross, 'deductions' => $r->deductions, 'net' => $r->net,
            'items_count' => $r->items_count ?? null, 'paid_count' => $r->paid_count ?? null,
        ];
    }

    private function detail(PayrollRun $r): array
    {
        $items = $r->items()->with(['payout:id,number,paid_on,status', 'commissions'])->orderBy('employee_name')->get();

        return $this->summary($r) + [
            'approved_at' => $r->approved_at?->toDateString(),
            'approver' => $r->approver?->name,
            'month_end' => CarbonImmutable::parse($r->period)->endOfMonth()->toDateString(),
            'items' => $items->map(fn (PayrollItem $i) => $this->item($i)),
            'unpaid' => Money::add('0', ...$items->whereNull('paid_at')->pluck('net')->all()),
        ];
    }

    private function item(PayrollItem $i): array
    {
        return [
            'id' => $i->id, 'employee_id' => $i->employee_id, 'name' => $i->employee_name, 'job_title' => $i->job_title,
            'basic' => $i->basic, 'allowances' => $i->allowances, 'allowance_lines' => $i->allowance_lines ?? [],
            'overtime_hours' => $i->overtime_hours, 'overtime' => $i->overtime,
            'commission' => $i->commission, 'bonuses' => $i->bonuses, 'bonus_notes' => $i->bonus_notes,
            'commissions' => $i->commissions->map(fn (PayrollCommission $c) => [
                'id' => $c->id, 'service' => $c->service, 'service_label' => PayrollCommission::SERVICES[$c->service] ?? $c->service, 'description' => $c->description,
                'paid_on' => $c->paid_on->toDateString(), 'base' => $c->base, 'rate' => $c->rate, 'amount' => $c->amount, 'invoice_id' => $c->invoice_id,
            ])->values(),
            'deductions' => $i->deductions, 'deduction_notes' => $i->deduction_notes,
            'earnings' => $i->earnings(), 'net' => $i->net, 'notes' => $i->notes,
            'attendance_days' => $i->attendance_days, 'attendance_hours' => $i->attendance_hours, 'payment_method' => $i->payment_method,
            'paid_at' => $i->paid_at?->toDateString(), 'payout' => $i->payout ? ['number' => $i->payout->number, 'paid_on' => $i->payout->paid_on->toDateString(), 'status' => $i->payout->status] : null,
        ];
    }
}
