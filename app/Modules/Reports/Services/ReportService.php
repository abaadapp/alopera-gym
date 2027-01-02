<?php

namespace App\Modules\Reports\Services;

use App\Core\Auth\PermissionRegistry;
use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\TenantContext;
use App\Models\Branch;
use App\Modules\Accounting\Services\FinanceReports;
use App\Modules\Finance\Models\CreditNote;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Gym\Models\Booking;
use App\Modules\Gym\Models\CheckIn;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipEvent;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\Sale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * All dashboard and report figures. Every query runs through tenant-scoped
 * models, so a report can only ever count the current club's rows.
 */
final class ReportService
{
    /**
     * The members with an active membership or a paid training package, which counts as one (owner's decision,
     * 2027-01-02), each once; a package is of the branch it was sold in, its invoice's.
     */
    private function activeMembers(?int $branch): int
    {
        $context = app(BranchContext::class);

        return $context->narrow(Membership::where('status', Membership::ACTIVE), $branch)->select('member_id')
            ->union(PtSubscription::countsAsMembership()->when($branch, fn ($q) => $q->whereHas('invoice', fn ($i) => $context->narrow($i, $branch)))->select('member_id'))
            ->get()->count();
    }

    /** @return array<string, mixed> */
    /**
     * The dashboard's figures, for one branch when $branch is given (see BranchContext::narrow()).
     */
    public function dashboard(?int $branch = null): array
    {
        $b = fn ($query, string $column = 'branch_id') => app(BranchContext::class)->narrow($query, $branch, $column);
        $today = CarbonImmutable::today();
        $monthStart = $today->startOfMonth();

        $active = $this->activeMembers($branch);
        $frozen = $b(Membership::where('status', Membership::FROZEN))->distinct('member_id')->count('member_id');
        $expiringSoon = $b(Membership::with('member:id,full_name,phone,member_no'))
            ->expiringWithin(7, $today)
            ->orderBy('ends_on')
            ->limit(10)
            ->get()
            ->map(fn (Membership $m) => [
                'id' => $m->id,
                'member_id' => $m->member_id,
                'member' => $m->member?->full_name,
                'phone' => $m->member?->phone,
                'plan' => $m->plan_snapshot['name'] ?? '',
                'ends_on' => $m->ends_on->toDateString(),
                'days_left' => $m->daysRemaining($today),
            ]);

        $expired = $b(Member::query())->whereHas('memberships', fn ($q) => $q->where('status', Membership::EXPIRED))
            ->whereDoesntHave('memberships', fn ($q) => $q->whereIn('status', [Membership::ACTIVE, Membership::FROZEN, Membership::SCHEDULED]))
            ->whereDoesntHave('ptSubscriptions', fn ($q) => $q->countsAsMembership())
            ->count();

        $todaySessions = $b(ClassSession::with(['program:id,name,color', 'trainer:id,name']))
            ->whereDate('starts_at', $today)
            ->where('status', '!=', ClassSession::CANCELLED)
            ->orderBy('starts_at')
            ->get()
            ->map(fn (ClassSession $s) => [
                'id' => $s->id,
                'program' => $s->program?->name,
                'color' => $s->program?->color,
                'trainer' => $s->trainer?->name,
                'time' => $s->starts_at->format('H:i'),
                'booked' => $s->booked_count,
                'capacity' => $s->capacity,
            ]);

        return [
            'kpis' => [
                'active_members' => $active,
                'frozen_members' => $frozen,
                'expired_members' => $expired,
                'expiring_7_days' => $b(Membership::expiringWithin(7, $today))->count(),
                'new_members_month' => $b(Member::where('joined_on', '>=', $monthStart))->count(),
                'renewals_month' => $b(Membership::query())->where('kind', Membership::KIND_RENEWAL)->whereNotNull('activated_at')->where('activated_at', '>=', $monthStart)->count(),
                'cancellations_month' => $b(Membership::query())->where('status', Membership::CANCELLED)->where('cancelled_at', '>=', $monthStart)->where(fn ($q) => $q->whereNull('cancel_reason')->orWhereNotIn('cancel_reason', ['upgraded', 'invoice_voided']))->count(),
                'revenue_month' => $this->netCollected($monthStart, $today->endOfDay(), $branch),
                'revenue_today' => $this->netCollected($today, $today->endOfDay(), $branch),
                'outstanding' => (string) $b(Invoice::open())->sum(DB::raw('total - credited_total - paid_total')),
                'overdue_invoices' => $b(Invoice::overdue())->count(),
                'pending_transfers' => $b(Payment::where('status', Payment::PENDING))->count(),
                'checkins_today' => $b(CheckIn::where('result', 'allowed'))->where('checked_in_at', '>=', $today)->count(),
                'low_stock' => PermissionRegistry::moduleEnabled('sales') ? Product::where('is_active', true)->lowStock()->count() : 0,
            ],
            'expiring' => $expiringSoon,
            'today_sessions' => $todaySessions,
            'revenue_trend' => $this->dailyRevenue($today->subDays(29), $today, $branch),
        ];
    }

