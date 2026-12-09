<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Modules\Gym\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The trainer's role is view-only (QA CLS-03): she sees the members and their memberships, not what they paid or owe.
 * The page data carries no price, discount, credit, invoice or balance for her (not merely hidden by the page);
 * whoever sells memberships or sees the invoices still gets them.
 */
class TrainerSeesNoMoneyTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const MONEY = ['total', 'discount', 'credit_applied', 'invoice_id'];

    /** A member with a paid membership and a second one sold, not paid (an open invoice: a balance). */
    private function memberWithMoney($club): array
    {
        $member = $this->member($club);
        $this->activeMembership($club, $member);
        $this->asTenant($club, fn () => app(MembershipService::class)->renew($member->fresh(), $this->plan($club, ['name' => 'Next', 'price' => 40])));

        return [$member];
    }

    public function test_the_trainer_gets_no_money_on_the_member_file(): void
    {
        $club = $this->club();
        [$member] = $this->memberWithMoney($club);
        $trainer = $this->staff($club, 'trainer');

        $this->actingAs($trainer)->get(route('club.members.show', $member))->assertOk()
            ->assertInertia(function (Assert $page) {
                $props = $page->toArray()['props'];
                $this->assertArrayNotHasKey('balance', $props['member']);
                $this->assertNull($props['paymentLink']);
                $this->assertCount(2, $props['memberships']);
                foreach ($props['memberships'] as $m) {
                    foreach (self::MONEY as $key) {
                        $this->assertArrayNotHasKey($key, $m, "membership.$key reached a trainer");
                    }
                }
                $this->assertNotNull($props['member']['membership']);
                foreach (self::MONEY as $key) {
                    $this->assertArrayNotHasKey($key, $props['member']['membership'], "member.membership.$key reached a trainer");
                }
                foreach ($props['events'] as $e) {
                    $this->assertArrayNotHasKey('total', $e['data'] ?? [], 'a membership event carried its total to a trainer');
                }
            });
    }

    public function test_the_trainer_gets_no_money_on_the_memberships_list_or_the_members_list(): void
    {
        $club = $this->club();
        $this->memberWithMoney($club);
        $trainer = $this->staff($club, 'trainer');

        $this->actingAs($trainer)->get(route('club.memberships.index'))->assertOk()
            ->assertInertia(function (Assert $page) {
                $page->where('seesMoney', false);
                $rows = $page->toArray()['props']['memberships']['data'];
                $this->assertCount(2, $rows);
                foreach ($rows as $m) {
                    foreach (self::MONEY as $key) {
                        $this->assertArrayNotHasKey($key, $m, "memberships list: $key reached a trainer");
                    }
                }
            });

        $this->actingAs($trainer)->get(route('club.members.index'))->assertOk()
            ->assertInertia(function (Assert $page) {
                foreach ($page->toArray()['props']['members']['data'] as $row) {
                    foreach (self::MONEY as $key) {
                        $this->assertArrayNotHasKey($key, $row['membership'] ?? [], "members list: membership.$key reached a trainer");
                    }
                }
            });

        $this->actingAs($trainer)->getJson(route('club.members.search', ['q' => 'Member']))->assertOk()
            ->assertJsonMissingPath('0.membership.total')->assertJsonMissingPath('0.membership.invoice_id');
    }

    public function test_sorting_the_memberships_by_price_is_not_open_to_a_trainer(): void
    {
        $club = $this->club();
        $this->memberWithMoney($club);
        $trainer = $this->staff($club, 'trainer');

        // The order would tell the prices apart: without the money it is the list's own order.
        $asc = $this->actingAs($trainer)->get(route('club.memberships.index', ['sort' => 'total', 'dir' => 'asc']))->viewData('page')['props']['memberships']['data'];
        $desc = $this->actingAs($trainer)->get(route('club.memberships.index', ['sort' => 'total', 'dir' => 'desc']))->viewData('page')['props']['memberships']['data'];
        $this->assertSame(array_column($asc, 'id'), array_column($desc, 'id'));
    }

    public function test_the_memberships_file_has_no_price_column_for_a_role_that_does_not_see_the_money(): void
    {
        $club = $this->club();
        $this->memberWithMoney($club);
        // A trainer the owner lets take the lists out (members.export), still without the money.
        $role = $this->asTenant($club, fn () => Role::where('key', 'trainer')->firstOrFail());
        $this->asTenant($club, fn () => $role->forceFill(['permissions' => [...$role->permissions, 'members.export']])->save());
        $trainer = $this->staff($club, 'trainer');

        $text = $this->actingAs($trainer)->get(route('club.memberships.export', ['format' => 'csv']))->assertOk()->streamedContent();
        $head = str_getcsv(strtok(preg_replace('/^\xEF\xBB\xBF/', '', $text), "\n"), ',', '"', '');
        $this->assertNotContains('الإجمالي', $head);
        $this->assertContains('الحصص', $head);

        $text = $this->actingAs($this->owner($club))->get(route('club.memberships.export', ['format' => 'csv']))->assertOk()->streamedContent();
        $this->assertContains('الإجمالي', str_getcsv(strtok(preg_replace('/^\xEF\xBB\xBF/', '', $text), "\n"), ',', '"', ''));
    }

    public function test_reception_finance_cashier_and_owner_still_see_the_money(): void
    {
        $club = $this->club();
        [$member] = $this->memberWithMoney($club);

        foreach ([$this->owner($club), $this->staff($club, 'reception'), $this->staff($club, 'finance')] as $user) {
            $this->actingAs($user)->get(route('club.members.show', $member))->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('member.balance', '40.000')
                    ->has('memberships.0.total')->has('memberships.0.invoice_id')
                    ->has('member.membership.total'));

            $this->actingAs($user)->get(route('club.memberships.index'))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('seesMoney', true)->has('memberships.data.0.total')->has('memberships.data.0.invoice_id'));
        }

        // The cashier sells memberships: their prices, not the invoices' balance (which «الرصيد المستحق» shows with invoices.view).
        $this->actingAs($this->staff($club, 'cashier'))->get(route('club.members.show', $member))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('memberships.0.total')->missing('member.balance'));
    }
}
