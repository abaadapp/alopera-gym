<?php

namespace Tests\Feature;

use App\Models\StaffNotification;
use App\Modules\Gym\Models\ShiftDay;
use App\Modules\Gym\Models\ShiftRequest;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Gym\Services\Shifts\ShiftStatus;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\BuildsShifts;
use Tests\TestCase;

/**
 * Staff requests (2026-12-09): a swap or a cover waits for the colleague, then management; an emergency change or a
 * punch correction goes straight to management. Approval re-checks the roster; every step is hers alone to take.
 */
class ShiftRequestsTest extends TestCase
{
    use BuildsClubs, BuildsShifts, RefreshDatabase;

    private function ask($user, array $data)
    {
        return $this->actingAs($user)->post(route('club.my-shifts.requests.store'), $data + ['reason' => 'ظرف عائلي']);
    }

    private function lastRequest($club): ShiftRequest
    {
        return $this->asTenant($club, fn () => ShiftRequest::latest('id')->firstOrFail());
    }

    public function test_a_swap_goes_colleague_then_management_and_changes_both_days(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        [$amiraUser, $amira] = $this->receptionist($club, 'أميرة');
        [$omaimaUser, $omaima] = $this->receptionist($club, 'أميمة');
        $noon = $this->shift($club, 'ظهر', '13:00', '16:00');
        $evening = $this->shift($club, 'مسائي', '16:00', '20:00');
        $mine = $this->day($club, $noon, $amira, '2026-12-10');
        $hers = $this->day($club, $evening, $omaima, '2026-12-10');

        $this->ask($amiraUser, ['type' => 'swap', 'shift_day_id' => $mine->id, 'colleague_day_id' => $hers->id])->assertSessionHasNoErrors();
        $request = $this->lastRequest($club);
        $this->assertSame(ShiftRequest::AWAITING_COLLEAGUE, $request->status);
        $this->asTenant($club, fn () => $this->assertTrue(StaffNotification::where('user_id', $omaimaUser->id)->exists()));

        $this->actingAs($omaimaUser)->post(route('club.my-shifts.requests.answer', $request), ['accept' => true])->assertSessionHasNoErrors();
        $this->assertSame(ShiftRequest::PENDING, $request->fresh()->status);

        $this->actingAs($this->owner($club))->post(route('club.shifts.requests.approve', $request))->assertSessionHasNoErrors();

        $this->asTenant($club, function () use ($noon, $evening, $amira, $omaima, $request) {
            $working = fn ($shift) => ShiftDay::where('shift_id', $shift->id)->where('status', ShiftDay::WORK)->pluck('employee_id')->all();
            $this->assertSame([$omaima->id], $working($noon));
            $this->assertSame([$amira->id], $working($evening));
            $this->assertSame(ShiftRequest::APPROVED, $request->fresh()->status);
        });
    }

    public function test_a_declined_swap_never_reaches_management(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        [$amiraUser, $amira] = $this->receptionist($club, 'أميرة');
        [$omaimaUser, $omaima] = $this->receptionist($club, 'أميمة');
        $mine = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-10');
        $hers = $this->day($club, $this->shift($club, 'مسائي', '16:00', '20:00'), $omaima, '2026-12-11');
        $this->ask($amiraUser, ['type' => 'swap', 'shift_day_id' => $mine->id, 'colleague_day_id' => $hers->id]);
        $request = $this->lastRequest($club);

        $this->actingAs($omaimaUser)->post(route('club.my-shifts.requests.answer', $request), ['accept' => false])->assertSessionHasNoErrors();

        $this->assertSame(ShiftRequest::DECLINED, $request->fresh()->status);
        $this->actingAs($this->owner($club))->post(route('club.shifts.requests.approve', $request))->assertSessionHasErrors('request');
    }

