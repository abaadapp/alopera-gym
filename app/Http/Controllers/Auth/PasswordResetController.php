<?php

namespace App\Http\Controllers\Auth;

use App\Core\Tenancy\HomeGym;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Inertia\Inertia;
use Inertia\Response;

class PasswordResetController extends Controller
{
    public function request(): Response
    {
        return Inertia::render('Auth/ForgotPassword');
    }

    public function email(Request $request): RedirectResponse
    {
        $request->validate(['email' => ['required', 'email']]);
        $email = strtolower($request->string('email'));
        // A demo club account (gym:demo-staff) may sign in with an address that is someone else's real inbox: no link
        // is mailed for it; the demo's owner gives a new password (gym:demo-staff --reset-passwords).
        if (! HomeGym::isDemo(DB::table('users')->where('email', $email)->value('tenant_id'))) {
            Password::broker('users')->sendResetLink(['email' => $email]);
        }

        // Same answer whether or not the account exists.
        return back()->with('success', 'إن كان البريد مسجّلًا ستصلك رسالة لإعادة تعيين كلمة المرور.');
    }

    public function reset(Request $request, string $token): Response
    {
        return Inertia::render('Auth/ResetPassword', ['token' => $token, 'email' => (string) $request->query('email')]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ]);

        $status = Password::broker('users')->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
                event(new PasswordReset($user));
            }
        );

        return $status === Password::PASSWORD_RESET
            ? redirect()->route('login')->with('success', 'تم تغيير كلمة المرور. سجّل الدخول.')
            : back()->withErrors(['email' => 'رابط إعادة التعيين غير صالح أو منتهي.']);
    }
}
