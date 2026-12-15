<?php

namespace Tests\Feature;

use App\Core\Tenancy\SiteDomains;
use App\Models\Tenant;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Program;
use App\Modules\Website\Models\SitePost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The website and portal in Urdu (#280): under /ur, right to left, beside Arabic (the default) and English (/en).
 * The club's words show their Urdu, else their English, else their Arabic; the site's own phrases come from
 * lang/ur.json and resources/js/i18n/*.ur.json, which hold every phrase the English files hold.
 */
class WebsiteUrduTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function base(Tenant $club, string $path = ''): string
    {
        return '/c/'.$club->slug.$path;
    }

    /** A site phrase in Urdu, as lang/ur.json has it. */
    private function ur(string $arabic): string
    {
        $words = json_decode((string) file_get_contents(lang_path('ur.json')), true);
        $this->assertArrayHasKey($arabic, $words);

        return $words[$arabic];
    }

    /** @return array<string, mixed> */
    private function visit(string $url): array
    {
        auth()->logout();

        return $this->get($url)->assertOk()->viewData('page')['props'];
    }

    /** @return array{0: array<string, mixed>, 1: int} */
    private function editor(Tenant $club): array
    {
        $props = $this->actingAs($this->owner($club))->get(route('club.website.edit'))->assertOk()->viewData('page')['props'];

        return [$props['doc'], $props['version']];
    }

    private function save(Tenant $club, array $doc, int $version): TestResponse
    {
        return $this->actingAs($this->owner($club))->put(route('club.website.draft.save'), ['doc' => $doc, 'version' => $version]);
    }

    public function test_urdu_is_under_ur_right_to_left_and_the_clubs_words_fall_back_to_english_then_arabic(): void
    {
        $club = $this->club();
        $this->plan($club, ['name' => 'باقة شهرية', 'name_en' => 'Monthly plan', 'name_ur' => 'ماہانہ پیکج', 'features' => ['ميزة'], 'features_en' => ['Free towel'], 'features_ur' => ['مفت تولیہ'], 'is_public' => true]);
        $this->plan($club, ['name' => 'باقة إنجليزية', 'name_en' => 'English only', 'sort' => 2, 'is_public' => true]);
        $this->plan($club, ['name' => 'باقة بلا ترجمة', 'sort' => 3, 'duration_value' => 3, 'is_public' => true]);

        $page = $this->get($this->base($club, '/ur/plans'))->assertOk()->assertSee('<html lang="ur" dir="rtl">', false)
            ->assertSee('<meta property="og:locale" content="ur_PK">', false);
        $page->assertInertia(fn (AssertableInertia $p) => $p->where('locale', 'ur')->where('dir', 'rtl')
            ->where('plans.0.name', 'ماہانہ پیکج')->where('plans.0.features', ['مفت تولیہ'])->where('plans.0.duration_label', '1 مہینہ')
            ->where('plans.1.name', 'English only')
            ->where('plans.2.name', 'باقة بلا ترجمة')->where('plans.2.duration_label', '3 مہینے')
            ->where('plans.0.type_label', $this->ur('شاملة')));

        // Arabic and English are as they were.
        $this->get($this->base($club, '/plans'))->assertInertia(fn (AssertableInertia $p) => $p->where('locale', 'ar')->where('plans.0.name', 'باقة شهرية'));
        $this->get($this->base($club, '/en/plans'))->assertInertia(fn (AssertableInertia $p) => $p->where('locale', 'en')->where('plans.0.name', 'Monthly plan'));
    }

    public function test_links_on_an_urdu_page_stay_in_urdu_and_the_switch_offers_both_other_languages(): void
    {
        $club = $this->club();
        $this->plan($club, ['is_public' => true]);

        $page = $this->get($this->base($club, '/ur'))->assertOk();
        $page->assertInertia(fn (AssertableInertia $p) => $p->where('chrome.home_url', url($this->base($club, '/ur')))
            ->where('seo.alternates', ['ar' => url($this->base($club, '')), 'en' => url($this->base($club, '/en')), 'ur' => url($this->base($club, '/ur'))]));
        $join = collect($page->viewData('page')['props']['page']['sections'])->firstWhere('type', 'plans')['feed']['plans'][0]['join_url'];
        $this->assertStringContainsString($this->base($club, '/ur/join'), $join);
        $page->assertSee('c\/{club}\/ur\/plans', false)
            ->assertSee('<link rel="alternate" hreflang="ur" href="'.url($this->base($club, '/ur')).'">', false);
    }

    public function test_on_the_club_domain_urdu_has_clean_addresses(): void
    {
        $club = $this->club();
        $club->update(['domain' => 'aloperagym.om']);
        config(['app.url' => 'https://app.aloperagym.om', 'gym.home_club' => $club->slug]);
        app(SiteDomains::class)->flush();

        $ur = $this->get('https://aloperagym.om/ur/plans')->assertOk();
        $this->assertSame('/ur/plans', $ur->viewData('page')['url']);
        $ur->assertInertia(fn (AssertableInertia $p) => $p->where('locale', 'ur')->where('seo.canonical', 'https://aloperagym.om/ur/plans'))
            ->assertSee('"uri":"ur\/plans"', false);
        $this->get('https://aloperagym.om/ur')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Site/Home')->where('locale', 'ur'));
        $this->get('https://aloperagym.om/c/'.$club->slug.'/ur/plans')->assertStatus(301)->assertRedirect('https://aloperagym.om/ur/plans');
        // The panel has no Urdu side.
        $this->get('https://app.aloperagym.om/ur/app')->assertNotFound();
    }

    public function test_the_sitemap_lists_each_page_in_urdu_too(): void
    {
        $club = $this->club();
        $this->plan($club, ['is_public' => true, 'is_active' => true]);
        $xml = $this->get($this->base($club, '/sitemap.xml'))->assertOk()->getContent();

        $this->assertStringContainsString('<loc>'.url($this->base($club, '/ur/plans')).'</loc>', $xml);
        $this->assertStringContainsString('<xhtml:link rel="alternate" hreflang="ur" href="'.url($this->base($club, '/ur/plans')).'"/>', $xml);
    }

    public function test_the_site_documents_urdu_is_kept_when_the_owner_saves_and_falls_back_to_the_english(): void
    {
        $club = $this->club();
        $this->plan($club, ['is_public' => true]);
        [$doc, $version] = $this->editor($club);
        $hero = collect($doc['sections'])->firstWhere('type', 'hero');
        $doc['en'] = ['sections' => [$hero['id'] => ['title' => 'Strong starts', 'title_2' => 'today.']]];
        $doc['ur'] = ['sections' => [$hero['id'] => ['title' => 'طاقت یہاں سے']], 'seo' => ['title' => 'الوپیرا جم']];
        $this->save($club, $doc, $version)->assertSessionHasNoErrors();

        // The owner saves again from the editor, which sends the document back as it got it: the Urdu stays.
        [$doc, $version] = $this->editor($club);
        $this->assertSame('طاقت یہاں سے', $doc['ur']['sections'][$hero['id']]['title']);
        $this->save($club, $doc, $version)->assertSessionHasNoErrors();
        [$doc, $version] = $this->editor($club);
        $this->actingAs($this->owner($club))->post(route('club.website.publish'), ['version' => $version])->assertSessionHasNoErrors();

        $data = collect($this->visit($this->base($club, '/ur'))['page']['sections'])->firstWhere('type', 'hero')['data'];
        $this->assertSame('طاقت یہاں سے', $data['title'], 'the Urdu written for it');
        $this->assertSame('today.', $data['title_2'], 'no Urdu: the English');
        $this->assertSame('الوپیرا جم', $this->visit($this->base($club, '/ur'))['seo']['title']);
        $this->assertSame('Strong starts', collect($this->visit($this->base($club, '/en'))['page']['sections'])->firstWhere('type', 'hero')['data']['title']);

        // The Urdu is checked like the English: a too long title is refused.
        [$doc, $version] = $this->editor($club);
        $doc['ur'] = ['sections' => [$hero['id'] => ['title' => str_repeat('a', 61)]]];
        $this->save($club, $doc, $version)->assertSessionHasErrors();
    }

    public function test_the_catalogue_and_news_show_their_urdu(): void
    {
        $club = $this->club();
        $this->asTenant($club, function () {
            Program::create(['name' => 'يوغا', 'slug' => 'yoga', 'name_en' => 'Yoga', 'name_ur' => 'یوگا', 'is_active' => true]);
            SitePost::create(['type' => 'news', 'title' => 'خبر', 'title_en' => 'News', 'title_ur' => 'خبر اردو', 'slug' => 'khabar', 'body' => 'نص', 'is_published' => true, 'published_at' => now()]);
        });

        $props = $this->visit($this->base($club, '/ur/news'));
        $this->assertSame('خبر اردو', $props['posts']['data'][0]['title']);
        $this->assertSame('نص', $this->visit($this->base($club, '/ur/news/khabar'))['post']['body'], 'no Urdu nor English: the Arabic');
    }

    public function test_forms_and_the_portal_answer_in_urdu(): void
    {
        $club = $this->club();

        $this->from($this->base($club, '/ur/contact'))->post($this->base($club, '/ur/contact'), ['message' => 'Hi'])
            ->assertRedirect($this->base($club, '/ur/contact'))
            ->assertSessionHasErrors(['name' => trans('validation.required', ['attribute' => trans('validation.attributes.name', [], 'ur')], 'ur')]);
        $this->from($this->base($club, '/ur/contact'))->post($this->base($club, '/ur/contact'), ['name' => 'Sara', 'phone' => '96890000000', 'message' => 'Hi'])
            ->assertSessionHas('success', $this->ur('تم استلام رسالتك بنجاح'));

        $this->get($this->base($club, '/ur/portal/login'))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Portal/Login')->where('locale', 'ur'));
        $this->get($this->base($club, '/ur/portal'))->assertRedirect(url($this->base($club, '/ur/portal/login')));
    }

    public function test_signing_up_on_the_urdu_site_keeps_urdu_on_her_file_and_the_desk_can_choose_it(): void
    {
        $club = $this->club();
        $plan = $this->plan($club, ['is_public' => true]);
        $form = ['membership_plan_id' => $plan->id, 'full_name' => 'Ayesha', 'phone' => '96890001133', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1', 'accept_terms' => '1', 'pay_now' => '0'] + $this->healthForm('no', true);
        $this->post($this->base($club, '/ur/join'), $form)->assertSessionHasNoErrors();
        $this->post($this->base($club, '/join'), ['phone' => '96890001134', 'full_name' => 'Sara'] + $form)->assertSessionHasNoErrors();

        [$urdu, $arabic] = $this->asTenant($club, fn () => [Member::where('phone', '96890001133')->sole(), Member::where('phone', '96890001134')->sole()]);
        $this->assertSame(['ur', 'en'], [$urdu->message_language, $urdu->messageLanguage()], 'Urdu kept; her WhatsApp messages go in English');
        $this->assertSame(['ar', 'ar'], [$arabic->message_language, $arabic->messageLanguage()]);

        // The desk chooses «اردو» on her file, and it stays.
        $this->actingAs($this->owner($club))->put(route('club.members.update', $arabic), ['full_name' => 'Sara', 'phone' => '96890001134', 'gender' => 'female', 'status' => 'active', 'message_language' => 'ur'])->assertSessionHasNoErrors();
        $this->assertSame('ur', $this->asTenant($club, fn () => $arabic->fresh()->message_language));
        $this->actingAs($this->owner($club))->put(route('club.members.update', $arabic), ['full_name' => 'Sara', 'phone' => '96890001134', 'gender' => 'female', 'status' => 'active', 'message_language' => 'fr'])->assertSessionHasErrors('message_language');
    }

    public function test_every_phrase_with_english_has_its_urdu(): void
    {
        foreach (['lang/en.json' => 'lang/ur.json', 'resources/js/i18n/site.en.json' => 'resources/js/i18n/site.ur.json', 'resources/js/i18n/portal.en.json' => 'resources/js/i18n/portal.ur.json', 'resources/js/i18n/panel.en.json' => 'resources/js/i18n/panel.ur.json'] as $en => $ur) {
            $english = json_decode((string) file_get_contents(base_path($en)), true);
            $urdu = json_decode((string) file_get_contents(base_path($ur)), true);
            $this->assertIsArray($urdu, $ur);
            $this->assertSame(array_keys($english), array_keys($urdu), $ur.' has the same phrases as '.$en);
            foreach ($english as $key => $value) {
                preg_match_all('/:[A-Za-z_]+/', $value, $a);
                preg_match_all('/:[A-Za-z_]+/', $urdu[$key], $b);
                $this->assertEqualsCanonicalizing(array_unique($a[0]), array_unique($b[0]), "$ur: «{$key}» keeps its values");
                $this->assertNotSame('', trim($urdu[$key]), "$ur: «{$key}»");
            }
        }
    }
}
