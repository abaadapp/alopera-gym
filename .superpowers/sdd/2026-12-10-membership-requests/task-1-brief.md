### Task 1: Schema, models, permission

**Files:**
- Create: `app/Modules/Gym/Database/migrations/2026_12_10_000100_membership_requests.php`
  - adds `gym_memberships.starts_on_activation` boolean default false;
  - creates `gym_membership_requests`.
- Create: `app/Modules/Gym/Models/MembershipRequest.php`
- Modify: `app/Modules/Gym/Models/Membership.php` (cast, `isWaiting(): bool` = status SCHEDULED and flag)
- Modify: `app/Core/Backup/TenantTables.php` (after `gym_membership_checkouts`)
- Modify: `app/Core/Auth/PermissionRegistry.php`:
  - add `memberships.start_date`;
  - change the `memberships.upgrade` label to «الانتقال لباقة أعلى» and its description to «ينقل المشتركة إلى باقة أعلى بدفع فرق السعر».
- Modify: `app/Core/Auth/SystemRoleSync.php` (`NEW` += `memberships.start_date`)
- Create: `database/migrations/2026_12_10_000200_grant_start_date_to_manager.php` (adds this one permission only)
- Test: `tests/Feature/MembershipRequestsSchemaTest.php`

**`gym_membership_requests` columns:**
- `tenant_id`, `member_id`, `membership_id`
- `type` (`upgrade`|`start_date`)
- `status` (`pending`|`approved`|`done`|`rejected`|`withdrawn`)
- `data` json: `{membership_plan_id, coupon_code}` or `{starts_on}`
- `difference` decimal(12,3) default 0, `reason`(255)
- `requested_by` FK users, `decided_by?`, `decided_at?`, `decision_note?`
- `result_membership_id?` (nullOnDelete), timestamps
- Partial unique index `(membership_id)` where status in (`pending`,`approved`): one open request per membership.

**Model constants:**
- `MembershipRequest::UPGRADE`, `START_DATE`, `PENDING`, `APPROVED`, `DONE`, `REJECTED`, `WITHDRAWN`
- `TYPES` labels: «انتقال لباقة أعلى», «تعديل تاريخ البداية»
- `STATUSES` labels: «بانتظار الاعتماد», «معتمد — بانتظار التحصيل», «نُفّذ», «مرفوض», «مسحوب»

**Steps:**
- [ ] **Write the failing tests:**
  - `test_requests_are_scoped_to_their_club`
  - `test_one_open_request_per_membership` (second pending insert → `UniqueConstraintViolationException`)
  - `test_old_memberships_are_not_waiting` (default false)
  - `test_the_migration_grants_only_start_date_to_the_manager` (a stripped `nutrition.view_all` stays off)
- [ ] **Run:** `DB_DATABASE=alopera_gym_mreq_testing php artisan test tests/Feature/MembershipRequestsSchemaTest.php`. Expected: FAIL.
- [ ] **Implement.**
- [ ] **Run again** with `tests/Feature/TenantIsolationTest.php`, `StaffRolesTest.php` and `PermissionsTest.php`. Expected: PASS.
- [ ] **Commit:** `feat(memberships): request table, waiting flag, start-date permission`

