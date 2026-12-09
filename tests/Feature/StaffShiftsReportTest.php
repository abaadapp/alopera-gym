<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\BuildsShifts;
use Tests\TestCase;

/** «الالتزام بالدوام» (2026-12-09): each employee's month against her shifts, her days one by one, printed and exported. */
class StaffShiftsReportTest extends TestCase
{
    use BuildsClubs, BuildsShifts, RefreshDatabase;

    private function busy(): array
    {
        $this->at('2026-12-12 22:00');
        $club = $this->club();
        $amira = $this->employee($club, 'أميرة');
        $noon = $this->shift($club, 'ظهر', '13:00', '16:00');
        $this->day($club, $noon, $amira, '2026-12-09');
        $this->day($club, $noon, $amira, '2026-12-10');
        $this->day($club, $noon, $amira, '2026-12-11');
        $this->punch($club, $amira, '2026-12-09 12:58', '2026-12-09 16:00');
        $this->punch($club, $amira, '2026-12-10 13:12', '2026-12-10 15:50');

        return [$club, $amira];
    }

    private function period(array $extra = []): array
    {
        return ['report' => 'staff-shifts', 'range' => 'custom', 'from' => '2026-12-01', 'to' => '2026-12-31'] + $extra;
    }

    public function test_the_sheet_summarises_each_employee_and_lists_her_days(): void
    {
        [$club, $amira] = $this->busy();

        $this->actingAs($this->owner($club))->get(route('club.reports.show', $this->period(['employee_id' => $amira->id])))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('data.summary.0.name', 'أميرة')
                ->where('data.summary.0.present_days', 2)
                ->where('data.summary.0.absent_days', 1)
                ->where('data.summary.0.late_minutes', 12)
                ->has('data.days', 3)
                ->where('data.days.1.state', 'done')
                ->where('data.days.1.late', 12)
                ->where('data.days.2.state', 'absent'));
    }

    public function test_the_sheet_exports_its_sheets(): void
    {
        [$club] = $this->busy();

        $csv = $this->actingAs($this->owner($club))->get(route('club.reports.export', $this->period(['format' => 'csv'])))->assertOk()->streamedContent();

        $this->assertStringContainsString('أميرة', $csv);
        $this->assertStringContainsString('غائبة', $csv);
    }

    public function test_reception_cannot_open_it(): void
    {
        [$club] = $this->busy();

        $this->actingAs($this->staff($club, 'reception'))->get(route('club.reports.show', $this->period()))->assertForbidden();
    }
}