    /** Net money collected in a period (payments less refunds), for one branch when given. */
    public function collected(CarbonImmutable $from, CarbonImmutable $to, ?int $branch = null): string
    {
        return $this->netCollected($from, $to, $branch);
    }

    private function netCollected(CarbonImmutable $from, CarbonImmutable $to, ?int $branch = null): string
    {
        $row = app(BranchContext::class)->narrow(Payment::completed()->bookedBetween($from, $to), $branch)
            ->selectRaw("coalesce(sum(case when kind = 'refund' then -amount else amount end), 0) as net")
            ->first();

        return number_format((float) $row->net, 3, '.', '');
    }

    /** @return list<array{date: string, amount: float}> */
    public function dailyRevenue(CarbonImmutable $from, CarbonImmutable $to, ?int $branch = null): array
    {
        $rows = app(BranchContext::class)->narrow(Payment::completed()->bookedBetween($from->startOfDay(), $to->endOfDay()), $branch)
            ->selectRaw('date('.Payment::BOOKED_AT.") as d, sum(case when kind = 'refund' then -amount else amount end) as net")
            ->groupBy('d')->pluck('net', 'd');

        $out = [];
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $out[] = ['date' => $d->toDateString(), 'amount' => round((float) ($rows[$d->toDateString()] ?? 0), 3)];
        }

