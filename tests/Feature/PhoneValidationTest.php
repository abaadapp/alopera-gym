<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Gym\Models\Member;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\Sale;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Website\Models\ContactMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * A phone typed in any form is checked as it will be stored (Phone::normalize): 8 to 15 digits. «--------», «+++++»
 * or «abcdefgh» are refused with «رقم الهاتف غير صحيح.» instead of being saved empty (QA RCP-03, WEB-05, WEB-06,
 * WEB-07, ADM-06). A member's own number is the one WhatsApp reaches: a mobile (RCP-12), Omani or international.
 */
class PhoneValidationTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const INVALID = 'رقم الهاتف غير صحيح.';

    private const JUNK = ['--------', '+++++', 'abcdefgh', 'xyz', '12-34'];

    private function assertPhoneRefused(TestResponse $response, string $field = 'phone'): void
    {
        $response->assertSessionHasErrors($field);
        $this->assertStringContainsString(self::INVALID, session('errors')->first($field));
    }

    private function newMember(Tenant $club, string $phone): TestResponse
    {
        return $this->actingAs($this->owner($club))->post(route('club.members.store'), $this->healthForm() + ['full_name' => 'Noor', 'phone' => $phone]);
    }

    private function memberPhone(Tenant $club): ?string
    {
        return $this->asTenant($club, fn () => Member::where('full_name', 'Noor')->latest('id')->value('phone'));
    }

    public function test_a_member_phone_without_digits_is_refused_and_never_saved_empty(): void
    {
        $club = $this->club();
        foreach (self::JUNK as $junk) {
            // Each one is told the number is wrong, not that it belongs to another member.
            $this->assertPhoneRefused($this->newMember($club, $junk));
        }
        $this->assertNull($this->memberPhone($club));
        $this->assertSame(0, $this->asTenant($club, fn () => Member::where('phone', '')->count()));
    }

    public function test_a_member_phone_local_omani_or_international_is_accepted_and_normalized(): void
    {
        $club = $this->club();
        foreach (['91234567' => '96891234567', '+968 7123 4567' => '96871234567', '00968 9222 3333' => '96892223333', '+44 7700 900123' => '447700900123', '٩١١١٢٢٢٣' => '96891112223'] as $typed => $stored) {
            $this->newMember($club, $typed)->assertSessionHasNoErrors();
            $this->assertSame($stored, $this->memberPhone($club), $typed);
        }
    }

    public function test_a_member_main_phone_must_be_a_mobile_but_an_old_landline_stays_editable(): void
    {
        $club = $this->club();
        $this->assertPhoneRefused($this->newMember($club, '24123456'));

        // A landline saved before this rule: her file is still edited without changing it.
        $member = $this->member($club, ['phone' => '96824123456']);
        $this->put(route('club.members.update', $member), ['full_name' => 'Old landline', 'phone' => '24123456'])->assertSessionHasNoErrors();
        $this->assertSame('Old landline', $this->asTenant($club, fn () => $member->fresh()->full_name));
    }

    public function test_member_secondary_phones_are_checked(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        foreach (['phone_alt', 'emergency_contact_phone'] as $field) {
            $this->assertPhoneRefused($this->actingAs($owner)->post(route('club.members.store'), $this->healthForm() + ['full_name' => 'Noor', 'phone' => '91234567', $field => '--------']), $field);
        }

        $member = $this->member($club);
        $this->put(route('club.members.update', $member), ['full_name' => $member->full_name, 'phone' => $member->phone, 'emergency_contact_phone' => '+968 9876 5432'])->assertSessionHasNoErrors();
        $this->assertSame('96898765432', $this->asTenant($club, fn () => $member->fresh()->emergency_contact_phone));
    }

    public function test_a_website_order_with_letters_for_a_phone_is_refused(): void
    {
        $club = $this->club();
        $product = $this->asTenant($club, fn () => Product::create(['name' => 'Water', 'price' => 0.5, 'show_on_website' => true, 'track_stock' => false]));
        $order = fn (string $phone) => $this->post(route('site.shop.order.store', ['club' => $club->slug]), [
            'items' => [['product_id' => $product->id, 'quantity' => 1]], 'name' => 'Online', 'phone' => $phone, 'payment_method' => 'pickup',
        ]);

        $this->assertPhoneRefused($order('abcdefgh'));
        $this->assertSame(0, $this->asTenant($club, fn () => Sale::count()));

        $order('+968 9123 4567')->assertSessionHasNoErrors();
        $this->assertSame('96891234567', $this->asTenant($club, fn () => Sale::latest('id')->value('customer_phone')));
    }

    public function test_the_contact_form_refuses_a_phone_without_digits_and_keeps_a_good_one_normalized(): void
    {
        $club = $this->club();
        $send = fn (string $phone) => $this->post(route('site.contact.send', ['club' => $club->slug]), ['name' => 'سارة', 'phone' => $phone, 'message' => 'استفسار']);

        $this->assertPhoneRefused($send('xyz'));
        $send('9123 4567')->assertSessionHasNoErrors();
        $send('+1 415 555 2671')->assertSessionHasNoErrors();
        $this->assertSame(['96891234567', '14155552671'], $this->asTenant($club, fn () => ContactMessage::orderBy('id')->pluck('phone')->all()));
    }

    public function test_the_portal_emergency_phone_is_not_erased_by_letters(): void
    {
        $club = $this->club();
        $member = $this->member($club, ['emergency_contact_phone' => '96899887766']);
        $this->asTenant($club, fn () => $member->forceFill(['password' => 'secret-pass-1'])->save());

        $this->assertPhoneRefused($this->actingAs($member, 'member')->put(route('portal.profile.update', ['club' => $club->slug]), ['emergency_contact_phone' => 'xyz']), 'emergency_contact_phone');
        $this->assertSame('96899887766', $this->asTenant($club, fn () => $member->fresh()->emergency_contact_phone));

        // A landline is a fine emergency number.
        $this->actingAs($member, 'member')->put(route('portal.profile.update', ['club' => $club->slug]), ['emergency_contact_phone' => '24123456'])->assertSessionHasNoErrors();
        $this->assertSame('96824123456', $this->asTenant($club, fn () => $member->fresh()->emergency_contact_phone));
    }

    public function test_an_employee_phone_is_checked_and_stored_normalized_with_no_plus(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $add = fn (string $name, string $phone) => $this->actingAs($owner)->post(route('club.employees.store'), ['name' => $name, 'phone' => $phone, 'status' => 'active', 'payment_method' => 'cash']);

        $this->assertPhoneRefused($add('هند', '+++++'));
        $add('سلمى', '+968 9123 4567')->assertSessionHasNoErrors();
        $this->assertSame('96891234567', $this->asTenant($club, fn () => Employee::where('name', 'سلمى')->value('phone')));
    }

    public function test_every_other_staff_form_phone_is_checked(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->actingAs($owner);

        $this->assertPhoneRefused($this->post(route('club.purchases.suppliers.store'), ['name' => 'Supplier', 'phone' => '--------']));
        $this->assertPhoneRefused($this->post(route('club.trainers.store'), ['name' => 'Trainer', 'phone' => '--------']));
        $this->assertPhoneRefused($this->post(route('club.branches.store'), ['name' => 'Branch 2', 'phone' => '--------']));
        $this->assertPhoneRefused($this->post(route('club.users.store'), ['name' => 'User', 'phone' => '--------']));
        $this->assertPhoneRefused($this->put(route('club.account.update'), ['name' => 'Owner', 'phone' => '--------']));
        $this->assertPhoneRefused($this->put(route('club.settings.update'), ['name' => 'Club', 'phone' => '--------']));
        $this->assertPhoneRefused($this->post(route('club.payment-links.store'), ['amount' => '5', 'description' => 'x', 'customer_name' => 'A', 'customer_phone' => '--------']), 'customer_phone');
        $this->assertPhoneRefused($this->post(route('club.invoices.store'), ['customer_mode' => 'walk_in', 'customer_phone' => '--------']), 'customer_phone');
        $this->assertPhoneRefused($this->post(route('club.gifts.store'), ['giver_name' => 'A', 'giver_phone' => '--------']), 'giver_phone');
    }
}
