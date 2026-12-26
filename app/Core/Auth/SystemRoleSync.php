<?php

namespace App\Core\Auth;

use App\Core\Audit\AuditLogger;
use App\Core\Tenancy\TenantContext;
use App\Models\Role;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Brings a club's stored system roles in step with SystemRoles after the staff roles changed (December 2026): a club
 * that already exists keeps its roles as they were saved, so this runs once from a migration for every club, and again
 * by hand with `php artisan gym:sync-roles` (idempotent: a second run changes nothing).
 *
 *   reception      gets every permission of its definition it lacks, and loses those of NEVER (the main dashboard,
 *                  the financial figures, the books, expenses, payroll, users and roles, sensitive settings, undoing
 *                  money). Anything else the owner added to it stays.
 *   trainer        the same: the view-only additions of its definition; NEVER taken off.
 *   nutritionist   created with its definition when the club has none.
 *   manager        only the permissions new in this change (NEW) that its definition holds, so it keeps seeing the
 *                  plans, personal training and nutrition pages; nothing taken off.
 *   cashier        the same as the manager: only NEW ones its definition holds (her own cash shift, 2026-12-09), so
 *                  what the owner took off the till's role stays off.
 *
 * Only system roles (is_system) are touched: custom roles and each person's own permission list are left as they are.
 * Every change is written to the audit trail (the role's own role.updated / role.created with before and after, and a
 * roles.synced summary of what was added and removed).
 */
final class SystemRoleSync
{
    /** The permissions introduced since the system roles were last defined (the desk's own cash shift the website's contact messages: 2026-12-09; the start date of a membership, the training files: 2026-12-10; the fixed assets: 2026-12-11; the team notes board: 2026-12-12; checking the machines' deposits: 2026-12-26). */
    public const NEW = ['plans.view', 'pt.view', 'pt.sessions', 'nutrition.view', 'nutrition.view_all', 'staff_shifts.view', 'staff_shifts.manage', 'cash_shifts.own', 'website.messages', 'memberships.start_date', 'training.files', 'training.view_all', 'assets.view', 'assets.manage', 'notes.view', 'notes.manage', 'revenue_devices.check'];

    /** The roles that only take the NEW permissions of their definition, never the whole of it again. */
    private const NEW_ONLY = [SystemRoles::MANAGER, SystemRoles::CASHIER];

    /** What reception and the trainer never hold (the club's rule, 2026-12): kept off the stored roles by every sync. */
    private const NEVER_STAFF = [
        'dashboard.view', 'reports.financial', 'reports.export',
        'accounting.view', 'accounting.manage', 'accounting.close', 'accounting.reopen', 'accounting.all_branches',
        'expenses.manage', 'dues.view', 'cash_shifts.view', 'cash_shifts.manage',
        'payroll.salaries', 'payroll.compensation', 'payroll.prepare', 'payroll.edit', 'payroll.approve', 'payroll.pay', 'payroll.payslips', 'payroll.reports',
        'employees.access', 'users.manage', 'roles.manage',
        'settings.manage', 'integrations.manage', 'backups.manage', 'branches.manage', 'papers.manage', 'whatsapp.manage_settings', 'website.manage',
        'invoices.void', 'invoices.credit', 'payments.refund', 'payments.cancel', 'payments.review', 'sales.refund',
        'plans.manage', 'members.delete', 'members.export',
    ];

    /** @var array<string, list<string>> */
    public const NEVER = [
        SystemRoles::RECEPTION => self::NEVER_STAFF,
        SystemRoles::TRAINER => self::NEVER_STAFF,
        SystemRoles::NUTRITIONIST => [],
    ];

    /** A description still the old default is replaced by the new one (one written by the owner stays). */
    private const OLD_DESCRIPTIONS = [
        SystemRoles::RECEPTION => 'تسجيل الدخول والحجوزات وبيع العضويات والمنتجات وتحصيل الدفعات وتسليم طلبات الموقع.',
        SystemRoles::TRAINER => 'حصصه وجلساته الفردية وتسجيل حضور أعضائه.',
        SystemRoles::NUTRITIONIST => 'المشتركات في باقات التغذية المسندة إليها فقط: الاسم والهاتف والباقة والتواريخ والحالة وجلسات المتابعة المتبقية، دون بيانات مالية.',
    ];

    public function __construct(
        private readonly TenantContext $tenants,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * What one stored system role becomes (a pure function, used by the migration too): its stored list with its
     * definition's permissions added (the manager: only the NEW ones its definition holds) and NEVER taken off; an old
     * default description replaced by the new one.
     *
     * @param  list<string>  $stored
     * @return array{permissions: list<string>, added: list<string>, removed: list<string>, description: ?string}
     */
    public static function plan(string $key, array $stored, ?string $description): array
    {
        $definition = SystemRoles::definitions()[$key];
        $wanted = in_array($key, self::NEW_ONLY, true)
            ? array_values(array_intersect(self::NEW, $definition['permissions']))
            : $definition['permissions'];
        $next = array_values(array_diff(array_values(array_unique([...$stored, ...$wanted])), self::NEVER[$key] ?? []));

        return [
            'permissions' => $next,
            'added' => array_values(array_diff($next, $stored)),
            'removed' => array_values(array_diff($stored, $next)),
            'description' => isset(self::OLD_DESCRIPTIONS[$key]) && $description === self::OLD_DESCRIPTIONS[$key] ? $definition['description'] : $description,
        ];
    }

    /** @return array<string, string> each system role's key => created, updated or unchanged */
    public function sync(Tenant $tenant): array
    {
        return $this->tenants->run($tenant, fn () => DB::transaction(function () {
            $result = [];
            $definitions = SystemRoles::definitions();

            foreach ([SystemRoles::RECEPTION, SystemRoles::TRAINER, SystemRoles::NUTRITIONIST, SystemRoles::MANAGER, SystemRoles::CASHIER] as $key) {
                $definition = $definitions[$key];
                $role = Role::where('key', $key)->lockForUpdate()->first();

                if (! $role) {
                    if ($key !== SystemRoles::NUTRITIONIST) {
                        $result[$key] = 'missing';

                        continue;
                    }
                    $role = Role::create([
                        'key' => $key, 'name' => $definition['name'], 'description' => $definition['description'],
                        'permissions' => $definition['permissions'], 'is_system' => true, 'is_locked' => false,
                    ]);
                    $this->audit->log('roles.synced', $role, ['role' => $key, 'added' => $definition['permissions'], 'removed' => []]);
                    $result[$key] = 'created';

                    continue;
                }

                // A custom role that happens to carry the key is not a system role: never touched.
                if (! $role->is_system) {
                    $result[$key] = 'unchanged';

                    continue;
                }

                $stored = array_values(array_filter((array) ($role->permissions ?? []), 'is_string'));
                if (in_array('*', $stored, true)) {
                    $result[$key] = 'unchanged';

                    continue;
                }

                ['permissions' => $next, 'added' => $added, 'removed' => $removed, 'description' => $description] = self::plan($key, $stored, $role->description);

                if ($added === [] && $removed === [] && $description === $role->description) {
                    $result[$key] = 'unchanged';

                    continue;
                }

                $role->permissions = $next;
                $role->description = $description;
                $role->save();
                $this->audit->log('roles.synced', $role, ['role' => $key, 'added' => $added, 'removed' => $removed]);
                $result[$key] = 'updated';
            }

            return $result;
        }));
    }
}
