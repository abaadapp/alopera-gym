<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Models\Shift;
use App\Modules\Gym\Services\Shifts\RosterService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The shifts management defines (2026-12-09, staff_shifts.manage): name, times, work or break. New times reach the
 * generated days from tomorrow on; a shift is archived (and back), never deleted — its past days keep reading.
 */
class ShiftController extends Controller
{
    public function __construct(private readonly RosterService $roster, private readonly AuditLogger $audit) {}

    public function store(Request $request): RedirectResponse
    {
        $shift = Shift::create($this->validated($request) + ['sort' => (int) Shift::max('sort') + 1]);
        $this->audit->log('shifts.shift_saved', $shift, ['name' => $shift->name, 'times' => Shift::hm($shift->starts_at).'–'.Shift::hm($shift->ends_at), 'kind' => $shift->kind]);

        return back()->with('success', 'أُضيفت الفترة «'.$shift->name.'».');
    }

    public function update(Request $request, Shift $shift): RedirectResponse
    {
        $before = $shift->only(['name', 'kind', 'starts_at', 'ends_at', 'color']);
        $shift->update($this->validated($request));
        $this->audit->logChanges('shifts.shift_saved', $shift, $before, $shift->only(['name', 'kind', 'starts_at', 'ends_at', 'color']));
        if ($shift->wasChanged(['starts_at', 'ends_at', 'kind'])) {
            $this->roster->regenerate(RosterService::today()->addDay());
        }

        return back()->with('success', 'حُفظت الفترة. الأوقات الجديدة تسري من الغد؛ الأيام الماضية واليوم تبقى كما كانت.');
    }

    public function archive(Request $request, Shift $shift): RedirectResponse
    {
        $archived = $request->boolean('archived', true);
        $shift->update(['archived_at' => $archived ? now() : null]);
        $this->audit->log('shifts.shift_archived', $shift, ['name' => $shift->name, 'archived' => $archived]);
        $this->roster->regenerate(RosterService::today()->addDay());

        return back()->with('success', $archived ? 'أُرشفت الفترة. أيامها الماضية تبقى في السجل.' : 'أُعيدت الفترة.');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'kind' => ['required', 'in:work,break'],
            'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i', 'after:starts_at'],
            'color' => ['nullable', 'string', 'max:20'],
        ], ['ends_at.after' => 'نهاية الفترة يجب أن تكون بعد بدايتها في اليوم نفسه.'], ['name' => 'اسم الفترة', 'starts_at' => 'البداية', 'ends_at' => 'النهاية']);

        return $data;
    }
}
