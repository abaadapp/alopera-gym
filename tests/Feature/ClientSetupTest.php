<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Gym\Models\ClassSchedule;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\Program;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\ScheduleService;
use App\Modules\Gym\Setup\ClientSetup;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Website\Content\SiteContent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * `gym:client-setup` (client requirements, 2026-12-02): a dry run changes nothing; --apply puts the staff, plans,
 * offers, packages, the 25 weekly classes (paused, no capacity) and the site's words in once; the demo rows are hidden
 * and stopped, never deleted; running it again adds nothing and keeps what the owner changed since.
 */
class ClientSetupTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private Tenant $club;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-06 08:00', 'Asia/Muscat')); // a Sunday
        $this->club = $this->club('Alopera');
        config(['gym.home_club' => $this->club->slug]);

        // What the live site showed: demo plans, team and timetable, and a facilities section.
        $this->plan($this->club, ['name' => 'بلس', 'price' => 45]);
        $this->asTenant($this->club, function () {
            Trainer::create(['name' => 'مدربة القوة']);
            foreach (['اللياقة والأجهزة' => 'program', 'التدريب الشخصي' => 'pt', 'التغذية' => 'program', 'HIIT' => 'class'] as $name => $category) {
                Program::create(['name' => $name, 'slug' => 'p-'.md5($name), 'category' => $category]);
            }
            $hiit = Program::where('name', 'HIIT')->first();
            ClassSchedule::create(['program_id' => $hiit->id, 'weekday' => 1, 'starts_at' => '18:30:00', 'duration_minutes' => 40, 'capacity' => 14, 'valid_from' => '2026-12-01']);
            app(ScheduleService::class)->generate(2);

            $content = app(SiteContent::class);
            $site = $content->site();
            $doc = $content->editable($site);
            $doc['sections'] = [
                ['id' => 'facilities', 'type' => 'services', 'data' => ['eyebrow' => 'خدمات النادي', 'title' => 'تمرين وتدريب وتغذية في مكان واحد']],
                ['id' => 'amenities', 'type' => 'services', 'data' => ['eyebrow' => 'المرافق', 'title' => 'كل ما تحتاجينه، في مكان واحد']],
                ['id' => 'trainers', 'type' => 'trainers', 'data' => ['title' => 'فريق التدريب']],
            ];
            $doc['header']['links'] = [['label' => 'المرافق', 'href' => '#amenities'], ['label' => 'الباقات', 'href' => '#pricing']];
            $content->saveDraft($doc, (int) $site->draft_version, $this->owner($this->club));
        });
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return $this->asTenant($this->club, fn () => [
            'plans' => MembershipPlan::count(), 'packages' => PtPackage::count(), 'trainers' => Trainer::count(),
            'employees' => Employee::count(), 'schedules' => ClassSchedule::count(), 'programs' => Program::count(),
        ]);
    }

    public function test_a_dry_run_saves_nothing(): void
    {
        $before = $this->counts();

        $this->artisan('gym:client-setup')->assertSuccessful();

        $this->assertSame($before, $this->counts());
        $this->assertTrue($this->asTenant($this->club, fn () => MembershipPlan::where('name', 'بلس')->value('is_public')));
    }

    public function test_apply_puts_the_catalogue_in_and_hides_the_demo_without_deleting_it(): void
    {
        $this->artisan('gym:client-setup', ['--apply' => true])->assertSuccessful();

        $this->asTenant($this->club, function () {
            // Plans: five regular, three opening offers, prices to three decimals, the hour pass at the door only.
            $this->assertSame(['2.000', '5.000', '10.000', '25.000', '15.000'], MembershipPlan::where('category', 'regular')->where('is_active', true)->orderBy('sort')->pluck('price')->all());
            $this->assertSame(['60.000', '110.000', '180.000'], MembershipPlan::where('category', 'offer')->orderBy('sort')->pluck('price')->all());
            $hour = MembershipPlan::where('name', 'اشتراك الساعة')->first();
            $this->assertSame(['hour', 1, 'gym'], [$hour->duration_unit, (int) $hour->duration_value, $hour->type]);
            $this->assertSame('Diamond Package', MembershipPlan::where('name', 'الماسية')->value('name_en'));
            $demo = MembershipPlan::where('name', 'بلس')->first();
            $this->assertFalse($demo->is_active);
            $this->assertFalse($demo->is_public);

            // Packages: private training without a validity, five nutrition packages; the group note on three.
            $pt = PtPackage::where('name', 'باقة التدريب الشخصي')->first();
            $this->assertSame([12, '100.000', 'training', null], [(int) $pt->sessions_count, $pt->price, $pt->service, $pt->validity_days]);
            $this->assertSame(5, PtPackage::where('service', 'nutrition')->count());
            $this->assertSame(['الباقة البرونزية', 'الباقة الفضية', 'الباقة الذهبية'], PtPackage::where('whatsapp_group', true)->orderBy('sort')->pluck('name')->all());
            $gold = PtPackage::where('name', 'الباقة الذهبية')->first();
            $this->assertSame([9, 3, '25.000'], [(int) $gold->sessions_count, (int) $gold->validity_months, $gold->price]);
            $this->assertCount(7, $gold->features);

            // Staff: seven, none with a salary or a login; the four on the team are trainers and nutritionists.
            $this->assertSame(7, Employee::count());
            $this->assertSame(0, Employee::whereNotNull('user_id')->count());
            $this->assertSame(['حنين', 'علا'], Trainer::where('role', 'trainer')->where('is_public', true)->orderBy('id')->pluck('name')->all());
            $this->assertSame(['مروة', 'ضحى'], Trainer::where('role', 'nutritionist')->orderBy('id')->pluck('name')->all());
            $this->assertNotNull(Employee::where('name', 'مروة')->value('trainer_id'));
            $this->assertNull(Employee::where('name', 'كوفا')->value('trainer_id'));
            $this->assertFalse(Trainer::where('name', 'مدربة القوة')->value('is_public'));

            // Programs: three in the programs section; the classes only on the timetable; HIIT off the site, kept.
            $this->assertEqualsCanonicalizing(['اللياقة والأجهزة', 'التدريب الشخصي', 'التغذية'], Program::listed()->pluck('name')->all());
            $this->assertSame(6, Program::where('category', 'class')->where('is_public', true)->where('in_programs_section', false)->count());
            $hiit = Program::where('name', 'HIIT')->first();
            $this->assertFalse($hiit->is_public);
            $this->assertFalse(ClassSchedule::where('program_id', $hiit->id)->value('is_active'));
            $this->assertSame(0, ClassSession::where('program_id', $hiit->id)->where('starts_at', '>', now())->count(), 'its unbooked future classes are gone');

            // Timetable: 25 slots of 45 minutes, paused, no capacity and no trainer, and no class made from them.
            $new = ClassSchedule::whereHas('program', fn ($q) => $q->where('category', 'class')->where('name', '!=', 'HIIT'));
            $this->assertSame(25, (clone $new)->count());
            $this->assertSame(0, (clone $new)->where('is_active', true)->count());
            $this->assertSame(0, (clone $new)->where(fn ($q) => $q->where('capacity', '!=', 0)->orWhereNotNull('trainer_id')->orWhere('duration_minutes', '!=', 45))->count());
            $this->assertSame([0 => 5, 1 => 5, 2 => 5, 3 => 5, 4 => 5], (clone $new)->get()->countBy('weekday')->sortKeys()->all());
            app(ScheduleService::class)->generate(2);
            $this->assertSame(0, ClassSession::whereIn('class_schedule_id', (clone $new)->pluck('id'))->count());

            // The site: a draft for the owner to publish.
            $site = app(SiteContent::class)->site();
            $draft = $site->draft;
            $this->assertSame(['facilities', 'trainers'], array_column($draft['sections'], 'id'));
            $this->assertSame('كل ما تحتاجينه في مكان واحد', $draft['sections'][0]['data']['title']);
            $this->assertSame('Everything You Need in One Place', $draft['en']['sections']['facilities']['title']);
            $this->assertSame('فريق التدريب والتغذية', $draft['sections'][1]['data']['title']);
            $this->assertSame(['#pricing'], array_column($draft['header']['links'], 'href'));
            $this->assertSame([['الأحد – الخميس', '8:00 ص – 8:00 م'], ['السبت', '10:00 ص – 6:00 م']], array_map(fn ($h) => [$h['days'], $h['hours']], $draft['contact']['hours']));
            $this->assertSame('Saturday', $draft['en']['contact']['hours'][$draft['contact']['hours'][1]['id']]['days']);
            $this->assertTrue(app(SiteContent::class)->status($site)['has_unpublished']);
        });
    }

    public function test_running_it_again_adds_nothing_and_keeps_the_owners_changes(): void
    {
        $this->artisan('gym:client-setup', ['--apply' => true])->assertSuccessful();
        $after = $this->counts();
        $this->asTenant($this->club, function () {
            MembershipPlan::where('name', 'الاشتراك الشهري الشامل')->update(['price' => '27.000']);
            Trainer::create(['name' => 'مدربة جديدة']);
            ClassSchedule::whereHas('program', fn ($q) => $q->where('name', 'ستيب'))->where('weekday', 0)->where('starts_at', '09:00:00')->update(['capacity' => 20, 'is_active' => true]);
        });

        $this->artisan('gym:client-setup', ['--apply' => true])->assertSuccessful();

        $this->assertSame($after['schedules'], $this->counts()['schedules']);
        $this->assertSame($after['plans'], $this->counts()['plans']);
        $this->assertSame($after['employees'], $this->counts()['employees']);
        $this->asTenant($this->club, function () {
            $this->assertSame('27.000', MembershipPlan::where('name', 'الاشتراك الشهري الشامل')->value('price'));
            $this->assertTrue(Trainer::where('name', 'مدربة جديدة')->value('is_public'));
            $this->assertSame(1, ClassSchedule::where('is_active', true)->where('capacity', 20)->count());
        });
    }

    public function test_the_service_reports_what_it_would_do(): void
    {
        $log = $this->asTenant($this->club, fn () => app(ClientSetup::class)->run($this->owner($this->club)));

        $this->assertContains(['area' => 'plans', 'action' => 'hidden', 'item' => 'بلس'], $log);
        $this->assertContains(['area' => 'website', 'action' => 'removed', 'item' => 'قسم المرافق'], $log);
    }
}
