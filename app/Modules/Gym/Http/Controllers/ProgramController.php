<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Support\Images\ImageRule;
use App\Core\Support\Images\ImageUpload;
use App\Core\Support\ImageStore;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Models\Booking;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Program;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ProgramController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Gym/Programs/Index', [
            'programs' => Program::withCount('schedules')->orderBy('sort')->orderBy('name')->get()->map(fn (Program $p) => $p->only(
                'id', 'name', 'name_en', 'slug', 'category', 'level', 'description', 'description_en', 'color', 'duration_minutes', 'default_capacity', 'price', 'is_public', 'in_programs_section', 'is_active', 'sort', 'schedules_count'
            ) + ['image_url' => $p->imageUrl(), 'image_download_url' => $p->image_path ? route('club.programs.image', $p) : null, 'image_has_original' => ImageStore::hasOriginal($p->image_path)]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $data['slug'] = $this->slug($data['name']);
        $program = new Program(collect($data)->except(['image', 'image_preview', 'image_direct'])->all());
        $image = ImageUpload::from($request, 'image');
        if (! $image) {
            $program->save();
        } else {
            ImageStore::commit(null, ImageStore::store($image, 'programs'), function (string $path) use ($program) {
                $program->image_path = $path;
                $program->save();
            });
        }

        return back()->with('success', 'تمت إضافة البرنامج.');
    }

    /** The image as it was uploaded, for download. */
    public function image(Program $program): \Symfony\Component\HttpFoundation\Response
    {
        return ImageStore::download($program->image_path, $program->name);
    }

    public function update(Request $request, Program $program): RedirectResponse
    {
        $data = $this->validated($request, $program);
        $program->fill(collect($data)->except(['image', 'image_preview', 'image_direct'])->all());
        $image = ImageUpload::from($request, 'image');
        if (! $image) {
            $program->save();
        } else {
            // The new image is stored and saved first; the old files go only after that worked. A refused image
            // shows its reason on the field and saves nothing.
            ImageStore::replace($program->image_path, $image, 'programs', null, function (string $path) use ($program) {
                $program->image_path = $path;
                $program->save();
            });
        }

        return back()->with('success', 'تم حفظ البرنامج.');
    }

    /**
     * A deleted program takes no booking, so its classes ahead that members have booked would be left refusing them
     * («هذا البرنامج موقوف») with the members still booked. Those classes are cancelled first (which gives the members
     * their credit back and tells them), or the program is paused instead: a pause keeps its bookings (#140). Under a
     * lock on the program, which a booking reads under a share lock, so none slips in between the check and the delete.
     *
     * Its classes ahead that nobody booked are cancelled with it, in the same transaction (owner's decision, 2026-12-09):
     * nobody is told, as nobody is booked; its past classes stay for the records. Its weekly slots are all stopped
     * already (an active one refuses the delete), the timetable's run makes no class for a deleted program, and a slot
     * cannot be saved again for one (ScheduleController).
     */
    public function destroy(Program $program): RedirectResponse
    {
        if ($program->schedules()->where('is_active', true)->exists()) {
            return back()->with('error', 'البرنامج مستخدم في الجدول الأسبوعي. أوقف حصصه أولًا.');
        }

        [$booked, $cancelled] = DB::transaction(function () use ($program) {
            Program::whereKey($program->id)->lockForUpdate()->first();
            $ahead = fn () => ClassSession::where('program_id', $program->id)->where('status', ClassSession::SCHEDULED)->where('starts_at', '>', now());
            $booked = $ahead()->whereHas('bookings', fn ($b) => $b->where('status', Booking::BOOKED))->count();
            if ($booked > 0) {
                return [$booked, 0];
            }
            $cancelled = $ahead()->update(['status' => ClassSession::CANCELLED, 'cancel_reason' => 'حُذف البرنامج']);
            $program->update(['is_active' => false]);
            $program->delete();

            return [0, $cancelled];
        });

        return $booked > 0
            ? back()->with('error', 'لهذا البرنامج حصص قادمة فيها حجوزات ('.match (true) {
                $booked === 1 => 'حصة واحدة', $booked === 2 => 'حصتان', $booked <= 10 => $booked.' حصص', default => $booked.' حصة',
            }.'). ألغي هذه الحصص أولًا، أو أوقفي البرنامج بدل حذفه فتبقى حجوزاته.')
            : back()->with('success', $cancelled > 0 ? 'تم حذف البرنامج، وأُلغيت حصصه القادمة التي لم يحجزها أحد.' : 'تم حذف البرنامج.');
    }

    private function slug(string $name): string
    {
        $base = Str::slug($name) ?: 'program';
        $slug = $base;
        $i = 2;
        while (Program::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Program $program = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'category' => ['required', 'in:class,program,pt'],
            'level' => ['required', 'in:'.implode(',', Program::LEVELS)],
            'description' => ['nullable', 'string', 'max:3000'],
            'name_en' => ['nullable', 'string', 'max:120'],
            'description_en' => ['nullable', 'string', 'max:3000'],
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'duration_minutes' => ['required', 'integer', 'min:10', 'max:300'],
            'default_capacity' => ['required', 'integer', 'min:1', 'max:500'],
            // Its price on a customer invoice; empty: not billed until set (owner's decision, 2026-11-21).
            'price' => ['nullable', 'numeric', 'decimal:0,3', 'min:0.001', 'max:99999'],
            'is_public' => ['boolean'],
            // Absent (the list's quick show/hide button): left as it is.
            'in_programs_section' => ['sometimes', 'boolean'],
            'is_active' => ['boolean'],
            'sort' => ['nullable', 'integer'],
            'image' => ImageRule::rules(),
            'image_preview' => ImageRule::previewRules(),
            'image_direct' => ImageRule::ticketRules(),
        ]);
    }
}
