<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\Trainer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PtPackageController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Gym/Pt/Packages', [
            'packages' => PtPackage::with('trainer:id,name')->orderBy('sort')->orderBy('price')->get()->map(fn ($p) => $p->only('id', 'name', 'name_en', 'description', 'description_en', 'sessions_count', 'session_minutes', 'price', 'validity_days', 'validity_months',
                'trainer_id', 'service', 'is_public', 'is_active', 'features', 'features_en', 'sort', 'whatsapp_group', 'giftable') + ['trainer' => $p->trainer?->name, 'validity_label' => $p->validityLabel()]),
            'trainers' => Trainer::where('is_active', true)->orderBy('sort')->orderBy('name')->get(['id', 'name', 'role']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        PtPackage::create($this->validated($request));

        return back()->with('success', 'تمت إضافة باقة التدريب الشخصي.');
    }

    public function update(Request $request, PtPackage $ptPackage): RedirectResponse
    {
        $ptPackage->update($this->validated($request));

        return back()->with('success', 'تم الحفظ.');
    }

    public function destroy(PtPackage $ptPackage): RedirectResponse
    {
        $ptPackage->update(['is_active' => false]);
        $ptPackage->delete();

        return back()->with('success', 'تم الحذف.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'name_en' => ['nullable', 'string', 'max:120'],
            'description_en' => ['nullable', 'string', 'max:1000'],
            // 0: a package without follow-up sessions (a consultation, files only): nothing is booked on it.
            'sessions_count' => ['required', 'integer', 'min:0', 'max:200'],
            'session_minutes' => ['required', 'integer', 'min:15', 'max:240'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999'],
            // Both empty: the package does not expire. Months, when given, decide the end date (a nutrition follow-up).
            'validity_days' => ['nullable', 'integer', 'min:1', 'max:730'],
            'validity_months' => ['nullable', 'integer', 'min:1', 'max:36'],
            'features' => ['nullable', 'array', 'max:12'],
            'features.*' => ['nullable', 'string', 'max:160'],
            'features_en' => ['nullable', 'array', 'max:12'],
            'features_en.*' => ['nullable', 'string', 'max:160'],
            'sort' => ['nullable', 'integer', 'min:-1000', 'max:1000'],
            'whatsapp_group' => ['boolean'],
            'trainer_id' => ['nullable', TenantRule::exists('gym_trainers')],
            'service' => ['nullable', Rule::in(['training', 'nutrition'])],
            'is_public' => ['boolean'],
            'is_active' => ['boolean'],
            // «متاحة للإهداء» (package gifts): offered in «هدايا» and, when shown on the site, «إهداء هذه الباقة».
            'giftable' => ['boolean'],
        ]);
        $data['service'] ??= 'training';
        $data['validity_days'] ??= null;
        $data['validity_months'] ??= null;
        if ($data['validity_months'] !== null) {
            $data['validity_days'] = null; // one length, never two that disagree
        }
        $data['features'] = array_values(array_filter($data['features'] ?? [], 'filled')) ?: null;
        $data['features_en'] = array_values(array_filter($data['features_en'] ?? [], 'filled')) ?: null;
        $data['sort'] ??= 0;
        $data['whatsapp_group'] = (bool) ($data['whatsapp_group'] ?? false);

        return $data;
    }
}
