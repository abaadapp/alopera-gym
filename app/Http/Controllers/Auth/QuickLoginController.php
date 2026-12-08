<?php

namespace App\Http\Controllers\Auth;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\QuickLogin;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/** TEMPORARY one-tap sign-in for the owner's own browsers (QuickLogin, #282). */
class QuickLoginController extends Controller
{
    /** «الدخول السريع على هذا الجهاز»: the owner unlocks the browser she is using. */
    public function unlock(Request $request, AuditLogger $audit): RedirectResponse
    {
        $owner = $request->user();
        abort_unless(QuickLogin::enabled() && $owner->isOwner(), 403);
        $audit->log('auth.quick_login_unlocked', $owner, ['days' => QuickLogin::DAYS]);

        return back()->withCookie(QuickLogin::unlock($owner))
            ->with('success', 'ظهرت أزرار الدخول السريع في صفحة الدخول على هذا المتصفح فقط، لمدة '.QuickLogin::DAYS.' يومًا.');
    }

    public function lock(Request $request, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()->isOwner(), 403);
        $audit->log('auth.quick_login_locked', $request->user());

        return back()->withCookie(QuickLogin::lock())->with('success', 'أُخفيت أزرار الدخول السريع عن هذا المتصفح.');
    }

    /** A button on the sign-in page: in as that staff member, only in a browser the owner unlocked. */
    public function login(Request $request, int $user, AuditLogger $audit): RedirectResponse
    {
        $owner = QuickLogin::owner($request);

        return $this->signIn($request, $owner, $owner ? QuickLogin::account($owner, $user) : null, $audit);
    }

    /** «معاينة: <role>»: in as that role's preview account, made on first tap (#288). */
    public function loginAsRole(Request $request, int $role, AuditLogger $audit): RedirectResponse
    {
        $owner = QuickLogin::owner($request);

        return $this->signIn($request, $owner, $owner ? QuickLogin::previewAccount($owner, $role) : null, $audit);
    }

    private function signIn(Request $request, ?User $owner, ?User $account, AuditLogger $audit): RedirectResponse
    {
        if (! $owner || ! $account) {
            return redirect()->route('login')->withCookie(QuickLogin::lock())->with('error', 'الدخول السريع غير متاح على هذا المتصفح.');
        }

        Auth::guard('web')->login($account);
        $request->session()->regenerate();
        $audit->log('auth.quick_login', $account, ['by_owner_id' => $owner->id, 'by_owner' => $owner->name]);
        Inertia::clearHistory();

        return redirect()->route($account->homeRoute());
    }
}
