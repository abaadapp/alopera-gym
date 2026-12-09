<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Audit\AuditLogger;
use App\Core\Papers\PaperFormat;
use App\Core\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Modules\Finance\Http\Controllers\InvoiceController;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Services\LoyaltyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Loyalty points: the club's rules (settings.manage), and a member's points turned into a code or adjusted (members.manage). */
class LoyaltyController extends Controller
{
    public function edit(TenantContext $tenants): Response
    {
        return Inertia::render('Club/Settings/Loyalty', [
            'settings' => LoyaltyService::settings($tenants->require()),
            'kinds' => array_intersect_key(InvoiceController::CATEGORY_LABELS, LoyaltyService::DEFAULTS['earn_on']),
        ]);
    }

    public function update(Request $request, TenantContext $tenants, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['boolean'],
            'points_per_omr' => ['required', 'integer', 'min:1', 'max:1000'],
            'value_per_100' => ['required', 'numeric', 'min:0.001', 'max:1000'],
            'min_redeem' => ['required', 'integer', 'min:1', 'max:100000'],
            'expiry_months' => ['required', 'integer', 'min:0', 'max:60'],
            'code_days' => ['required', 'integer', 'min:1', 'max:365'],
            'earn_on' => ['array'],
            'earn_on.*' => ['boolean'],
        ], [], ['points_per_omr' => 'النقاط لكل ريال', 'value_per_100' => 'قيمة 100 نقطة', 'min_redeem' => 'أقل استبدال', 'expiry_months' => 'مدة الصلاحية', 'code_days' => 'صلاحية الكود']);

        $tenant = $tenants->require();
        $before = LoyaltyService::settings($tenant);
        $after = [
            'enabled' => (bool) ($data['enabled'] ?? false),
            'points_per_omr' => (int) $data['points_per_omr'],
            'value_per_100' => number_format((float) $data['value_per_100'], 3, '.', ''),
            'min_redeem' => (int) $data['min_redeem'],
            'expiry_months' => (int) $data['expiry_months'],
            'code_days' => (int) $data['code_days'],
            'earn_on' => collect(LoyaltyService::DEFAULTS['earn_on'])->mapWithKeys(fn ($on, $kind) => [$kind => (bool) ($data['earn_on'][$kind] ?? false)])->all(),
        ];
        $tenant->forceFill(['settings' => array_replace($tenant->settings ?? [], ['loyalty' => $after])])->save();
        $audit->logChanges('loyalty.settings_changed', $tenant, $before, $after);

        return back()->with('success', 'حُفظت إعدادات نقاط الولاء.');
    }

    public function redeem(Request $request, Member $member, LoyaltyService $loyalty): RedirectResponse
    {
        $data = $request->validate(['points' => ['required', 'integer', 'min:1']], [], ['points' => 'النقاط']);
        $coupon = $loyalty->redeem($member, (int) $data['points']);

        $value = PaperFormat::money($coupon->value, app(TenantContext::class)->require()->currency);

        return back()->with('success', "استُبدلت {$data['points']} نقطة بكود خصم {$coupon->code} بقيمة {$value}، صالح حتى {$coupon->valid_until->locale('ar')->translatedFormat('j F Y')}.");
    }

    public function adjust(Request $request, Member $member, LoyaltyService $loyalty): RedirectResponse
    {
        $data = $request->validate(['points' => ['required', 'integer', 'between:-100000,100000'], 'note' => ['required', 'string', 'max:200']], [], ['points' => 'النقاط', 'note' => 'السبب']);
        $loyalty->adjust($member, (int) $data['points'], $data['note']);

        return back()->with('success', 'عُدّل رصيد النقاط.');
    }
}
