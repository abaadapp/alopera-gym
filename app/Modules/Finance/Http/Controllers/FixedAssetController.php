<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Core\Auth\PermissionRegistry;
use App\Core\Notifications\StaffNotifier;
use App\Core\Support\BusinessRuleException;
use App\Core\Support\Files\SafeFiles;
use App\Core\Support\Money;
use App\Core\Support\NumberSequence;
use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\TenantContext;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\FixedAsset;
use App\Modules\Finance\Models\FixedAssetMaintenance;
use App\Modules\Inventory\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «الأصول الثابتة» (2026-12-11): the register of the club's equipment and furniture. Viewing with assets.view; adding,
 * editing, retiring and recording a maintenance with assets.manage (the routes). No depreciation, no journal entry.
 */
class FixedAssetController extends Controller
{
    /** The warranty «ending soon» and the maintenance «due» windows of the list's filters, in days. */
    private const WARRANTY_SOON = 30;

    private const MAINTENANCE_SOON = 7;

    public function index(Request $request): Response
    {
        $query = $this->filtered($request);
        $today = CarbonImmutable::today();

        return Inertia::render('Finance/Assets/Index', [
            'assets' => (clone $query)->with('branch:id,name', 'supplier:id,name')->orderBy('number')
                ->paginate(in_array($request->integer('per_page'), [30, 50, 100], true) ? $request->integer('per_page') : 30)->withQueryString()
                ->through(fn (FixedAsset $a) => $this->row($a, $today)),
            'totals' => ['count' => (clone $query)->count(), 'cost' => Money::normalize((string) ((clone $query)->sum('cost') ?? 0))],
            'filters' => $request->only('q', 'branch_id', 'category', 'status', 'warranty', 'maintenance', 'per_page'),
        ] + $this->formOptions($request));
    }

    public function show(Request $request, FixedAsset $fixedAsset): Response
    {
        $fixedAsset->load('branch:id,name', 'supplier:id,name', 'creator:id,name');

        return Inertia::render('Finance/Assets/Show', [
            'asset' => $this->row($fixedAsset, CarbonImmutable::today()) + [
                'interval' => $fixedAsset->maintenance_interval_months,
                'retired_on' => $fixedAsset->retired_on?->toDateString(),
                'retired_reason' => $fixedAsset->retired_reason,
                'file_name' => $fixedAsset->file_name,
                'file_is_image' => str_starts_with((string) $fixedAsset->file_mime, 'image/'),
                'created_by' => $fixedAsset->creator?->name,
            ],
            'maintenances' => $fixedAsset->maintenances()->with('recorder:id,name')->orderByDesc('done_on')->orderByDesc('id')->get()
                ->map(fn (FixedAssetMaintenance $m) => [
                    'id' => $m->id, 'done_on' => $m->done_on->toDateString(), 'description' => $m->description, 'cost' => $m->cost,
                    'performed_by' => $m->performed_by, 'recorded_by' => $m->recorder?->name,
                ]),
            'maintenanceCost' => Money::normalize((string) ($fixedAsset->maintenances()->sum('cost') ?? 0)),
        ] + $this->formOptions($request));
    }

    public function store(Request $request, TenantContext $tenants, BranchContext $branches): RedirectResponse
    {
        $data = $this->validated($request);
        $asset = DB::transaction(function () use ($request, $tenants, $branches, $data) {
            $asset = new FixedAsset($data);
            $asset->number = NumberSequence::next('fixed_asset');
            $asset->branch_id = $branches->assign($data['branch_id'] ?? null);
            $asset->created_by = $asset->updated_by = $request->user()->id;
            $this->attach($asset, $request->file('file'), $tenants);
            $asset->save();

            return $asset;
        });

        return redirect()->route('club.fixed-assets.show', $asset)->with('success', 'تمت إضافة الأصل '.$asset->number);
    }

    public function update(Request $request, FixedAsset $fixedAsset, TenantContext $tenants): RedirectResponse
    {
        $this->assertNotRetired($fixedAsset, 'لا يُعدَّل');
        $data = $this->validated($request, $fixedAsset);
        DB::transaction(function () use ($request, $tenants, $fixedAsset, $data) {
            $fixedAsset->fill($data);
            $fixedAsset->updated_by = $request->user()->id;
            $previous = $fixedAsset->file_path;
            if ($this->attach($fixedAsset, $request->file('file'), $tenants)) {
                SafeFiles::deleteAfterCommit($previous);
            }
            $fixedAsset->save();
        });

        return back()->with('success', 'تم حفظ الأصل.');
    }

