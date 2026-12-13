<?php

namespace Tests\Feature;

use App\Core\Auth\PermissionRegistry;
use App\Core\Auth\SystemRoles;
use App\Core\Auth\SystemRoleSync;
use App\Core\Tenancy\SiteDomains;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Gym\Models\TeamNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * «ملاحظات الفريق» at /note (owner's request, 2026-12-12): every staff member opens the board, adds a problem to one of
 * four sections, edits a problem's text and changes its status (owner's decision, 2026-12-13); only notes.manage (the
 * owner, the manager) deletes, and sees who added or last changed a problem. A change carries the revision it was made
 * from: an older one is refused with the latest row, so two people never overwrite each other unknowingly.
 * The page polls a small feed that answers «nothing changed» until something did. Every write is in the audit trail.
 */
class TeamNotesTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const ROLES = [SystemRoles::OWNER, SystemRoles::MANAGER, SystemRoles::RECEPTION, SystemRoles::FINANCE, SystemRoles::TRAINER, SystemRoles::CASHIER, SystemRoles::NUTRITIONIST];

    private function user(Tenant $club, string $role): User
    {
        return $role === SystemRoles::OWNER ? $this->owner($club) : $this->staff($club, $role);
    }

    private function add(User $user, array $data = []): TestResponse
    {
        return $this->actingAs($user)->postJson(route('club.team-notes.store'), $data + ['section' => 'reception', 'body' => 'الطابعة لا تعمل']);
    }

    private function note(Tenant $club, array $attributes = []): TeamNote
    {
        return $this->asTenant($club, fn () => TeamNote::create($attributes + ['section' => 'admin', 'body' => 'مشكلة', 'status' => TeamNote::NEW]));
    }

    public function test_the_permissions_are_registered_and_every_system_role_opens_the_board(): void
    {
        $this->assertContains('notes.view', PermissionRegistry::all());
        $this->assertContains('notes.manage', PermissionRegistry::all());
        $this->assertContains('notes.view', SystemRoleSync::NEW);
        $this->assertContains('notes.manage', SystemRoleSync::NEW);

        $club = $this->club();
        foreach (self::ROLES as $role) {
            $user = $this->user($club, $role);
            $this->actingAs($user)->get('/note')->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('Gym/Notes')
                ->has('sections', 4)
                ->has('statuses', 4)
                ->where('canManage', in_array($role, [SystemRoles::OWNER, SystemRoles::MANAGER], true)));
            $this->add($user, ['body' => "من $role"])->assertCreated()->assertJsonPath('note.body', "من $role")->assertJsonPath('note.status', 'new');
        }

        $this->asTenant($club, function () {
            $this->assertSame(7, TeamNote::count());
        });
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $club->id, 'event' => 'notes.created', 'subject_type' => 'TeamNote']);
    }

    public function test_the_board_is_at_note_outside_the_app_prefix(): void
    {
        $this->assertSame(url('/note'), route('club.team-notes.index'));
    }

    public function test_every_staff_member_edits_and_changes_the_status_but_only_notes_manage_deletes(): void
    {
        $club = $this->club();
        $reception = $this->staff($club, SystemRoles::RECEPTION, ['name' => 'سارة الاستقبال']);
        $trainer = $this->staff($club, SystemRoles::TRAINER, ['name' => 'هند المدربة']);
        $owner = $this->owner($club);
        $id = $this->add($trainer)->json('note.id');
        $note = $this->asTenant($club, fn () => TeamNote::findOrFail($id));

        // The owner's decision (2026-12-13): anyone on the board edits a problem and changes its status, normally.
        $this->actingAs($reception)->patchJson(route('club.team-notes.update', $note), ['status' => 'in_progress', 'revision' => 1])
            ->assertOk()->assertJsonPath('note.status', 'in_progress')->assertJsonPath('note.revision', 2);
        $this->actingAs($trainer)->patchJson(route('club.team-notes.update', $note), ['body' => '  الطابعة الثانية لا تعمل  ', 'revision' => 2])
            ->assertOk()->assertJsonPath('note.body', 'الطابعة الثانية لا تعمل')->assertJsonPath('note.revision', 3);

        $this->asTenant($club, function () use ($note, $reception, $trainer) {
            $fresh = $note->fresh();
            $this->assertSame('in_progress', $fresh->status);
            $this->assertSame($reception->id, $fresh->status_changed_by);
            $this->assertNotNull($fresh->status_changed_at);
            // Who changed it last: the trainer, from the panel.
            $this->assertSame($trainer->id, $fresh->changed_by);
            $this->assertSame('panel', $fresh->changed_source);
            $this->assertNull($fresh->changed_ip_hash);
            $this->assertNotNull($fresh->changed_at);
        });
        $status = DB::table('audit_logs')->where(['event' => 'notes.status', 'subject_id' => $note->id, 'actor_id' => $reception->id])->first();
        $this->assertNotNull($status);
        $this->assertSame(['status' => 'new'], json_decode($status->old_values, true));
        $this->assertSame(['status' => 'in_progress'], json_decode($status->new_values, true));
        $this->assertSame('panel', json_decode($status->properties, true)['source']);
        $updated = DB::table('audit_logs')->where(['event' => 'notes.updated', 'subject_id' => $note->id, 'actor_id' => $trainer->id])->first();
        $this->assertSame(['body' => 'الطابعة لا تعمل'], json_decode($updated->old_values, true));
        $this->assertSame(['body' => 'الطابعة الثانية لا تعمل'], json_decode($updated->new_values, true));
        $this->assertSame('panel', json_decode($updated->properties, true)['source']);

        // Deleting stays with notes.manage: final, and the owner did not ask to open it.
        $this->actingAs($reception)->deleteJson(route('club.team-notes.destroy', $note))->assertForbidden();
        $this->actingAs($trainer)->deleteJson(route('club.team-notes.destroy', $note))->assertForbidden();
        $this->asTenant($club, fn () => $this->assertNotNull(TeamNote::find($note->id)));

        $this->actingAs($owner)->deleteJson(route('club.team-notes.destroy', $note))->assertOk();
        $this->asTenant($club, fn () => $this->assertNull(TeamNote::find($note->id)));
        $this->assertDatabaseHas('audit_logs', ['event' => 'notes.deleted', 'subject_id' => $note->id, 'actor_id' => $owner->id]);
    }

    public function test_a_change_sent_from_an_older_copy_is_refused_with_the_latest_row(): void
    {
        $club = $this->club();
        $reception = $this->staff($club, SystemRoles::RECEPTION);
        $trainer = $this->staff($club, SystemRoles::TRAINER);
        $note = $this->note($club);

        // Both opened the board at revision 1; reception saves first.
        $this->actingAs($reception)->patchJson(route('club.team-notes.update', $note), ['body' => 'نص الاستقبال', 'revision' => 1])->assertOk();

        $stale = $this->actingAs($trainer)->patchJson(route('club.team-notes.update', $note), ['body' => 'نص المدربة', 'revision' => 1])
            ->assertStatus(409)->json();
        $this->assertStringContainsString('قبل قليل', $stale['message']);
        $this->assertSame('نص الاستقبال', $stale['note']['body']);
        $this->assertSame(2, $stale['note']['revision']);
        $this->actingAs($trainer)->patchJson(route('club.team-notes.update', $note), ['status' => 'solved', 'revision' => 1])->assertStatus(409);

        $this->asTenant($club, function () use ($note) {
            $fresh = $note->fresh();
            $this->assertSame('نص الاستقبال', $fresh->body);
            $this->assertSame(TeamNote::NEW, $fresh->status);
            $this->assertSame(2, $fresh->revision);
        });
        $this->assertSame(1, DB::table('audit_logs')->where('subject_id', $note->id)->whereIn('event', ['notes.updated', 'notes.status'])->count());

        // From the latest copy it goes through; and asking for what is already there is no conflict, whatever the copy.
        $this->actingAs($trainer)->patchJson(route('club.team-notes.update', $note), ['body' => 'نص المدربة', 'revision' => 2])->assertOk()->assertJsonPath('note.revision', 3);
        $this->actingAs($reception)->patchJson(route('club.team-notes.update', $note), ['body' => 'نص المدربة', 'revision' => 1])->assertOk()->assertJsonPath('note.revision', 3);
        // A change without its copy's revision (an old page) is asked to reload.
        $this->actingAs($trainer)->patchJson(route('club.team-notes.update', $note), ['status' => 'solved'])->assertUnprocessable()->assertJsonValidationErrors(['revision' => 'أعيدي تحميل الصفحة']);
    }

    public function test_an_unchanged_status_or_text_writes_nothing(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $note = $this->note($club);

        $this->actingAs($owner)->patchJson(route('club.team-notes.update', $note), ['status' => 'new', 'body' => 'مشكلة', 'revision' => 1])->assertOk();
        $this->assertDatabaseMissing('audit_logs', ['event' => 'notes.status', 'subject_id' => $note->id]);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'notes.updated', 'subject_id' => $note->id]);
        $this->actingAs($owner)->patchJson(route('club.team-notes.update', $note), ['revision' => 1])->assertUnprocessable();
    }

    public function test_an_account_without_the_permission_is_refused(): void
    {
        $club = $this->club();
        $role = $this->asTenant($club, fn () => Role::create(['key' => 'custom-'.Str::random(4), 'name' => 'مخصص', 'permissions' => ['members.view'], 'is_system' => false, 'is_locked' => false]));
        $user = $this->staff($club, $role->key);
        $note = $this->note($club);

        $this->actingAs($user)->get('/note')->assertForbidden();
        $this->actingAs($user)->getJson(route('club.team-notes.feed'))->assertForbidden();
        $this->add($user)->assertForbidden();
        $this->actingAs($user)->patchJson(route('club.team-notes.update', $note), ['status' => 'solved', 'revision' => 1])->assertForbidden();
    }

    public function test_another_clubs_notes_are_invisible_and_untouchable(): void
    {
        $mine = $this->club('Mine');
        $other = $this->club('Other');
        $theirs = $this->note($other, ['body' => 'سرّ النادي الآخر']);
        $this->note($mine, ['body' => 'ملاحظتنا']);
        $owner = $this->owner($mine);

        $this->actingAs($owner)->get('/note')->assertOk()->assertDontSee('سرّ النادي الآخر')->assertInertia(fn (Assert $page) => $page->has('notes', 1));
        $feed = $this->actingAs($owner)->getJson(route('club.team-notes.feed'))->assertOk()->json();
        $this->assertSame(['ملاحظتنا'], array_column($feed['notes'], 'body'));

        $this->actingAs($owner)->patchJson(route('club.team-notes.update', $theirs), ['status' => 'solved', 'revision' => 1])->assertNotFound();
        $this->actingAs($owner)->deleteJson(route('club.team-notes.destroy', $theirs))->assertNotFound();
        $this->actingAs($this->staff($mine, SystemRoles::RECEPTION))->patchJson(route('club.team-notes.update', $theirs), ['body' => 'من نادٍ آخر', 'revision' => 1])->assertNotFound();
        $this->asTenant($other, fn () => $this->assertSame([TeamNote::NEW, 'سرّ النادي الآخر'], [$theirs->fresh()->status, $theirs->fresh()->body]));
    }

    public function test_adding_is_validated_in_arabic(): void
    {
        $club = $this->club();
        $reception = $this->staff($club, SystemRoles::RECEPTION);

        $this->add($reception, ['body' => '   '])->assertUnprocessable()->assertJsonValidationErrors(['body' => 'اكتبي المشكلة']);
        $this->add($reception, ['body' => str_repeat('ب', 1001)])->assertUnprocessable()->assertJsonValidationErrors(['body' => '1000']);
        $this->add($reception, ['section' => 'finance'])->assertUnprocessable()->assertJsonValidationErrors(['section' => 'القسم']);
        $this->add($reception, ['body' => str_repeat('ب', 1000)])->assertCreated();

        $owner = $this->owner($club);
        $note = $this->note($club);
        $this->actingAs($owner)->patchJson(route('club.team-notes.update', $note), ['status' => 'closed', 'revision' => 1])->assertUnprocessable()->assertJsonValidationErrors(['status' => 'الحالة']);
        $this->actingAs($owner)->patchJson(route('club.team-notes.update', $note), ['body' => '', 'revision' => 1])->assertUnprocessable()->assertJsonValidationErrors(['body']);
    }

    public function test_the_same_submission_sent_twice_adds_one_note(): void
    {
        $club = $this->club();
        $reception = $this->staff($club, SystemRoles::RECEPTION);
        $key = (string) Str::uuid();

        $first = $this->add($reception, ['client_key' => $key])->assertCreated()->json('note.id');
        $second = $this->add($reception, ['client_key' => $key])->assertSuccessful()->json('note.id');

        $this->assertSame($first, $second);
        $this->asTenant($club, fn () => $this->assertSame(1, TeamNote::count()));
    }

    public function test_adding_is_rate_limited_per_person(): void
    {
        $club = $this->club();
        $reception = $this->staff($club, SystemRoles::RECEPTION);
        $trainer = $this->staff($club, SystemRoles::TRAINER);

        for ($i = 1; $i <= 30; $i++) {
            $this->add($reception, ['body' => "ملاحظة $i"])->assertCreated();
        }
        $this->add($reception, ['body' => 'الحادية والثلاثون'])->assertStatus(429);
        $this->add($trainer, ['body' => 'من المدربة'])->assertCreated();
    }

    public function test_the_feed_says_nothing_changed_until_something_did(): void
    {
        $club = $this->club();
        $reception = $this->staff($club, SystemRoles::RECEPTION);
        $owner = $this->owner($club);

        $first = $this->actingAs($reception)->getJson(route('club.team-notes.feed'))->assertOk()->assertJsonPath('changed', true)->json();
        $this->assertSame([], $first['notes']);
        $this->actingAs($reception)->getJson(route('club.team-notes.feed', ['v' => $first['v']]))->assertOk()->assertExactJson(['v' => $first['v'], 'changed' => false]);

        $id = $this->add($reception, ['section' => 'training', 'body' => 'جهاز الجري معطل'])->json('note.id');
        $second = $this->actingAs($owner)->getJson(route('club.team-notes.feed', ['v' => $first['v']]))->assertOk()->assertJsonPath('changed', true)->json();
        $this->assertNotSame($first['v'], $second['v']);
        $this->assertSame([['id' => $id, 'section' => 'training', 'body' => 'جهاز الجري معطل', 'status' => 'new']],
            array_map(fn ($n) => array_intersect_key($n, array_flip(['id', 'section', 'body', 'status'])), $second['notes']));

        // A status change in the same second is still a change.
        $this->actingAs($owner)->patchJson(route('club.team-notes.update', $id), ['status' => 'solved', 'revision' => 1])->assertOk();
        $third = $this->actingAs($reception)->getJson(route('club.team-notes.feed', ['v' => $second['v']]))->assertJsonPath('changed', true)->json();
        $this->assertSame('solved', $third['notes'][0]['status']);

        $this->actingAs($owner)->deleteJson(route('club.team-notes.destroy', $id))->assertOk();
        $fourth = $this->actingAs($reception)->getJson(route('club.team-notes.feed', ['v' => $third['v']]))->assertJsonPath('changed', true)->json();
        $this->assertSame([], $fourth['notes']);
    }

    public function test_the_author_is_shown_to_managers_only(): void
    {
        $club = $this->club();
        $reception = $this->staff($club, SystemRoles::RECEPTION, ['name' => 'سارة الاستقبال']);
        $trainer = $this->staff($club, SystemRoles::TRAINER);
        $this->add($reception);

        $forOwner = $this->actingAs($this->owner($club))->getJson(route('club.team-notes.feed'))->json('notes.0');
        $this->assertSame('سارة الاستقبال', $forOwner['author']);

        $forTrainer = $this->actingAs($trainer)->getJson(route('club.team-notes.feed'))->json('notes.0');
        $this->assertArrayNotHasKey('author', $forTrainer);
        $this->actingAs($trainer)->get('/note')->assertDontSee('سارة الاستقبال');
    }

    public function test_managers_alone_see_who_changed_a_problem_last(): void
    {
        $club = $this->club();
        $reception = $this->staff($club, SystemRoles::RECEPTION, ['name' => 'سارة الاستقبال']);
        $trainer = $this->staff($club, SystemRoles::TRAINER);
        $owner = $this->owner($club);
        $id = $this->add($reception)->json('note.id');

        $row = fn (User $user) => collect($this->actingAs($user)->getJson(route('club.team-notes.feed'))->json('notes'))->firstWhere('id', $id);
        // Never changed: nothing to say.
        $this->assertNull($row($owner)['last_by']);
        $this->assertNull($row($owner)['last_source']);

        $this->actingAs($trainer)->patchJson(route('club.team-notes.update', $id), ['status' => 'in_progress', 'revision' => 1])->assertOk();
        $this->actingAs($reception)->patchJson(route('club.team-notes.update', $id), ['body' => 'الطابعة ما زالت معطلة', 'revision' => 2])->assertOk();

        $this->assertSame('سارة الاستقبال', $row($owner)['last_by']);
        $this->assertSame('panel', $row($owner)['last_source']);
        foreach (['last_by', 'last_source', 'author', 'source'] as $key) {
            $this->assertArrayNotHasKey($key, $row($trainer), $key);
        }
        $this->assertSame(3, $row($trainer)['revision']);
    }

    public function test_a_guest_signs_in_and_comes_back_to_the_board(): void
    {
        $club = $this->club();
        $reception = $this->staff($club, SystemRoles::RECEPTION);

        // A plain /note sends a guest to the public board (TeamNotesPublicTest); the managers' link signs in first.
        $this->get('/note?login=1')->assertRedirect(route('login'));
        $this->post(route('login.store'), ['email' => $reception->email, 'password' => 'password'])->assertRedirect(url('/note'));
    }

    public function test_the_website_domain_serves_its_own_public_board(): void
    {
        $club = $this->club();
        $club->update(['domain' => 'aloperagym.om']);
        config(['app.url' => 'https://app.aloperagym.om', 'gym.home_club' => $club->slug]);
        app(SiteDomains::class)->flush();

        // No longer moved to the panel (owner's decision, 2026-12-12: open to anyone with the link).
        $this->get('https://aloperagym.om/note')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Site/TeamNotes'));
        $this->get('https://www.aloperagym.om/note')->assertStatus(301)->assertRedirect('https://aloperagym.om/note');
        $this->postJson('https://aloperagym.om/note', ['section' => 'admin', 'body' => 'من الموقع'])->assertCreated();
        $this->get('https://app.aloperagym.om/note')->assertRedirect('https://aloperagym.om/note');
    }

    public function test_existing_clubs_system_roles_get_the_notes_permissions_once(): void
    {
        $club = $this->club();
        $keys = [SystemRoles::MANAGER, SystemRoles::RECEPTION, SystemRoles::FINANCE, SystemRoles::TRAINER, SystemRoles::CASHIER, SystemRoles::NUTRITIONIST];
        $custom = $this->asTenant($club, fn () => Role::create(['key' => 'custom-x', 'name' => 'مخصص', 'permissions' => ['members.view'], 'is_system' => false, 'is_locked' => false]));
        $roles = fn () => $this->asTenant($club, fn () => Role::whereIn('key', $keys)->get()->keyBy('key'));
        foreach ($roles() as $role) {
            // As stored before this change, and with something the owner took off earlier (must stay off).
            $role->forceFill(['permissions' => array_values(array_diff($role->permissions, ['notes.view', 'notes.manage', 'members.view']))])->save();
        }
        $before = $roles()->map(fn ($r) => $r->permissions);

        $migration = require base_path('database/migrations/2026_12_12_000200_grant_team_notes.php');
        $migration->up();
        $migration->up(); // a second run changes nothing

        $after = $roles();
        foreach ($keys as $key) {
            $expected = $key === SystemRoles::MANAGER ? ['notes.view', 'notes.manage'] : ['notes.view'];
            $this->assertEqualsCanonicalizing([...$before[$key], ...$expected], $after[$key]->permissions, $key);
            $this->assertSame(1, DB::table('audit_logs')->where(['event' => 'roles.synced', 'subject_id' => $after[$key]->id])->count(), "$key: one audit row");
        }
        $this->asTenant($club, fn () => $this->assertSame(['members.view'], $custom->fresh()->permissions));

        // And the sync command agrees: nothing left to add for the notes.
        app(SystemRoleSync::class)->sync($club);
        $synced = $roles();
        foreach ($keys as $key) {
            $this->assertSame(in_array('notes.manage', $synced[$key]->permissions, true), $key === SystemRoles::MANAGER, $key);
            $this->assertContains('notes.view', $synced[$key]->permissions, $key);
        }
    }

    public function test_the_definitions_give_every_role_the_board_and_only_the_owner_and_manager_its_management(): void
    {
        foreach (SystemRoles::definitions() as $key => $definition) {
            if ($key === SystemRoles::OWNER) {
                $this->assertSame(['*'], $definition['permissions']);

                continue;
            }
            $this->assertContains('notes.view', $definition['permissions'], $key);
            $this->assertSame($key === SystemRoles::MANAGER, in_array('notes.manage', $definition['permissions'], true), $key);
        }
    }
}
