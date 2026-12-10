<?php

namespace Tests\Feature;

use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Website\Models\ContactMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/** Spec 4: website pages read live data, online sign-up, member portal, SEO. */
class SiteAndPortalTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    public function test_public_pages_render_with_server_side_seo_and_live_plans(): void
    {
        $club = $this->club('Alopera');
        $this->plan($club, ['name' => 'الباقة الذهبية', 'price' => 99]);
        $this->plan($club, ['name' => 'باقة مخفية', 'is_public' => false]);

        foreach (['site.home', 'site.plans', 'site.programs', 'site.trainers', 'site.schedule', 'site.news', 'site.contact', 'site.join'] as $name) {
            $this->get(route($name, ['club' => $club->slug]))->assertOk();
        }

        $html = $this->get(route('site.plans', ['club' => $club->slug]))->assertOk()->getContent();
        $this->assertStringContainsString('<title inertia>الباقات والأسعار | '.e($club->name).'</title>', $html);
        $this->assertStringContainsString('<meta name="description"', $html);
        $this->assertStringContainsString('application/ld+json', $html);

        $this->get(route('site.plans', ['club' => $club->slug]))
            ->assertInertia(fn ($page) => $page->component('Site/Plans')->has('plans', 1)->where('plans.0.name', 'الباقة الذهبية'));

        $this->get(route('site.sitemap', ['club' => $club->slug]))->assertOk()->assertHeader('Content-Type', 'application/xml');
        $this->get('/c/no-such-club')->assertNotFound();
    }

    public function test_signup_paying_at_the_desk_creates_the_member_and_sells_nothing_yet(): void
    {
        $club = $this->club();
        $plan = $this->plan($club);

        $this->post(route('site.join.store', ['club' => $club->slug]), [
            'membership_plan_id' => $plan->id, 'full_name' => 'نورة الكندية', 'phone' => '9123 4567',
            'password' => 'secret-pass', 'password_confirmation' => 'secret-pass', 'accept_terms' => true, 'pay_now' => false,
        ] + $this->healthForm('no', true))->assertRedirect(route('portal.dashboard', ['club' => $club->slug]));

        $this->asTenant($club, function () {
            $member = Member::where('phone', '96891234567')->firstOrFail();
            $this->assertSame('website', $member->source);
            $this->assertFalse($member->marketing_opt_in, 'Marketing consent is opt-in only.');
            // The sale happens when she pays at the desk (owner's decision, 2026-11-24): nothing is sold before.
            $this->assertSame(0, $member->memberships()->count());
        });
        $this->assertAuthenticated('member');

        $this->actingAs($this->owner($club))->get(route('club.members.index', ['membership' => 'pending']))
            ->assertInertia(fn ($page) => $page->where('members.total', 0));
    }

    public function test_signup_rejects_honeypot_and_duplicate_phone(): void
    {
        $club = $this->club();
        $plan = $this->plan($club);
        $this->member($club, ['phone' => '96891234567']);
        $data = ['membership_plan_id' => $plan->id, 'full_name' => 'X', 'phone' => '91234567', 'password' => 'secret-pass', 'password_confirmation' => 'secret-pass', 'accept_terms' => true] + $this->healthForm('no', true);

        $this->post(route('site.join.store', ['club' => $club->slug]), $data)->assertSessionHasErrors('phone');
        $this->post(route('site.join.store', ['club' => $club->slug]), ['website' => 'spam', 'phone' => '92222222'] + $data)->assertSessionHasErrors('website');
    }

    public function test_portal_shows_membership_and_renewal_needs_online_payment(): void
    {
        $club = $this->club();
        $member = $this->member($club, ['password' => 'secret123']);
        $plan = $this->plan($club);
        $this->activeMembership($club, $member, $plan);

        $this->actingAs($member, 'member');
        $this->get(route('portal.dashboard', ['club' => $club->slug]))
            ->assertInertia(fn ($page) => $page->component('Portal/Dashboard')->where('current.status', 'active')->has('profile.qr_token'));

        // Without online payment nothing is sold from the portal: the desk renews it when she pays (MembershipCheckoutTest).
        $this->post(route('portal.renew.store', ['club' => $club->slug]), ['membership_plan_id' => $plan->id])->assertSessionHasErrors('membership_plan_id');
        $this->assertSame(0, $this->asTenant($club, fn () => Membership::where('member_id', $member->id)->where('status', 'pending')->count()));
    }

    public function test_contact_form_is_stored_for_the_club(): void
    {
        $club = $this->club();
        $this->post(route('site.contact.send', ['club' => $club->slug]), ['name' => 'Sara', 'phone' => '96890000000', 'message' => 'Hello'])->assertSessionHas('success');
        $this->assertSame(1, $this->asTenant($club, fn () => ContactMessage::count()));
    }

    public function test_club_custom_domain_serves_its_site_at_the_root(): void
    {
        $club = $this->club();
        $club->update(['domain' => 'alopera.om']);
        $this->plan($club, ['name' => 'Domain Plan']);

        $this->get('http://alopera.om/plans')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Site/Plans')->where('plans.0.name', 'Domain Plan'));
        $this->get('http://alopera.om/')->assertOk()->assertInertia(fn ($page) => $page->component('Site/Home'));
    }

    public function test_the_starting_home_page_promises_no_online_payment(): void
    {
        $club = $this->club();
        $json = json_encode($this->get(route('site.home', ['club' => $club->slug]))->viewData('page')['props'], JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('دفع إلكتروني', $json);
        $this->assertStringNotContainsString('ادفع', $json);
    }

    public function test_club_edits_the_hero_line_and_highlights_and_clearing_hides_them(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $props = $this->actingAs($owner)->get(route('club.website.edit'))->viewData('page')['props'];
        [$doc, $version] = [$props['doc'], $props['version']];
        $doc['sections'][0]['data']['eyebrow'] = 'نادٍ عائلي';
        $doc['sections'][0]['data']['facts'] = [['id' => 'f1', 'title' => 'مسبح داخلي', 'text' => 'مسبح مدفأ طوال العام.']];
        $this->actingAs($owner)->put(route('club.website.draft.save'), ['doc' => $doc, 'version' => $version])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('club.website.publish'), ['version' => $version + 1])->assertSessionHasNoErrors();

        $this->get(route('site.home', ['club' => $club->slug]))->assertInertia(fn ($page) => $page
            ->where('page.sections.0.data.eyebrow', 'نادٍ عائلي')
            ->where('page.sections.0.data.facts.0.title', 'مسبح داخلي'));

        $doc['sections'][0]['data']['eyebrow'] = '';
        $doc['sections'][0]['data']['facts'] = [];
        $this->actingAs($owner)->put(route('club.website.draft.save'), ['doc' => $doc, 'version' => $version + 1])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('club.website.publish'), ['version' => $version + 2])->assertSessionHasNoErrors();
        $this->get(route('site.home', ['club' => $club->slug]))->assertInertia(fn ($page) => $page
            ->where('page.sections.0.data.eyebrow', '')->has('page.sections.0.data.facts', 0));
    }
}