    public function retire(Request $request, FixedAsset $fixedAsset, StaffNotifier $notifier): RedirectResponse
    {
        $this->assertNotRetired($fixedAsset, 'مستبعد من قبل');
        $data = $request->validate([
            'retired_on' => ['required', 'date', 'before_or_equal:today'],
            'retired_reason' => ['required', 'string', 'max:255'],
        ]);
        $fixedAsset->forceFill($data + ['status' => FixedAsset::RETIRED, 'updated_by' => $request->user()->id])->save();
        // Nothing more to warn about.
        $notifier->resolve('asset:'.$fixedAsset->id.':*');

        return back()->with('success', 'تم استبعاد الأصل '.$fixedAsset->number.'.');
    }

    /**
     * A maintenance done: logged, and the next one moved to the latest maintenance's date plus the asset's interval (no
     * interval: the one that was due is done, so no next date). An asset under maintenance is back in service.
     */
    public function storeMaintenance(Request $request, FixedAsset $fixedAsset, StaffNotifier $notifier): RedirectResponse
    {
        $data = $request->validate([
            'done_on' => ['required', 'date', 'before_or_equal:today'],
            'description' => ['required', 'string', 'max:500'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'performed_by' => ['nullable', 'string', 'max:160'],
        ]);

        DB::transaction(function () use ($request, $fixedAsset, $data) {
            $asset = FixedAsset::whereKey($fixedAsset->id)->lockForUpdate()->firstOrFail();
            $this->assertNotRetired($asset, 'لا تُسجَّل عليه صيانة');

            $log = new FixedAssetMaintenance(['done_on' => $data['done_on'], 'description' => $data['description'],
                'cost' => isset($data['cost']) && $data['cost'] !== '' ? Money::normalize($data['cost']) : null, 'performed_by' => $data['performed_by'] ?? null]);
            $log->fixed_asset_id = $asset->id;
            $log->recorded_by = $request->user()->id;
            $log->save();

            $latest = CarbonImmutable::parse($asset->maintenances()->max('done_on'));
            $asset->next_maintenance_on = $asset->maintenance_interval_months ? $latest->addMonthsNoOverflow($asset->maintenance_interval_months) : null;
            if ($asset->status === FixedAsset::UNDER_MAINTENANCE) {
                $asset->status = FixedAsset::IN_SERVICE;
            }
            $asset->updated_by = $request->user()->id;
            $asset->save();
        });
        $notifier->resolve('asset:'.$fixedAsset->id.':maintenance:*');

        return back()->with('success', 'تم تسجيل الصيانة.');
    }

    public function file(FixedAsset $fixedAsset): StreamedResponse
    {
        abort_unless($fixedAsset->file_path && Storage::disk('local')->exists($fixedAsset->file_path), 404);

        return Storage::disk('local')->download($fixedAsset->file_path, $fixedAsset->file_name ?: basename($fixedAsset->file_path));
    }

    /** @return Builder<FixedAsset> */
    private function filtered(Request $request): Builder
    {
        $today = CarbonImmutable::today();
        $status = $request->string('status')->toString();

        return BranchContext::scope(FixedAsset::query())
            ->when($request->integer('branch_id'), fn ($q, $branch) => app(BranchContext::class)->narrow($q, $branch))
            ->when($request->string('category')->toString(), fn ($q, $category) => $q->where('category', $category))
            ->when(match ($status) {
                'all' => null,
                FixedAsset::IN_SERVICE, FixedAsset::UNDER_MAINTENANCE, FixedAsset::RETIRED => $status,
                default => 'active',
            }, fn ($q, $s) => $s === 'active' ? $q->where('status', '!=', FixedAsset::RETIRED) : $q->where('status', $s))
            ->when($request->string('warranty')->toString() === 'ending', fn ($q) => $q->whereBetween('warranty_until', [$today->toDateString(), $today->addDays(self::WARRANTY_SOON)->toDateString()]))
            ->when($request->string('maintenance')->toString() === 'due', fn ($q) => $q->where('status', '!=', FixedAsset::RETIRED)->where('next_maintenance_on', '<=', $today->addDays(self::MAINTENANCE_SOON)->toDateString()))
            ->when($request->string('q')->toString(), fn ($q, $t) => $q->where(fn ($w) => $w->where('name', 'ilike', '%'.addcslashes($t, '%_\\').'%')
                ->orWhere('number', 'ilike', '%'.addcslashes($t, '%_\\').'%')->orWhere('serial_number', 'ilike', '%'.addcslashes($t, '%_\\').'%')));
    }

    /** @return array<string, mixed> */
    private function row(FixedAsset $a, CarbonImmutable $today): array
    {
        $retired = $a->isRetired();

        return $a->only('id', 'number', 'name', 'category', 'location', 'serial_number', 'cost', 'status', 'branch_id', 'supplier_id', 'supplier_name', 'notes') + [
            'branch' => $a->branch?->name,
            'supplier' => $a->supplier?->name ?? $a->supplier_name,
            'purchase_date' => $a->purchase_date?->toDateString(),
            'warranty_until' => $a->warranty_until?->toDateString(),
            'maintenance_interval_months' => $a->maintenance_interval_months,
            'next_maintenance_on' => $a->next_maintenance_on?->toDateString(),
            'has_file' => $a->file_path !== null,
            'warranty_ending' => ! $retired && $a->warranty_until && $a->warranty_until->betweenIncluded($today, $today->addDays(self::WARRANTY_SOON)),
            'warranty_ended' => $a->warranty_until !== null && $a->warranty_until->lt($today),
            'maintenance_due' => $a->status === FixedAsset::IN_SERVICE && $a->next_maintenance_on && $a->next_maintenance_on->lte($today->addDays(self::MAINTENANCE_SOON)),
            'maintenance_overdue' => $a->status === FixedAsset::IN_SERVICE && $a->next_maintenance_on && $a->next_maintenance_on->lt($today),
        ];
    }

    /** The choices the page's filters and forms offer. @return array<string, mixed> */
    private function formOptions(Request $request): array
    {
        return [
            'branches' => app(BranchContext::class)->choices(),
            'categories' => FixedAsset::query()->whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
            // Suppliers belong to the sales & inventory module; without it the asset takes a supplier's name only.
            'suppliers' => PermissionRegistry::moduleEnabled('inventory') ? Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name']) : [],
            'statuses' => FixedAsset::STATUSES,
            'canManage' => $request->user()->can('assets.manage'),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?FixedAsset $asset = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'category' => ['nullable', 'string', 'max:80'],
            'branch_id' => ['nullable', ...app(BranchContext::class)->rule($asset?->branch_id)],
            'location' => ['nullable', 'string', 'max:120'],
            'serial_number' => ['nullable', 'string', 'max:120'],
            'purchase_date' => ['nullable', 'date', 'before_or_equal:today'],
            'cost' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'supplier_id' => ['nullable', TenantRule::exists('suppliers')->whereNull('deleted_at')],
            'supplier_name' => ['nullable', 'string', 'max:160'],
            'warranty_until' => ['nullable', 'date'],
            'maintenance_interval_months' => ['nullable', 'integer', 'min:1', 'max:120'],
            'next_maintenance_on' => ['nullable', 'date', 'required_with:maintenance_interval_months'],
            // Retired only by retiring, with its date and reason.
            'status' => ['required', Rule::in([FixedAsset::IN_SERVICE, FixedAsset::UNDER_MAINTENANCE])],
            'notes' => ['nullable', 'string', 'max:2000'],
            'file' => ['nullable', 'file', 'max:'.config('gym.max_document_kb'), 'mimes:pdf,jpg,jpeg,png,webp'],
        ]);
        $data['cost'] = Money::normalize($data['cost']);
        $data['category'] = isset($data['category']) ? trim($data['category']) ?: null : null;
        // A supplier of the list, or a name written in: not both.
        if (! empty($data['supplier_id'])) {
            $data['supplier_name'] = null;
        }
        unset($data['file']);
        // Edited without a branch field: the asset keeps its branch.
        if ($asset && ! $request->has('branch_id')) {
            unset($data['branch_id']);
        }

        return $data;
    }

    /** Stores a new photo or document on the private disk: true when one was given. */
    private function attach(FixedAsset $asset, ?UploadedFile $file, TenantContext $tenants): bool
    {
        if (! $file) {
            return false;
        }
        $asset->forceFill([
            'file_path' => SafeFiles::putUpload($file, 'tenants/'.$tenants->require()->id.'/fixed-assets'),
            'file_name' => mb_substr($file->getClientOriginalName(), 0, 200),
            'file_mime' => $file->getMimeType(),
            'file_size' => $file->getSize(),
        ]);

        return true;
    }

    private function assertNotRetired(FixedAsset $asset, string $what): void
    {
        if ($asset->isRetired()) {
            throw new BusinessRuleException('asset.retired', 'الأصل '.$asset->number.' مستبعد: '.$what.'.');
        }
    }
}
