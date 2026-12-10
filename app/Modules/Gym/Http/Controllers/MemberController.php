<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Audit\AuditLogger;
use App\Core\Export\ExcelLimit;
use App\Core\Export\TableExporter;
use App\Core\Support\Images\ImageRule;
use App\Core\Support\Images\ImageUpload;
use App\Core\Support\ImageStore;
use App\Core\Support\Money;
use App\Core\Support\Phone;
use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Gym\Http\GymPresenter;
use App\Modules\Gym\Models\AccessCredential;
use App\Modules\Gym\Models\Booking;
use App\Modules\Gym\Models\CheckIn;
use App\Modules\Gym\Models\Coupon;
use App\Modules\Gym\Models\GiftMembership;
use App\Modules\Gym\Models\LoyaltyEntry;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipCheckout;
use App\Modules\Gym\Models\MembershipEvent;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\MembershipRequest;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\LoyaltyService;
use App\Modules\Gym\Services\MemberService;
use App\Modules\Gym\Services\MembershipService;
use App\Modules\Gym\Services\TrainingAccess;
use App\Modules\Gym\Support\HealthQuestions;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Services\InvoiceMessage;
use App\Modules\Payments\Services\OnlinePaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class MemberController extends Controller
{
    public function __construct(private readonly MemberService $members) {}

    public function index(Request $request): Response
    {
        $money = GymPresenter::seesMembershipMoney($request->user());
        $members = $this->listed($request, ['currentMembership', 'upcomingMembership'])
            ->paginate(in_array($request->integer('per_page'), [25, 50, 100], true) ? $request->integer('per_page') : 25)->withQueryString()
            ->through(fn (Member $m) => GymPresenter::memberRow($m, $money));

        return Inertia::render('Gym/Members/Index', ['members' => $members, 'filters' => $request->only('q', 'membership', 'status', 'sort', 'dir', 'per_page')]);
    }

    /**
     * The members the list shows for these filters (search, membership, the member's status), in its order, in the
     * branch the user sees. The list pages it; the export takes every one of them, so the file holds what was asked for.
     *
     * @param  list<string>  $with
     */
    private function listed(Request $request, array $with): Builder
    {
        $status = $request->string('membership')->toString();

        return BranchContext::scope(Member::with($with))
            ->search($request->string('q')->toString())
            ->when($status === 'active', fn ($q) => $q->whereHas('memberships', fn ($m) => $m->where('status', Membership::ACTIVE)))
            ->when($status === 'frozen', fn ($q) => $q->whereHas('memberships', fn ($m) => $m->where('status', Membership::FROZEN)))
            ->when($status === 'expiring', fn ($q) => $q->whereHas('memberships', fn ($m) => $m->expiringWithin(7)))
            ->when($status === 'expired', fn ($q) => $q->whereDoesntHave('memberships', fn ($m) => $m->whereIn('status', [Membership::ACTIVE, Membership::FROZEN, Membership::SCHEDULED, Membership::PENDING])))
            ->when($status === 'new', fn ($q) => $q->whereNull('enrolled_at'))
            ->when($status === 'pending', fn ($q) => $q->whereHas('memberships', fn ($m) => $m->where('status', Membership::PENDING)))
            ->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            // The order the table asks for (its headings and «ترتيب»), newest first otherwise.
            ->tap(function ($q) use ($request) {
                $dir = $request->string('dir')->toString() === 'desc' ? 'desc' : 'asc';
                $ends = Membership::select('ends_on')->whereColumn('gym_memberships.member_id', 'gym_members.id')
                    ->whereIn('status', [Membership::ACTIVE, Membership::FROZEN, Membership::SCHEDULED, Membership::PENDING])->orderByDesc('ends_on')->limit(1);
                match ($request->string('sort')->toString()) {
                    'name' => $q->orderBy('full_name', $dir),
                    'joined' => $q->orderBy('joined_on', $dir)->orderBy('id', $dir),
                    // Members with no current membership have no end date: at the bottom either way (PostgreSQL puts
                    // them first when descending), the newest of them first.
                    'ends_on' => $q->orderByRaw('('.$ends->toSql().') '.$dir.' nulls last', $ends->getBindings())->orderByDesc('gym_members.id'),
                    default => $q->latest('id'),
                };
            });
    }

    /**
     * تفعيل المشترك: reception confirms the new member's face and fingerprint were taken on the door device, once.
     * A membership she bought waiting for her first day starts today (owner's rule, 2026-12-10); any other stays as it is.
     */
    public function enroll(Request $request, Member $member): RedirectResponse
    {
        $request->validate(['face' => ['accepted'], 'fingerprint' => ['accepted']], [
            'face.accepted' => 'أكّد أن بصمة الوجه سُجّلت على الجهاز.',
            'fingerprint.accepted' => 'أكّد أن بصمة الإصبع سُجّلت على الجهاز.',
        ]);
        if (! $member->hasPaidMembership()) {
            return back()->with('error', Member::NO_MEMBERSHIP_TO_ENROLL);
        }

        $done = DB::transaction(function () use ($request, $member) {
            $locked = Member::whereKey($member->id)->lockForUpdate()->firstOrFail();
            if ($locked->isEnrolled()) {
                return false;
            }
            $locked->forceFill(['enrolled_at' => now(), 'enrolled_by' => $request->user()->id])->save();
            // Her first day: what she bought waiting for it starts today (2026-12-10).
            app(MembershipService::class)->startWaitingFor($locked, CarbonImmutable::now(app(TenantContext::class)->get()?->timezone ?: config('app.timezone'))->startOfDay());

            return true;
        });

        return $done
            ? back()->with('success', 'تم تفعيل المشترك '.$member->full_name.'.')
            : back()->with('error', 'هذا المشترك مفعّل من قبل.');
    }

    /**
     * Quick lookup for reception, POS and pickers. `has_memberships`: whether she has had a membership (not counting
     * cancelled sales), so a sale to her is a renewal («اشتراك جديد» decides it as the member page does).
     */
    public function search(Request $request): JsonResponse
    {
        $money = GymPresenter::seesMembershipMoney($request->user());
        $results = Member::with(['currentMembership', 'upcomingMembership'])
            ->withExists(['memberships as has_memberships' => fn ($q) => $q->whereNot('status', Membership::CANCELLED)])
            ->search($request->string('q')->toString())->limit(10)->get()
            ->map(fn (Member $m) => GymPresenter::memberRow($m, $money) + ['has_memberships' => (bool) $m->has_memberships]);

        return response()->json($results);
    }

    public function create(): Response
    {
        return Inertia::render('Gym/Members/Form', ['member' => null, 'branches' => app(BranchContext::class)->choices(), 'healthQuestions' => HealthQuestions::forFrontend()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $data['branch_id'] = app(BranchContext::class)->assign($data['branch_id'] ?? null);
        $photo = ImageUpload::from($request, 'photo');
        // Answered by the staff on her behalf (owner's decision, 2026-12-10): required for a new member.
        $health = $data['health'];
        unset($data['photo'], $data['photo_preview'], $data['photo_direct'], $data['health']);

        // The photo is stored first: a refused photo registers nothing, and a failed registration leaves no file.
        $path = $photo ? ImageStore::store($photo, 'members') : null;
        try {
            $member = DB::transaction(function () use ($data, $path, $health) {
                $member = $this->members->create($data);
                if ($path) {
                    $member->forceFill(['photo_path' => $path])->save();
                }
                HealthQuestions::record($member, $health, 'reception');

                return $member;
            });
        } catch (Throwable $e) {
            ImageStore::delete($path);

            throw $e;
        }

        return redirect()->route('club.members.show', $member)->with('success', 'تم تسجيل المشترك '.$member->member_no.'.');
    }

    public function show(Request $request, Member $member, OnlinePaymentService $online): Response
    {
        $user = $request->user();
        $member->load(['branch:id,name', 'currentMembership']);

        $memberships = Membership::where('member_id', $member->id)->latest('id')->get();
        // The member's account is one across branches; a user tied to a branch sees another branch's invoices and
        // payments in it, without opening or collecting them (their pages answer 404 for that user).
        $branches = app(BranchContext::class);
        $invoices = $user->can('invoices.view')
            ? Invoice::where('billable_type', 'member')->where('billable_id', $member->id)->latest('id')->limit(50)->get()
            : collect();
        // A bank transfer still waiting for approval, by invoice: the payment dialog warns before cash or a card is taken.
        $waiting = Payment::pendingTransfers($invoices->pluck('id'));
        $invoices = $invoices->map(fn (Invoice $i) => $i->only('id', 'number', 'type', 'status', 'total', 'paid_total', 'issue_date') + [
            'balance' => $i->balance(), 'issue_date' => $i->issue_date->toDateString(), 'reachable' => $branches->allows($user, $i->owningBranchId()),
            'pending_transfer' => $waiting[$i->id] ?? null,
        ])->all();
        $payments = $user->can('invoices.view')
            ? Payment::where('payer_type', 'member')->where('payer_id', $member->id)->latest('id')->limit(50)->get()
                ->map(fn (Payment $p) => $p->only('id', 'receipt_number', 'kind', 'method', 'status', 'amount', 'reference') + ['paid_at' => $p->paid_at?->format('Y-m-d H:i'), 'invoice_id' => $p->invoice_id, 'reachable' => $branches->allows($user, $p->owningBranchId())])
            : [];

        // What she paid and owes: for whoever sells memberships or sees the invoices, not a view-only trainer (CLS-03).
        // The balance goes with the invoices, as «الرصيد المستحق» shows it.
        $money = GymPresenter::seesMembershipMoney($user);

        // A membership she was sent to pay from afar, not paid yet: not a sale (nothing is owed), just the link to send.
        $link = $money ? MembershipCheckout::with(['plan:id,name', 'invoice'])->where('member_id', $member->id)->where('status', MembershipCheckout::OPEN)->latest('id')->first() : null;

        // Subscription operations (2026-12-10): which memberships she has used (no new start date for those), the plans
        // above each one, and the requests still open on her memberships.
        $used = CheckIn::whereIn('membership_id', $memberships->pluck('id'))->where('result', 'allowed')->distinct()->pluck('membership_id')->all();
        $activePlans = MembershipPlan::active()->get(['id', 'price']);
        $gifts = GiftMembership::whereIn('membership_id', $memberships->pluck('id'))->pluck('price', 'membership_id');
        $higher = fn (Membership $m) => $activePlans->filter(fn ($p) => Money::cmp($p->price, $gifts[$m->id] ?? $m->price) > 0)->pluck('id')->values();
        $live = fn (Membership $m) => in_array($m->status, [Membership::ACTIVE, Membership::SCHEDULED], true) && ! $m->freezes->contains(fn ($f) => $f->ended_on === null);

        return Inertia::render('Gym/Members/Show', [
            'seesMoney' => $money,
            'membershipRequests' => MembershipRequest::with(['member:id,full_name,member_no', 'membership:id,plan_snapshot', 'requester:id,name', 'requester.employee:id,user_id,name', 'decider:id,name', 'decider.employee:id,user_id,name'])
                ->where('member_id', $member->id)->whereIn('status', [MembershipRequest::PENDING, MembershipRequest::APPROVED])->oldest()->get()
                ->map(fn (MembershipRequest $r) => MembershipRequestController::row($r, $user, $money))->values(),
            'paymentLink' => $link && $link->invoice ? [
                'id' => $link->id,
                'channel' => $link->channel,
                'plan' => $link->plan?->name,
                'amount' => $link->invoice->total,
                'url' => $link->token ? route('site.checkout.show', ['club' => app(TenantContext::class)->require()->slug, 'token' => $link->token]) : null,
                'created_at' => $link->created_at->format('Y-m-d H:i'),
            ] : null,
            'member' => GymPresenter::memberRow($member, $money) + $member->only(
                'gender', 'national_id', 'nationality', 'address', 'emergency_contact_name', 'emergency_contact_phone',
                'goals', 'source', 'notes', 'whatsapp_opt_in', 'marketing_opt_in', 'message_language', 'phone_alt', 'branch_id'
            ) + [
                'date_of_birth' => $member->date_of_birth?->toDateString(),
                'health_notes' => $member->health_notes,
                // Her health answers, to whom her health notes are shown (this page: members.view).
                'health' => HealthQuestions::present($member),
                'photo_download_url' => $member->photo_path ? route('club.members.photo', $member) : null,
                'photo_has_original' => ImageStore::hasOriginal($member->photo_path),
                'branch' => $member->branch?->name,
                'has_portal_access' => $member->password !== null,
                'qr_token' => $user->can('members.manage') ? $member->qr_token : null,
            ] + ($user->can('invoices.view') ? [
                'balance' => Money::normalize(Invoice::where('billable_type', 'member')->where('billable_id', $member->id)->open()->get()->sum(fn ($i) => (float) $i->balance())),
            ] : []),
            'memberships' => $memberships->load('freezes.creator:id,name')->map(fn ($m) => GymPresenter::membership($m, $money) + ['invoice_reachable' => $branches->allows($user, $m->branch_id ? (int) $m->branch_id : null),
                'waiting' => $m->isWaiting(),
                'can_change_start' => $live($m) && ! in_array($m->id, $used, true),
                'upgrade_plan_ids' => $live($m) ? $higher($m) : [],
                // Every freeze: when, how long, why and who — one set for a later day shows as scheduled.
                'freezes' => $m->freezes->sortByDesc('id')->values()->map(fn ($f) => [
                    'id' => $f->id, 'starts_on' => $f->starts_on->toDateString(), 'planned_end_on' => $f->planned_end_on?->toDateString(), 'ended_on' => $f->ended_on?->toDateString(),
                    'days' => $f->days, 'reason' => $f->reason, 'by' => $f->creator?->name,
                    'state' => $f->ended_on ? 'ended' : ($m->status === Membership::FROZEN ? 'running' : 'scheduled'),
                ]),
            ]),
            'events' => MembershipEvent::whereIn('membership_id', $memberships->pluck('id'))->with('user:id,name')->latest('id')->limit(30)->get()
                // A sale's event carries its total: not to whom the price is not shown.
                ->map(fn ($e) => ['type' => $e->type, 'data' => $money || ! is_array($e->data) ? $e->data : (array_diff_key($e->data, ['total' => true]) ?: null), 'user' => $e->user?->name, 'at' => $e->created_at->format('Y-m-d H:i'), 'membership_id' => $e->membership_id]),
            'invoices' => $invoices,
            'payments' => $payments,
            'loyalty' => $this->loyalty($member),
            'bookings' => Booking::where('member_id', $member->id)->with('session.program:id,name')->latest('id')->limit(30)->get()
                ->map(fn (Booking $b) => ['id' => $b->id, 'status' => $b->status, 'source' => $b->source, 'program' => $b->session?->program?->name, 'starts_at' => $b->session?->starts_at->format('Y-m-d H:i'), 'session_id' => $b->class_session_id]),
            'checkins' => CheckIn::where('member_id', $member->id)->orderByDesc('checked_in_at')->orderByDesc('id')->limit(30)->get()
                ->map(fn (CheckIn $c) => $c->only('id', 'method', 'result', 'reason') + ['at' => $c->checked_in_at->format('Y-m-d H:i')]),
            // Sent only to whom the tab shows them (members.documents): a document's title and file name say what is in it.
            'documents' => $user->can('members.documents') ? $member->documents()->with('uploader:id,name')->latest()->get()
                ->map(fn ($d) => $d->only('id', 'type', 'title', 'original_name', 'size') + ['uploaded_by' => $d->uploader?->name, 'created_at' => $d->created_at->toDateString(), 'expires_on' => $d->expires_on?->toDateString()]) : [],
            'notes' => $member->notesLog()->with('user:id,name')->latest()->limit(50)->get()
                ->map(fn ($n) => $n->only('id', 'channel', 'direction', 'body') + ['user' => $n->user?->name, 'at' => $n->created_at->format('Y-m-d H:i'), 'follow_up_on' => $n->follow_up_on?->toDateString()]),
            'messages' => $user->canAny(['whatsapp.view_all', 'whatsapp.view_reports']) ? Message::where('member_id', $member->id)->latest('id')->limit(50)->get()
                ->map(fn ($m) => $m->only('id', 'direction', 'type', 'template_key', 'body', 'status', 'error_code') + ['at' => $m->created_at->format('Y-m-d H:i')]) : [],
            // Door cards only to whom «وسائل الدخول» shows them (members.manage), as the QR above: a card number opens the door.
            'credentials' => $user->can('members.manage') ? AccessCredential::where('holder_type', 'member')->where('holder_id', $member->id)->get(['id', 'type', 'identifier', 'label', 'is_active'])
                ->map(fn (AccessCredential $c) => ['identifier' => $c->shownIdentifier()] + $c->only('id', 'type', 'label', 'is_active')) : [],
            // The price each was sold at: for whoever sells packages or sees the invoices (not a view-only trainer).
            'pt' => $member->ptSubscriptions()->with(['package:id,name,service,whatsapp_group', 'trainer:id,name'])->latest()->get()
                ->map(fn ($s) => $s->only('id', 'status', 'sessions_total', 'sessions_used') + ['price' => $user->canAny(['pt.manage', 'pt.sell', 'invoices.view']) ? $s->price : null,
                    'package' => $s->package?->name, 'trainer' => $s->trainer?->name, 'expires_on' => $s->expires_on?->toDateString(),
                    'starts_on' => $s->starts_on?->toDateString(), 'service' => $s->package?->service ?? 'training', 'whatsapp_group' => (bool) $s->package?->whatsapp_group]),
            'plans' => MembershipPlan::active()->with('programs:id')->orderBy('sort')->get()->map(fn ($p) => GymPresenter::plan($p)),
            // The sale form's packages (training and nutrition): for whoever sells them.
            'ptPackages' => $user->can('pt.sell') ? PtPackage::where('is_active', true)->get(['id', 'name', 'sessions_count', 'price', 'service', 'trainer_id']) : [],
            'trainers' => Trainer::where('is_active', true)->orderBy('sort')->orderBy('name')->get(['id', 'name', 'role']),
            // An invoice's templates are sent from «إرسال الفاتورة» (the invoice's own values), not from this list.
            'templates' => $user->can('whatsapp.send') ? MessageTemplate::where('status', 'approved')->where('is_active', true)->get(['key', 'name', 'body', 'variables'])
                ->reject(fn (MessageTemplate $t) => array_intersect((array) $t->variables, InvoiceMessage::INVOICE_VALUES) !== [])
                ->map(fn (MessageTemplate $t) => $t->only('key', 'name', 'body'))->values() : [],
            'onlinePayments' => $online->available(),
            // «ملف التدريب»: for her trainer (her own trainees) or whoever sees every training file.
            'trainingFile' => TrainingAccess::allows($user, $member->id),
        ]);
    }

    public function edit(Member $member): Response
    {
        return Inertia::render('Gym/Members/Form', [
            'member' => $member->only('id', 'full_name', 'phone', 'phone_alt', 'email', 'gender', 'national_id', 'nationality', 'address',
                'emergency_contact_name', 'emergency_contact_phone', 'goals', 'source', 'status', 'notes', 'whatsapp_opt_in', 'marketing_opt_in', 'message_language', 'branch_id') + [
                    'date_of_birth' => $member->date_of_birth?->toDateString(),
                    'health_notes' => $member->health_notes,
                    'health' => $member->health_answers,
                    'photo_url' => $member->photoThumbUrl(), // a 96px box: the thumbnail is plenty
                    'photo_download_url' => $member->photo_path ? route('club.members.photo', $member) : null,
                    'photo_has_original' => ImageStore::hasOriginal($member->photo_path),
                ],
            'branches' => app(BranchContext::class)->choices(),
            'healthQuestions' => HealthQuestions::forFrontend(),
        ]);
    }

    /**
     * Her health answers and notes, for «اشتراك جديد» once she is picked: to whom her file shows them (members.view).
     */
    public function health(Member $member): JsonResponse
    {
        return response()->json([
            'answers' => $member->health_answers,
            'notes' => $member->health_notes,
            'answered_at' => $member->health_answered_at?->format('Y-m-d H:i'),
            'source' => $member->health_source,
            'source_label' => HealthQuestions::SOURCES[$member->health_source] ?? null,
        ]);
    }

    /** The photo as it was uploaded, for download. */
    public function photo(Member $member): \Symfony\Component\HttpFoundation\Response
    {
        return ImageStore::download($member->photo_path, $member->full_name);
    }

    public function update(Request $request, Member $member): RedirectResponse
    {
        $data = $this->validated($request, $member);
        $health = $data['health'] ?? null;
        unset($data['health']);
        // The old photo goes only once the edit is saved: a refused edit (a phone already taken) keeps it.
        $old = $member->photo_path;
        if ($photo = ImageUpload::from($request, 'photo')) {
            $member->photo_path = ImageStore::store($photo, 'members');
        }
        unset($data['photo'], $data['photo_preview'], $data['photo_direct']);
        try {
            $this->members->update($member, $data);
            if (is_array($health) && $health !== []) {
                HealthQuestions::record($member, $health, 'reception');
            }
        } catch (Throwable $e) {
            if ($member->photo_path !== $old) {
                ImageStore::delete($member->photo_path);
                $member->photo_path = $old;
            }
            throw $e;
        }
        if ($member->photo_path !== $old) {
            ImageStore::delete($old);
        }

        return redirect()->route('club.members.show', $member)->with('success', 'تم حفظ بيانات المشترك.');
    }

    public function destroy(Member $member): RedirectResponse
    {
        if ($member->memberships()->whereIn('status', [Membership::ACTIVE, Membership::FROZEN, Membership::SCHEDULED])->exists()) {
            return back()->with('error', 'لا يمكن حذف مشترك لديه اشتراك ساري. ألغِ الاشتراك أولًا.');
        }
        // A sale waiting for payment (its invoice and payment link stay live) or training still ahead would outlive
        // the file: they are settled first.
        if ($member->memberships()->where('status', Membership::PENDING)->exists()) {
            return back()->with('error', 'للمشترك اشتراك بانتظار الدفع. أكمل دفعه أو ألغِه قبل حذف المشترك.');
        }
        if (PtSubscription::where('member_id', $member->id)->whereIn('status', [PtSubscription::PENDING, PtSubscription::ACTIVE])->exists()) {
            return back()->with('error', 'للمشترك باقة تدريب شخصي قائمة. أنهِها أو ألغِها قبل حذف المشترك.');
        }
        $member->delete();

        return redirect()->route('club.members.index')->with('success', 'تم حذف المشترك.');
    }

    public function portalPassword(Request $request, Member $member, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', Password::min(8)]]);
        // A new password ends the sessions remembered with the old one.
        $member->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60)])->save();
        $audit->log('member.portal_password_set', $member);

        return back()->with('success', 'تم تعيين كلمة مرور بوابة المشترك.');
    }

    public function rotateQr(Member $member, AuditLogger $audit): RedirectResponse
    {
        $member->rotateQrToken();
        $audit->log('member.qr_rotated', $member);

        return back()->with('success', 'تم إصدار رمز QR جديد؛ الرمز القديم لم يعد صالحًا.');
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse|JsonResponse
    {
        // The list's own members for the filters on screen, every page of them, in its order; the id last, so that reading
        // in pieces of 500 neither repeats nor skips a member whose name (or date) another shares.
        $query = $this->listed($request, ['currentMembership'])->orderBy('gym_members.id');
        $format = $request->string('format')->toString() === 'xlsx' ? 'xlsx' : 'csv';
        $count = (clone $query)->count();
        if ($format === 'xlsx' && ($refusal = ExcelLimit::check($count))) {
            return $refusal;
        }
        // The file holds phones and e-mails: who took it, when, in what form, how many rows and with which filters (by
        // name, never the words searched for, which may themselves be a name or a phone).
        $audit->log('members.exported', null, ['format' => $format, 'rows' => $count, 'membership' => $request->string('membership')->toString() ?: null,
            'status' => $request->string('status')->toString() ?: null, 'searched' => $request->filled('q')]);
        $rows = function () use ($query) {
            foreach ($query->lazy(500) as $m) {
                $ms = $m->currentMembership;
                yield [$m->member_no, $m->full_name, $m->phone, $m->email, Member::STATUS_LABELS[$m->status] ?? $m->status, $m->joined_on?->toDateString(),
                    $ms?->plan_snapshot['name'] ?? '', $ms ? (Membership::STATUS_LABELS[$ms->status] ?? $ms->status) : '', $ms?->ends_on?->toDateString() ?? '',
                    $m->marketing_opt_in ? 'نعم' : 'لا', $m->last_check_in_at?->format('Y-m-d H:i')];
            }
        };

        return TableExporter::download('members', ['رقم المشترك', 'الاسم', 'الهاتف', 'البريد', 'الحالة', 'تاريخ الانضمام', 'الباقة الحالية', 'حالة الاشتراك', 'تنتهي في', 'موافقة تسويق', 'آخر دخول'], $rows(), $format);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Member $member = null): array
    {
        // Compared as stored: in lower case.
        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower(trim($request->input('email')))]);
        }

        $identity = MemberService::identityRules($member);

        return $request->validate([
            'full_name' => $identity['full_name'],
            'phone' => $identity['phone'],
            'phone_alt' => ['nullable', 'string', 'max:32', Phone::rule()],
            'email' => $identity['email'],
            'gender' => ['nullable', 'in:female,male'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'national_id' => ['nullable', 'string', 'max:40'],
            'nationality' => ['nullable', 'string', 'size:2'],
            'address' => ['nullable', 'string', 'max:255'],
            'emergency_contact_name' => ['nullable', 'string', 'max:120'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:32', Phone::rule()],
            'goals' => ['nullable', 'string', 'max:1000'],
            'source' => ['nullable', 'string', 'max:30'],
            'status' => ['nullable', 'in:active,inactive,blocked'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'whatsapp_opt_in' => ['boolean'],
            'marketing_opt_in' => ['boolean'],
            // The language of her WhatsApp messages (owner's decision, 2026-11-21).
            'message_language' => ['sometimes', 'in:'.implode(',', array_keys(Member::MESSAGE_LANGUAGES))],
            'branch_id' => ['nullable', ...app(BranchContext::class)->rule($member?->branch_id)],
            'photo' => ImageRule::rules(),
            'photo_preview' => ImageRule::previewRules(),
            'photo_direct' => ImageRule::ticketRules(),
            // The health questionnaire: every answer for a new member; for one registered, all or none (none: kept).
            ...HealthQuestions::rules(required: $member === null),
        ], HealthQuestions::messages());
    }

    /** Her loyalty points, their movements and her codes from points, while the club has them on. */
    private function loyalty(Member $member): array
    {
        $settings = LoyaltyService::settings(app(TenantContext::class)->require());
        if (! $settings['enabled'] && $member->loyalty_points === 0) {
            return ['enabled' => false];
        }

        return [
            'enabled' => $settings['enabled'],
            'balance' => $member->loyalty_points,
            'worth' => LoyaltyService::worth($member->loyalty_points, $settings),
            'min_redeem' => (int) $settings['min_redeem'],
            'value_per_100' => $settings['value_per_100'],
            'expiring' => (int) LoyaltyEntry::where('member_id', $member->id)->where('remaining', '>', 0)->whereNotNull('expires_on')->where('expires_on', '<=', today()->addDays(30))->sum('remaining'),
            'entries' => LoyaltyEntry::where('member_id', $member->id)->with('creator:id,name')->latest('id')->limit(30)->get()->map(fn (LoyaltyEntry $e) => [
                'id' => $e->id, 'kind' => $e->kind, 'label' => LoyaltyEntry::KINDS[$e->kind] ?? $e->kind, 'points' => $e->points, 'note' => $e->note,
                'expires_on' => $e->kind === 'earn' || $e->kind === 'adjust' ? $e->expires_on?->toDateString() : null, 'invoice_id' => $e->invoice_id,
                'by' => $e->creator?->name, 'at' => $e->created_at->format('Y-m-d H:i'),
            ]),
            'codes' => Coupon::where('member_id', $member->id)->latest('id')->limit(10)->get()->map(fn (Coupon $c) => [
                'code' => $c->code, 'value' => $c->value, 'valid_until' => $c->valid_until?->toDateString(), 'used' => $c->used_count >= (int) ($c->max_uses ?? 1),
            ]),
        ];
    }
}