    public function test_a_cover_request_moves_her_day_to_the_colleague(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        [$amiraUser, $amira] = $this->receptionist($club, 'أميرة');
        [$omaimaUser, $omaima] = $this->receptionist($club, 'أميمة');
        $noon = $this->shift($club, 'ظهر', '13:00', '16:00');
        $mine = $this->day($club, $noon, $amira, '2026-12-10');

        $this->ask($amiraUser, ['type' => 'cover', 'shift_day_id' => $mine->id, 'colleague_id' => $omaima->id])->assertSessionHasNoErrors();
        $request = $this->lastRequest($club);
        $this->actingAs($omaimaUser)->post(route('club.my-shifts.requests.answer', $request), ['accept' => true]);
        $this->actingAs($this->owner($club))->post(route('club.shifts.requests.approve', $request))->assertSessionHasNoErrors();

        $this->asTenant($club, fn () => $this->assertSame([$omaima->id], ShiftDay::where('shift_id', $noon->id)->where('status', ShiftDay::WORK)->pluck('employee_id')->all()));
    }

    public function test_an_emergency_leave_at_shortens_the_day_and_is_not_early_leave(): void
    {
        $this->at('2026-12-10 09:00');
        $club = $this->club();
        [$amiraUser, $amira] = $this->receptionist($club, 'أميرة');
        $day = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-10');

        $this->ask($amiraUser, ['type' => 'emergency', 'shift_day_id' => $day->id, 'change' => ['kind' => 'leave_at', 'time' => '14:30']])->assertSessionHasNoErrors();
        $this->actingAs($this->owner($club))->post(route('club.shifts.requests.approve', $this->lastRequest($club)))->assertSessionHasNoErrors();
        $this->punch($club, $amira, '2026-12-10 13:00', '2026-12-10 14:30');
        $this->at('2026-12-10 17:00');

        $this->asTenant($club, function () use ($day) {
            $fresh = $day->fresh();
            $this->assertSame(['14:30', ShiftDay::REQUEST], [substr($fresh->ends_at, 0, 5), $fresh->source]);
            $this->assertSame(0, app(ShiftStatus::class)->for(collect([$fresh]))[$day->id]['early']);
        });
    }

    public function test_an_emergency_absence_sent_today_and_approved_tomorrow_still_applies(): void
    {
        $this->at('2026-12-10 08:00');
        $club = $this->club();
        [$amiraUser, $amira] = $this->receptionist($club, 'أميرة');
        $day = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-10');
        $this->ask($amiraUser, ['type' => 'emergency', 'shift_day_id' => $day->id, 'change' => ['kind' => 'absent']])->assertSessionHasNoErrors();

        $this->at('2026-12-11 09:00');
        $this->actingAs($this->owner($club))->post(route('club.shifts.requests.approve', $this->lastRequest($club)))->assertSessionHasNoErrors();

        $this->asTenant($club, fn () => $this->assertSame(ShiftDay::LEAVE, $day->fresh()->status));
    }

    public function test_a_correction_request_within_30_days_creates_the_punch_on_approval(): void
    {
        $this->at('2026-12-10 18:00');
        $club = $this->club();
        [$amiraUser, $amira] = $this->receptionist($club, 'أميرة');

        $this->ask($amiraUser, ['type' => 'correction', 'change' => ['date' => '2026-12-01', 'in' => '13:00', 'out' => '16:00']])->assertSessionHasNoErrors();
        $request = $this->lastRequest($club);
        $this->assertSame(ShiftRequest::PENDING, $request->status);
        $this->actingAs($this->owner($club))->post(route('club.shifts.requests.approve', $request))->assertSessionHasNoErrors();

        $this->asTenant($club, function () use ($amira) {
            $row = StaffAttendance::where('employee_id', $amira->id)->sole();
            $this->assertSame(['correction', '2026-12-01 13:00'], [$row->method, $row->clock_in_at->setTimezone('Asia/Muscat')->format('Y-m-d H:i')]);
        });
    }

    public function test_a_correction_older_than_30_days_or_in_the_future_is_refused(): void
    {
        $this->at('2026-12-10 18:00');
        $club = $this->club();
        [$amiraUser] = $this->receptionist($club, 'أميرة');

        $this->ask($amiraUser, ['type' => 'correction', 'change' => ['date' => '2026-11-09', 'in' => '13:00', 'out' => '16:00']])->assertSessionHasErrors('change.date');
        $this->ask($amiraUser, ['type' => 'correction', 'change' => ['date' => '2026-12-11', 'in' => '13:00', 'out' => '16:00']])->assertSessionHasErrors('change.date');
    }

