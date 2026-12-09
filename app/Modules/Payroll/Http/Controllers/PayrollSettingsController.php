<?php

namespace App\Modules\Payroll\Http\Controllers;

use App\Core\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Modules\Accounting\Models\Account;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * إعدادات الرواتب والحضور: working day, overtime rate, the default payout account, the duplicate-punch window, and the
 * grace minutes before a shift counts late or left early (2026-12-09: 0 until management sets them — no policy assumed).
 */
class PayrollSettingsController extends Controller
{
    public const DEFAULTS = ['work_hours' => 8, 'overtime_rate' => null, 'payout_account_id' => null, 'punch_window_seconds' => 60, 'late_grace_minutes' => 0, 'early_leave_grace_minutes' => 0];

    public function edit(TenantContext $tenants): Response
    {
        return Inertia::render('Club/Settings/Payroll', [
            'settings' => array_merge(self::DEFAULTS, $tenants->require()->settings['payroll'] ?? []),
            'accounts' => Account::money()->postable()->whereIn('kind', Account::PAYING_KINDS)->orderBy('code')->get(['id', 'code', 'name', 'kind']),
        ]);
    }

    public function update(Request $request, TenantContext $tenants): RedirectResponse
    {
        $data = $request->validate([
            'payout_account_id' => ['nullable', 'integer'],
            'punch_window_seconds' => ['required', 'integer', 'min:0', 'max:900'],
            'late_grace_minutes' => ['sometimes', 'integer', 'min:0', 'max:120'],
            'early_leave_grace_minutes' => ['sometimes', 'integer', 'min:0', 'max:120'],
        ], [], ['punch_window_seconds' => 'مهلة البصمة المكررة', 'late_grace_minutes' => 'مهلة التأخير', 'early_leave_grace_minutes' => 'مهلة الخروج المبكر']);
        foreach (['late_grace_minutes', 'early_leave_grace_minutes'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = (int) $data[$key];
            }
        }

        // Not sent at all: the stored account stays (array_merge below), as the hidden settings do.
        if (! empty($data['payout_account_id']) && ! Account::money()->postable()->whereIn('kind', Account::PAYING_KINDS)->whereKey($data['payout_account_id'])->exists()) {
            $data['payout_account_id'] = null;
        }

        $tenant = $tenants->require();
        $settings = $tenant->settings ?? [];
        // Daily work hours and the overtime rate are read by no calculation, so the page no longer asks for them;
        // what a club saved before is kept as it was. Overtime and deductions are entered on each payroll line.
        $settings['payroll'] = array_merge($settings['payroll'] ?? [], $data);
        $tenant->forceFill(['settings' => $settings])->save();

        return back()->with('success', 'حُفظت إعدادات الرواتب والحضور.');
    }
}
