<?php

namespace Tests\Feature;

use App\Core\Support\BusinessRuleException;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Models\TrainingLog;
use App\Modules\Gym\Models\TrainingMeasurement;
use App\Modules\Gym\Models\TrainingProfile;
use App\Modules\Gym\Models\TrainingProgram;
use App\Modules\Gym\Services\TrainingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\BuildsNutrition;
use Tests\TestCase;

/**
 * The training file (2026-12-10): one per member — the health questionnaire, the measurements and fitness tests, the
 * program in versions that are never changed, the session log (closing her private session when it is one). Health
 * text is encrypted at rest and every write is audited by its event alone.
 */
class TrainingFileTest extends TestCase
{
    use BuildsClubs, BuildsNutrition, RefreshDatabase;

    /** @return array{Tenant, User, Trainer, Member, PtSubscription} */
    private function trainee(): array
    {
        $club = $this->club();
        [$user, $trainer] = $this->nutritionist($club, 'trainer');
        $member = $this->member($club);
        $subscription = $this->nutritionSubscription($club, $member, $trainer, sessions: 8, service: 'training');

        return [$club, $user, $trainer, $member, $subscription];
    }

    /** @return array<string, mixed> */
    private function programForm(string $first = 'سكوات'): array
    {
        return ['title' => 'تقسيم يومين', 'goal' => 'strength', 'starts_on' => now()->toDateString(), 'instructions' => 'إحماء عشر دقائق',
            'days' => [
                ['name' => 'اليوم الأول', 'focus' => 'الجزء السفلي', 'exercises' => [
                    ['name' => $first, 'sets' => 3, 'reps' => '10-12', 'weight' => '20 كجم', 'rest' => '60ث', 'notes' => 'ظهر مستقيم'],
                    ['name' => '', 'sets' => null, 'reps' => '', 'weight' => '', 'rest' => '', 'notes' => ''],
                ]],
                ['name' => 'اليوم الثاني', 'focus' => '', 'exercises' => [['name' => 'ضغط', 'sets' => 3, 'reps' => '8']]],
                ['name' => '', 'focus' => '', 'exercises' => []],
            ]];
    }

