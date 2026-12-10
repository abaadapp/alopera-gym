<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Gym\Http\Requests\TrainingRules;
use App\Modules\Gym\Http\TrainingPresenter;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\TrainingProgram;
use App\Modules\Gym\Services\TrainingAccess;
use App\Modules\Gym\Services\TrainingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Writing a member's training file (2026-12-10) — her questionnaire, a measurement, a new program version, a session
 * log (closing her private session when it is one) — and printing a program version. Behind training.access;
 * TrainingAccess decides the rest: a member outside her trainees is 404.
 */
class TrainingFileController extends Controller
{
    public function __construct(private readonly TrainingService $training) {}

    public function saveProfile(Request $request, int $member): RedirectResponse
    {
        $member = $this->member($request, $member);
        $this->training->saveProfile($member, $request->validate(TrainingRules::profile()));

        return back()->with('success', 'حُفظ الملف الصحي.');
    }

    public function storeMeasurement(Request $request, int $member): RedirectResponse
    {
        $member = $this->member($request, $member);
        $this->training->addMeasurement($member, $request->validate(TrainingRules::measurement()));

        return back()->with('success', 'أُضيف القياس.');
    }

    public function storeProgram(Request $request, int $member): RedirectResponse
    {
        $member = $this->member($request, $member);
        $program = $this->training->newProgram($member, $request->validate(TrainingRules::program()));

        return back()->with('success', 'حُفظ البرنامج (النسخة '.$program->version.').');
    }

    /** «تسجيل الجلسة»: a log on its own, or on one of her private sessions, which it closes as completed. */
    public function storeLog(Request $request, int $member): RedirectResponse
    {
        $member = $this->member($request, $member);
        $data = $request->validate(TrainingRules::log());

        $session = null;
        if (! empty($data['pt_session_id'])) {
            $session = PtSession::findOrFail($data['pt_session_id']);
            abort_unless((int) $session->member_id === $member->id && TrainingAccess::canLogSession($request->user(), $session), 404);
        }

        $this->training->addLog($member, $data, $session);

        return back()->with('success', $session && $session->status === PtSession::SCHEDULED ? 'سُجّلت الجلسة وأُغلقت مكتملة.' : 'سُجّلت الجلسة.');
    }

    public function printProgram(Request $request, int $program): Response
    {
        $program = TrainingProgram::with(['member:id,full_name,member_no', 'author:id,name'])->findOrFail($program);
        abort_unless(TrainingAccess::allows($request->user(), $program->member_id), 404);

        return Inertia::render('Gym/Training/ProgramPrint', [
            'program' => TrainingPresenter::program($program),
            'member' => $program->member?->full_name,
            'member_no' => $program->member?->member_no,
            'author' => $program->author?->name,
        ]);
    }

    /** The member, when this user opens her training file: else 404. */
    private function member(Request $request, int $id): Member
    {
        $member = Member::findOrFail($id);
        abort_unless(TrainingAccess::allows($request->user(), $member->id), 404);

        return $member;
    }
}
