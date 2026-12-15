<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipCheckout;
use App\Modules\Gym\Support\HealthQuestions;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Services\TemplateCatalog;
use App\Modules\Payments\Models\PaymentIntent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * One health questionnaire, the same everywhere (owner's decision, 2026-12-10): five yes/no questions, a short detail
 * for each «نعم», and «ملاحظات صحية أخرى». Answered by the staff at reception for a new member (the «مشتركة جديدة» form
 * and «اشتراك جديد»), by the member herself on the website's sign-up and on the payment link she is sent, with her own
 * acknowledgment. Kept encrypted on the member, never in the audit log, never in a WhatsApp message, and shown to
 * whoever sees the member's file (as her health notes).
 */
class HealthQuestionsTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private function online(Tenant $club): void
    {
        Http::fake([
            '*/v1/intention/' => Http::response(['client_secret' => 'cs_abc', 'intention_order_id' => 9911], 201),
            '*' => Http::response(['messages' => [['id' => 'wamid.OK']]], 200),
        ]);
        $this->asTenant($club, function () {
            TenantIntegration::create([
                'provider' => 'paymob', 'is_enabled' => true, 'mode' => 'test',
                'credentials' => ['secret_key' => 'sk_test', 'public_key' => 'pk_test', 'hmac_secret' => 'hmac', 'integration_ids' => '111'],
            ]);
            TenantIntegration::create([
                'provider' => 'whatsapp', 'is_enabled' => true, 'public_identifier' => 'PNID-1',
                'credentials' => ['phone_number_id' => 'PNID-1', 'access_token' => 'EAAG-test'],
            ]);
            TemplateCatalog::seedDefaults();
            MessageTemplate::query()->update(['status' => 'approved']);
        });
    }

    private function raw(Tenant $club): string
    {
        return (string) $this->asTenant($club, fn () => DB::table('gym_members')->value('health_answers'));
    }

    public function test_the_new_member_form_needs_every_answer_and_keeps_them_encrypted(): void
    {
        $club = $this->club();
        $reception = $this->staff($club, 'reception');
        $form = ['full_name' => 'نوف', 'phone' => '91112233'];

        $this->actingAs($reception)->get(route('club.members.create'))->assertInertia(fn (AssertableInertia $p) => $p->component('Gym/Members/Form')
            ->has('healthQuestions', 5)->where('healthQuestions.0.key', 'chronic'));

        // Nothing answered, one question left, a «نعم» without its detail: refused, nobody registered.
        $this->actingAs($reception)->post(route('club.members.store'), $form)->assertSessionHasErrors('health');
        $partial = $this->healthForm();
        unset($partial['health']['doctor']);
        $this->actingAs($reception)->post(route('club.members.store'), $form + $partial)->assertSessionHasErrors('health.doctor.answer');
        $yes = $this->healthForm();
        $yes['health']['chronic'] = ['answer' => 'yes', 'detail' => ''];
        $this->actingAs($reception)->post(route('club.members.store'), $form + $yes)->assertSessionHasErrors('health.chronic.detail');
        $this->asTenant($club, fn () => $this->assertSame(0, Member::count()));

        $yes['health']['chronic']['detail'] = 'ضغط مرتفع';
        $this->actingAs($reception)->post(route('club.members.store'), $form + $yes + ['health_notes' => 'حساسية من الغبار'])->assertSessionHasNoErrors();

        $this->asTenant($club, function () {
            $member = Member::sole();
            $this->assertSame(['answer' => 'yes', 'detail' => 'ضغط مرتفع'], $member->health_answers['chronic']);
            $this->assertSame(['answer' => 'no', 'detail' => null], $member->health_answers['doctor']);
            $this->assertSame('reception', $member->health_source);
            $this->assertNotNull($member->health_answered_at);
            $this->assertSame('حساسية من الغبار', $member->health_notes);
            // Never in the audit log, in any form.
            $this->assertStringNotContainsString('ضغط', json_encode(AuditLog::all()->toArray(), JSON_UNESCAPED_UNICODE));
        });
        // Encrypted at rest.
        $this->assertStringNotContainsString('ضغط', $this->raw($club));
        $this->assertStringNotContainsString('chronic', $this->raw($club));
    }

    public function test_editing_a_member_keeps_her_answers_unless_they_are_changed(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $member = $this->member($club, ['phone' => '96891112233']);
        $this->asTenant($club, fn () => $member->forceFill(['health_answers' => ['chronic' => ['answer' => 'no', 'detail' => null]], 'health_source' => 'website', 'health_answered_at' => now()->subDay()])->save());

        $this->actingAs($owner)->get(route('club.members.edit', $member))->assertInertia(fn (AssertableInertia $p) => $p->has('healthQuestions', 5)
            ->where('member.health.chronic.answer', 'no'));

        // An edit without the questionnaire leaves her answers as they are.
        $this->actingAs($owner)->put(route('club.members.update', $member), ['full_name' => 'اسم جديد', 'phone' => '96891112233'])->assertSessionHasNoErrors();
        $this->asTenant($club, fn () => $this->assertSame('website', $member->fresh()->health_source));

        $this->actingAs($owner)->put(route('club.members.update', $member), ['full_name' => 'اسم جديد', 'phone' => '96891112233'] + $this->healthForm('yes'))->assertSessionHasNoErrors();
        $this->asTenant($club, function () use ($member) {
            $this->assertSame('reception', $member->fresh()->health_source);
            $this->assertSame('تفاصيل injury', $member->fresh()->health_answers['injury']['detail']);
        });
    }

    public function test_the_website_sign_up_asks_her_and_her_acknowledgment(): void
    {
        $club = $this->club();
        $plan = $this->plan($club);
        $form = ['membership_plan_id' => $plan->id, 'full_name' => 'نورة', 'phone' => '9123 4567', 'password' => 'secret-pass', 'password_confirmation' => 'secret-pass', 'accept_terms' => true, 'pay_now' => false];

        $this->get(route('site.join', ['club' => $club->slug]))->assertInertia(fn (AssertableInertia $p) => $p->component('Site/Join')->has('healthQuestions', 5));

        $this->post(route('site.join.store', ['club' => $club->slug]), $form)->assertSessionHasErrors(['health', 'health_ack']);
        $this->post(route('site.join.store', ['club' => $club->slug]), $form + $this->healthForm())->assertSessionHasErrors('health_ack');
        $this->asTenant($club, fn () => $this->assertSame(0, Member::count()));

        $this->post(route('site.join.store', ['club' => $club->slug]), $form + $this->healthForm('yes', true))->assertSessionHasNoErrors();
        $this->asTenant($club, function () {
            $member = Member::sole();
            $this->assertSame('website', $member->health_source);
            $this->assertSame('yes', $member->health_answers['pregnancy']['answer']);
        });
    }

    public function test_the_member_file_shows_her_answers_with_a_warning_to_whoever_sees_her_health_notes(): void
    {
        $club = $this->club();
        $member = $this->member($club);
        $this->asTenant($club, fn () => $member->forceFill([
            'health_answers' => ['chronic' => ['answer' => 'no', 'detail' => null], 'injury' => ['answer' => 'yes', 'detail' => 'ركبة'], 'pregnancy' => ['answer' => 'no', 'detail' => null],
                'medication' => ['answer' => 'no', 'detail' => null], 'doctor' => ['answer' => 'no', 'detail' => null]],
            'health_source' => 'link', 'health_answered_at' => now(),
        ])->save());

        foreach (['reception', 'trainer'] as $role) {
            $this->actingAs($this->staff($club, $role))->get(route('club.members.show', $member))->assertInertia(fn (AssertableInertia $p) => $p
                ->where('member.health.any_yes', true)->where('member.health.source', 'link')->has('member.health.answers', 5)
                ->where('member.health.answers.1.answer', 'yes')->where('member.health.answers.1.detail', 'ركبة'));
            $this->actingAs($this->staff($club, $role))->getJson(route('club.members.health', $member))->assertOk()->assertJsonPath('answers.injury.detail', 'ركبة');
        }
        // Whoever may not open the member's file gets neither (a list without members.view).
        $outsider = $this->staff($club, 'nutritionist');
        $outsider->forceFill(['custom_permissions' => ['nutrition.view', 'notes.view']])->save();
        $this->actingAs($outsider)->get(route('club.members.show', $member))->assertForbidden();
        $this->actingAs($outsider)->getJson(route('club.members.health', $member))->assertForbidden();
    }

    public function test_the_payment_link_asks_her_health_before_paying_and_saves_it_as_hers(): void
    {
        $club = $this->club();
        $this->online($club);
        $member = $this->member($club, ['full_name' => 'هدى البلوشية']);
        $plan = $this->plan($club, ['price' => 25]);
        $this->actingAs($this->owner($club))->post(route('club.memberships.store', $member), ['membership_plan_id' => $plan->id, 'mode' => 'new', 'payment_method' => 'link'])
            ->assertSessionHasNoErrors();
        $checkout = $this->asTenant($club, fn () => MembershipCheckout::sole());
        auth()->logout();
        $args = ['club' => $club->slug, 'token' => $checkout->token];

        $this->get(route('site.checkout.show', $args))->assertInertia(fn (AssertableInertia $p) => $p->component('Site/CheckoutPay')
            ->where('health.needed', true)->has('health.questions', 5)->where('name', 'هدى')
            // Nothing of hers beyond her first name: no answers, no notes, no phone.
            ->missing('health.answers')->missing('health.notes')->missing('phone'));

        // Paying before answering opens nothing.
        $this->post(route('site.checkout.start', $args))->assertRedirect(route('site.checkout.show', $args));
        $this->asTenant($club, fn () => $this->assertSame(0, PaymentIntent::count()));

        // Every answer and her acknowledgment are needed.
        $this->post(route('site.checkout.health', $args), $this->healthForm())->assertSessionHasErrors('health_ack');
        $this->post(route('site.checkout.health', $args), ['health_ack' => true])->assertSessionHasErrors('health');
        $this->asTenant($club, fn () => $this->assertNull($member->fresh()->health_answers));

        // Saved as hers, then on to Paymob; nothing is sold until the money is confirmed.
        $this->post(route('site.checkout.health', $args), $this->healthForm('yes', true) + ['health_notes' => 'ربو خفيف'])->assertRedirect();
        $this->asTenant($club, function () use ($member) {
            $fresh = $member->fresh();
            $this->assertSame('link', $fresh->health_source);
            $this->assertSame('تفاصيل doctor', $fresh->health_answers['doctor']['detail']);
            $this->assertSame('ربو خفيف', $fresh->health_notes);
            $this->assertSame(1, PaymentIntent::count());
            $this->assertSame(0, Membership::count());
        });
        $this->get(route('site.checkout.show', $args))->assertInertia(fn (AssertableInertia $p) => $p->where('health.needed', false));
        $this->post(route('site.checkout.start', $args))->assertRedirect();
    }

    public function test_a_member_who_answered_before_pays_from_the_link_directly(): void
    {
        $club = $this->club();
        $this->online($club);
        $member = $this->member($club);
        $this->asTenant($club, fn () => $member->forceFill(['health_answers' => ['chronic' => ['answer' => 'no', 'detail' => null]], 'health_source' => 'website', 'health_answered_at' => now()])->save());
        $plan = $this->plan($club, ['price' => 25]);
        $this->actingAs($this->owner($club))->post(route('club.memberships.store', $member), ['membership_plan_id' => $plan->id, 'mode' => 'new', 'payment_method' => 'link']);
        $checkout = $this->asTenant($club, fn () => MembershipCheckout::sole());
        auth()->logout();

        $this->get(route('site.checkout.show', ['club' => $club->slug, 'token' => $checkout->token]))->assertInertia(fn (AssertableInertia $p) => $p->where('health.needed', false));
        $this->post(route('site.checkout.start', ['club' => $club->slug, 'token' => $checkout->token]));
        $this->asTenant($club, fn () => $this->assertSame(1, PaymentIntent::count()));
    }

    public function test_a_link_withdrawn_or_paid_takes_no_answers(): void
    {
        $club = $this->club();
        $this->online($club);
        $member = $this->member($club);
        $plan = $this->plan($club, ['price' => 25]);
        $owner = $this->owner($club);
        $this->actingAs($owner)->post(route('club.memberships.store', $member), ['membership_plan_id' => $plan->id, 'mode' => 'new', 'payment_method' => 'link']);
        $checkout = $this->asTenant($club, fn () => MembershipCheckout::sole());
        $this->actingAs($owner)->post(route('club.memberships.link.cancel', $checkout));
        auth()->logout();

        $this->post(route('site.checkout.health', ['club' => $club->slug, 'token' => $checkout->token]), $this->healthForm('no', true))
            ->assertRedirect(route('site.checkout.show', ['club' => $club->slug, 'token' => $checkout->token]));
        $this->asTenant($club, fn () => $this->assertNull($member->fresh()->health_answers));
    }

    public function test_health_never_goes_into_a_whatsapp_message(): void
    {
        $club = $this->club();
        $this->online($club);
        $plan = $this->plan($club, ['price' => 25]);
        $reception = $this->staff($club, 'reception');

        $this->actingAs($reception)->post(route('club.subscriptions.store'), [
            'full_name' => 'سارة', 'phone' => '9123 4567', 'membership_plan_id' => $plan->id, 'mode' => 'new', 'payment_method' => 'link',
            'health_notes' => 'سرّي-ملاحظة',
        ] + $this->healthForm('yes'))->assertSessionHasNoErrors();

        $this->asTenant($club, function () {
            $this->assertGreaterThan(0, Message::count());
            $all = json_encode(Message::all()->map(fn ($m) => [$m->body, $m->template_params])->all(), JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('تفاصيل', $all);
            $this->assertStringNotContainsString('سرّي', $all);
        });
    }

    public function test_the_questions_and_their_messages_have_english_and_urdu_for_the_website(): void
    {
        $js = fn (string $lang) => json_decode((string) file_get_contents(resource_path("js/i18n/portal.$lang.json")), true);
        $server = fn (string $lang) => json_decode((string) file_get_contents(lang_path("$lang.json")), true);
        foreach (['en', 'ur'] as $lang) {
            foreach (HealthQuestions::QUESTIONS as [$question]) {
                $this->assertArrayHasKey($question, $js($lang), "$lang: $question");
            }
            foreach (array_unique(array_values(HealthQuestions::messages())) as $message) {
                $this->assertArrayHasKey($message, $server($lang), "$lang: $message");
            }
        }
    }
}