    public function test_approval_is_refused_when_the_day_changed_after_the_request(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        [$amiraUser, $amira] = $this->receptionist($club, 'أميرة');
        [$omaimaUser, $omaima] = $this->receptionist($club, 'أميمة');
        $mine = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-10');
        $this->ask($amiraUser, ['type' => 'cover', 'shift_day_id' => $mine->id, 'colleague_id' => $omaima->id]);
        $request = $this->lastRequest($club);
        $this->actingAs($omaimaUser)->post(route('club.my-shifts.requests.answer', $request), ['accept' => true]);
        $this->asTenant($club, fn () => $mine->fresh()->update(['status' => ShiftDay::LEAVE, 'source' => ShiftDay::MANUAL])); // management changed it meanwhile

        $this->actingAs($this->owner($club))->post(route('club.shifts.requests.approve', $request))->assertSessionHasErrors('request');

        $this->assertSame(ShiftRequest::PENDING, $request->fresh()->status);
    }

    public function test_approval_is_refused_when_the_colleague_would_overlap(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        [$amiraUser, $amira] = $this->receptionist($club, 'أميرة');
        [$omaimaUser, $omaima] = $this->receptionist($club, 'أميمة');
        $mine = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-10');
        $this->ask($amiraUser, ['type' => 'cover', 'shift_day_id' => $mine->id, 'colleague_id' => $omaima->id]);
        $request = $this->lastRequest($club);
        $this->actingAs($omaimaUser)->post(route('club.my-shifts.requests.answer', $request), ['accept' => true]);
        $this->day($club, $this->shift($club, 'طويل', '12:00', '17:00'), $omaima, '2026-12-10'); // given another shift meanwhile

        $this->actingAs($this->owner($club))->post(route('club.shifts.requests.approve', $request))->assertSessionHasErrors('request');
    }

    public function test_only_the_addressed_colleague_can_answer(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        [$amiraUser, $amira] = $this->receptionist($club, 'أميرة');
        [, $omaima] = $this->receptionist($club, 'أميمة');
        [$ruqayaUser] = $this->receptionist($club, 'رقية');
        $mine = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-10');
        $this->ask($amiraUser, ['type' => 'cover', 'shift_day_id' => $mine->id, 'colleague_id' => $omaima->id]);
        $request = $this->lastRequest($club);

        $this->actingAs($ruqayaUser)->post(route('club.my-shifts.requests.answer', $request), ['accept' => true])->assertNotFound();
        $this->actingAs($amiraUser)->post(route('club.my-shifts.requests.answer', $request), ['accept' => true])->assertNotFound();
        $this->assertSame(ShiftRequest::AWAITING_COLLEAGUE, $request->fresh()->status);
    }

    public function test_an_employee_cannot_request_on_another_employees_day_or_a_past_day(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        [$amiraUser] = $this->receptionist($club, 'أميرة');
        [, $omaima] = $this->receptionist($club, 'أميمة');
        $shift = $this->shift($club, 'ظهر', '13:00', '16:00');
        $hers = $this->day($club, $shift, $omaima, '2026-12-10');

        $this->ask($amiraUser, ['type' => 'emergency', 'shift_day_id' => $hers->id, 'change' => ['kind' => 'absent']])->assertSessionHasErrors('shift_day_id');

        $amira = $this->asTenant($club, fn () => Employee::where('user_id', $amiraUser->id)->firstOrFail());
        $past = $this->day($club, $shift, $amira, '2026-12-08');
        $this->ask($amiraUser, ['type' => 'emergency', 'shift_day_id' => $past->id, 'change' => ['kind' => 'absent']])->assertSessionHasErrors('shift_day_id');
    }

    public function test_she_can_withdraw_her_request_before_a_decision(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        [$amiraUser, $amira] = $this->receptionist($club, 'أميرة');
        $day = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-10');
        $this->ask($amiraUser, ['type' => 'emergency', 'shift_day_id' => $day->id, 'change' => ['kind' => 'absent']]);
        $request = $this->lastRequest($club);

        $this->actingAs($amiraUser)->post(route('club.my-shifts.requests.withdraw', $request))->assertSessionHasNoErrors();

        $this->assertSame(ShiftRequest::WITHDRAWN, $request->fresh()->status);
    }

