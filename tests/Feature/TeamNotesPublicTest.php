<?php

namespace Tests\Feature;

use App\Core\Auth\SystemRoles;
use App\Core\Tenancy\SiteDomains;
use App\Models\Tenant;
use App\Modules\Gym\Models\TeamNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * «ملاحظات الفريق» open to anyone with the link (the owner's decision, 2026-12-12, "fully open"): on the website's domain
 * https://aloperagym.om/note shows the board without a sign-in; anyone adds a problem, edits a problem's text and changes
 * its status (owner's decision, 2026-12-13). Never a delete, and nothing about who added or changed what. The panel's board (https://app.aloperagym.om/note) stays
 * as it was for signed-in staff; a guest there is sent to the public board.
 */
class TeamNotesPublicTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const SITE = 'https://aloperagym.om';

    private const PANEL = 'https://app.aloperagym.om';

    /** The gym on its two addresses, as in production. */
    private function split(): Tenant
    {
        $club = $this->club();
        $club->update(['domain' => 'aloperagym.om']);
        config(['app.url' => self::PANEL, 'gym.home_club' => $club->slug]);
        app(SiteDomains::class)->flush();

        return $club->fresh();
    }

    private function note(Tenant $club, array $attributes = []): TeamNote
    {
        return $this->asTenant($club, fn () => TeamNote::create($attributes + ['section' => 'admin', 'body' => 'مشكلة', 'status' => TeamNote::NEW]));
    }

    private function add(array $data = [], string $ip = '127.0.0.1'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson(self::SITE.'/note', $data + ['section' => 'reception', 'body' => 'المكيّف لا يعمل']);
    }

    public function test_a_guest_on_the_website_domain_sees_the_board(): void
    {
        $club = $this->split();
        $this->note($club, ['section' => 'training', 'body' => 'جهاز الجري معطل', 'status' => TeamNote::IN_PROGRESS]);

        $response = $this->get(self::SITE.'/note')->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Site/TeamNotes')
                ->has('sections', 4)
                ->has('statuses', 4)
                ->has('notes', 1)
                ->where('notes.0', fn ($n) => collect($n)->keys()->sort()->values()->all() === ['body', 'id', 'revision', 'section', 'status'])
                ->where('notes.0.body', 'جهاز الجري معطل')
                ->where('notes.0.status', 'in_progress')
                ->where('maxLength', 1000)
                ->where('minLength', 3)
                ->where('urls.feed', self::SITE.'/note/feed')
                ->where('urls.store', self::SITE.'/note')
                ->where('urls.update', self::SITE.'/note/__id__')
                // The discreet link for the managers: the panel's board, through the sign-in.
                ->where('panelUrl', self::PANEL.'/note?login=1'));

        $this->assertStringNotContainsString('canManage', (string) $response->getContent());
        // www goes to the bare domain, like every other page.
        $this->get('https://www.aloperagym.om/note')->assertStatus(301)->assertRedirect(self::SITE.'/note');
    }

    public function test_a_guest_adds_a_problem_kept_as_public_without_an_author(): void
    {
        $club = $this->split();

        $note = $this->add(['section' => 'nutrition', 'body' => '  الميزان يحتاج معايرة  '], '203.0.113.7')
            ->assertCreated()->json('note');

        $this->assertSame(['body', 'id', 'revision', 'section', 'status'], collect($note)->keys()->sort()->values()->all());
        $this->assertSame('الميزان يحتاج معايرة', $note['body']);
        $this->assertSame('new', $note['status']);

        $this->asTenant($club, function () use ($note) {
            $stored = TeamNote::findOrFail($note['id']);
            $this->assertNull($stored->created_by);
            $this->assertSame('public', $stored->source);
            $this->assertNotNull($stored->ip_hash);
            $this->assertStringNotContainsString('203.0.113.7', (string) $stored->ip_hash);
            $this->assertArrayNotHasKey('ip_hash', $stored->toArray());
        });
        $audit = DB::table('audit_logs')->where(['tenant_id' => $club->id, 'event' => 'notes.created', 'subject_id' => $note['id']])->first();
        $this->assertNotNull($audit);
        $this->assertSame('public', json_decode($audit->properties, true)['source']);
    }

    public function test_what_a_guest_sends_beyond_the_section_and_the_text_is_ignored(): void
    {
        $club = $this->split();
        $owner = $this->owner($club);

        $id = $this->add(['status' => 'solved', 'created_by' => $owner->id, 'source' => 'panel', 'tenant_id' => 999])->assertCreated()->json('note.id');

        $this->asTenant($club, function () use ($id) {
            $stored = TeamNote::findOrFail($id);
            $this->assertSame(TeamNote::NEW, $stored->status);
            $this->assertNull($stored->created_by);
            $this->assertSame('public', $stored->source);
        });
    }

    public function test_the_same_submission_sent_twice_adds_one_note(): void
    {
        $club = $this->split();
        $key = '0b6f3c1e-4a8d-4f7e-9a51-2d3c4b5a6f70';

        $first = $this->add(['client_key' => $key])->assertCreated()->json('note.id');
        $second = $this->add(['client_key' => $key])->assertOk()->json('note.id');

        $this->assertSame($first, $second);
        $this->asTenant($club, fn () => $this->assertSame(1, TeamNote::count()));
        $this->add(['client_key' => 'not a key!'])->assertUnprocessable();
    }

    private function change(TeamNote|int $note, array $data, string $ip = '127.0.0.1'): TestResponse
    {
        $id = $note instanceof TeamNote ? $note->id : $note;

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->patchJson(self::SITE.'/note/'.$id, $data);
    }

    public function test_a_guest_edits_the_text_and_changes_the_status(): void
    {
        $club = $this->split();
        $reception = $this->staff($club, SystemRoles::RECEPTION);
        $note = $this->note($club, ['created_by' => $reception->id]);

        $edited = $this->change($note, ['body' => '  المكيّف في الصالة الثانية لا يعمل  ', 'revision' => 1], '203.0.113.9')->assertOk()->json('note');
        $this->assertSame(['body', 'id', 'revision', 'section', 'status'], collect($edited)->keys()->sort()->values()->all());
        $this->assertSame('المكيّف في الصالة الثانية لا يعمل', $edited['body']);
        $this->assertSame(2, $edited['revision']);

        $this->change($note, ['status' => 'in_progress', 'revision' => 2], '203.0.113.9')->assertOk()
            ->assertJsonPath('note.status', 'in_progress')->assertJsonPath('note.revision', 3);

        $this->asTenant($club, function () use ($note, $reception) {
            $fresh = $note->fresh();
            $this->assertSame('in_progress', $fresh->status);
            $this->assertSame('المكيّف في الصالة الثانية لا يعمل', $fresh->body);
            // The author stays who she was; the last change is the public link's, kept with a hash of the address.
            $this->assertSame($reception->id, $fresh->created_by);
            $this->assertSame('panel', $fresh->source);
            $this->assertNull($fresh->changed_by);
            $this->assertNull($fresh->status_changed_by);
            $this->assertNotNull($fresh->status_changed_at);
            $this->assertSame('public', $fresh->changed_source);
            $this->assertSame(TeamNote::hashAddress('203.0.113.9'), $fresh->changed_ip_hash);
            $this->assertArrayNotHasKey('changed_ip_hash', $fresh->toArray());
        });

        $updated = DB::table('audit_logs')->where(['tenant_id' => $club->id, 'event' => 'notes.updated', 'subject_id' => $note->id])->first();
        $this->assertNull($updated->actor_id);
        $this->assertSame('public', json_decode($updated->properties, true)['source']);
        $this->assertSame(['body' => 'مشكلة'], json_decode($updated->old_values, true));
        $this->assertSame(['body' => 'المكيّف في الصالة الثانية لا يعمل'], json_decode($updated->new_values, true));
        $status = DB::table('audit_logs')->where(['tenant_id' => $club->id, 'event' => 'notes.status', 'subject_id' => $note->id])->first();
        $this->assertSame('public', json_decode($status->properties, true)['source']);
        $this->assertSame(['status' => 'new'], json_decode($status->old_values, true));
        $this->assertSame(['status' => 'in_progress'], json_decode($status->new_values, true));
    }

    public function test_a_guest_still_cannot_delete(): void
    {
        $club = $this->split();
        $note = $this->note($club);

        $this->assertContains($this->deleteJson(self::SITE.'/note/'.$note->id)->status(), [404, 405]);
        $this->assertContains($this->putJson(self::SITE.'/note/'.$note->id, ['body' => 'غيّرتها', 'revision' => 1])->status(), [404, 405]);
        // The panel's own routes, as a guest: not signed in.
        $this->patchJson(self::PANEL.'/note/'.$note->id, ['status' => 'solved', 'revision' => 1])->assertUnauthorized();
        $this->deleteJson(self::PANEL.'/note/'.$note->id)->assertUnauthorized();

        $this->asTenant($club, fn () => $this->assertSame('مشكلة', $note->fresh()->body));
    }

    public function test_what_a_guest_sends_beyond_the_text_the_status_and_the_revision_is_ignored(): void
    {
        $club = $this->split();
        $owner = $this->owner($club);
        $note = $this->note($club);

        $this->change($note, ['body' => 'نص جديد', 'revision' => 1, 'section' => 'training', 'created_by' => $owner->id, 'changed_by' => $owner->id, 'source' => 'public', 'tenant_id' => 999])->assertOk();

        $this->asTenant($club, function () use ($note) {
            $fresh = $note->fresh();
            $this->assertSame(['admin', 'نص جديد', null, null, 'panel'], [$fresh->section, $fresh->body, $fresh->created_by, $fresh->changed_by, $fresh->source]);
        });
    }

    public function test_a_change_from_an_older_copy_is_refused_and_the_latest_row_given_back(): void
    {
        $club = $this->split();
        $note = $this->note($club);

        // Two phones opened the board at revision 1; the first saves.
        $this->change($note, ['status' => 'solved', 'revision' => 1], '198.51.100.1')->assertOk();

        $stale = $this->change($note, ['body' => 'نص من الهاتف الثاني', 'revision' => 1], '198.51.100.2')->assertStatus(409)->json();
        $this->assertStringContainsString('قبل قليل', $stale['message']);
        $this->assertSame(['body' => 'مشكلة', 'id' => $note->id, 'revision' => 2, 'section' => 'admin', 'status' => 'solved'], collect($stale['note'])->sortKeys()->all());
        $this->change($note, ['status' => 'postponed', 'revision' => 1], '198.51.100.2')->assertStatus(409);
        $this->asTenant($club, fn () => $this->assertSame([TeamNote::SOLVED, 'مشكلة', 2], [$note->fresh()->status, $note->fresh()->body, $note->fresh()->revision]));

        // The same status the first phone set: nothing to refuse.
        $this->change($note, ['status' => 'solved', 'revision' => 1], '198.51.100.2')->assertOk()->assertJsonPath('note.revision', 2);
        // From the latest copy, it goes through.
        $this->change($note, ['body' => 'نص من الهاتف الثاني', 'revision' => 2], '198.51.100.2')->assertOk()->assertJsonPath('note.revision', 3);
        $this->change($note, ['status' => 'new'], '198.51.100.2')->assertUnprocessable()->assertJsonValidationErrors(['revision']);
    }

    public function test_a_public_change_is_validated_and_kept_as_plain_text(): void
    {
        $club = $this->split();
        $note = $this->note($club);

        $this->change($note, ['body' => '  اب  ', 'revision' => 1])->assertUnprocessable()->assertJsonValidationErrors(['body' => '3']);
        $this->change($note, ['body' => '   ', 'revision' => 1])->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->change($note, ['body' => str_repeat('ب', 1001), 'revision' => 1])->assertUnprocessable()->assertJsonValidationErrors(['body' => '1000']);
        $this->change($note, ['body' => ['مصفوفة'], 'revision' => 1])->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->change($note, ['status' => 'closed', 'revision' => 1])->assertUnprocessable()->assertJsonValidationErrors(['status' => 'الحالة']);
        $this->change($note, ['revision' => 1])->assertUnprocessable();
        // The hidden field a person never fills.
        $this->change($note, ['status' => 'solved', 'revision' => 1, 'website' => 'http://spam.example'])->assertUnprocessable();
        $this->asTenant($club, fn () => $this->assertSame([1, TeamNote::NEW], [$note->fresh()->revision, $note->fresh()->status]));

        $html = $this->change($note, ['body' => "<b>عريض</b> <script>alert(1)</script>\u{0007}", 'revision' => 1, 'website' => ''])->assertOk()->json('note.body');
        $this->assertSame('<b>عريض</b> <script>alert(1)</script>', $html);
    }

    public function test_public_changes_are_limited_per_address_apart_from_adding(): void
    {
        $club = $this->split();
        $note = $this->note($club);
        $revision = 1;
        $flip = function (string $ip) use ($note, &$revision): TestResponse {
            $status = $revision % 2 === 1 ? 'in_progress' : 'new';
            $response = $this->change($note, ['status' => $status, 'revision' => $revision], $ip);
            if ($response->status() === 200) {
                $revision = $response->json('note.revision');
            }

            return $response;
        };

        for ($i = 1; $i <= 30; $i++) {
            $flip('198.51.100.1')->assertOk();
        }
        $flip('198.51.100.1')->assertStatus(429);
        $flip('198.51.100.2')->assertOk();
        // Adding has its own counter.
        $this->add(['body' => 'إضافة بعد التعديلات'], '198.51.100.1')->assertCreated();

        // Three hundred a day from one address, however slowly.
        for ($minute = 1; $minute <= 9; $minute++) {
            $this->travel(61)->seconds();
            for ($i = 1; $i <= 30; $i++) {
                $flip('198.51.100.1')->assertOk();
            }
        }
        $this->travel(61)->seconds();
        $flip('198.51.100.1')->assertStatus(429);
        $this->asTenant($club, fn () => $this->assertSame(302, $note->fresh()->revision));
    }

    public function test_another_clubs_note_cannot_be_changed_from_this_clubs_website(): void
    {
        $club = $this->split();
        $other = $this->club('Other');
        $theirs = $this->note($other, ['body' => 'سرّ النادي الآخر']);

        $this->change($theirs, ['body' => 'من موقع نادٍ آخر', 'revision' => 1])->assertNotFound();
        $this->patchJson('/c/'.$club->slug.'/note/'.$theirs->id, ['status' => 'solved', 'revision' => 1])->assertNotFound();

        $this->asTenant($other, fn () => $this->assertSame(['سرّ النادي الآخر', TeamNote::NEW, 1], [$theirs->fresh()->body, $theirs->fresh()->status, $theirs->fresh()->revision]));
    }

    public function test_the_public_feed_shows_no_author_and_says_nothing_changed_until_something_did(): void
    {
        $club = $this->split();
        $reception = $this->staff($club, SystemRoles::RECEPTION, ['name' => 'سارة الاستقبال']);
        $manager = $this->staff($club, SystemRoles::MANAGER, ['name' => 'منى المديرة']);
        $note = $this->note($club, ['created_by' => $reception->id]);
        $this->asTenant($club, fn () => $note->forceFill(['status' => TeamNote::SOLVED, 'status_changed_by' => $manager->id, 'status_changed_at' => now()])->save());

        $first = $this->getJson(self::SITE.'/note/feed')->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertDontSee('سارة الاستقبال')->assertDontSee('منى المديرة')
            ->assertJsonPath('changed', true)->json();
        $this->assertSame([['id' => $note->id, 'section' => 'admin', 'body' => 'مشكلة', 'status' => 'solved', 'revision' => 2]], $first['notes']);
        $this->assertSame(['changed', 'notes', 'v'], collect($first)->keys()->sort()->values()->all());

        $this->getJson(self::SITE.'/note/feed?v='.urlencode($first['v']))->assertOk()->assertExactJson(['v' => $first['v'], 'changed' => false]);

        $this->add(['body' => 'باب الخزائن مكسور']);
        $second = $this->getJson(self::SITE.'/note/feed?v='.urlencode($first['v']))->assertJsonPath('changed', true)->json();
        $this->assertCount(2, $second['notes']);
    }

    public function test_adding_is_validated_and_kept_as_plain_text(): void
    {
        $club = $this->split();

        $this->add(['body' => '  اب  '])->assertUnprocessable()->assertJsonValidationErrors(['body' => '3']);
        $this->add(['body' => '   '])->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->add(['body' => str_repeat('ب', 1001)])->assertUnprocessable()->assertJsonValidationErrors(['body' => '1000']);
        $this->add(['section' => 'finance'])->assertUnprocessable()->assertJsonValidationErrors(['section' => 'القسم']);
        $this->add(['body' => ['مصفوفة']])->assertUnprocessable()->assertJsonValidationErrors(['body']);

        // Kept as typed and given back as text (the page shows it as text, never as HTML); control characters dropped.
        $html = $this->add(['body' => "<b>عريض</b> <script>alert(1)</script>\u{0007}"])->assertCreated()->json('note.body');
        $this->assertSame('<b>عريض</b> <script>alert(1)</script>', $html);
        $this->asTenant($club, fn () => $this->assertSame(1, TeamNote::count()));
    }

    public function test_the_hidden_field_a_person_never_fills_turns_a_robot_away(): void
    {
        $club = $this->split();

        $this->add(['website' => 'http://spam.example'])->assertUnprocessable();
        $this->asTenant($club, fn () => $this->assertSame(0, TeamNote::count()));

        $this->add(['website' => ''])->assertCreated();
    }

    public function test_adding_is_limited_per_address_by_the_minute_and_by_the_day(): void
    {
        $club = $this->split();

        for ($i = 1; $i <= 10; $i++) {
            $this->add(['body' => "ملاحظة رقم $i"], '198.51.100.1')->assertCreated();
        }
        $this->add(['body' => 'الحادية عشرة'], '198.51.100.1')->assertStatus(429);
        $this->add(['body' => 'من عنوان آخر'], '198.51.100.2')->assertCreated();

        // A hundred a day from one address, however slowly.
        for ($minute = 1; $minute <= 9; $minute++) {
            $this->travel(61)->seconds();
            for ($i = 1; $i <= 10; $i++) {
                $this->add(['body' => "دقيقة $minute رقم $i"], '198.51.100.1')->assertCreated();
            }
        }
        $this->travel(61)->seconds();
        $this->add(['body' => 'بعد المئة'], '198.51.100.1')->assertStatus(429);
        $this->asTenant($club, fn () => $this->assertSame(101, TeamNote::count()));
    }

    public function test_the_feed_is_limited_per_address(): void
    {
        $this->split();

        $limited = false;
        for ($i = 1; $i <= 130; $i++) {
            if ($this->getJson(self::SITE.'/note/feed')->status() === 429) {
                $limited = true;

                break;
            }
        }
        $this->assertTrue($limited, 'the feed answers 429 past its limit');
        $this->assertGreaterThan(60, $i, 'well above one tab polling every 5 seconds');
    }

    public function test_the_club_comes_from_the_domain_and_another_clubs_notes_are_never_shown(): void
    {
        $club = $this->split();
        $other = $this->club('Other');
        $this->note($other, ['body' => 'سرّ النادي الآخر']);
        $this->note($club, ['body' => 'ملاحظتنا']);

        $this->get(self::SITE.'/note')->assertOk()->assertDontSee('سرّ النادي الآخر')
            ->assertInertia(fn (Assert $page) => $page->has('notes', 1)->where('notes.0.body', 'ملاحظتنا'));
        $feed = $this->getJson(self::SITE.'/note/feed')->json('notes');
        $this->assertSame(['ملاحظتنا'], array_column($feed, 'body'));

        $id = $this->add(['body' => 'من الرابط العام'])->assertCreated()->json('note.id');
        $this->asTenant($club, fn () => $this->assertNotNull(TeamNote::find($id)));
        $this->asTenant($other, fn () => $this->assertSame(['سرّ النادي الآخر'], TeamNote::pluck('body')->all()));
    }

    public function test_without_a_domain_each_clubs_public_board_is_its_own(): void
    {
        $mine = $this->club('Mine');
        $other = $this->club('Other');
        $this->note($mine, ['body' => 'ملاحظتنا']);
        $this->note($other, ['body' => 'ملاحظتهم']);

        $this->get('/c/'.$mine->slug.'/note')->assertOk()->assertInertia(fn (Assert $page) => $page->has('notes', 1)->where('notes.0.body', 'ملاحظتنا'));
        $this->getJson('/c/'.$other->slug.'/note/feed')->assertOk()->assertJsonPath('notes.0.body', 'ملاحظتهم')->assertJsonCount(1, 'notes');
        $this->postJson('/c/'.$mine->slug.'/note', ['section' => 'admin', 'body' => 'من الرابط'])->assertCreated();
        $this->asTenant($other, fn () => $this->assertSame(1, TeamNote::count()));

        // A club this system does not serve has no public board.
        config(['gym.home_club' => $mine->slug]);
        $this->get('/c/'.$other->slug.'/note')->assertNotFound();
    }

    public function test_the_managers_see_a_public_problem_as_added_from_the_public_link(): void
    {
        $club = $this->split();
        $owner = $this->owner($club);
        $reception = $this->staff($club, SystemRoles::RECEPTION);
        $id = $this->add()->json('note.id');

        $row = collect($this->actingAs($owner)->getJson(self::PANEL.'/note/feed')->assertOk()->json('notes'))->firstWhere('id', $id);
        $this->assertNull($row['author']);
        $this->assertSame('public', $row['source']);

        // The board itself is unchanged for staff: reception sees no author and no source.
        $forReception = collect($this->actingAs($reception)->getJson(self::PANEL.'/note/feed')->json('notes'))->firstWhere('id', $id);
        $this->assertArrayNotHasKey('author', $forReception);
        $this->assertArrayNotHasKey('source', $forReception);

        // A guest changes it: the managers see that the last change came from the public link, and nobody else does.
        $this->change($id, ['status' => 'in_progress', 'revision' => 1])->assertOk();
        $row = collect($this->actingAs($owner)->getJson(self::PANEL.'/note/feed')->json('notes'))->firstWhere('id', $id);
        $this->assertSame('public', $row['last_source']);
        $this->assertNull($row['last_by']);
        $this->assertArrayNotHasKey('last_source', collect($this->actingAs($reception)->getJson(self::PANEL.'/note/feed')->json('notes'))->firstWhere('id', $id));

        // And reception (no notes.manage) changes its status there too; the public board shows it.
        $this->actingAs($reception)->patchJson(self::PANEL.'/note/'.$id, ['status' => 'solved', 'revision' => 2])->assertOk()->assertJsonPath('note.status', 'solved');
        $this->getJson(self::SITE.'/note/feed')->assertJsonPath('notes.0.status', 'solved')->assertJsonPath('notes.0.revision', 3);
    }

    public function test_the_panel_board_is_unchanged_for_signed_in_staff(): void
    {
        $club = $this->split();
        $owner = $this->owner($club);

        $this->actingAs($owner)->get(self::PANEL.'/note')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Gym/Notes')->where('canManage', true));
        $this->actingAs($owner)->postJson(self::PANEL.'/note', ['section' => 'admin', 'body' => 'من اللوحة'])->assertCreated();
        $this->asTenant($club, function () use ($owner) {
            $note = TeamNote::firstOrFail();
            $this->assertSame('panel', $note->source);
            $this->assertSame($owner->id, $note->created_by);
            $this->assertNull($note->ip_hash);
        });
    }

    public function test_a_guest_on_the_panels_board_is_sent_to_the_public_board(): void
    {
        $club = $this->split();
        $reception = $this->staff($club, SystemRoles::RECEPTION);

        $this->get(self::PANEL.'/note')->assertStatus(302)->assertRedirect(self::SITE.'/note');

        // The managers' link («للإدارة: تسجيل الدخول»): through the sign-in, then back to the panel's board.
        $this->get(self::PANEL.'/note?login=1')->assertRedirect(self::PANEL.'/login');
        $this->post(self::PANEL.'/login', ['email' => $reception->email, 'password' => 'password'])->assertRedirect(self::PANEL.'/note');
        $this->get(self::PANEL.'/note')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Gym/Notes'));
    }

    public function test_without_the_domain_split_a_guest_is_sent_to_the_clubs_public_path(): void
    {
        $club = $this->club();
        config(['gym.home_club' => $club->slug]);

        $this->get('/note')->assertStatus(302)->assertRedirect(url('/c/'.$club->slug.'/note'));
    }

    public function test_the_admin_address_sends_the_old_club_path_to_the_website(): void
    {
        $club = $this->split();

        $this->get(self::PANEL.'/c/'.$club->slug.'/note')->assertStatus(301)->assertRedirect(self::SITE.'/note');
    }

    public function test_the_sitemap_leaves_the_board_out(): void
    {
        $this->split();

        $xml = $this->get(self::SITE.'/sitemap.xml')->assertOk()->getContent();
        $this->assertStringNotContainsString('/note', $xml);
    }
}
