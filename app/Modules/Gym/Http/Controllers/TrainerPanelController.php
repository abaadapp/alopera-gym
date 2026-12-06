<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Gym\Http\GymPresenter;
use App\Modules\Gym\Models\Booking;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Services\BookingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The trainer's own screen: her schedule, what she has to finish, rosters and attendance (spec 1.10, #263). */
class TrainerPanelController extends Controller
{
    public function index(Request $request): Response
    {
        $trainer = $request->user()->trainer;
        $from = CarbonImmutable::today();
        $classes = fn () => ClassSession::with('program:id,name,color')->where('trainer_id', $trainer?->id);
        $pt = fn () => PtSession::with('member:id,full_name,phone')->where('trainer_id', $trainer?->id);

        return Inertia::render('Gym/TrainerPanel/Index', [
            'trainer' => $trainer?->only('id', 'name'),
            // The club's day (Asia/Muscat), not the phone's: the week strip starts here.
            'today' => $from->toDateString(),
            // Her own schedule, from the system: today and the six days after it, classes and private sessions.
            'sessions' => $trainer ? $classes()->between($from, $from->addDays(7))->where('status', '!=', ClassSession::CANCELLED)
                ->orderBy('starts_at')->get()->map(fn ($s) => GymPresenter::session($s)) : [],
            'pt' => $trainer ? $pt()->whereBetween('starts_at', [$from, $from->addDays(7)])->where('status', '!=', PtSession::CANCELLED)
                ->orderBy('starts_at')->limit(100)->get()->map(fn (PtSession $s) => self::pt($s)) : [],
            // What she still has to finish: her classes and private sessions that have started and are not closed.
            'pending' => [
                'classes' => $trainer ? $classes()->where('status', ClassSession::SCHEDULED)->where('starts_at', '<=', now())
                    ->where('starts_at', '>=', $from->subDays(7))->orderBy('starts_at')->get()->map(fn ($s) => GymPresenter::session($s)) : [],
                'pt' => $trainer ? $pt()->where('status', PtSession::SCHEDULED)->where('starts_at', '<=', now())
                    ->where('starts_at', '>=', $from->subDays(30))->orderBy('starts_at')->limit(50)->get()->map(fn (PtSession $s) => self::pt($s)) : [],
            ],
            // Her last closed classes, to correct an attendance.
            'recent' => $trainer ? $classes()->where('status', ClassSession::COMPLETED)->where('starts_at', '>=', $from->subDays(7))
                ->orderByDesc('starts_at')->limit(10)->get()->map(fn ($s) => GymPresenter::session($s)) : [],
        ]);
    }

    /** «إنهاء الحصة»: her own class, once it has started (BookingService::complete). */
    public function complete(Request $request, ClassSession $session, BookingService $bookings): RedirectResponse
    {
        $this->authorizeSession($request, $session);
        $absent = $bookings->complete($session);

        return back()->with('success', $absent > 0 ? "انتهت الحصة، وسُجّل غياب {$absent} لم يُسجَّل حضورهن." : 'انتهت الحصة.');
    }

    public function session(Request $request, ClassSession $session): Response
    {
        $this->authorizeSession($request, $session);
        $session->load(['program:id,name,color', 'trainer:id,name']);

        return Inertia::render('Gym/TrainerPanel/Session', [
            'session' => GymPresenter::session($session),
            'bookings' => Booking::with('member:id,full_name,member_no,phone')->where('class_session_id', $session->id)
                ->where('status', '!=', Booking::CANCELLED)->orderBy('id')->get()
                ->map(fn (Booking $b) => ['id' => $b->id, 'status' => $b->status, 'member' => $b->member?->only('id', 'full_name', 'member_no', 'phone')]),
        ]);
    }

    /** Trainers open only their own classes; managers with classes.manage open any. */
    private function authorizeSession(Request $request, ClassSession $session): void
    {
        $user = $request->user();
        if (! $user->can('classes.manage')) {
            abort_unless($user->trainer && $session->trainer_id === $user->trainer->id, 403);
        }
    }

    /** @return array<string, mixed> */
    private static function pt(PtSession $s): array
    {
        return [
            'id' => $s->id, 'member' => $s->member?->full_name, 'phone' => $s->member?->phone,
            'starts_at' => $s->starts_at->format('Y-m-d H:i'), 'date' => $s->starts_at->toDateString(), 'time' => $s->starts_at->format('H:i'),
            'ends_at' => $s->ends_at->format('H:i'), 'status' => $s->status, 'notes' => $s->notes, 'started' => $s->starts_at->lte(now()),
        ];
    }
}
