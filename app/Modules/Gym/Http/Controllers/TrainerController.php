<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Support\Images\ImageRule;
use App\Core\Support\Images\ImageUpload;
use App\Core\Support\ImageStore;
use App\Core\Support\Phone;
use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Gym\Models\Trainer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TrainerController extends Controller
{
    public function index(TenantContext $tenants): Response
    {
        return Inertia::render('Gym/Trainers/Index', [
            'trainers' => BranchContext::scope(Trainer::with(['availabilities', 'user:id,name,email']))->orderBy('sort')->orderBy('name')->get()->map(fn (Trainer $t) => $t->only(
                'id', 'name', 'name_en', 'title', 'title_en', 'phone', 'email', 'bio', 'bio_en', 'specialties', 'specialties_en', 'color', 'is_public', 'is_active', 'sort', 'user_id', 'branch_id'
            ) + [
                'role' => $t->roleKey(),
                'photo_url' => $t->photoThumbUrl(),
                'photo_download_url' => $t->photo_path ? route('club.trainers.photo', $t) : null,
                'photo_has_original' => ImageStore::hasOriginal($t->photo_path),
                'user' => $t->user?->only('id', 'name', 'email'),
                'availability' => $t->availabilities->map(fn ($a) => ['weekday' => $a->weekday, 'starts_at' => substr($a->starts_at, 0, 5), 'ends_at' => substr($a->ends_at, 0, 5)]),
            ]),
            // Staff accounts that can be linked so the trainer can sign in to her own screen.
            'users' => User::ofTenant($tenants->require()->id)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'email']),
            'branches' => app(BranchContext::class)->choices(),
            'roles' => Trainer::ROLES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $trainer = new Trainer(collect($data)->except(['photo', 'photo_preview', 'photo_direct'])->all());
        $photo = ImageUpload::from($request, 'photo');
        if (! $photo) {
            $trainer->save();
        } else {
            ImageStore::commit(null, ImageStore::store($photo, 'trainers'), function (string $path) use ($trainer) {
                $trainer->photo_path = $path;
                $trainer->save();
            });
        }

        return back()->with('success', 'تمت إضافة المدرب.');
    }

    /** The photo as it was uploaded, for download. */
    public function photo(Trainer $trainer): \Symfony\Component\HttpFoundation\Response
    {
        return ImageStore::download($trainer->photo_path, $trainer->name);
    }

    public function update(Request $request, Trainer $trainer): RedirectResponse
    {
        $data = $this->validated($request, $trainer);
        // Multipart forms drop empty arrays: a missing key means "no specialties".
        $data['specialties'] = $data['specialties'] ?? [];
        $trainer->fill(collect($data)->except(['photo', 'photo_preview', 'photo_direct'])->all());
        $photo = ImageUpload::from($request, 'photo');
        if (! $photo) {
            $trainer->save();
        } else {
            // The new photo is stored and saved first; the old files go only after that worked.
            ImageStore::replace($trainer->photo_path, $photo, 'trainers', null, function (string $path) use ($trainer) {
                $trainer->photo_path = $path;
                $trainer->save();
            });
        }

        return back()->with('success', 'تم حفظ بيانات المدرب.');
    }

    public function destroy(Trainer $trainer): RedirectResponse
    {
        $trainer->update(['is_active' => false, 'is_public' => false]);
        $trainer->delete();

        return back()->with('success', 'تم حذف المدرب.');
    }

    public function availability(Request $request, Trainer $trainer): RedirectResponse
    {
        $data = $request->validate([
            'slots' => ['array', 'max:42'],
            'slots.*.weekday' => ['required', 'integer', 'between:0,6'],
            'slots.*.starts_at' => ['required', 'date_format:H:i'],
            'slots.*.ends_at' => ['required', 'date_format:H:i', 'after:slots.*.starts_at'],
        ], ['slots.*.ends_at.after' => 'وقت النهاية يجب أن يكون بعد وقت البداية.']);

        DB::transaction(function () use ($trainer, $data) {
            $trainer->availabilities()->delete();
            foreach ($data['slots'] ?? [] as $slot) {
                $trainer->availabilities()->create($slot);
            }
        });

        return back()->with('success', 'تم حفظ أوقات توفر المدرب.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Trainer $trainer = null): array
    {
        $tenantId = app(TenantContext::class)->require()->id;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'role' => ['nullable', Rule::in(array_keys(Trainer::ROLES))],
            'title' => ['nullable', 'string', 'max:120'],
            'title_en' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:32', Phone::rule()],
            'email' => ['nullable', 'email'],
            'bio' => ['nullable', 'string', 'max:2000'],
            'specialties' => ['nullable', 'array', 'max:10'],
            'specialties.*' => ['string', 'max:60'],
            'name_en' => ['nullable', 'string', 'max:120'],
            'bio_en' => ['nullable', 'string', 'max:2000'],
            'specialties_en' => ['nullable', 'array', 'max:10'],
            'specialties_en.*' => ['string', 'max:60'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'is_public' => ['boolean'],
            'is_active' => ['boolean'],
            'sort' => ['nullable', 'integer'],
            'branch_id' => ['nullable', ...app(BranchContext::class)->rule($trainer?->branch_id)],
            'user_id' => ['nullable', Rule::exists('users', 'id')->where('tenant_id', $tenantId), Rule::unique('gym_trainers', 'user_id')->ignore($trainer?->id)],
            'photo' => ImageRule::rules(),
            'photo_preview' => ImageRule::previewRules(),
            'photo_direct' => ImageRule::ticketRules(),
        ]);

        $data['role'] = $data['role'] ?? $trainer?->roleKey() ?? Trainer::TRAINER;
        // Same format as members (968XXXXXXXX), so the number dials and links to WhatsApp correctly.
        if (filled($data['phone'] ?? null)) {
            $data['phone'] = Phone::normalize($data['phone']);
        }

        return $data;
    }
}