    public function test_staff_attendance_manage_alone_approves_a_correction_but_not_a_swap(): void
    {
        $this->at('2026-12-10 18:00');
        $club = $this->club();
        [$amiraUser, $amira] = $this->receptionist($club, 'أميرة');
        [, $omaima] = $this->receptionist($club, 'أميمة');
        $clerk = $this->staff($club, 'reception');
        $clerk->forceFill(['custom_permissions' => ['staff_attendance.manage']])->save();

        $this->ask($amiraUser, ['type' => 'correction', 'change' => ['date' => '2026-12-09', 'in' => '13:00', 'out' => '16:00']]);
        $correction = $this->lastRequest($club);
        $this->actingAs($clerk)->post(route('club.shifts.requests.approve', $correction))->assertSessionHasNoErrors();
        $this->assertSame(ShiftRequest::APPROVED, $correction->fresh()->status);

        $day = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-11');
        $this->ask($amiraUser, ['type' => 'emergency', 'shift_day_id' => $day->id, 'change' => ['kind' => 'absent']]);
        $this->actingAs($clerk)->post(route('club.shifts.requests.approve', $this->lastRequest($club)))->assertForbidden();
    }

    public function test_a_swap_with_a_colleague_in_the_same_cell_is_refused(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        [$amiraUser, $amira] = $this->receptionist($club, 'أميرة');
        [, $omaima] = $this->receptionist($club, 'أميمة');
        $noon = $this->shift($club, 'ظهر', '13:00', '16:00');
        $mine = $this->day($club, $noon, $amira, '2026-12-10');
        $hers = $this->day($club, $noon, $omaima, '2026-12-10');

        $this->ask($amiraUser, ['type' => 'swap', 'shift_day_id' => $mine->id, 'colleague_day_id' => $hers->id])->assertSessionHasErrors('colleague_day_id');
    }

    public function test_a_correction_that_cannot_be_applied_says_why_under_request(): void
    {
        $this->at('2026-12-10 18:00');
        $club = $this->club();
        [$amiraUser, $amira] = $this->receptionist($club, 'أميرة');
        $this->ask($amiraUser, ['type' => 'correction', 'change' => ['date' => '2026-12-09', 'in' => '13:00', 'out' => '16:00']]);
        $this->punch($club, $amira, '2026-12-09 12:00', '2026-12-09 17:00'); // recorded meanwhile, overlapping

        $this->actingAs($this->owner($club))->post(route('club.shifts.requests.approve', $this->lastRequest($club)))->assertSessionHasErrors('request');
    }

    public function test_an_impossible_time_is_refused_not_a_server_error(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        [$amiraUser, $amira] = $this->receptionist($club, 'أميرة');
        $day = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-10');

        $this->ask($amiraUser, ['type' => 'emergency', 'shift_day_id' => $day->id, 'change' => ['kind' => 'leave_at', 'time' => '13:99']])->assertSessionHasErrors('change.time');
        $this->ask($amiraUser, ['type' => 'correction', 'change' => ['date' => '2026-12-08', 'in' => '25:00']])->assertSessionHasErrors('change.in');
    }

    public function test_a_decided_request_cannot_be_rejected_afterwards(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        [$amiraUser, $amira] = $this->receptionist($club, 'أميرة');
        $day = $this->day($club, $this->shift($club, 'ظهر', '13:00', '16:00'), $amira, '2026-12-10');
        $this->ask($amiraUser, ['type' => 'emergency', 'shift_day_id' => $day->id, 'change' => ['kind' => 'absent']]);
        $request = $this->lastRequest($club);
        $owner = $this->owner($club);
        $this->actingAs($owner)->post(route('club.shifts.requests.approve', $request))->assertSessionHasNoErrors();

        $this->actingAs($owner)->post(route('club.shifts.requests.reject', $request))->assertSessionHasErrors('request');
        $this->assertSame(ShiftRequest::APPROVED, $request->fresh()->status);
    }

    public function test_an_account_without_an_employee_file_gets_404(): void
    {
        $this->at('2026-12-09 10:00');
        $club = $this->club();
        $loose = $this->staff($club, 'reception');

        $this->actingAs($loose)->get(route('club.my-shifts'))->assertNotFound();
        $this->ask($loose, ['type' => 'correction', 'change' => ['date' => '2026-12-08', 'in' => '13:00']])->assertNotFound();
    }
}
