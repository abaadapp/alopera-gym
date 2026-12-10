<?php

namespace Tests\Feature;

use App\Core\Auth\SystemRoles;
use App\Core\Notifications\StaffAlerts;
use App\Models\Role;
use App\Models\StaffNotification;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Events\BookingCancelled;
use App\Modules\Gym\Models\ClassSchedule;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\BookingService;
use App\Modules\Gym\Services\PtService;
use App\Modules\Gym\Services\ScheduleService;
use App\Modules\Website\Content\SectionTypes;
use App\Modules\Website\Content\SitePages;
use App\Modules\Website\Content\SiteTranslation;
use App\Modules\Website\Models\ContactMessage;
use App\Modules\Website\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The owner's decisions of 2026-12-09 (staff, classes and wording):
 *  - cancelling a personal-training session is the desk's or a manager's (it gives the member's package credit back),
 *    never the trainer's or the nutritionist's, even by a hand-made request; they still mark it done or missed;
 *  - deleting a program cancels its classes ahead that nobody booked (no message: nobody to tell), past ones stay;
 *  - the website's contact messages reach the desk: reception and the manager see and handle them, and hear of them;
 *  - the website speaks to women: «اشتركي الآن», and stored text changes only where it is still the old default.
 */
class OwnerDecisionsStaffWordsTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    // --- Personal training: cancelling is the desk's ---

    public function test_a_trainer_or_nutritionist_cannot_cancel_her_own_session_but_still_closes_it(): void
    {
        $club = $this->club();
        foreach (['trainer' => 'training', 'nutritionist' => 'nutrition'] as $role => $service) {
            [$user, $mine] = $this->trainerUser($club, $role);
            $sub = $this->ptSubscription($club, $mine, $service);
            $session = $this->ptSession($club, $sub, now()->subMinutes(10));

            $this->actingAs($user)->post(route('club.pt.close', $session), ['status' => 'cancelled', 'notes' => 'ظرف'])->assertForbidden();
            $this->asTenant($club, fn () => $this->assertSame(PtSession::SCHEDULED, $session->fresh()->status, "$role: not cancelled"));

            $this->actingAs($user)->post(route('club.pt.close', $session), ['status' => 'completed'])->assertSessionHasNoErrors();
            $this->asTenant($club, function () use ($session, $sub) {
                $this->assertSame(PtSession::COMPLETED, $session->fresh()->status);
                $this->assertSame(1, (int) $sub->fresh()->sessions_used);
            });
        }
    }

    public function test_the_desk_cancels_a_session_and_the_package_keeps_its_credit(): void
    {
        $club = $this->club();
        $trainer = $this->asTenant($club, fn () => Trainer::create(['name' => 'المدربة']));
        $sub = $this->ptSubscription($club, $trainer, 'training');
        $session = $this->ptSession($club, $sub, now()->addDay());

        $this->actingAs($this->staff($club, 'reception'))->post(route('club.pt.close', $session), ['status' => 'cancelled', 'notes' => 'طلب المشتركة'])
            ->assertSessionHasNoErrors();
        $this->asTenant($club, function () use ($session, $sub) {
            $this->assertSame(PtSession::CANCELLED, $session->fresh()->status);
            $this->assertSame(0, (int) $sub->fresh()->sessions_used);
        });
    }

    // --- Deleting a program ---

    public function test_deleting_a_program_cancels_its_unbooked_classes_ahead_and_keeps_the_past(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $zumba = $this->program($club);
        $yoga = $this->program($club, ['name' => 'Yoga']);
        $past = $this->classSession($club, $zumba, ['starts_at' => now()->subDays(2)->setTime(18, 0)]);
        $ahead = $this->classSession($club, $zumba, ['starts_at' => now()->addDays(2)->setTime(18, 0)]);
        // A class whose only booking was cancelled has nobody booked either.
        $released = $this->classSession($club, $zumba, ['starts_at' => now()->addDays(3)->setTime(18, 0)]);
        $member = $this->member($club);
        $this->activeMembership($club, $member);
        $this->asTenant($club, function () use ($member, $released) {
            $booking = app(BookingService::class)->book($member, $released);
            app(BookingService::class)->cancel($booking, true, 'test');
        });
        $other = $this->classSession($club, $yoga, ['starts_at' => now()->addDays(2)->setTime(18, 0)]);
        // A stopped weekly slot of the program (an active one refuses the delete).
        $slot = $this->asTenant($club, fn () => ClassSchedule::create([
            'program_id' => $zumba->id, 'weekday' => now()->addDays(4)->dayOfWeek, 'starts_at' => '07:00',
            'duration_minutes' => 60, 'capacity' => 12, 'valid_from' => today(), 'is_active' => false,
        ]));

        Event::fake([BookingCancelled::class]);
        $this->actingAs($owner)->delete(route('club.programs.destroy', $zumba))->assertSessionHas('success');
        Event::assertNotDispatched(BookingCancelled::class);

        $this->asTenant($club, function () use ($past, $ahead, $released, $other) {
            $this->assertSame(ClassSession::CANCELLED, $ahead->fresh()->status);
            $this->assertSame('حُذف البرنامج', $ahead->fresh()->cancel_reason);
            $this->assertSame(ClassSession::CANCELLED, $released->fresh()->status);
            $this->assertSame(ClassSession::SCHEDULED, $past->fresh()->status, 'the past stays for history');
            $this->assertSame(ClassSession::SCHEDULED, $other->fresh()->status, 'another program is not touched');
        });

        // Its slots make no class again: not the timetable's run, nor the slot switched back on.
        $this->asTenant($club, fn () => app(ScheduleService::class)->generate(3));
        $this->actingAs($owner)->put(route('club.schedule.update', $slot), [
            'program_id' => $zumba->id, 'weekday' => $slot->weekday, 'starts_at' => '07:00', 'duration_minutes' => 60, 'capacity' => 12, 'is_active' => true,
        ])->assertSessionHasErrors('program_id');
        $this->asTenant($club, function () use ($slot) {
            $this->assertSame(0, ClassSession::where('class_schedule_id', $slot->id)->count());
            $this->assertFalse((bool) $slot->fresh()->is_active);
        });
    }

    // --- Contact messages reach the desk ---

    public function test_reception_and_the_manager_see_and_handle_contact_messages_and_hear_of_them(): void
    {
        $club = $this->club();
        $reception = $this->staff($club, 'reception');
        $manager = $this->staff($club, 'manager');
        $trainer = $this->staff($club, 'trainer');
        $owner = $this->owner($club);

        $message = $this->asTenant($club, function () {
            $message = ContactMessage::create(['name' => 'سارة', 'phone' => '96891234567', 'message' => 'كم سعر الاشتراك؟']);
            app(StaffAlerts::class)->contact($message);

            return $message;
        });

        $alerted = fn ($user) => StaffNotification::withoutGlobalScopes()->where('user_id', $user->id)->where('key', 'contact:'.$message->id)->exists();
        $this->assertTrue($alerted($reception));
        $this->assertTrue($alerted($manager));
        $this->assertTrue($alerted($owner));
        $this->assertFalse($alerted($trainer));

        foreach ([$reception, $manager] as $user) {
            $this->actingAs($user)->get(route('club.website.messages'))->assertOk();
            // The website itself stays the owner's.
            $this->actingAs($user)->get(route('club.website.edit'))->assertForbidden();
        }
        $this->actingAs($trainer)->get(route('club.website.messages'))->assertForbidden();

        $this->actingAs($reception)->post(route('club.website.messages.read', $message))->assertRedirect();
        $this->asTenant($club, fn () => $this->assertSame('read', $message->fresh()->status));
        $this->assertNotNull(StaffNotification::withoutGlobalScopes()->where('user_id', $manager->id)->where('key', 'contact:'.$message->id)->value('read_at'));
    }

    public function test_a_custom_role_with_the_website_keeps_the_messages(): void
    {
        $club = $this->club();
        $role = $this->asTenant($club, fn () => Role::create(['key' => 'web', 'name' => 'الموقع', 'permissions' => ['website.manage'], 'is_system' => false]));
        $user = $this->staff($club, 'web');

        $this->actingAs($user)->get(route('club.website.messages'))->assertOk();
        $this->assertSame(['website.manage'], $role->fresh()->permissions);
    }

    public function test_an_existing_club_gives_its_desk_roles_the_contact_messages_and_nothing_else(): void
    {
        $club = $this->club();
        $roles = fn () => $this->asTenant($club, fn () => Role::whereIn('key', [SystemRoles::RECEPTION, SystemRoles::MANAGER, SystemRoles::TRAINER])->get()->keyBy('key'));
        foreach ($roles() as $role) {
            $role->forceFill(['permissions' => array_values(array_diff($role->permissions, ['website.messages', 'members.manage']))])->save();
        }
        $before = $roles()->map(fn ($r) => $r->permissions);

        $migration = require base_path('database/migrations/2026_12_09_000500_grant_contact_messages_to_the_desk.php');
        $migration->up();
        $migration->up(); // a second run changes nothing

        $after = $roles();
        foreach ([SystemRoles::RECEPTION, SystemRoles::MANAGER] as $key) {
            $this->assertEqualsCanonicalizing([...$before[$key], 'website.messages'], $after[$key]->permissions, $key);
            $this->assertNotContains('members.manage', $after[$key]->permissions, "$key: only the new permission is added");
        }
        $this->assertSame($before[SystemRoles::TRAINER], $after[SystemRoles::TRAINER]->permissions);
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $club->id, 'event' => 'roles.synced', 'subject_id' => $after[SystemRoles::RECEPTION]->id]);
    }

    // --- The website speaks to women ---

    public function test_the_site_defaults_say_ishtariki_and_keep_their_english_and_urdu(): void
    {
        $join = SitePages::defaults()['join'];
        $this->assertSame('اشتركي الآن', $join['title']);
        $this->assertSame('اختاري الباقة وأكملي بياناتكِ.', $join['subtitle']);
        $this->assertSame('ابدئي اشتراككِ', SectionTypes::get('hero')['defaults']['primary']['label']);

        $doc = ['pages' => SitePages::defaults(), 'sections' => []];
        $this->assertSame('Join now', SiteTranslation::apply($doc, 'en')['pages']['join']['title']);
        $this->assertSame('ابھی شامل ہوں', SiteTranslation::apply($doc, 'ur')['pages']['join']['title']);
    }

    public function test_stored_site_text_changes_only_where_it_is_still_the_old_default(): void
    {
        $club = $this->club();
        $doc = fn (string $joinTitle, string $heroLabel) => [
            'v' => 1,
            'pages' => ['join' => ['title' => $joinTitle, 'subtitle' => 'اختر الباقة وأكمل بياناتك.']],
            'sections' => [['id' => 'top', 'type' => 'hero', 'visible' => true, 'tone' => 'auto', 'data' => ['primary' => ['label' => $heroLabel, 'href' => '@join']]]],
        ];
        $this->asTenant($club, fn () => SiteSetting::query()->update([
            'published' => json_encode($doc('اشترك الآن', 'ابدئي عضويتكِ'), JSON_UNESCAPED_UNICODE),
            'draft' => json_encode($doc('سجّلي معنا اليوم', 'اشترك الآن يا بطلة'), JSON_UNESCAPED_UNICODE),
            'hero_cta_label' => 'اشترك الآن', 'draft_version' => 3, 'published_draft_version' => 2,
        ]));

        $migration = require base_path('app/Modules/Website/Database/migrations/2026_12_09_000600_feminine_site_calls_to_action.php');
        $migration->up();

        $site = DB::table('site_settings')->where('tenant_id', $club->id)->first();
        $published = json_decode($site->published, true);
        $draft = json_decode($site->draft, true);
        $this->assertSame('اشتركي الآن', $published['pages']['join']['title']);
        $this->assertSame('اختاري الباقة وأكملي بياناتكِ.', $published['pages']['join']['subtitle']);
        $this->assertSame('ابدئي اشتراككِ', $published['sections'][0]['data']['primary']['label']);
        // What the owner wrote herself stays as she wrote it.
        $this->assertSame('سجّلي معنا اليوم', $draft['pages']['join']['title']);
        $this->assertSame('اشترك الآن يا بطلة', $draft['sections'][0]['data']['primary']['label']);
        $this->assertSame('اشتركي الآن', $site->hero_cta_label);
        $this->assertSame(4, (int) $site->draft_version, 'the draft changed (its subtitle)');
        $this->assertSame(2, (int) $site->published_draft_version, 'a draft ahead of the site stays ahead');
    }

    /** @return array{User, Trainer} */
    private function trainerUser(Tenant $club, string $role): array
    {
        $user = $this->staff($club, $role);

        return [$user, $this->asTenant($club, fn () => Trainer::create(['name' => 'المدربة '.$user->id, 'user_id' => $user->id]))];
    }

    private function ptSubscription(Tenant $club, Trainer $trainer, string $service): PtSubscription
    {
        $member = $this->member($club);

        return $this->asTenant($club, function () use ($member, $trainer, $service) {
            $package = PtPackage::create(['name' => "{$service} package", 'service' => $service, 'sessions_count' => 4, 'price' => 40, 'validity_days' => 30]);
            $subscription = app(PtService::class)->sell($member, $package, $trainer);
            app(PaymentService::class)->record($subscription->invoice()->first(), $subscription->price, 'cash');

            return $subscription->fresh();
        });
    }

    private function ptSession(Tenant $club, PtSubscription $subscription, \DateTimeInterface $startsAt): PtSession
    {
        $start = CarbonImmutable::instance($startsAt);

        return $this->asTenant($club, fn () => PtSession::create([
            'pt_subscription_id' => $subscription->id, 'trainer_id' => $subscription->trainer_id, 'member_id' => $subscription->member_id,
            'starts_at' => $start, 'ends_at' => $start->addHour(), 'status' => PtSession::SCHEDULED,
        ]));
    }
}
