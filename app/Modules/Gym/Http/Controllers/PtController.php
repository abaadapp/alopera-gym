<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Support\SubmittedOnce;
use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\PaidSales;
use App\Modules\Gym\Services\PtService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Personal training: subscriptions and their sessions. */
class PtController extends Controller
{
    public function __construct(private readonly PtService $pt) {}

    public function index(Request $request): Response
    {
        $own = self::ownTrainerId($request->user());
        // The price a package was sold at: for whoever sells packages or sees the invoices, not for a view-only trainer.
        $prices = $request->user()->canAny(['pt.manage', 'pt.sell', 'invoices.view']);

        return Inertia::render('Gym/Pt/Index', [
            'subscriptions' => PtSubscription::with(['member:id,full_name,member_no', 'package:id,name,session_minutes,service', 'trainer:id,name'])
                ->when($own !== null, fn ($q) => $q->where('trainer_id', $own))
                ->when($request->string('status')->toString() ?: 'active', fn ($q, $s) => $s === 'all' ? $q : $q->where('status', $s))
                ->latest()->paginate(25)->withQueryString()
                ->through(fn (PtSubscription $s) => $s->only('id', 'status', 'sessions_total', 'sessions_used', 'trainer_id', 'invoice_id') + [
                    'price' => $prices ? $s->price : null,
                    'member' => $s->member?->only('id', 'full_name', 'member_no'), 'package' => $s->package?->name, 'trainer' => $s->trainer?->name,
                    'expires_on' => $s->expires_on?->toDateString(), 'remaining' => $s->sessionsRemaining(), 'service' => $s->package?->service ?? 'training',
                ]),
            'upcoming' => BranchContext::scope(PtSession::with(['member:id,full_name', 'trainer:id,name']))->where('status', PtSession::SCHEDULED)
                ->when($own !== null, fn ($q) => $q->where('trainer_id', $own))
                ->where('starts_at', '>=', now()->startOfDay())->orderBy('starts_at')->limit(50)->get()
                ->map(fn (PtSession $s) => ['id' => $s->id, 'member' => $s->member?->full_name, 'trainer' => $s->trainer?->name, 'starts_at' => $s->starts_at->format('Y-m-d H:i'), 'ends_at' => $s->ends_at->format('H:i'), 'status' => $s->status, 'started' => $s->starts_at->lte(now())]),
            'trainers' => Trainer::where('is_active', true)->orderBy('sort')->orderBy('name')->get(['id', 'name', 'role']),
            'filters' => $request->only('status'),
        ]);
    }

    /**
     * A view-only holder (pt.view without scheduling or managing) linked to a trainer's record sees that trainer's
     * subscriptions and sessions only; a trainer-role account not linked to a record sees none (0 matches nothing).
     * Any other view-only holder sees the club's. Null: no narrowing.
     */
    public static function ownTrainerId(User $user): ?int
    {
        if ($user->can('pt.schedule')) {
            return null;
        }

        return $user->trainer?->id ?? ($user->isTrainer() ? 0 : null);
    }

    public function store(Request $request, Member $member): RedirectResponse
    {
        $data = $request->validate([
            'pt_package_id' => ['required', TenantRule::exists('gym_pt_packages')],
            'trainer_id' => ['nullable', TenantRule::exists('gym_trainers')],
            // Sold only paid (owner's decision, 2026-11-25): the package and its whole payment are one step.
            'payment_method' => ['required', 'in:'.implode(',', PaidSales::METHODS)],
            'payment_reference' => ['nullable', 'string', 'max:120'],
            'client_key' => SubmittedOnce::RULE,
        ], ['payment_method.required' => 'اختاري طريقة الدفع.']);
        $package = PtPackage::findOrFail($data['pt_package_id']);
        // One form, one sale: paid on the spot, a double click must not sell (and charge) twice.
        $invoiceId = SubmittedOnce::run($data['client_key'] ?? null, 'pt-sale:'.$member->id, fn () => app(PaidSales::class)->pt($member, $package,
            isset($data['trainer_id']) ? Trainer::find($data['trainer_id']) : null, ['method' => $data['payment_method'], 'reference' => $data['payment_reference'] ?? null])->invoice_id);

        return redirect()->route('club.invoices.show', $invoiceId)->with('success', $package->serviceKind() === 'nutrition' ? 'تم بيع باقة التغذية ودفعها وتفعيلها.' : 'تم بيع التدريب الشخصي ودفعه وتفعيله.');
    }

    public function schedule(Request $request, PtSubscription $subscription): RedirectResponse
    {
        $data = $request->validate([
            'starts_at' => ['required', 'date'],
            'trainer_id' => ['nullable', TenantRule::exists('gym_trainers')],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $this->pt->schedule($subscription, CarbonImmutable::parse($data['starts_at']), $data['trainer_id'] ?? null, $data['notes'] ?? null);

        return back()->with('success', 'تمت جدولة الجلسة.');
    }

    public function close(Request $request, PtSession $ptSession): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:completed,no_show,cancelled'],
            'notes' => ['nullable', 'string', 'max:500'],
            'reason' => ['nullable', 'string', 'max:255'], // why it is closed before its start time
        ]);

        $user = $request->user();
        // Whoever schedules sessions (pt.sessions, pt.manage) closes any; a trainer or a nutritionist only her own, as
        // done or missed. Cancelling gives the member's paid session back, so it is the desk's or a manager's (owner's
        // decision, 2026-12-09), even by a hand-made request.
        if (! $user->can('pt.schedule')) {
            abort_if($data['status'] === PtSession::CANCELLED, 403, 'إلغاء الجلسة من الاستقبال أو الإدارة.');
            abort_unless($user->trainer && $ptSession->trainer_id === $user->trainer->id, 403);
        }

        $this->pt->close($ptSession, $data['status'], $data['notes'] ?? null, $data['reason'] ?? null);

        return back()->with('success', 'تم تحديث الجلسة.');
    }
}
