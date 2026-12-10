<?php

namespace Tests\Feature;

use App\Core\Auth\SystemRoles;
use App\Models\Role;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\TrainingAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\BuildsNutrition;
use Tests\TestCase;

/**
 * Who opens a member's training file (2026-12-10): her trainer, through a training package of hers with the member
 * (whatever its status); whoever has training.view_all, every member's. Another trainer's trainee is not found (404),
 * reception and the nutritionist have no training files at all (403).
 */
class TrainingAccessTest extends TestCase
{
    use BuildsClubs, BuildsNutrition, RefreshDatabase;

    public function test_the_roles_carry_the_training_files(): void
    {
        $roles = SystemRoles::definitions();

        $this->assertContains('training.files', $roles[SystemRoles::TRAINER]['permissions']);
        $this->assertContains('training.view_all', $roles[SystemRoles::MANAGER]['permissions']);
        foreach ([SystemRoles::RECEPTION, SystemRoles::NUTRITIONIST, SystemRoles::CASHIER] as $key) {
            $this->assertNotContains('training.files', $roles[$key]['permissions'], $key);
            $this->assertNotContains('training.view_all', $roles[$key]['permissions'], $key);
        }
    }

    public function test_the_migration_gives_an_existing_club_its_training_files(): void
    {
        $club = $this->club();
        $this->asTenant($club, function () {
            foreach (Role::whereIn('key', [SystemRoles::TRAINER, SystemRoles::MANAGER])->get() as $role) {
                // As a club stored before the training files; and a manager the owner took the nutrition pages off.
                $role->forceFill(['permissions' => array_values(array_diff($role->permissions, ['training.files', 'training.view_all', 'nutrition.view_all']))])->save();
            }
        });

        (require base_path('database/migrations/2026_12_10_000300_grant_training_files.php'))->up();

        $this->asTenant($club, function () {
            $trainer = Role::where('key', SystemRoles::TRAINER)->firstOrFail()->permissions;
            $manager = Role::where('key', SystemRoles::MANAGER)->firstOrFail()->permissions;
            $this->assertContains('training.files', $trainer);
            $this->assertNotContains('training.view_all', $trainer);
            $this->assertContains('training.view_all', $manager);
            $this->assertNotContains('nutrition.view_all', $manager);
            $this->assertNotContains('training.files', Role::where('key', SystemRoles::RECEPTION)->firstOrFail()->permissions);
            $this->assertNotContains('training.files', Role::where('key', SystemRoles::NUTRITIONIST)->firstOrFail()->permissions);
        });
        $this->assertDatabaseHas('audit_logs', ['event' => 'roles.synced', 'tenant_id' => $club->id]);
    }

    public function test_her_trainees_whatever_the_status_and_nobody_else(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club, 'trainer');
        $colleague = $this->asTenant($club, fn () => Trainer::create(['name' => 'زميلة']));

        $members = [];
        foreach ([PtSubscription::ACTIVE, PtSubscription::PENDING, PtSubscription::COMPLETED, PtSubscription::EXPIRED, PtSubscription::CANCELLED] as $status) {
            $members[$status] = $this->member($club);
            $this->nutritionSubscription($club, $members[$status], $mine, $status, service: 'training');
        }
        $theirs = $this->member($club);
        $this->nutritionSubscription($club, $theirs, $colleague, service: 'training');
        // Her nutrition follow-up with a member does not make the member her trainee.
        $nutrition = $this->member($club);
        $this->nutritionSubscription($club, $nutrition, $mine);

        $this->asTenant($club, function () use ($user, $members, $theirs, $nutrition, $club) {
            foreach ($members as $status => $member) {
                $this->assertTrue(TrainingAccess::allows($user, $member->id), $status);
            }
            $this->assertFalse(TrainingAccess::allows($user, $theirs->id));
            $this->assertFalse(TrainingAccess::allows($user, $nutrition->id));
            $this->assertTrue(TrainingAccess::allows($this->owner($club), $theirs->id));
        });

