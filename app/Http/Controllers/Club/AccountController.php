<?php

namespace App\Http\Controllers\Club;

use App\Core\Audit\AuditLogger;
use App\Core\Support\Phone;
use App\Core\Tenancy\BranchContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «حسابي»: the signed-in staff member's own account — what they are (role, branch, permissions in short), their name
 * and phone, and their password (the current one is asked first). Their email, role and branch are set by whoever
 * manages users.
 */
class AccountController extends Controller
{
    public function show(Request $request, BranchContext $branches): Response
    {
        $user = $request->user()->loadMissing('role:id,name,key', 'branch:id,name');

        return Inertia::render('Club/Account', [
            'account' => [
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => $user->role?->name,
                'branch' => $user->branch?->name,
                'branch_locked' => ! $branches->canSwitch($user),
                'last_login_at' => $user->last_login_at?->format('Y-m-d H:i'),
                'created_at' => $user->created_at?->format('Y-m-d'),
            ],
        ]);
    }

    public function update(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'phone' => ['nullable', 'string', 'max:32', Phone::rule()],
        ]);
        $user = $request->user();
        // A phone not sent at all stays as it is; one sent empty is cleared.
        $phone = array_key_exists('phone', $data) ? ($data['phone'] ? Phone::normalize($data['phone']) : null) : $user->phone;
        $user->fill(['name' => $data['name'], 'phone' => $phone])->save();
        $audit->log('user.profile_updated', $user);

        return back()->with('success', 'تم حفظ بيانات حسابك.');
    }

    public function password(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password:web'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ], ['current_password.current_password' => 'كلمة المرور الحالية غير صحيحة.']);

        $user = $request->user();
        // A new remember token ends the sessions remembered on other devices, as a reset does; this one stays signed in.
        $user->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60)])->save();
        $audit->log('user.password_changed', $user);

        return back()->with('success', 'تم تغيير كلمة المرور.');
    }
}
