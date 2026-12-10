<?php

namespace Tests\Feature;

use App\Core\Auth\SystemRoles;
use App\Models\Role;
use App\Models\Tenant;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipRequest;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/** Subscription requests (2026-12-10): their table, the waiting flag, and the start-date permission. */
class MembershipRequestsSchemaTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function request(Tenant $club, Membership $membership, string $status = 'pending'): MembershipRequest
    {
        $user = $this->owner($club);

        return $this->asTenant($club, fn () => MembershipRequest::create([
            'member_id' => $membership->member_id, 'membership_id' => $membership->id, 'type' => MembershipRequest::START_DATE,
            'status' => $status, 'data' => ['starts_on' => '2026-12-20'], 'reason' => 'سافرت', 'requested_by' => $user->id,
        ]));
    }

    public function test_requests_are_scoped_to_their_club(): void
    {
        $club = $this->club();
        $other = $this->club('B');
        $this->request($club, $this->activeMembership($club, $this->member($club)));

        $this->assertSame(1, $this->asTenant($club, fn () => MembershipRequest::count()));
        $this->assertSame(0, $this->asTenant($other, fn () => MembershipRequest::count()));
    }

    public function test_one_open_request_per_membership(): void
    {
        $club = $this->club();
        $membership = $this->activeMembership($club, $this->member($club));
        $this->request($club, $membership, 'rejected');
        $this->request($club, $membership);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->request($club, $membership, 'approved');
    }

    public function test_old_memberships_are_not_waiting(): void
    {
        $club = $this->club();
        $membership = $this->activeMembership($club, $this->member($club));

        $this->assertFalse($this->asTenant($club, fn () => Membership::findOrFail($membership->id)->isWaiting()));
    }

    public function test_the_migration_grants_only_start_date_to_the_manager(): void
    {
        $club = $this->club();
        $this->asTenant($club, function () {
            $manager = Role::where('key', SystemRoles::MANAGER)->firstOrFail();
            $manager->forceFill(['permissions' => array_values(array_diff($manager->permissions, ['memberships.start_date', 'nutrition.view_all']))])->save();
        });

        (require base_path('database/migrations/2026_12_10_000200_grant_start_date_to_manager.php'))->up();

        $this->asTenant($club, function () {
            $permissions = Role::where('key', SystemRoles::MANAGER)->firstOrFail()->permissions;
            $this->assertContains('memberships.start_date', $permissions);
            $this->assertNotContains('nutrition.view_all', $permissions);
            $this->assertNotContains('memberships.start_date', Role::where('key', SystemRoles::RECEPTION)->firstOrFail()->permissions);
        });
    }
}
