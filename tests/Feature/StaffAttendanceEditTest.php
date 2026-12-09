<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Modules\Gym\Models\StaffAttendance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\BuildsShifts;
use Tests\TestCase;

/** A recorded punch can be corrected (2026-12-09): by staff_attendance.manage, with a reason; the old times stay in the audit. */
class StaffAttendanceEditTest extends TestCase
{
    use BuildsClubs, BuildsShifts, RefreshDatabase;

    public function test_a_manager_edits_a_punch_with_a_reason_and_the_old_times_are_in_the_audit(): void
    {
        $this->at('2026-12-10 18:00');
        $club = $this->club();
        $manager = $this->staff($club, 'manager');
        $amira = $this->employee($club, 'أميرة');
        $row = $this->punch($club, $amira, '2026-12-10 13:40', '2026-12-10 16:00');

        $this->actingAs($manager)->put(route('club.staff-attendance.update', $row), ['date' => '2026-12-10', 'in' => '13:02', 'out' => '16:00', 'reason' => 'الجهاز لم يقرأ البصمة عند الدخول'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->asTenant($club, function () use ($row) {
            $fresh = StaffAttendance::findOrFail($row->id);
            $this->assertSame('2026-12-10 13:02', $fresh->clock_in_at->setTimezone('Asia/Muscat')->format('Y-m-d H:i'));
            $this->assertStringContainsString('الجهاز لم يقرأ البصمة', $fresh->notes);
            $log = AuditLog::where('event', 'staff_attendance.edited')->sole();
            $this->assertStringContainsString('13:40', json_encode($log->old_values));
            $this->assertStringContainsString('13:02', json_encode($log->new_values));
        });
    }

    public function test_an_edit_without_a_reason_or_overlapping_another_punch_is_refused(): void
    {
        $this->at('2026-12-10 18:00');
        $club = $this->club();
        $owner = $this->owner($club);
        $amira = $this->employee($club, 'أميرة');
        $row = $this->punch($club, $amira, '2026-12-10 08:00', '2026-12-10 12:00');
        $this->punch($club, $amira, '2026-12-10 13:00', '2026-12-10 16:00');

        $this->actingAs($owner)->put(route('club.staff-attendance.update', $row), ['date' => '2026-12-10', 'in' => '08:00', 'out' => '12:00'])
            ->assertSessionHasErrors('reason');
        $this->actingAs($owner)->put(route('club.staff-attendance.update', $row), ['date' => '2026-12-10', 'in' => '08:00', 'out' => '14:00', 'reason' => 'خطأ'])
            ->assertSessionHasErrors('in');
        $this->actingAs($owner)->put(route('club.staff-attendance.update', $row), ['date' => '2026-12-10', 'in' => '08:00', 'out' => '20:00', 'reason' => 'خطأ'])
            ->assertSessionHasErrors();
    }

    public function test_reception_cannot_edit_a_punch(): void
    {
        $this->at('2026-12-10 18:00');
        $club = $this->club();
        $row = $this->punch($club, $this->employee($club, 'أميرة'), '2026-12-10 13:00', '2026-12-10 16:00');

        $this->actingAs($this->staff($club, 'reception'))->put(route('club.staff-attendance.update', $row), ['date' => '2026-12-10', 'in' => '12:00', 'out' => '16:00', 'reason' => 'تجربة'])
            ->assertForbidden();
    }

    public function test_a_punch_of_another_club_is_not_found(): void
    {
        $this->at('2026-12-10 18:00');
        $other = $this->club('B');
        $row = $this->punch($other, $this->employee($other, 'سعاد'), '2026-12-10 13:00', '2026-12-10 16:00');
        $club = $this->club();

        $this->actingAs($this->owner($club))->put(route('club.staff-attendance.update', $row->id), ['date' => '2026-12-10', 'in' => '12:00', 'out' => '16:00', 'reason' => 'تجربة'])
            ->assertNotFound();
    }
}
