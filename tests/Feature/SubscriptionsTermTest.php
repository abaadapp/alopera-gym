<?php

namespace Tests\Feature;

use App\Core\Auth\PermissionRegistry;
use App\Core\Auth\SystemRoles;
use App\Modules\Accounting\Services\ChartOfAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The panel says «الاشتراكات» / «اشتراك» for memberships (owner's decision, 2026-12-09), completing «المشتركين» (#294):
 * no «عضوية», «العضويات», «عضويتكِ»… is left in what staff or members read. Code identifiers (membership, memberships.*)
 * are English and not touched. The exceptions are listed below, each with its reason.
 */
class SubscriptionsTermTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    /** Any form of the membership noun: عضوية، العضوية، العضويات، عضويات، عضويتكِ، لعضوية… */
    private const MEMBERSHIP_NOUN = '/عضوي/u';

    /**
     * Where the old word may stay, and why: file => a pattern every allowed line matches.
     *
     * @var array<string, string>
     */
    private const ALLOWED = [
        // The WhatsApp texts Meta approved (and their earlier versions, matched against what Meta holds): a change
        // would need a new approval, so they stay as Meta has them.
        'app/Modules/Messaging/Services/TemplateCatalog.php' => "/'(body|previous_bodies)' =>/u",
        // Historical defaults matched against stored rows, so an old description is recognised and replaced.
        'app/Core/Auth/SystemRoleSync.php' => '/SystemRoles::RECEPTION => /u',
    ];

    public function test_no_membership_noun_is_left_in_the_panel_site_or_portal_sources(): void
    {
        $found = [];
        foreach (['app', 'resources/js', 'lang'] as $root) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($root), RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $path = str_replace(base_path().'/', '', $file->getPathname());
                // Migrations hold the old texts on purpose: they find the stored rows that still carry them.
                if (! preg_match('/\.(php|ts|tsx|json|md)$/', $path) || str_contains($path, '/Database/migrations/')) {
                    continue;
                }
                foreach (file($file->getPathname()) as $n => $line) {
                    if (preg_match(self::MEMBERSHIP_NOUN, $line) && ! (isset(self::ALLOWED[$path]) && preg_match(self::ALLOWED[$path], $line))) {
                        $found[] = $path.':'.($n + 1).': '.mb_substr(trim($line), 0, 120);
                    }
                }
            }
        }

        $this->assertSame([], $found, "«عضوية» is now «اشتراك» (and «العضويات» «الاشتراكات»):\n".implode("\n", $found));
    }

    public function test_the_permission_labels_and_role_descriptions_say_subscriptions(): void
    {
        $this->assertSame('الاشتراكات', PermissionRegistry::GROUPS['memberships']['label']);
        $this->assertSame('بيع وتجديد الاشتراكات', PermissionRegistry::GROUPS['memberships']['permissions']['memberships.sell']);
        $this->assertSame('يبيع اشتراكًا جديدًا أو يجدّد اشتراكًا قائمًا بفاتورة.', PermissionRegistry::DESCRIPTIONS['memberships.sell']);

        $texts = [];
        foreach (PermissionRegistry::GROUPS as $group) {
            $texts[] = $group['label'];
            array_push($texts, ...array_values($group['permissions']));
        }
        array_push($texts, ...array_values(PermissionRegistry::DESCRIPTIONS));
        foreach (SystemRoles::definitions() as $role) {
            $texts[] = (string) ($role['description'] ?? '');
        }
        foreach ($texts as $text) {
            $this->assertDoesNotMatchRegularExpression(self::MEMBERSHIP_NOUN, $text);
        }
    }

    public function test_a_club_holding_the_old_built_in_texts_gets_the_new_ones_and_its_own_words_stay(): void
    {
        $club = $this->club();
        $this->asTenant($club, fn () => app(ChartOfAccounts::class)->ensure());
        $migration = require base_path('database/migrations/2026_12_09_000700_subscriptions_term_in_built_in_labels.php');

        foreach (['reception', 'cashier'] as $key) {
            DB::table('roles')->where('tenant_id', $club->id)->where('key', $key)->update(['description' => $migration::ROLES[$key][0]]);
        }
        DB::table('roles')->where('tenant_id', $club->id)->where('key', 'trainer')->update(['description' => 'وصف كتبته المالكة عن العضويات']);
        DB::table('gym_accounts')->where('tenant_id', $club->id)->where('system_key', 'revenue_membership')->update(['name' => 'إيرادات العضويات']);

        $migration->up();

        foreach (['reception' => SystemRoles::RECEPTION, 'cashier' => SystemRoles::CASHIER] as $key => $role) {
            $this->assertSame($migration::ROLES[$key][1], DB::table('roles')->where('tenant_id', $club->id)->where('key', $key)->value('description'));
            $this->assertSame(SystemRoles::definitions()[$role]['description'], $migration::ROLES[$key][1], "$key: the migration writes today's definition");
        }
        $this->assertSame(SystemRoles::definitions()[SystemRoles::TRAINER]['description'], $migration::ROLES['trainer'][1]);
        $this->assertSame('وصف كتبته المالكة عن العضويات', DB::table('roles')->where('tenant_id', $club->id)->where('key', 'trainer')->value('description'));
        $this->assertSame('إيرادات الاشتراكات', DB::table('gym_accounts')->where('tenant_id', $club->id)->where('system_key', 'revenue_membership')->value('name'));
    }

    public function test_the_portal_and_site_keep_their_english_and_urdu_for_the_new_words(): void
    {
        $portal = json_decode((string) file_get_contents(resource_path('js/i18n/portal.en.json')), true);
        $this->assertSame('My membership', $portal['اشتراكي']);
        $this->assertSame('Member no. :number', $portal['رقم المشتركة :number']);
        $this->assertSame('You have no valid membership on the date of this class.', trans('لا يوجد اشتراك ساري بتاريخ هذه الحصة.', [], 'en'));
        $this->assertSame('Start your membership', trans('ابدئي اشتراككِ', [], 'en'));
    }
}