        // An account not linked to a trainer record sees nothing.
        $unlinked = $this->staff($club, 'trainer');
        $this->asTenant($club, fn () => $this->assertFalse(TrainingAccess::allows($unlinked, $members[PtSubscription::ACTIVE]->id)));
        $this->actingAs($unlinked)->get(route('club.training.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('linked', false)->has('members.data', 0));
    }

    public function test_the_list_and_the_file_follow_the_scope(): void
    {
        $club = $this->club();
        [$user, $mine] = $this->nutritionist($club, 'trainer');
        $colleague = $this->asTenant($club, fn () => Trainer::create(['name' => 'زميلة']));
        $ended = $this->member($club, ['full_name' => 'أمل المنتهية']);
        $this->nutritionSubscription($club, $ended, $mine, PtSubscription::EXPIRED, service: 'training');
        $active = $this->member($club, ['full_name' => 'سارة النشطة', 'date_of_birth' => now()->subYears(30)->toDateString()]);
        $this->nutritionSubscription($club, $active, $mine, sessions: 8, service: 'training');
        $theirs = $this->member($club, ['full_name' => 'هدى']);
        $this->nutritionSubscription($club, $theirs, $colleague, service: 'training');
        $plain = $this->member($club, ['full_name' => 'بلا باقة']);

        // Hers, the current package first.
        $this->actingAs($user)->get(route('club.training.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Gym/Training/Index')
            ->where('linked', true)
            ->where('all', false)
            ->has('members.data', 2)
            ->where('members.data.0.name', 'سارة النشطة')
            ->where('members.data.0.age', 30)
            ->where('members.data.0.subscription.remaining', 8)
            ->where('members.data.0.last_measured_on', null)
            ->where('members.data.1.name', 'أمل المنتهية'));
        $this->actingAs($user)->get(route('club.training.index', ['q' => 'سارة']))->assertInertia(fn (Assert $page) => $page->has('members.data', 1));

        $this->actingAs($user)->get(route('club.training.show', $active->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Gym/Training/Show')
            ->where('member.name', 'سارة النشطة')
            ->where('member.age', 30)
            ->has('subscriptions', 1));
        $this->actingAs($user)->get(route('club.training.show', $ended->id))->assertOk();
        $this->actingAs($user)->get(route('club.training.show', $theirs->id))->assertNotFound();
        $this->actingAs($user)->get(route('club.training.show', $plain->id))->assertNotFound();
        $this->actingAs($user)->put(route('club.training.profile', $theirs->id), ['goal' => 'fitness'])->assertNotFound();
        $this->actingAs($user)->post(route('club.training.measurements.store', $theirs->id), ['weight_kg' => 70])->assertNotFound();

        // The manager (training.view_all) sees every trainee and opens every member's file.
        $manager = $this->staff($club, 'manager');
        $this->actingAs($manager)->get(route('club.training.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('all', true)->has('members.data', 3));
        $this->actingAs($manager)->get(route('club.training.show', $theirs->id))->assertOk();
        $this->actingAs($manager)->put(route('club.training.profile', $plain->id), ['goal' => 'fitness'])->assertSessionHasNoErrors();

        // Reception and the nutritionist have no training files.
        foreach (['reception', 'nutritionist'] as $role) {
            $staff = $this->staff($club, $role);
            $this->actingAs($staff)->get(route('club.training.index'))->assertForbidden();
            $this->actingAs($staff)->get(route('club.training.show', $active->id))->assertForbidden();
            $this->actingAs($staff)->post(route('club.training.measurements.store', $active->id), ['weight_kg' => 70])->assertForbidden();
        }

        // The member page links the file for whom it opens, not for reception.
        $this->actingAs($user)->get(route('club.members.show', $active->id))->assertInertia(fn (Assert $page) => $page->where('trainingFile', true));
        $this->actingAs($user)->get(route('club.members.show', $theirs->id))->assertInertia(fn (Assert $page) => $page->where('trainingFile', false));
        $this->actingAs($this->staff($club, 'reception'))->get(route('club.members.show', $active->id))->assertInertia(fn (Assert $page) => $page->where('trainingFile', false));

        // A member of another club is not found, even by its owner.
        $other = $this->club('Other');
        $this->actingAs($this->owner($other))->get(route('club.training.show', $active->id))->assertNotFound();
    }
}