    public function test_her_trainer_fills_the_health_file_encrypted_and_audited(): void
    {
        [$club, $user, , $member] = $this->trainee();

        $this->actingAs($user)->put(route('club.training.profile', $member->id), [
            'goal' => 'rehab', 'fitness_level' => 'beginner', 'injuries' => 'رباط الركبة اليسرى', 'medications' => 'Ventolin',
            'conditions' => ['asthma', 'joints'], 'doctor_clearance' => true, 'days_per_week' => 3, 'height_cm' => 162, 'limitations' => 'لا قفز',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($user)->put(route('club.training.profile', $member->id), ['goal' => 'fly'])->assertSessionHasErrors('goal');
        $this->actingAs($user)->put(route('club.training.profile', $member->id), ['goal' => 'fitness', 'conditions' => ['flu']])->assertSessionHasErrors('conditions.0');

        $profile = $this->asTenant($club, fn () => TrainingProfile::where('member_id', $member->id)->sole());
        $this->assertSame(['asthma', 'joints'], $profile->conditions);
        $this->assertSame('رباط الركبة اليسرى', $profile->injuries);
        $this->assertTrue($profile->doctor_clearance);
        foreach (['injuries' => 'رباط الركبة اليسرى', 'medications' => 'Ventolin', 'limitations' => 'لا قفز'] as $column => $plain) {
            $raw = DB::table('gym_training_profiles')->where('id', $profile->id)->value($column);
            $this->assertNotSame($plain, $raw);
            $this->assertStringNotContainsString($plain, $raw);
        }

        $logs = DB::table('audit_logs')->where('event', 'training.profile_saved')->get();
        $this->assertCount(1, $logs);
        $this->assertSame($member->id, (int) $logs[0]->subject_id);
        $this->assertStringNotContainsString('Ventolin', $logs[0]->old_values.$logs[0]->new_values.$logs[0]->properties);
        // Not written by the models either (they are not Auditable).
        $this->assertSame(0, DB::table('audit_logs')->where('event', 'like', 'training\\_%')->count());

        $this->actingAs($user)->get(route('club.training.show', $member->id))->assertInertia(fn (Assert $page) => $page
            ->where('profile.goal', 'rehab')
            ->where('profile.injuries', 'رباط الركبة اليسرى')
            ->where('profile.doctor_clearance', true));
    }

    public function test_measurements_show_her_progress_and_an_empty_one_is_refused(): void
    {
        [$club, $user, , $member] = $this->trainee();
        $this->actingAs($user)->put(route('club.training.profile', $member->id), ['goal' => 'weight_loss', 'height_cm' => 165]);

        $this->actingAs($user)->post(route('club.training.measurements.store', $member->id), ['weight_kg' => 82, 'pushups' => 5, 'measured_on' => now()->subMonth()->toDateString()])
            ->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('club.training.measurements.store', $member->id), ['weight_kg' => 80, 'pushups' => 12, 'plank_seconds' => 45, 'note' => 'تحسّن واضح'])
            ->assertSessionHasNoErrors();
        // Nothing measured, out of range, a fraction of a push-up: refused.
        $this->actingAs($user)->post(route('club.training.measurements.store', $member->id), ['note' => 'بلا قياس'])->assertSessionHasErrors('weight_kg');
        $this->actingAs($user)->post(route('club.training.measurements.store', $member->id), ['weight_kg' => 800])->assertSessionHasErrors('weight_kg');
        $this->actingAs($user)->post(route('club.training.measurements.store', $member->id), ['pushups' => 2.5])->assertSessionHasErrors('pushups');

        $this->asTenant($club, function () use ($member) {
            $this->assertSame(2, TrainingMeasurement::where('member_id', $member->id)->count());
            $this->assertNotSame('تحسّن واضح', DB::table('gym_training_measurements')->whereNotNull('note')->value('note'));
        });
        $this->assertSame(2, DB::table('audit_logs')->where('event', 'training.measurement_added')->count());

        $this->actingAs($user)->get(route('club.training.show', $member->id))->assertInertia(fn (Assert $page) => $page
            ->has('measurements', 2)
            ->where('measurements.0.weight_kg', 82)
            ->where('measurements.0.pushups', 5)
            ->where('measurements.1.weight_kg', 80)
            ->where('measurements.1.pushups', 12)
            ->where('measurements.1.plank_seconds', 45)
            ->where('measurements.1.bmi', 29.4)
            ->where('measurements.1.note', 'تحسّن واضح'));
        $this->actingAs($user)->get(route('club.training.index'))->assertInertia(fn (Assert $page) => $page
            ->where('members.data.0.last_measured_on', now()->toDateString()));

        // The service refuses it too.
        $this->expectException(BusinessRuleException::class);
        $this->asTenant($club, fn () => app(TrainingService::class)->addMeasurement($member, ['note' => 'x', 'weight_kg' => null]));
    }

    public function test_the_program_is_versioned_and_its_history_kept(): void
    {
        [$club, $user, , $member] = $this->trainee();

        $this->actingAs($user)->post(route('club.training.programs.store', $member->id), $this->programForm())->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('club.training.programs.store', $member->id), $this->programForm('اندفاع'))->assertSessionHasNoErrors();
        // No day with an exercise, a ninth day, an end before the start: refused.
        $this->actingAs($user)->post(route('club.training.programs.store', $member->id), ['days' => [['name' => '', 'exercises' => []]]])->assertSessionHasErrors('days');
        $this->actingAs($user)->post(route('club.training.programs.store', $member->id), ['days' => []])->assertSessionHasErrors('days');
        $this->actingAs($user)->post(route('club.training.programs.store', $member->id), ['starts_on' => '2026-12-10', 'ends_on' => '2026-12-01'] + $this->programForm())->assertSessionHasErrors('ends_on');

        [$first, $second] = $this->asTenant($club, fn () => TrainingProgram::where('member_id', $member->id)->orderBy('version')->get()->all());
        $this->assertSame([1, 2], [$first->version, $second->version]);
        // Empty exercise rows and empty days are dropped; version 1 is as it was saved.
        $this->assertCount(2, $first->days);
        $this->assertSame([['name' => 'سكوات', 'sets' => 3, 'reps' => '10-12', 'weight' => '20 كجم', 'rest' => '60ث', 'notes' => 'ظهر مستقيم']], $first->days[0]['exercises']);
        $this->assertSame('اندفاع', $second->days[0]['exercises'][0]['name']);
        $this->assertSame(2, DB::table('audit_logs')->where('event', 'training.program_saved')->count());

        $this->actingAs($user)->get(route('club.training.show', $member->id))->assertInertia(fn (Assert $page) => $page
            ->where('program.version', 2)
            ->where('program.days.0.exercises.0.name', 'اندفاع')
            ->has('versions', 2)
            ->where('versions.1.version', 1));
        $this->actingAs($user)->get(route('club.training.programs.print', $first->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Gym/Training/ProgramPrint')
            ->where('program.version', 1)
            ->where('program.days.0.exercises.0.name', 'سكوات')
            ->where('member', $member->full_name));

        // A saved version is never changed.
        $this->expectException(\LogicException::class);
        $this->asTenant($club, fn () => $first->update(['instructions' => 'changed']));
    }

    public function test_a_log_on_her_session_closes_it_once(): void
    {
        [$club, $user, , $member, $subscription] = $this->trainee();
        $program = $this->asTenant($club, fn () => app(TrainingService::class)->newProgram($member, $this->programForm()));
        $session = $this->followUp($club, $subscription, CarbonImmutable::now()->subHour());

        $log = fn (array $extra = []) => $this->actingAs($user)->post(route('club.training.logs.store', $member->id), $extra + [
            'pt_session_id' => $session->id, 'program_id' => $program->id, 'effort' => 7, 'notes' => 'ألم خفيف في الكتف',
            'exercises' => [['name' => 'سكوات', 'sets' => 3, 'reps' => '12', 'weight' => '22 كجم'], ['name' => '']],
        ]);

        $log()->assertRedirect()->assertSessionHasNoErrors();
        $this->asTenant($club, function () use ($session, $subscription) {
            $this->assertSame(PtSession::COMPLETED, $session->fresh()->status);
            $this->assertSame(1, $subscription->fresh()->sessions_used);
            $saved = TrainingLog::where('pt_session_id', $session->id)->sole();
            $this->assertSame([['name' => 'سكوات', 'sets' => 3, 'reps' => '12', 'weight' => '22 كجم', 'notes' => null]], $saved->exercises);
            $this->assertSame($session->starts_at->toDateString(), $saved->logged_on->toDateString());
            $this->assertSame('ألم خفيف في الكتف', $saved->notes);
            $this->assertNull($session->fresh()->notes);
        });
        $this->assertNotSame('ألم خفيف في الكتف', DB::table('gym_training_logs')->value('notes'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'training.log_recorded', 'subject_id' => $member->id]);

        // One log per session: the second is refused, and the session is not counted twice.
        $log()->assertSessionHasErrors('pt_session_id');
        $this->asTenant($club, function () use ($subscription) {
            $this->assertSame(1, TrainingLog::count());
            $this->assertSame(1, $subscription->fresh()->sessions_used);
        });

        $this->actingAs($user)->get(route('club.training.show', $member->id))->assertInertia(fn (Assert $page) => $page
            ->has('logs', 1)
            ->where('logs.0.effort', 7)
            ->where('logs.0.program_version', 1)
            ->where('logs.0.pt_session_id', $session->id)
            ->has('sessions', 0));
    }

    public function test_a_session_not_hers_or_not_started_is_not_logged(): void
    {
        [$club, $user, $trainer, $member, $subscription] = $this->trainee();
        $colleague = $this->asTenant($club, fn () => Trainer::create(['name' => 'زميلة']));
        $theirs = $this->nutritionSubscription($club, $member, $colleague, service: 'training');
        $colleagues = $this->followUp($club, $theirs, CarbonImmutable::now()->subHour());
        $later = $this->followUp($club, $subscription, CarbonImmutable::now()->addDay());
        $other = $this->member($club);
        $otherSub = $this->nutritionSubscription($club, $other, $trainer, service: 'training');
        $otherSession = $this->followUp($club, $otherSub, CarbonImmutable::now()->subHour());

        // Another trainer's session with the same member: not hers to log.
        $this->actingAs($user)->post(route('club.training.logs.store', $member->id), ['pt_session_id' => $colleagues->id, 'notes' => 'x'])->assertNotFound();
        // Her own session of another member, sent under this member: not found.
        $this->actingAs($user)->post(route('club.training.logs.store', $member->id), ['pt_session_id' => $otherSession->id, 'notes' => 'x'])->assertNotFound();
        // Hers, not started yet: closing early is the management's (pt.close_early), so nothing is kept.
        $this->actingAs($user)->post(route('club.training.logs.store', $member->id), ['pt_session_id' => $later->id, 'notes' => 'x'])->assertSessionHasErrors();

        $this->asTenant($club, function () use ($colleagues, $later) {
            $this->assertSame(0, TrainingLog::count());
            $this->assertSame(PtSession::SCHEDULED, $colleagues->fresh()->status);
            $this->assertSame(PtSession::SCHEDULED, $later->fresh()->status);
        });

        // A log on its own, without a session, on the day she gives.
        $this->actingAs($user)->post(route('club.training.logs.store', $member->id), ['logged_on' => now()->subDays(2)->toDateString(), 'effort' => 11])->assertSessionHasErrors('effort');
        $this->actingAs($user)->post(route('club.training.logs.store', $member->id), ['logged_on' => now()->subDays(2)->toDateString(), 'effort' => 6, 'exercises' => [['name' => 'مشي', 'notes' => '20 دقيقة']]])
            ->assertSessionHasNoErrors();
        $this->asTenant($club, fn () => $this->assertSame(now()->subDays(2)->toDateString(), TrainingLog::sole()->logged_on->toDateString()));

        // The open sessions of her own packages are on her file (the colleague's package stays the colleague's).
        $this->actingAs($user)->get(route('club.training.show', $member->id))->assertInertia(fn (Assert $page) => $page
            ->has('sessions', 1)
            ->where('sessions.0.id', $later->id)
            ->where('sessions.0.can_log', true)
            ->where('sessions.0.started', false));
    }

    public function test_the_portal_shows_her_current_program_only(): void
    {
        $club = $this->club();
        [$user, $trainer] = $this->nutritionist($club, 'trainer');
        $member = $this->member($club, ['password' => 'secret123']);
        $this->activeMembership($club, $member);
        $this->nutritionSubscription($club, $member, $trainer, service: 'training');

        $this->actingAs($user);
        $this->asTenant($club, function () use ($member) {
            $service = app(TrainingService::class);
            $service->saveProfile($member, ['goal' => 'rehab', 'injuries' => 'سرّي: الركبة', 'height_cm' => 160]);
            $service->addMeasurement($member, ['weight_kg' => 70, 'pushups' => 10, 'note' => 'ملاحظة المدربة']);
            $service->newProgram($member, $this->programForm('النسخة الأولى'));
            $service->newProgram($member, $this->programForm('النسخة الثانية'));
            $service->addLog($member, ['notes' => 'سجل خاص', 'effort' => 5]);
        });
        auth('web')->logout();

        $this->actingAs($member, 'member');
        $response = $this->get(route('portal.training', ['club' => $club->slug]))->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Portal/Training')
            ->where('program.version', 2)
            ->where('program.days.0.exercises.0.name', 'النسخة الثانية')
            ->has('measurements', 1)
            ->where('measurements.0.weight_kg', 70)
            ->where('measurements.0.pushups', 10)
            ->missing('measurements.0.note')
            ->missing('profile')
            ->missing('logs')
            ->where('member.training', true));
        $content = $response->getContent();
        foreach (['النسخة الأولى', 'سرّي: الركبة', 'ملاحظة المدربة', 'سجل خاص'] as $private) {
            $this->assertStringNotContainsString($private, $content);
        }

        // A member with no training package: no tab, no page.
        $other = $this->member($club, ['password' => 'secret123']);
        $this->activeMembership($club, $other);
        $this->actingAs($other, 'member');
        $this->get(route('portal.dashboard', ['club' => $club->slug]))->assertInertia(fn (Assert $page) => $page->where('member.training', false));
        $this->get(route('portal.training', ['club' => $club->slug]))->assertNotFound();
    }
}
