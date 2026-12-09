<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Gym\Models\Booking;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Services\BookingService;
use App\Modules\Messaging\Jobs\SendWhatsAppMessage;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Services\MemberNotifier;
use App\Modules\Messaging\Services\TemplateCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * CLS-04 / CLS-05: the WhatsApp messages about a booked class. The time reads as the panel writes it, in Arabic
 * («7:00 م», not «7:00 PM»), in the club's day; and when a class is moved, the message names the class as it was
 * booked (its old day and time) and then the new time — not the new time twice.
 */
class ClassChangedMessageTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private Tenant $gym;

    private Member $member;

    private ClassSession $class;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([SendWhatsAppMessage::class]);
        $this->gym = $this->club();
        $this->asTenant($this->gym, function () {
            TenantIntegration::create([
                'provider' => 'whatsapp', 'is_enabled' => true, 'public_identifier' => 'PNID-1',
                'credentials' => ['phone_number_id' => 'PNID-1', 'access_token' => 'EAAG-test'],
            ]);
            TemplateCatalog::seedDefaults();
            MessageTemplate::query()->update(['status' => 'approved']);
        });
        $this->member = $this->member($this->gym, ['full_name' => 'سارة الهنائية']);
        $this->activeMembership($this->gym, $this->member);
        $this->class = $this->classSession($this->gym, $this->program($this->gym, ['name' => 'يوغا']), ['starts_at' => self::tomorrow('19:00')]);
        $this->asTenant($this->gym, fn () => app(BookingService::class)->book($this->member, $this->class));
    }

    private static function tomorrow(string $time): CarbonImmutable
    {
        return CarbonImmutable::tomorrow()->setTimeFromTimeString($time);
    }

    private static function day(CarbonImmutable $at): string
    {
        return $at->locale('ar')->translatedFormat('l j F');
    }

    /** @return array<string, string> the values of the last message of this template, by name */
    private function values(string $key): array
    {
        return $this->asTenant($this->gym, function () use ($key) {
            $message = Message::where('template_key', $key)->latest('id')->firstOrFail();

            return array_combine((array) MessageTemplate::where('key', $key)->value('variables'), $message->template_params);
        });
    }

    private function move(string $time, array $extra = []): void
    {
        $this->actingAs($this->owner($this->gym))->put(route('club.sessions.update', $this->class), $extra + [
            'trainer_id' => null, 'room' => null, 'capacity' => 10, 'starts_at' => self::tomorrow($time)->format('Y-m-d H:i'),
        ])->assertSessionHasNoErrors();
    }

    public function test_the_booking_confirmation_gives_the_time_in_arabic(): void
    {
        $values = $this->values('booking_confirmed');

        $this->assertSame('7:00 م', $values['time']);
        $this->assertSame(self::day(self::tomorrow('19:00')), $values['date']);
    }

    public function test_a_moved_class_names_its_old_time_and_then_the_new_one(): void
    {
        $this->move('19:30');

        $values = $this->values('class_changed');
        $this->assertSame(self::day(self::tomorrow('19:00')), $values['date'], 'The class as she booked it.');
        $this->assertSame('7:00 م', $values['time'], 'The class as she booked it.');
        $this->assertSame('الموعد الجديد '.self::day(self::tomorrow('19:30')).' الساعة 7:30 م', $values['change']);
    }

    public function test_a_class_moved_to_the_morning_reads_with_the_morning_mark(): void
    {
        $this->move('08:15');

        $values = $this->values('class_changed');
        $this->assertSame('7:00 م', $values['time']);
        $this->assertStringEndsWith('الساعة 8:15 ص', $values['change']);
    }

    public function test_a_change_of_room_only_keeps_the_same_time(): void
    {
        $this->move('19:00', ['room' => 'B']);

        $values = $this->values('class_changed');
        $this->assertSame('7:00 م', $values['time']);
        $this->assertSame('القاعة: B', $values['change']);
    }

    public function test_the_reminder_and_the_cancellation_give_the_time_in_arabic(): void
    {
        $this->asTenant($this->gym, function () {
            app(MemberNotifier::class)->classReminder(Booking::firstOrFail());
            app(BookingService::class)->cancelSession($this->class, 'المدربة مريضة');
        });

        $this->assertSame('7:00 م', $this->values('class_reminder')['time']);
        $this->assertSame('7:00 م', $this->values('booking_cancelled')['time']);
    }
}
