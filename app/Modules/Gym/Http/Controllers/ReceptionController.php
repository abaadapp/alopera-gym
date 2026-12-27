<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Tenancy\BranchContext;
use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\Payment;
use App\Modules\Gym\Http\GymPresenter;
use App\Modules\Gym\Models\CheckIn;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Payments\Services\OnlinePaymentService;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Simplified front-desk screen (spec 1.10): search, register/renew, invoice,
 * booking, status check and WhatsApp — on one page.
 */
class ReceptionController extends Controller
{
    public function index(): Response
    {
        $pending = BranchContext::scope(Membership::with(['member:id,full_name', 'invoice:id,number,total,paid_total']))->where('status', Membership::PENDING)->latest('id')->limit(10)->get();
        $waiting = Payment::pendingTransfers($pending->pluck('invoice_id'));

        return Inertia::render('Gym/Reception', [
            // A payment link can be offered only while online payment works (MembershipCheckouts).
            'onlinePayments' => app(OnlinePaymentService::class)->available(),
            // The branch this desk works in (a user tied to a branch: theirs; else the one shown in the top bar).
            'todaySessions' => BranchContext::scope(ClassSession::with(['program:id,name,color', 'trainer:id,name']))
                ->whereDate('starts_at', today())->where('status', '!=', ClassSession::CANCELLED)
                ->orderBy('starts_at')->get()->map(fn ($s) => GymPresenter::session($s)),
            'recentCheckins' => BranchContext::scope(CheckIn::with('member:id,full_name,member_no'))->orderByDesc('checked_in_at')->orderByDesc('id')->limit(12)->get()
                ->map(fn (CheckIn $c) => ['id' => $c->id, 'member' => $c->member?->full_name, 'member_id' => $c->member_id, 'result' => $c->result, 'reason' => $c->reason, 'at' => $c->checked_in_at->format('H:i')]),
            'expiringToday' => BranchContext::scope(Membership::with('member:id,full_name,phone'))->where('status', Membership::ACTIVE)->whereDate('ends_on', '<=', today()->addDays(3))
                ->orderBy('ends_on')->limit(10)->get()->map(fn ($m) => ['member_id' => $m->member_id, 'member' => $m->member?->full_name, 'ends_on' => $m->ends_on->toDateString(), 'plan' => $m->plan_snapshot['name'] ?? '']),
            // With a bank transfer still waiting for approval on the invoice: the payment dialog warns before cash is taken.
            'pendingPayments' => $pending->map(fn ($m) => ['member_id' => $m->member_id, 'member' => $m->member?->full_name, 'invoice_id' => $m->invoice_id, 'number' => $m->invoice?->number, 'balance' => $m->invoice?->balance(),
                'pending_transfer' => $waiting[$m->invoice_id] ?? null]),
            // Sign-ups from the website (or the WhatsApp assistant's link) that chose to pay here, of the last 30 days, not
            // sold anything yet (WEB-01): the note the sign-up wrote for the desk (no staff author, a follow-up day) marks them.
            'websiteSignups' => BranchContext::scope(Member::query())->whereIn('source', ['website', 'whatsapp'])
                ->where('created_at', '>=', now()->subDays(30))->doesntHave('memberships')->doesntHave('ptSubscriptions')
                ->whereHas('notesLog', fn ($q) => $q->where('channel', 'note')->whereNull('user_id')->whereNotNull('follow_up_on'))
                ->latest('id')->limit(10)->get(['id', 'full_name', 'phone', 'created_at'])
                ->map(fn (Member $m) => ['member_id' => $m->id, 'member' => $m->full_name, 'phone' => $m->phone, 'at' => $m->created_at->toDateString()]),
            'plans' => MembershipPlan::active()->orderBy('sort')->get()->map(fn ($p) => GymPresenter::plan($p)),
            // Sold from the same window, with who follows them: for whoever sells packages.
            'ptPackages' => GymPresenter::salePackages(auth()->user()),
            'trainers' => auth()->user()?->can('pt.sell') ? Trainer::where('is_active', true)->orderBy('sort')->orderBy('name')->get(['id', 'name', 'role']) : [],
            'stats' => [
                'checkins' => BranchContext::scope(CheckIn::query())->where('result', 'allowed')->where('checked_in_at', '>=', today())->count(),
                'denied' => BranchContext::scope(CheckIn::query())->where('result', 'denied')->where('checked_in_at', '>=', today())->count(),
                // What came in today is a takings figure: only for whoever sees the financial figures (reports.financial).
                'collected' => ! auth()->user()?->can('reports.financial') ? null : (float) Payment::completed()->where('kind', 'payment')->where('paid_at', '>=', today())->where('received_by', auth()->id())->sum('amount'),
            ],
        ]);
    }
}