        return $out;
    }

    /**
     * Full report for a period, each headline figure compared with another period:
     * by default the same number of days just before it.
     *
     * @return array<string, mixed>
     */
    public function period(CarbonImmutable $from, CarbonImmutable $to, bool $financial = true, ?CarbonImmutable $prevFrom = null, ?CarbonImmutable $prevTo = null, ?int $branch = null): array
    {
        if ($prevFrom === null || $prevTo === null) {
            $days = (int) $from->diffInDays($to) + 1;
            $prevTo = $from->subDay();
            $prevFrom = $prevTo->subDays($days - 1);
        }

        $current = $this->headline($from, $to, $financial, $branch);
        $previous = $this->headline($prevFrom, $prevTo, $financial, $branch);

        $comparison = [];
        foreach ($current as $key => $value) {
            $prev = (float) ($previous[$key] ?? 0);
            $comparison[$key] = [
                'current' => $value,
                'previous' => $previous[$key] ?? 0,
                'change' => $prev == 0.0 ? null : round(((float) $value - $prev) / abs($prev) * 100, 1),
            ];
        }

        return [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'previous_from' => $prevFrom->toDateString(), 'previous_to' => $prevTo->toDateString()],
            'comparison' => $comparison,
            'plans' => $this->byPlan($from, $to, $financial, $branch),
            'programs' => $this->byProgram($from, $to, $branch),
            'trainers' => $this->byTrainer($from, $to, $branch),
            'revenue_by_method' => $financial ? $this->revenueBy('method', $from, $to, $branch) : [],
            'revenue_by_type' => $financial ? $this->revenueByType($from, $to, $branch) : [],
            'expenses_by_category' => $financial ? $this->expensesByCategory($from, $to, $branch) : [],
            'products' => $financial && PermissionRegistry::moduleEnabled('sales') ? $this->productSales($from, $to, $branch) : [],
            'trend' => $financial ? $this->dailyRevenue($from, $to, $branch) : [],
        ];
    }

    /**
     * A query narrowed to one branch (its records, and for the main branch those without one); unchanged for the
     * whole club. See BranchContext::narrow().
     *
     * @template T
     *
     * @param  T  $query
     * @return T
     */
    private function in($query, ?int $branch, string $column = 'branch_id')
    {
        return app(BranchContext::class)->narrow($query, $branch, $column);
    }

    /** @return array<string, int|float|string> */
    private function headline(CarbonImmutable $from, CarbonImmutable $to, bool $financial, ?int $branch = null): array
    {
        $end = $to->endOfDay();
        $events = MembershipEvent::whereBetween('created_at', [$from, $end])
            ->when($branch, fn ($q) => $q->whereIn('membership_id', $this->in(Membership::query(), $branch)->select('id')))
            ->selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type');

        $activated = $this->in(Membership::whereBetween('activated_at', [$from, $end]), $branch)
            ->selectRaw('kind, count(*) as how_many')->groupBy('kind')->pluck('how_many', 'kind');

        $sessions = $this->in(ClassSession::whereBetween('starts_at', [$from, $end])->where('status', '!=', ClassSession::CANCELLED), $branch);
        $sessionCount = (clone $sessions)->count();
        $capacity = (int) (clone $sessions)->sum('capacity');
        $bookings = Booking::whereHas('session', fn ($q) => $this->in($q->whereBetween('starts_at', [$from, $end]), $branch))
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $attended = (int) ($bookings[Booking::ATTENDED] ?? 0);
        $noShow = (int) ($bookings[Booking::NO_SHOW] ?? 0);
        $live = $attended + $noShow + (int) ($bookings[Booking::BOOKED] ?? 0);

        $row = [
            'new_memberships' => (int) ($activated[Membership::KIND_NEW] ?? 0),
            'renewals' => (int) ($activated[Membership::KIND_RENEWAL] ?? 0),
            'upgrades' => (int) ($activated[Membership::KIND_UPGRADE] ?? 0),
            'cancellations' => (int) ($events['cancelled'] ?? 0),
            'freezes' => (int) ($events['frozen'] ?? 0),
            'expirations' => (int) ($events['expired'] ?? 0),
            'new_members' => $this->in(Member::whereBetween('joined_on', [$from, $to]), $branch)->count(),
            'checkins' => $this->in(CheckIn::where('result', 'allowed')->whereBetween('checked_in_at', [$from, $end]), $branch)->count(),
            'sessions' => $sessionCount,
            'bookings' => $live,
            'attendance_rate' => ($attended + $noShow) > 0 ? round($attended / ($attended + $noShow) * 100, 1) : 0,
            'occupancy_rate' => $capacity > 0 ? round($live / $capacity * 100, 1) : 0,
        ];

        if ($financial) {
            $revenue = (float) $this->netCollected($from, $end, $branch);
            // The period's result is the books' (the income statement): what was earned less every expense — salaries
            // and supplier purchases with the rest — not the money collected less the expenses register.
            $statement = app(FinanceReports::class)->incomeStatement($from->toDateString(), $to->toDateString(), $branch);
            // net of credit notes: what the invoices are worth after partial refunds and reductions
            $issued = (float) $this->in(Invoice::whereBetween('issue_date', [$from, $to])->where('status', '!=', Invoice::VOID), $branch)->sum(DB::raw('total - credited_total'));
            // «نسبة التحصيل حتى اليوم»: what the period's invoices have been paid until today (a later payment raises an
            // old period's rate; it says so), each invoice at most its worth (a credit note without a refund leaves more
            // paid than the invoice is now worth: never above 100%).
            $collectedOnIssued = (float) $this->in(Invoice::whereBetween('issue_date', [$from, $to])->where('status', '!=', Invoice::VOID), $branch)->sum(DB::raw('least(paid_total, total - credited_total)'));

            $row += [
                'revenue' => round($revenue, 3),
                'earned' => round((float) $statement['total_revenue'], 3),
                'expenses' => round((float) $statement['total_expenses'], 3),
                'net' => round((float) $statement['net'], 3),
                'invoiced' => round($issued, 3),
                'collection_rate' => $issued > 0 ? round($collectedOnIssued / $issued * 100, 1) : 0,
                'refunds' => round((float) $this->in(Payment::completed()->where('kind', Payment::KIND_REFUND)->bookedBetween($from, $end), $branch)->sum('amount'), 3),
                'credit_notes' => round((float) $this->in(CreditNote::whereBetween('created_at', [$from, $end]), $branch)->sum('amount'), 3),
                // What the completed sales came to, as تقرير المبيعات counts them: after the discount on the whole sale
                // (the lines' amounts are before it).
                'product_sales' => PermissionRegistry::moduleEnabled('sales')
                    ? round((float) $this->in(Sale::where('status', Sale::COMPLETED)->whereRaw(Sale::COMPLETED_AT.' between ? and ?', [$from, $end]), $branch)->sum('total'), 3)
                    : 0,
            ];
        }

        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function byPlan(CarbonImmutable $from, CarbonImmutable $to, bool $financial, ?int $branch = null): array
    {
        return $this->in(Membership::whereBetween('activated_at', [$from, $to->endOfDay()]), $branch)
            ->selectRaw("membership_plan_id, plan_snapshot->>'name' as name, count(*) as sold, sum(case when kind = 'renewal' then 1 else 0 end) as renewals, sum(total) as revenue")
            ->groupBy('membership_plan_id', DB::raw("plan_snapshot->>'name'"))
            ->orderByDesc('sold')
            ->get()
            ->map(fn ($r) => [
                'plan' => $r->name,
                'sold' => (int) $r->sold,
                'renewals' => (int) $r->renewals,
                'revenue' => $financial ? round((float) $r->revenue, 3) : null,
            ])->all();
    }

    /** Programs ranked by demand. @return list<array<string, mixed>> */
    public function byProgram(CarbonImmutable $from, CarbonImmutable $to, ?int $branch = null): array
    {
        return $this->in(DB::table('gym_class_sessions as s'), $branch, 's.branch_id')
            ->join('gym_programs as p', 'p.id', '=', 's.program_id')
            ->leftJoin('gym_bookings as b', function ($j) {
                $j->on('b.class_session_id', '=', 's.id')->where('b.status', '!=', Booking::CANCELLED);
            })
            ->where('s.tenant_id', app(TenantContext::class)->require()->id)
            ->whereBetween('s.starts_at', [$from, $to->endOfDay()])
            ->where('s.status', '!=', ClassSession::CANCELLED)
            ->groupBy('p.id', 'p.name', 'p.color')
            ->selectRaw("p.name, p.color, count(distinct s.id) as sessions, count(b.id) as bookings,
                sum(case when b.status = 'attended' then 1 else 0 end) as attended,
                sum(case when b.status = 'no_show' then 1 else 0 end) as no_show")
            ->orderByDesc('bookings')
            ->get()
            ->map(fn ($r) => [
                'program' => $r->name,
                'color' => $r->color,
                'sessions' => (int) $r->sessions,
                'bookings' => (int) $r->bookings,
                'attended' => (int) $r->attended,
                'no_show' => (int) $r->no_show,
                'attendance_rate' => ($r->attended + $r->no_show) > 0 ? round($r->attended / ($r->attended + $r->no_show) * 100, 1) : 0,
                'avg_per_session' => $r->sessions > 0 ? round($r->bookings / $r->sessions, 1) : 0,
            ])->all();
    }

    /**
     * Each trainer's classes (sessions, bookings, attended, no-shows) and completed personal-training sessions in the
     * period, with the team's totals compared with the earlier period.
     *
     * @return array{rows: list<array<string, mixed>>, comparison: array<string, array{current: int|float, previous: int|float, change: float|null}>}
     */
    public function trainers(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $prevFrom, CarbonImmutable $prevTo, ?int $branch = null): array
    {
        $rows = $this->trainerRows($from, $to, $branch);
        $totals = fn (array $rows) => [
            'trainers' => count(array_filter($rows, fn ($r) => $r['sessions'] > 0 || $r['pt_completed'] > 0)),
            'sessions' => array_sum(array_column($rows, 'sessions')),
            'bookings' => array_sum(array_column($rows, 'bookings')),
            'attendance_rate' => ($a = array_sum(array_column($rows, 'attended'))) + ($n = array_sum(array_column($rows, 'no_show'))) > 0 ? round($a / ($a + $n) * 100, 1) : 0,
            'pt_completed' => array_sum(array_column($rows, 'pt_completed')),
        ];

        return ['rows' => $rows, 'comparison' => $this->compare($totals($rows), $totals($this->trainerRows($prevFrom, $prevTo, $branch)))];
    }

    /** @return list<array<string, mixed>> */
    private function trainerRows(CarbonImmutable $from, CarbonImmutable $to, ?int $branch = null): array
    {
        $classes = $this->in(DB::table('gym_class_sessions as s'), $branch, 's.branch_id')
            ->leftJoin('gym_bookings as b', function ($j) {
                $j->on('b.class_session_id', '=', 's.id')->where('b.status', '!=', Booking::CANCELLED);
            })
            ->where('s.tenant_id', app(TenantContext::class)->require()->id)
            ->whereNotNull('s.trainer_id')
            ->whereBetween('s.starts_at', [$from, $to->endOfDay()])
            ->where('s.status', '!=', ClassSession::CANCELLED)
            ->groupBy('s.trainer_id')
            ->selectRaw("s.trainer_id, count(distinct s.id) as sessions, count(b.id) as bookings,
                sum(case when b.status = 'attended' then 1 else 0 end) as attended,
                sum(case when b.status = 'no_show' then 1 else 0 end) as no_show")
            ->get()->keyBy('trainer_id');
        $pt = $this->in(PtSession::where('status', PtSession::COMPLETED)->whereBetween('starts_at', [$from, $to->endOfDay()]), $branch)
            ->selectRaw('trainer_id, count(*) as total')->groupBy('trainer_id')->pluck('total', 'trainer_id');
        $names = Trainer::whereIn('id', $classes->keys()->merge($pt->keys())->unique())->pluck('name', 'id');

        return $names->map(function (string $name, int $id) use ($classes, $pt) {
            $c = $classes->get($id);
            $attended = (int) ($c->attended ?? 0);
            $noShow = (int) ($c->no_show ?? 0);

            return [
                'id' => $id, 'trainer' => $name, 'sessions' => (int) ($c->sessions ?? 0), 'bookings' => (int) ($c->bookings ?? 0),
                'attended' => $attended, 'no_show' => $noShow, 'attendance_rate' => $attended + $noShow > 0 ? round($attended / ($attended + $noShow) * 100, 1) : 0,
                'pt_completed' => (int) ($pt[$id] ?? 0),
            ];
        })->sortByDesc(fn ($r) => [$r['bookings'], $r['pt_completed']])->values()->all();
    }

    /**
     * Each branch's period figures with their change against the earlier period, and its active members now. Records
     * without a branch count as the main branch's (BranchContext::narrow), so the branches add up to the club.
     *
     * @return list<array<string, mixed>>
     */
    public function branches(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $prevFrom, CarbonImmutable $prevTo, bool $financial): array
    {
        $context = app(BranchContext::class);
        $figures = function (int $branch, CarbonImmutable $from, CarbonImmutable $to) use ($context, $financial): array {
            $end = $to->endOfDay();
            $in = fn ($query) => $context->narrow($query, $branch);
            $row = [
                'new_members' => $in(Member::whereBetween('joined_on', [$from, $to]))->count(),
                'memberships_sold' => $in(Membership::whereBetween('activated_at', [$from, $end]))->count(),
                'checkins' => $in(CheckIn::where('result', 'allowed')->whereBetween('checked_in_at', [$from, $end]))->count(),
                'sessions' => $in(ClassSession::whereBetween('starts_at', [$from, $end])->where('status', '!=', ClassSession::CANCELLED))->count(),
            ];
            if ($financial) {
                $row['revenue'] = (float) $this->netCollected($from, $end, $branch);
                $row['expenses'] = round((float) $in(Expense::whereBetween('expense_date', [$from, $to]))->sum('amount'), 3);
            }

            return $row;
        };

        return Branch::orderByDesc('is_main')->orderBy('name')->get()->map(fn (Branch $b) => [
            'id' => $b->id,
            'name' => $b->name,
            'is_main' => $b->is_main,
            'is_active' => $b->is_active,
            'active_members' => $this->activeMembers($b->id),
            'comparison' => $this->compare($figures($b->id, $from, $to), $figures($b->id, $prevFrom, $prevTo)),
        ])->all();
    }

    /**
     * @param  array<string, int|float>  $current
     * @param  array<string, int|float>  $previous
     * @return array<string, array{current: int|float, previous: int|float, change: float|null}>
     */
    private function compare(array $current, array $previous): array
    {
        $out = [];
        foreach ($current as $key => $value) {
            $prev = (float) ($previous[$key] ?? 0);
            $out[$key] = ['current' => $value, 'previous' => $previous[$key] ?? 0, 'change' => $prev == 0.0 ? null : round(((float) $value - $prev) / abs($prev) * 100, 1)];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function byTrainer(CarbonImmutable $from, CarbonImmutable $to, ?int $branch = null): array
    {
        return $this->in(DB::table('gym_class_sessions as s'), $branch, 's.branch_id')
            ->join('gym_trainers as t', 't.id', '=', 's.trainer_id')
            ->leftJoin('gym_bookings as b', function ($j) {
                $j->on('b.class_session_id', '=', 's.id')->where('b.status', '!=', Booking::CANCELLED);
            })
            ->where('s.tenant_id', app(TenantContext::class)->require()->id)
            ->whereBetween('s.starts_at', [$from, $to->endOfDay()])
            ->where('s.status', '!=', ClassSession::CANCELLED)
            ->groupBy('t.id', 't.name')
            ->selectRaw("t.name, count(distinct s.id) as sessions, count(b.id) as bookings, sum(case when b.status = 'attended' then 1 else 0 end) as attended")
            ->orderByDesc('bookings')
            ->get()
            ->map(fn ($r) => ['trainer' => $r->name, 'sessions' => (int) $r->sessions, 'bookings' => (int) $r->bookings, 'attended' => (int) $r->attended])
            ->all();
    }

    /** @return list<array{key: string, amount: float}> */
    private function revenueBy(string $column, CarbonImmutable $from, CarbonImmutable $to, ?int $branch = null): array
    {
        return $this->in(Payment::completed()->bookedBetween($from, $to->endOfDay()), $branch)
            ->selectRaw("$column as k, sum(case when kind = 'refund' then -amount else amount end) as net")
            ->groupBy('k')->orderByDesc('net')->get()
            ->map(fn ($r) => ['key' => (string) $r->k, 'amount' => round((float) $r->net, 3)])->all();
    }

    /** @return list<array{key: string, amount: float}> */
    private function revenueByType(CarbonImmutable $from, CarbonImmutable $to, ?int $branch = null): array
    {
        return $this->in(Payment::completed()->bookedBetween($from, $to->endOfDay()), $branch, 'payments.branch_id')
            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->selectRaw("invoices.type as k, sum(case when payments.kind = 'refund' then -payments.amount else payments.amount end) as net")
            ->groupBy('invoices.type')->orderByDesc('net')->get()
            ->map(fn ($r) => ['key' => (string) $r->k, 'amount' => round((float) $r->net, 3)])->all();
    }

    /** @return list<array{key: string, amount: float}> */
    private function expensesByCategory(CarbonImmutable $from, CarbonImmutable $to, ?int $branch = null): array
    {
        return $this->in(Expense::whereBetween('expense_date', [$from, $to]), $branch, 'expenses.branch_id')
            ->leftJoin('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
            ->selectRaw("coalesce(expense_categories.name, 'غير مصنف') as k, sum(expenses.amount) as total")
            ->groupBy('k')->orderByDesc('total')->get()
            ->map(fn ($r) => ['key' => (string) $r->k, 'amount' => round((float) $r->total, 3)])->all();
    }

    /** @return list<array<string, mixed>> */
    private function productSales(CarbonImmutable $from, CarbonImmutable $to, ?int $branch = null): array
    {
        // After the discount on the whole sale, so the products add up to what the sales came to.
        $sales = $this->in(Sale::where('status', Sale::COMPLETED)->whereRaw(Sale::COMPLETED_AT.' between ? and ?', [$from, $to->endOfDay()]), $branch);

        return DB::query()->fromSub(Sale::netLines($sales), 'l')
            ->selectRaw('product_id, name, sum(quantity) as qty, sum(net_total) as revenue, sum(quantity * unit_cost + addons_cost) as cost')
            ->groupBy('product_id', 'name')->orderByDesc('revenue')->limit(20)->get()
            ->map(fn ($r) => [
                'product' => $r->name,
                'quantity' => round((float) $r->qty, 3),
                'revenue' => round((float) $r->revenue, 3),
                'profit' => round((float) $r->revenue - (float) $r->cost, 3),
            ])->all();
    }
}
