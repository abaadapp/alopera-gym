<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * Changing one's own password (staff «حسابي») ends the sessions remembered on other devices,
 * as the reset paths already do: a «remember me» cookie copied before the change no longer signs in. The session in use
 * stays signed in.
 */
class PasswordChangeEndsRememberedSessionsTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    public function test_a_staff_member_changing_her_password_ends_her_remembered_sessions(): void
    {
        $owner = $this->owner($this->club());
        $owner->forceFill(['remember_token' => 'stolen-remember-token-value'])->save();

        $this->actingAs($owner)->put(route('club.account.password'), [
            'current_password' => 'password', 'password' => 'N3w-Pass!word-2026', 'password_confirmation' => 'N3w-Pass!word-2026',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNotSame('stolen-remember-token-value', $owner->fresh()->getRememberToken());
        $this->get(route('club.dashboard'))->assertOk(); // still signed in here
    }
}
