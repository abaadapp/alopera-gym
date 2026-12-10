<?php

namespace Tests\Feature;

use App\Core\Auth\PermissionRegistry;
use App\Core\Auth\SystemRoles;
use App\Modules\Accounting\Services\ChartOfAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * The panel says «المشتركين» for the club's members (owner's request, 2026-12-08), not «الأعضاء». The words for
 * membership (عضوية, العضويات) are not part of the change.
 */
class SubscribersTermTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    private const MEMBER_NOUN = '/(?<![\x{0621}-\x{064A}])(?:[وفبل]?ال|لل|[وبل])?(?:عضو|عضوة|أعضاء|عضوات|أعضائه)(?![\x{0621}-\x{064A}])/u';

    public function test_the_permission_labels_and_role_descriptions_say_subscribers(): void
    {
        $this->assertSame('المشتركين', PermissionRegistry::GROUPS['members']['label']);
        $this->assertSame('عرض المشتركين', PermissionRegistry::GROUPS['members']['permissions']['members.view']);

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
            $this->assertDoesNotMatchRegularExpression(self::MEMBER_NOUN, $text);
        }
    }

    public function test_a_club_holding_the_old_built_in_texts_gets_the_new_ones_and_its_own_words_stay(): void
    {
        $club = $this->club();
        $this->asTenant($club, fn () => app(ChartOfAccounts::class)->ensure());
        $migration = require base_path('database/migrations/2026_12_08_000100_subscribers_term_in_built_in_labels.php');
        [$receptionOld, $receptionNew] = $migration::ROLES['reception'];

        DB::table('roles')->where('tenant_id', $club->id)->where('key', 'reception')->update(['description' => $receptionOld]);
        DB::table('roles')->where('tenant_id', $club->id)->where('key', 'trainer')->update(['description' => 'وصف كتبته المالكة للأعضاء']);
        DB::table('gym_accounts')->where('tenant_id', $club->id)->where('system_key', 'receivable')->update(['name' => 'ذمم الأعضاء']);

        $migration->up();

        $this->assertSame($receptionNew, DB::table('roles')->where('tenant_id', $club->id)->where('key', 'reception')->value('description'));
        $this->assertSame('وصف كتبته المالكة للأعضاء', DB::table('roles')->where('tenant_id', $club->id)->where('key', 'trainer')->value('description'));
        $this->assertSame('ذمم المشتركين', DB::table('gym_accounts')->where('tenant_id', $club->id)->where('system_key', 'receivable')->value('name'));
        // «العضويات» then became «الاشتراكات» (2026-12-09): the next migration takes this text to today's definition.
        $next = require base_path('database/migrations/2026_12_09_000700_subscriptions_term_in_built_in_labels.php');
        $this->assertSame($receptionNew, $next::ROLES['reception'][0]);
        $this->assertSame(SystemRoles::definitions()[SystemRoles::RECEPTION]['description'], $next::ROLES['reception'][1]);
    }
}
