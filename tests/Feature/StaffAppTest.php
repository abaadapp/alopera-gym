<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The staff app (#261): the panel saved to a phone's home screen. The staff pages link its manifest, the members'
 * website does not; the manifest starts at /app, which lands each role on its own screen; its icons are the club's
 * approved files; and the service worker keeps no data, it only answers a lost connection with the offline page.
 */
class StaffAppTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    public function test_the_manifest_is_public_and_opens_the_panel_full_screen(): void
    {
        $response = $this->get(route('staff.manifest'))->assertOk();

        $this->assertStringStartsWith('application/manifest+json', (string) $response->headers->get('Content-Type'));
        $manifest = $response->json();
        $this->assertSame('/app', $manifest['start_url']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('rtl', $manifest['dir']);
        $this->assertSame(['192x192', '512x512'], array_column($manifest['icons'], 'sizes'));
        foreach ($manifest['icons'] as $icon) {
            $this->assertFileExists(public_path(ltrim((string) parse_url($icon['src'], PHP_URL_PATH), '/')));
            // Never cropped into a mask: the logo stays whole.
            $this->assertSame('any', $icon['purpose']);
        }
    }

    public function test_the_staff_pages_link_the_app_and_the_members_website_does_not(): void
    {
        $club = $this->club();

        $this->get(route('login'))->assertOk()->assertSee('rel="manifest"', false)->assertSee('apple-mobile-web-app-capable', false);

        foreach (['reception', 'trainer', 'nutritionist'] as $role) {
            $this->actingAs($this->staff($club, $role))->get(route('club.dashboard'))->assertRedirect();
        }
        $this->actingAs($this->staff($club, 'reception'))->get(route('club.reception'))->assertOk()->assertSee('rel="manifest"', false);
        auth()->logout();

        $this->get(route('site.home', ['club' => $club->slug]))->assertOk()->assertDontSee('rel="manifest"', false);
    }

    public function test_the_service_worker_keeps_no_data(): void
    {
        $worker = (string) file_get_contents(public_path('staff-sw.js'));

        $this->assertFileExists(public_path('offline.html'));
        // It caches the offline page alone, and answers only whole-page loads that fail.
        $this->assertSame(1, substr_count($worker, 'cache.add('));
        $this->assertStringContainsString("event.request.mode !== 'navigate'", $worker);
        $this->assertStringNotContainsString('cache.put', $worker);
    }
}
