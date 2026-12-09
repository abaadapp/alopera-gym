<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\Program;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Gym\Services\BookingService;
use App\Modules\Messaging\Models\Conversation;
use App\Modules\Messaging\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * QA batch 5b, the small findings with a behaviour behind them: the members list sorted by end date keeps members
 * without a membership at the bottom both ways (RCP-06); a second punch within the window says it was not counted
 * again, and which punch it was (RCP-14); a program with booked classes ahead is not deleted (CLS-09); the inbox list
 * shows the last reply's own state, not «delivered» for a reply still waiting (WEB-08).
 */
class QaBatch5bTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    public function test_sorting_by_end_date_puts_members_without_a_membership_last_both_ways(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $none = $this->member($club, ['full_name' => 'بلا عضوية']);
        $soon = $this->member($club, ['full_name' => 'تنتهي قريبًا']);
        $this->activeMembership($club, $soon, $this->plan($club, ['duration_value' => 1, 'duration_unit' => 'month']));
        $late = $this->member($club, ['full_name' => 'تنتهي لاحقًا']);
        $this->activeMembership($club, $late, $this->plan($club, ['name' => 'Quarter', 'duration_value' => 3, 'duration_unit' => 'month']));

        $order = fn (string $dir) => $this->actingAs($owner)->get(route('club.members.index', ['sort' => 'ends_on', 'dir' => $dir]))->assertOk()
            ->viewData('page')['props']['members']['data'];

        $this->assertSame([$late->id, $soon->id, $none->id], array_column($order('desc'), 'id'));
        $this->assertSame([$soon->id, $late->id, $none->id], array_column($order('asc'), 'id'));
    }

    public function test_a_second_punch_within_the_window_is_not_counted_and_says_so(): void
    {
        $club = $this->club();
        $account = $this->staff($club, 'reception', ['name' => 'منى']);
        $this->travelTo(now()->startOfDay()->setTime(9, 0));

        $this->actingAs($account)->post(route('club.staff-attendance.punch'))->assertSessionHas('success', 'تم تسجيل الحضور.');
        $this->travel(20)->seconds();
        $this->actingAs($account)->post(route('club.staff-attendance.punch'))
            ->assertSessionHas('success', 'سُجّل حضوركِ قبل لحظات (9:00 ص)، فلم تُحسب بصمة ثانية.');
        $this->assertSame(1, $this->asTenant($club, fn () => StaffAttendance::count()));
        $this->assertNull($this->asTenant($club, fn () => StaffAttendance::sole()->clock_out_at));

        $this->travelTo(now()->setTime(17, 0));
        $this->actingAs($account)->post(route('club.staff-attendance.punch'))->assertSessionHas('success', 'تم تسجيل الانصراف.');
        $this->travel(30)->seconds();
        $this->actingAs($account)->post(route('club.staff-attendance.punch'))
            ->assertSessionHas('success', 'سُجّل انصرافكِ قبل لحظات (5:00 م)، فلم تُحسب بصمة ثانية.');
        $this->assertSame(1, $this->asTenant($club, fn () => StaffAttendance::count()), 'no new day is opened by the repeat');
    }

    public function test_a_program_with_booked_classes_ahead_is_not_deleted(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $zumba = $this->program($club);
        $session = $this->classSession($club, $zumba);
        $member = $this->member($club);
        $this->activeMembership($club, $member);
        $this->asTenant($club, fn () => app(BookingService::class)->book($member, $session));

        $this->actingAs($owner)->delete(route('club.programs.destroy', $zumba))
            ->assertSessionHas('error', 'لهذا البرنامج حصص قادمة فيها حجوزات (حصة واحدة). ألغي هذه الحصص أولًا، أو أوقفي البرنامج بدل حذفه فتبقى حجوزاته.');
        $this->asTenant($club, function () use ($zumba) {
            $this->assertNotNull(Program::find($zumba->id), 'the program is still there');
            $this->assertTrue(Program::find($zumba->id)->is_active, 'and not paused either');
        });

        // With those classes cancelled (and a class ahead with no booking), it goes.
        $this->asTenant($club, fn () => app(BookingService::class)->cancelSession(ClassSession::find($session->id), 'test'));
        $this->classSession($club, $zumba, ['starts_at' => now()->addDays(3)->setTime(18, 0)]);
        $this->actingAs($owner)->delete(route('club.programs.destroy', $zumba))->assertSessionHas('success');
        $this->asTenant($club, fn () => $this->assertNull(Program::find($zumba->id)));
    }

    public function test_the_inbox_list_shows_the_last_replys_own_state(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        [$chat, $reply] = $this->asTenant($club, function () {
            $chat = Conversation::create(['phone' => '96891111111', 'contact_name' => 'سارة', 'last_inbound_at' => now(), 'first_inbound_at' => now(),
                'last_message_at' => now(), 'last_direction' => 'outbound', 'last_preview' => 'أهلًا', 'status' => Conversation::OPEN]);
            Message::create(['conversation_id' => $chat->id, 'direction' => 'inbound', 'source' => Message::SOURCE_CUSTOMER, 'type' => 'text',
                'to_phone' => $chat->phone, 'body' => 'سؤال', 'status' => Message::RECEIVED]);
            $reply = Message::create(['conversation_id' => $chat->id, 'direction' => 'outbound', 'source' => Message::SOURCE_PLATFORM, 'type' => 'text',
                'to_phone' => $chat->phone, 'body' => 'أهلًا', 'status' => Message::QUEUED]);

            return [$chat, $reply];
        });
        $row = fn () => collect($this->actingAs($owner)->getJson(route('club.whatsapp.feed'))->json('conversations'))->firstWhere('id', $chat->id);

        $this->assertSame('queued', $row()['last_status']);
        $this->actingAs($owner)->get(route('club.whatsapp.index'))->assertInertia(fn (Assert $page) => $page->where('conversations.0.last_status', 'queued'));

        $this->asTenant($club, fn () => $reply->forceFill(['status' => Message::READ])->save());
        $this->assertSame('read', $row()['last_status']);

        // The customer wrote last: no tick at all.
        $this->asTenant($club, fn () => Conversation::whereKey($chat->id)->update(['last_direction' => 'inbound']));
        $this->assertNull($row()['last_status']);
    }
}
