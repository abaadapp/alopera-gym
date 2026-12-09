<?php

namespace Tests\Feature;

use App\Core\Support\BusinessRuleException;
use App\Models\StaffNotification;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Models\ClassSchedule;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Program;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Models\TrainerAvailability;
use App\Modules\Gym\Services\PtService;
use App\Modules\Gym\Services\ScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * CLS-02: a weekly timetable slot makes dated classes for its trainer, and those must not land on her personal-training
 * sessions. Saving a slot whose classes would overlap one of her booked PT sessions is refused, naming the first one;
 * the hourly generation of later weeks skips the one class a PT session booked since then holds, and tells the staff.
 */
class ClassSchedulePtClashTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private Tenant $gym;

    private User $owner;

    private Program $zumba;

    private Trainer $coach;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gym = $this->club();
        $this->owner = $this->owner($this->gym);
        $this->zumba = $this->program($this->gym);
        $this->coach = $this->coach('Coach');
    }

    private function coach(string $name): Trainer
    {
        return $this->asTenant($this->gym, function () use ($name) {
            $trainer = Trainer::create(['name' => $name]);
            foreach (range(0, 6) as $day) {
                TrainerAvailability::create(['trainer_id' => $trainer->id, 'weekday' => $day, 'starts_at' => '06:00', 'ends_at' => '23:00']);
            }

            return $trainer;
        });
    }

    /** Tomorrow (plus whole weeks) at this time: always on the slot's weekday, always in the future. */
    private static function at(string $time, int $weeks = 0): CarbonImmutable
    {
        return CarbonImmutable::tomorrow()->addWeeks($weeks)->setTimeFromTimeString($time);
    }

    private function ptAt(CarbonImmutable $start, Trainer $trainer): PtSession
    {
        return $this->asTenant($this->gym, function () use ($start, $trainer) {
            $package = PtPackage::create(['name' => 'PT', 'sessions_count' => 4, 'session_minutes' => 60, 'price' => 40, 'validity_days' => 120]);
            $subscription = app(PtService::class)->sell($this->member($this->gym), $package, $trainer);
            app(PaymentService::class)->record($subscription->invoice()->first(), $subscription->price, 'cash');

            return app(PtService::class)->schedule($subscription->fresh(), $start);
        });
    }

    /** @return array<string, mixed> */
    private function slotForm(string $time, ?Trainer $trainer, int $minutes = 60): array
    {
        return [
            'program_id' => $this->zumba->id, 'trainer_id' => $trainer?->id, 'weekday' => (string) self::at('00:00')->dayOfWeek,
            'starts_at' => $time, 'duration_minutes' => (string) $minutes, 'capacity' => '12', 'room' => 'A', 'is_active' => true,
        ];
    }

    private function saveSlot(string $time, ?Trainer $trainer, ?ClassSchedule $slot = null, int $minutes = 60): TestResponse
    {
        $form = $this->slotForm($time, $trainer, $minutes);

        return $slot
            ? $this->actingAs($this->owner)->put(route('club.schedule.update', $slot), $form)
            : $this->actingAs($this->owner)->post(route('club.schedule.store'), $form);
    }

    /** @return list<string> the slot's scheduled classes, as «Y-m-d H:i» */
    private function classes(): array
    {
        return $this->asTenant($this->gym, fn () => ClassSession::where('status', ClassSession::SCHEDULED)->orderBy('starts_at')
            ->get()->map(fn (ClassSession $s) => $s->starts_at->format('Y-m-d H:i'))->all());
    }

    private function ptMessage(CarbonImmutable $start): string
    {
        return 'المدرب لديه جلسة تدريب شخصي في موعد إحدى حصص هذا الجدول: '.$start->format('Y/m/d H:i').'–'.$start->addHour()->format('H:i').'.';
    }

    public function test_a_new_weekly_slot_over_a_booked_pt_session_is_refused_and_nothing_is_saved(): void
    {
        $this->ptAt(self::at('10:00', 1), $this->coach);

        $this->saveSlot('10:30', $this->coach)->assertSessionHasErrors(['trainer_id' => $this->ptMessage(self::at('10:00', 1))]);
        $this->assertSame(0, $this->asTenant($this->gym, fn () => ClassSchedule::count()));
        $this->assertSame([], $this->classes());

        // Back to back is fine, and so is another trainer, or the same slot with no trainer.
        $this->saveSlot('11:00', $this->coach)->assertSessionHasNoErrors();
        $this->saveSlot('10:00', $this->coach('Other'))->assertSessionHasNoErrors();
        $this->saveSlot('10:00', null)->assertSessionHasNoErrors();
        $this->assertSame(3, $this->asTenant($this->gym, fn () => ClassSchedule::count()));
    }

    public function test_the_first_clashing_date_is_named(): void
    {
        $this->ptAt(self::at('18:30', 2), $this->coach);
        $this->ptAt(self::at('18:00', 1), $this->coach);

        $this->saveSlot('18:00', $this->coach)->assertSessionHasErrors(['trainer_id' => $this->ptMessage(self::at('18:00', 1))]);
    }

    public function test_moving_a_slot_onto_a_pt_session_is_refused_and_the_slot_keeps_its_classes(): void
    {
        $this->saveSlot('18:00', $this->coach)->assertSessionHasNoErrors();
        $slot = $this->asTenant($this->gym, fn () => ClassSchedule::sole());
        $before = $this->classes();
        $this->ptAt(self::at('10:00'), $this->coach);

        $this->saveSlot('09:30', $this->coach, $slot)->assertSessionHasErrors(['trainer_id' => $this->ptMessage(self::at('10:00'))]);
        $this->assertSame('18:00', substr($this->asTenant($this->gym, fn () => $slot->fresh()->starts_at), 0, 5));
        $this->assertSame($before, $this->classes());

        // A longer class running into it is refused too; ending as it starts is not.
        $this->saveSlot('09:00', $this->coach, $slot, 90)->assertSessionHasErrors('trainer_id');
        $this->saveSlot('09:00', $this->coach, $slot)->assertSessionHasNoErrors();
    }

    public function test_giving_a_slot_with_a_booked_class_to_a_trainer_with_pt_then_is_refused(): void
    {
        $other = $this->coach('Other');
        $this->saveSlot('18:00', $this->coach)->assertSessionHasNoErrors();
        $slot = $this->asTenant($this->gym, fn () => ClassSchedule::sole());
        // The first class has a booking: it keeps its time and would take the slot's new trainer.
        $booked = $this->asTenant($this->gym, fn () => ClassSession::orderBy('starts_at')->first());
        $this->asTenant($this->gym, fn () => $booked->forceFill(['booked_count' => 1])->save());
        // Moved by hand to 12:00, so the slot's new time (18:00) does not meet the PT session; the booked class does.
        $this->asTenant($this->gym, fn () => $booked->forceFill(['starts_at' => self::at('12:00'), 'ends_at' => self::at('13:00')])->save());
        $this->ptAt(self::at('12:00'), $other);

        $this->saveSlot('18:00', $other, $slot)->assertSessionHasErrors(['trainer_id' => $this->ptMessage(self::at('12:00'))]);
        $this->assertSame($this->coach->id, $this->asTenant($this->gym, fn () => $booked->fresh()->trainer_id));
    }

    public function test_a_cancelled_pt_session_does_not_block_a_slot(): void
    {
        $pt = $this->ptAt(self::at('10:00', 1), $this->coach);
        $this->asTenant($this->gym, fn () => app(PtService::class)->close($pt, PtSession::CANCELLED, 'اعتذار'));

        $this->saveSlot('10:00', $this->coach)->assertSessionHasNoErrors();
        $this->assertContains(self::at('10:00', 1)->format('Y-m-d H:i'), $this->classes());
    }

    public function test_a_pt_session_cannot_be_booked_over_a_class_the_timetable_made(): void
    {
        $this->saveSlot('10:00', $this->coach)->assertSessionHasNoErrors();

        try {
            $this->ptAt(self::at('10:30'), $this->coach);
            $this->fail('Expected pt.trainer_busy');
        } catch (BusinessRuleException $e) {
            $this->assertSame('pt.trainer_busy', $e->rule);
        }
    }

    public function test_the_generation_of_later_weeks_skips_a_class_on_a_pt_session_and_tells_the_staff(): void
    {
        // The slot is saved with its four weeks of classes; then a PT session is booked in the sixth week, where no
        // class exists yet, so PtService lets it in.
        $this->saveSlot('10:00', $this->coach)->assertSessionHasNoErrors();
        $pt = $this->ptAt(self::at('10:00', 5), $this->coach);
        $this->gym->update(['settings' => ['class_session_weeks_ahead' => 7] + ($this->gym->settings ?? [])]);

        $this->artisan('gym:sessions', ['--tenant' => $this->gym->slug])->assertSuccessful();

        $classes = $this->classes();
        $this->assertNotContains(self::at('10:00', 5)->format('Y-m-d H:i'), $classes, 'No class on top of the PT session.');
        $this->assertContains(self::at('10:00', 4)->format('Y-m-d H:i'), $classes);
        $this->assertContains(self::at('10:00', 6)->format('Y-m-d H:i'), $classes, 'The weeks after it are still made.');

        $alerts = $this->asTenant($this->gym, fn () => StaffNotification::where('user_id', $this->owner->id)->where('kind', 'class')->get());
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('Zumba', $alerts[0]->text);
        $this->assertStringContainsString('تدريب شخصي', $alerts[0]->text);
        $this->assertStringContainsString(self::at('10:00', 5)->format('Y/m/d'), $alerts[0]->text);

        // The next run says it once, and does not fail.
        $this->artisan('gym:sessions', ['--tenant' => $this->gym->slug])->assertSuccessful();
        $this->assertSame(1, $this->asTenant($this->gym, fn () => StaffNotification::where('user_id', $this->owner->id)->where('kind', 'class')->count()));

        // Once the PT session is cancelled, the hour is free and the class is made.
        $this->asTenant($this->gym, fn () => app(PtService::class)->close($pt, PtSession::CANCELLED, 'اعتذار'));
        $this->asTenant($this->gym, fn () => app(ScheduleService::class)->generate(7));
        $this->assertContains(self::at('10:00', 5)->format('Y-m-d H:i'), $this->classes());
    }

    public function test_the_generate_button_says_how_many_classes_it_left_out(): void
    {
        $this->saveSlot('10:00', $this->coach)->assertSessionHasNoErrors();
        $this->ptAt(self::at('10:00', 5), $this->coach);
        $this->gym->update(['settings' => ['class_session_weeks_ahead' => 7] + ($this->gym->settings ?? [])]);

        $this->actingAs($this->owner)->post(route('club.sessions.generate'))->assertRedirect()
            ->assertSessionHas('success', 'تم توليد 2 حصة قادمة من الجدول الأسبوعي. لم تُنشأ 1 لأن المدرب لديه جلسة تدريب شخصي في وقتها (انظر التنبيهات).');
    }
}
