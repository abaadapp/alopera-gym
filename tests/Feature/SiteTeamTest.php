<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Gym\Models\Booking;
use App\Modules\Gym\Models\ClassSchedule;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Program;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\BookingService;
use App\Modules\Gym\Services\ScheduleService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The team of trainers and nutritionists (owner's request, 2026-12-02): each has a role and a job title, the site shows
 * them in two groups (public and active only, in the panel's order), the lists that pick a person carry the role, a
 * class without a trainer works everywhere, and a hidden program leaves the site only.
 */
class SiteTeamTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function person(Tenant $club, array $attributes): Trainer
    {
        return $this->asTenant($club, fn () => Trainer::create($attributes + ['is_public' => true, 'is_active' => true]));
    }

    /** @return array<string, mixed> */
    private function home(Tenant $club, string $prefix = ''): array
    {
        auth()->logout();

        return $this->get('/c/'.$club->slug.$prefix)->assertOk()->viewData('page')['props'];
    }

    /** @param array<string, mixed> $props @return array<string, mixed> */
    private function teamFeed(array $props): array
    {
        return collect($props['page']['sections'])->firstWhere('type', 'trainers')['feed'];
    }

    public function test_the_panel_saves_role_title_and_english_words_and_keeps_the_role_when_not_sent(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);

        $this->actingAs($owner)->post(route('club.trainers.store'), [
            'name' => 'منى', 'name_en' => 'Mona', 'role' => 'nutritionist', 'title' => 'أخصائية تغذية علاجية', 'title_en' => 'Clinical nutritionist',
            'bio' => 'نبذة', 'bio_en' => 'Bio', 'sort' => 2, 'is_public' => true, 'is_active' => true,
        ])->assertSessionHasNoErrors();
        $mona = $this->asTenant($club, fn () => Trainer::where('name', 'منى')->firstOrFail());
        $this->assertSame(['nutritionist', 'أخصائية تغذية علاجية', 'Clinical nutritionist', 'Bio', 2], [$mona->role, $mona->title, $mona->title_en, $mona->bio_en, $mona->sort]);

        // A form that does not send the role leaves it as it is; a new record without one is a trainer.
        $this->actingAs($owner)->put(route('club.trainers.update', $mona), ['name' => 'منى', 'is_public' => false, 'is_active' => true])->assertSessionHasNoErrors();
        $this->assertSame('nutritionist', $this->asTenant($club, fn () => $mona->fresh()->role));
        $this->actingAs($owner)->post(route('club.trainers.store'), ['name' => 'سارة'])->assertSessionHasNoErrors();
        $this->assertSame('trainer', $this->asTenant($club, fn () => Trainer::where('name', 'سارة')->value('role')));

        $this->actingAs($owner)->post(route('club.trainers.store'), ['name' => 'خطأ', 'role' => 'manager'])->assertSessionHasErrors('role');

        $this->actingAs($owner)->get(route('club.trainers.index'))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('roles', Trainer::ROLES)
            ->where('trainers', fn ($list) => collect($list)->firstWhere('name', 'منى')['role'] === 'nutritionist' && collect($list)->firstWhere('name', 'منى')['title_en'] === 'Clinical nutritionist'));
    }

    public function test_the_lists_that_pick_a_person_carry_her_role_and_old_records_read_as_trainers(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        // A record from before roles: the column's default makes it a trainer.
        $old = $this->person($club, ['name' => 'قديمة']);
        $this->person($club, ['name' => 'منى', 'role' => 'nutritionist']);
        $this->assertSame('trainer', $this->asTenant($club, fn () => $old->fresh()->role));
        $this->assertSame('nutritionist', Trainer::roleForService('nutrition'));
        $this->assertSame('trainer', Trainer::roleForService('training'));

        $roles = fn ($list) => collect($list)->pluck('role', 'name')->all() === ['قديمة' => 'trainer', 'منى' => 'nutritionist'];
        $this->actingAs($owner)->get(route('club.pt-packages.index'))->assertInertia(fn (AssertableInertia $p) => $p->where('trainers', $roles));
        $this->actingAs($owner)->get(route('club.pt.index'))->assertInertia(fn (AssertableInertia $p) => $p->where('trainers', $roles));
        $this->actingAs($owner)->get(route('club.schedule.index'))->assertInertia(fn (AssertableInertia $p) => $p->where('trainers', $roles));
        $this->actingAs($owner)->get(route('club.sessions.index'))->assertInertia(fn (AssertableInertia $p) => $p->where('trainers', $roles));
        $member = $this->member($club);
        $this->actingAs($owner)->get(route('club.members.show', $member))->assertInertia(fn (AssertableInertia $p) => $p->where('trainers', $roles));
    }

    public function test_the_site_shows_trainers_then_nutritionists_public_and_active_only_in_the_panels_order(): void
    {
        $club = $this->club();
        $this->person($club, ['name' => 'ريم', 'sort' => 2, 'title' => 'مدربة لياقة', 'phone' => '96899998888', 'email' => 'private@team.test']);
        $this->person($club, ['name' => 'نورة', 'sort' => 1, 'bio' => 'نبذة نورة']);
        $this->person($club, ['name' => 'منى', 'role' => 'nutritionist', 'title' => 'أخصائية تغذية']);
        $this->person($club, ['name' => 'مخفية', 'is_public' => false]);
        $this->person($club, ['name' => 'موقوفة', 'is_active' => false, 'role' => 'nutritionist']);

        $props = $this->home($club);
        $feed = $this->teamFeed($props);
        $this->assertSame(['trainer', 'nutritionist'], array_column($feed['groups'], 'role'));
        $this->assertSame(['نورة', 'ريم'], array_column($feed['groups'][0]['trainers'], 'name'));
        $this->assertSame(['منى'], array_column($feed['groups'][1]['trainers'], 'name'));
        $this->assertSame(['المدربات', 'أخصائيات التغذية'], array_column($feed['groups'], 'label'));
        $this->assertSame('مدربة لياقة', $feed['groups'][0]['trainers'][1]['title']);
        $this->assertSame('نبذة نورة', $feed['groups'][0]['trainers'][0]['bio']);
        // No photo is no photo: the page draws her initial, nothing stands in for it.
        $this->assertNull($feed['groups'][0]['trainers'][0]['photo_url']);
        $this->assertSame(['نورة', 'ريم', 'منى'], array_column($feed['trainers'], 'name'));

        $json = json_encode($props, JSON_UNESCAPED_UNICODE);
        foreach (['مخفية', 'موقوفة', 'private@team.test', '96899998888'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $json);
        }

        $this->get('/c/'.$club->slug.'/trainers')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('groups.0.role', 'trainer')->where('groups.0.trainers.0.name', 'نورة')->where('groups.0.trainers.1.name', 'ريم')
            ->where('groups.1.role', 'nutritionist')->where('groups.1.trainers.0.name', 'منى')->missing('groups.2')
            ->where('chrome.team_labels.nutritionist', 'أخصائيات التغذية'));
    }

    public function test_the_limit_is_per_group_so_no_group_is_pushed_off_the_section(): void
    {
        $club = $this->club();
        foreach (range(1, 5) as $i) {
            $this->person($club, ['name' => "مدربة $i", 'sort' => $i]);
        }
        $this->person($club, ['name' => 'منى', 'role' => 'nutritionist', 'sort' => 99]);

        $feed = $this->teamFeed($this->home($club));
        // The starting section's limit is 4: four trainers, and the nutritionist is still there.
        $this->assertCount(4, $feed['groups'][0]['trainers']);
        $this->assertSame(['منى'], array_column($feed['groups'][1]['trainers'], 'name'));
        // The team page shows everyone.
        $this->get('/c/'.$club->slug.'/trainers')->assertInertia(fn (AssertableInertia $p) => $p->has('groups.0.trainers', 5)->has('groups.1.trainers', 1));
    }

    public function test_only_nutritionists_make_one_group_and_the_english_site_shows_the_english_words(): void
    {
        $club = $this->club();
        $this->person($club, ['name' => 'منى', 'name_en' => 'Mona', 'role' => 'nutritionist', 'title' => 'أخصائية تغذية', 'title_en' => 'Nutritionist', 'bio' => 'نبذة', 'bio_en' => 'Bio']);

        $feed = $this->teamFeed($this->home($club));
        $this->assertSame(['nutritionist'], array_column($feed['groups'], 'role'));
        $this->assertSame('أخصائية تغذية', $feed['groups'][0]['trainers'][0]['title']);

        $english = $this->home($club, '/en');
        $feed = $this->teamFeed($english);
        $this->assertSame(['Mona', 'Nutritionist', 'Bio'], [$feed['groups'][0]['trainers'][0]['name'], $feed['groups'][0]['trainers'][0]['title'], $feed['groups'][0]['trainers'][0]['bio']]);
        $this->assertSame('Nutritionists', $feed['groups'][0]['label']);
        $this->assertSame('Training & nutrition team', collect($english['page']['sections'])->firstWhere('type', 'trainers')['data']['title']);
    }

    public function test_the_team_section_title_is_the_owners_content(): void
    {
        $club = $this->club();
        $this->person($club, ['name' => 'نورة']);
        $props = $this->actingAs($this->owner($club))->get(route('club.website.edit'))->assertOk()->viewData('page')['props'];
        [$doc, $version] = [$props['doc'], $props['version']];
        $this->assertSame('فريق التدريب والتغذية', collect($doc['sections'])->firstWhere('type', 'trainers')['data']['title']);
        foreach ($doc['sections'] as &$s) {
            if ($s['type'] === 'trainers') {
                $s['data']['title'] = 'فريقنا';
                $s['data']['trainers_label'] = 'الكوتشات';
            }
        }
        unset($s);
        $this->actingAs($this->owner($club))->put(route('club.website.draft.save'), ['doc' => $doc, 'version' => $version])->assertSessionHasNoErrors();
        $this->actingAs($this->owner($club))->post(route('club.website.publish'), ['version' => $version + 1])->assertSessionHasNoErrors();

        $section = collect($this->home($club)['page']['sections'])->firstWhere('type', 'trainers');
        $this->assertSame('فريقنا', $section['data']['title']);
        $this->assertSame('الكوتشات', $section['feed']['groups'][0]['label']);
    }

    public function test_a_class_without_a_trainer_is_timetabled_generated_booked_and_shown_without_a_name(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $program = $this->program($club, ['name' => 'يوغا', 'is_public' => true]);
        $slot = ['program_id' => $program->id, 'trainer_id' => null, 'weekday' => now()->addDays(2)->dayOfWeek, 'starts_at' => '18:00', 'duration_minutes' => 60, 'is_active' => true];

        // Capacity is required, as before.
        $this->actingAs($owner)->post(route('club.schedule.store'), $slot)->assertSessionHasErrors('capacity');
        $this->actingAs($owner)->post(route('club.schedule.store'), $slot + ['capacity' => 0])->assertSessionHasErrors('capacity');
        $this->actingAs($owner)->post(route('club.schedule.store'), $slot + ['capacity' => 8])->assertSessionHasNoErrors();

        $session = $this->asTenant($club, fn () => ClassSession::orderBy('starts_at')->firstOrFail());
        $this->assertNull($session->trainer_id);
        $this->assertSame(8, (int) $session->capacity);

        $this->actingAs($owner)->get(route('club.schedule.index'))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('slots.0.trainer', null));
        $this->actingAs($owner)->get(route('club.sessions.index', ['week' => $session->starts_at->toDateString()]))->assertOk();
        $this->actingAs($owner)->get(route('club.sessions.show', $session))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('session.trainer', null));

        $member = $this->member($club);
        $this->activeMembership($club, $member);
        $booking = $this->asTenant($club, fn () => app(BookingService::class)->book($member, $session->fresh(), 'reception'));
        $this->assertSame(Booking::BOOKED, $booking->status);

        auth()->logout();
        $this->get('/c/'.$club->slug.'/schedule')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('sessions.0.program', 'يوغا')->where('sessions.0.trainer', null));
        $days = collect($this->home($club)['page']['sections'])->firstWhere('type', 'schedule')['feed']['days'];
        $this->assertNull(collect($days)->flatMap(fn ($d) => $d['sessions'])->first()['trainer']);
    }

    public function test_generating_sessions_twice_makes_each_class_once(): void
    {
        $club = $this->club();
        $program = $this->program($club);
        $schedule = $this->asTenant($club, fn () => ClassSchedule::create([
            'program_id' => $program->id, 'weekday' => now()->addDays(3)->dayOfWeek, 'starts_at' => '07:30',
            'duration_minutes' => 45, 'capacity' => 10, 'valid_from' => today(),
        ]));

        $first = $this->asTenant($club, fn () => app(ScheduleService::class)->generate(3));
        $this->assertGreaterThan(0, $first);
        $this->assertSame(0, $this->asTenant($club, fn () => app(ScheduleService::class)->generate(3)));
        $this->artisan('gym:sessions')->assertSuccessful();
        $this->artisan('gym:sessions')->assertSuccessful();

        $count = $this->asTenant($club, fn () => ClassSession::where('class_schedule_id', $schedule->id)->count());
        $this->assertSame($count, $this->asTenant($club, fn () => ClassSession::where('class_schedule_id', $schedule->id)->distinct()->count('starts_at')));
        $this->assertGreaterThanOrEqual($first, $count);

        // The database refuses a second class for the same slot, whatever makes it.
        $existing = $this->asTenant($club, fn () => ClassSession::where('class_schedule_id', $schedule->id)->firstOrFail());
        $this->expectException(UniqueConstraintViolationException::class);
        $this->asTenant($club, fn () => ClassSession::create([
            'class_schedule_id' => $schedule->id, 'program_id' => $program->id, 'starts_at' => $existing->starts_at,
            'ends_at' => $existing->ends_at, 'capacity' => 10,
        ]));
    }

    public function test_a_hidden_program_leaves_the_site_only(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $yoga = $this->program($club, ['name' => 'يوغا', 'is_public' => true]);
        $this->program($club, ['name' => 'زومبا', 'is_public' => true]);
        $plan = $this->plan($club);
        $this->asTenant($club, fn () => $plan->programs()->sync([$yoga->id]));
        $this->asTenant($club, fn () => ClassSchedule::create([
            'program_id' => $yoga->id, 'weekday' => now()->addDays(2)->dayOfWeek, 'starts_at' => '18:00', 'duration_minutes' => 60, 'capacity' => 10, 'valid_from' => today(),
        ]));
        $this->asTenant($club, fn () => app(ScheduleService::class)->generate(2));
        $session = $this->asTenant($club, fn () => ClassSession::where('program_id', $yoga->id)->orderBy('starts_at')->firstOrFail());
        $member = $this->member($club);
        $this->activeMembership($club, $member, $plan);
        $this->asTenant($club, fn () => app(BookingService::class)->book($member, $session, 'reception'));
        $before = $this->asTenant($club, fn () => [ClassSchedule::where('program_id', $yoga->id)->count(), ClassSession::where('program_id', $yoga->id)->count(), Booking::count()]);

        $this->actingAs($owner)->put(route('club.programs.update', $yoga), [
            'name' => 'يوغا', 'category' => 'class', 'level' => 'all', 'color' => '#123456', 'duration_minutes' => 60, 'default_capacity' => 10, 'is_public' => false, 'is_active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertFalse($this->asTenant($club, fn () => $yoga->fresh()->is_public));

        $programs = collect($this->home($club)['page']['sections'])->firstWhere('type', 'programs')['feed']['programs'];
        $this->assertSame(['زومبا'], array_column($programs, 'name'));
        $this->get('/c/'.$club->slug.'/programs')->assertInertia(fn (AssertableInertia $p) => $p->has('programs', 1)->where('programs.0.name', 'زومبا'));

        // In the panel nothing moved: its timetable, classes, bookings and plan are as they were.
        $this->assertSame($before, $this->asTenant($club, fn () => [ClassSchedule::where('program_id', $yoga->id)->count(), ClassSession::where('program_id', $yoga->id)->count(), Booking::count()]));
        $this->assertSame(Booking::BOOKED, $this->asTenant($club, fn () => Booking::firstOrFail()->status));
        $this->assertSame([$yoga->id], $this->asTenant($club, fn () => $plan->fresh()->programs()->pluck('gym_programs.id')->all()));
        $this->actingAs($owner)->get(route('club.programs.index'))->assertInertia(fn (AssertableInertia $p) => $p->where('programs', fn ($list) => collect($list)->contains(fn ($p) => $p['name'] === 'يوغا' && $p['is_public'] === false)));
        $this->actingAs($owner)->get(route('club.sessions.show', $session))->assertOk();
    }
}
