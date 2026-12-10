# Subscription Operations and Approval Requests — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Deliver four changes:
- a new member's paid membership starts on her activation day (enrollment or first allowed entry);
- «الانتقال لباقة أعلى» charges the plan-price difference;
- the start date of an unused membership can be changed;
- whoever lacks the permission sends an approval request, which management approves (an upgrade is then collected at the desk exactly as approved).

**Architecture:**
- A `starts_on_activation` flag on `gym_memberships`, set in `MembershipService::create()` and cleared by `MembershipService::startOnActivation()`. The callers are enrollment (`MemberController`, `ZkPushCommands`) and the first allowed entry (`AccessControlService::recordEntry`).
- `MembershipService::upgrade()` is rewritten to the new pricing and dates.
- A new `MembershipService::changeStart()`.
- A new table `gym_membership_requests` with `MembershipRequestService` (create, approve, reject, withdraw, collect). Execution goes through `PaidSales` and `MembershipService`.

**Tech Stack:** Laravel 13 / PHP 8.4 / PostgreSQL 16 / Inertia React TS, PHPUnit feature tests.

**Spec:** `docs/superpowers/specs/2026-12-10-membership-requests-design.md`

## Global Constraints

**Money and existing data**
- Money is `decimal(12,3)`, and arithmetic goes through `App\Core\Support\Money`.
- An invoice issued is never changed. An upgrade issues its own invoice for the difference. A start-date change touches no money.
- Memberships sold before deploy are never altered: the migration adds `starts_on_activation` with default `false`.

**Tenancy, routes and permissions**
- New tables use `BelongsToTenant` and are listed in `TenantTables`. Request ids are validated with `TenantRule::exists()`.
- Club routes use `can:` middleware.
- New permission `memberships.start_date` («تعديل تاريخ بداية العضوية»). It is granted to the stored manager role by a migration that adds only it, modelled on `database/migrations/2026_12_09_000200_grant_staff_shifts_to_manager.php`.

**Policy**
- No downgrade, no refund, no new cancellation path.
- Paid at the desk (rule of 2026-11-25). An approved upgrade runs only through `PaidSales::upgrade` with a payment.

**Behaviour**
- Audit events: `membership_request.created|approved|rejected|withdrawn|collected`.
- Membership events: `started_on_activation`, `start_changed`.
- Bell kind `membership`, through `StaffNotifier::notify()` and `notifyUser()`.

## Review Focus

1. **A waiting membership never expires or starts by the clock.** `runDailyTransitions` skips it, and enrollment is allowed with it even after its provisional end.
2. **First entry and enrollment race.** Whichever comes first starts it, exactly once (locked). The other finds it already started and changes nothing.
3. **Upgrade price chain.** Upgrade A100 → B150 (paid 50), then B → C200, charges 50. A gift membership's value is the gift price. A cheaper or same-price plan is refused.
4. **Stale approval.** Approval and collection recompute the difference. If it differs from the stored one, or the membership has changed (status, entry recorded, another sale pending), they refuse with `request` and the request stays as it was.
5. **One open request per membership, and no double collection.** Collecting an approved upgrade twice (double click) charges once.

---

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

### Task 2: Start on the activation day

**Files:**
- Modify: `app/Modules/Gym/Services/MembershipService.php`
- Modify: `app/Modules/Gym/Models/Membership.php` (`grantsAccessOn`)
- Modify: `app/Modules/Gym/Models/Member.php` (`hasPaidMembership`)
- Modify: `app/Modules/Gym/Http/Controllers/MemberController.php` (enroll)
- Modify: `app/Modules/Gym/Access/ZkPush/ZkPushCommands.php` (`enrollWhenComplete`)
- Modify: `app/Modules/Gym/Access/AccessControlService.php` (`recordEntry`)
- Test: `tests/Feature/MembershipStartsOnActivationTest.php`

**Interfaces — Produces:**
- **`create()`** sets `starts_on_activation = true` when all three hold:
  - `$kind === KIND_NEW`;
  - the member has `enrolled_at === null`;
  - `starts_on` is absent or equals today.

  `activate()` keeps a waiting membership `SCHEDULED`: `starts_on` is today and the flag is set, so it is scheduled, not active.
- **`MembershipService::startOnActivation(Membership $m, CarbonImmutable $day): bool`**
  - Under a row lock, if it is still waiting: `starts_on = $day`, `ends_on = plan->endDateFrom($day)` (from `plan_snapshot`'s duration via the plan; a gift uses its duration plan), `status = ACTIVE`, flag false.
  - Writes the event `started_on_activation` with `{from, to, ends_on}` and dispatches `MembershipActivated`.
  - Returns false when it is no longer waiting.
- **`MembershipService::startWaitingFor(Member $member, CarbonImmutable $day): int`** starts each of her waiting memberships. Called on enrollment.
- **`runDailyTransitions`** skips waiting memberships: no start, no expiry.
- **`Membership::grantsAccessOn`** returns true for a waiting membership whatever the date.
- **`Member::hasPaidMembership`** also counts a waiting membership whatever its `ends_on`.
- **`AccessControlService::recordEntry`**: after an allowed entry whose membership `isWaiting()`, it calls `startOnActivation($membership, today in the club zone)`.

**Tests:**
- `test_a_new_member_not_enrolled_waits_and_starts_on_enrollment_day`: sold 2026-12-01 as a monthly, enrolled 2026-12-08, gives `starts_on` 12-08 and `ends_on` 2027-01-08.
- `test_her_first_allowed_entry_starts_it_when_it_comes_first` (manual check-in through `CheckInController`).
- `test_enrollment_after_the_entry_changes_nothing`
- `test_a_waiting_membership_never_expires_or_starts_by_the_daily_job` (2 months later it is still waiting, and enrollment is allowed).
- `test_a_start_date_chosen_by_staff_wins` (a date 3 days back means no waiting).
- `test_an_already_enrolled_member_and_a_renewal_never_wait`
- `test_the_invoice_is_unchanged_when_it_starts`

**Steps:**
- [ ] **Write the tests.**
- [ ] **Run them.** Expected: FAIL.
- [ ] **Implement.**
- [ ] **Run them**, plus `tests/Feature/AttendanceMembershipTest.php`, `MemberEnrollment*Test.php` and `ZkPush*Test.php`. Expected: PASS.
- [ ] **Commit:** `feat(memberships): a new member's membership starts on her first day`

### Task 3: «الانتقال لباقة أعلى» at the price difference

**Files:**
- Modify: `MembershipService.php`:
  - `upgrade()`;
  - new `upgradeTerms(Membership $current, MembershipPlan $plan): array{value: string, starts_on: CarbonImmutable, ends_on: CarbonImmutable, waiting: bool}`;
  - new `paidValue(Membership $m): string`.
- Modify: `MembershipController::quote` (`upgrade_from` uses `paidValue`) and `MembershipController::upgrade`.
- Test: `tests/Feature/MembershipUpgradeDifferenceTest.php`

**Rules:**
- **`paidValue()`:**
  - normally `price − discount` (not minus `credit_applied`);
  - a gift membership uses the gift's price;
  - never negative.
- **Allowed** from ACTIVE, or from SCHEDULED including waiting.
- **Refused**, each with a `BusinessRuleException` and Arabic copy:
  - `membership.upgrade_frozen`: FROZEN, or an open or scheduled freeze;
  - `membership.upgrade_not_higher`: `Money::cmp(plan->price, current->price) <= 0`;
  - `membership.upgrade_shorter`: the new end ≤ today or ≤ the current end.
- **Dates and credit:**
  - The new period starts on `current->starts_on`. The waiting flag is copied.
  - `ends_on = plan->endDateFrom(start)` plus the frozen days already taken (`sum(gym_membership_freezes.days)` of closed freezes).
  - The credit is `paidValue(current)`.
- `activate()` is unchanged: it replaces the current membership as `upgraded` and calls `pushBack`.

**Tests:**
- `test_moving_up_charges_the_price_difference_and_keeps_the_start` (monthly 15 started 12-01, quarterly 40: invoice 25, starts 12-01, ends 2027-03-01)
- `test_a_chain_of_upgrades_charges_only_the_new_difference` (100 → 150 → 200 charges 50 the second time)
- `test_a_gift_membership_is_worth_the_gift_price`
- `test_a_cheaper_or_equal_plan_is_refused`
- `test_a_frozen_membership_cannot_move_up_until_resumed`
- `test_a_waiting_membership_moves_up_and_still_waits`
- `test_the_quote_shows_the_same_difference`

**Steps:**
- [ ] **Write the tests.**
- [ ] **Run them.** Expected: FAIL.
- [ ] **Implement.**
- [ ] **Run them**, plus every existing test that greps `upgrade` in `tests/Feature`. Expected: PASS. Update any old test that asserted the pro-rata credit, and record the change as a ruling.
- [ ] **Commit:** `feat(memberships): move to a higher plan at the price difference`

### Task 4: Change the start date

**Files:**
- Modify: `MembershipService.php`: `changeStart(Membership $m, CarbonImmutable $start, string $reason): Membership`
- Modify: `MembershipController.php`: `startDate(Request, Membership)`
- Modify: routes: `POST /memberships/{membership}/start-date` → `club.memberships.start-date`, `can:memberships.start_date`
- Test: `tests/Feature/MembershipStartDateTest.php`

**Rules:**
- **Refused** when:
  - status is not ACTIVE or SCHEDULED;
  - any allowed `CheckIn` has `membership_id = m.id` (`membership.used`);
  - `$start < today`;
  - it overlaps another of her ACTIVE, SCHEDULED or FROZEN memberships (reuse `assertNoOverlap`, excluding itself).
- **Effect:**
  - `starts_on = start`, `ends_on` moves by the same number of days;
  - status becomes SCHEDULED, or ACTIVE when the start is today;
  - the waiting flag is set false;
  - `pushBack` on her later memberships;
  - event `start_changed` with `{from, to, reason}`.

**Tests:**
- `test_an_unused_membership_moves_to_a_new_start_and_keeps_its_length`
- `test_a_used_membership_or_a_past_date_is_refused`
- `test_later_periods_move_with_it`
- `test_reception_without_the_permission_is_forbidden`

**Steps:**
- [ ] **Write the tests.**
- [ ] **Run them.** Expected: FAIL.
- [ ] **Implement.**
- [ ] **Run them.** Expected: PASS.
- [ ] **Commit:** `feat(memberships): change the start date of an unused membership`

### Task 5: Approval requests

**Files:**
- Create: `app/Modules/Gym/Services/MembershipRequestService.php`
- Create: `app/Modules/Gym/Http/Controllers/MembershipRequestController.php`
- Modify: `app/Modules/Gym/Http/routes.php`:
  - `POST /memberships/{membership}/requests` (`club.membership-requests.store`, `can:memberships.sell`)
  - `GET /membership-requests` (`club.membership-requests.index`, gate `memberships.requests`)
  - `POST /membership-requests/{membershipRequest}/approve|reject` (gate `memberships.decide`)
  - `POST /membership-requests/{membershipRequest}/withdraw` (the requester, or a decider)
  - `POST /membership-requests/{membershipRequest}/collect` (`can:memberships.sell`, plus the payment fields and `client_key`, as in `MembershipController::upgrade`)
- Modify: `app/Providers/AppServiceProvider.php`:
  - gate `memberships.decide` = canAny(`memberships.upgrade`, `memberships.start_date`);
  - gate `memberships.requests` = canAny(that, `memberships.sell`).
- Modify: `app/Models/StaffNotification.php`, `NotificationController::KIND_LABELS` and `Topbar` icons, only if `membership` is not already a kind. It already is: reuse it.
- Test: `tests/Feature/MembershipRequestsTest.php`

**Interfaces — Produces:**
- **`create(Membership $m, string $type, array $data, string $reason, User $by): MembershipRequest`**
  - It validates by calling the same checks as the operation, as a dry run:
    - `upgradeTerms` for `upgrade` (the difference is `plan price − paidValue`, minus the coupon discount if any);
    - the `changeStart` rules for `start_date`.
  - It stores the difference and notifies the deciders for that type.
  - **Refused when:**
    - the user already holds the type's permission (`request.direct`: «نفّذيها مباشرة»);
    - an open request exists for the membership.
- **`approve(MembershipRequest $r, User $by, ?string $note)`**, under a lock while pending:
  - `start_date` runs `changeStart` and becomes DONE;
  - `upgrade` recomputes the difference and refuses on a mismatch; if it matches, it becomes APPROVED and notifies the requester.
- **`collect(MembershipRequest $r, array $payment, User $by): Membership`**, under a lock while APPROVED:
  - recomputes the difference and refuses on a mismatch;
  - runs `PaidSales::upgrade($m, plan, ['coupon_code'], payment)`;
  - becomes DONE with `result_membership_id`.

  It is wrapped in `SubmittedOnce` by the controller.
- **`reject` and `withdraw`:** allowed while PENDING or APPROVED, under a lock.
- **`mayDecide(User, MembershipRequest): bool`**: the type's permission.
- **Errors:** every operation's `BusinessRuleException` or `ValidationException` is rethrown under the `request` key.

**Tests:**
- `test_reception_sends_an_upgrade_request_with_the_difference_and_the_manager_is_notified`
- `test_approving_an_upgrade_waits_for_the_desk_to_collect_exactly_that` (the collected invoice equals the stored difference)
- `test_a_start_date_request_runs_on_approval`
- `test_approval_refuses_when_the_price_changed_since` (**RF4**)
- `test_collecting_twice_charges_once` (**RF5**)
- `test_one_open_request_per_membership`
- `test_someone_with_the_permission_is_told_to_do_it_directly`
- `test_reception_cannot_approve` (403)
- `test_ids_from_another_club_are_not_found`

**Steps:**
- [ ] **Write the tests.**
- [ ] **Run them.** Expected: FAIL.
- [ ] **Implement.**
- [ ] **Run them.** Expected: PASS.
- [ ] **Commit:** `feat(memberships): approval requests for upgrades and start dates`

### Task 6: Screens

**Files:**
- Modify: `resources/js/Pages/Gym/Members/Show.tsx`, the membership row actions:
  - **«الانتقال لباقة أعلى»**, shown for ACTIVE or SCHEDULED. Plans are filtered to dearer ones, and the difference comes from `quote`. With `memberships.upgrade` it is the existing paid flow; without it, the button reads «طلب موافقة» and the form asks for the reason.
  - **«تعديل تاريخ البداية»**, shown when `can_change_start` (the server computes it: no allowed entry, status ACTIVE or SCHEDULED). It is a direct POST with `memberships.start_date`, or a request without it.
  - A **badge «ينتظر أول حضور»** on waiting memberships.
  - **Open requests** on the member file, with «تحصيل الفرق» (the payment picker, reusing `PaymentPicker`) for APPROVED upgrades, and «سحب».
- Modify: `app/Modules/Gym/Http/Controllers/MemberController.php::show` props:
  - per membership: `waiting`, `can_change_start`;
  - `requests` (open ones for the member);
  - `can.request` flags.
- Create: `resources/js/Pages/Gym/MembershipRequests/Index.tsx`: pending first, then approved awaiting collection, then the last 50 decided, each with approve and reject plus a note.
- Modify: `resources/js/lib/nav.ts`: tab «طلبات الموافقة» in «العضويات والباقات», permission `['memberships.upgrade','memberships.start_date','memberships.sell']`.
- Test: `tests/Feature/MembershipRequestPagesTest.php`, plus `tests/js/` only if pure helpers are added.

**Steps:**
- [ ] **Write the failing prop tests:**
  - the member show page carries `waiting`, `can_change_start` and `requests`;
  - the requests index lists pending first;
  - the cashier role gets 403 on the index.
- [ ] **Implement** the controllers and pages.
- [ ] **Run:** `tsc`, `vitest`, `npm run build`.
- [ ] **Browser check** on an isolated database at desktop and 390px, as reception:
  - request an upgrade;
  - as the owner, approve it;
  - as reception, collect it;
  - change a start date.
- [ ] **Commit:** `feat(memberships): request, approve and collect from the member file`

### Task 7: Docs and full verification

- [ ] Update `docs/ARCHITECTURE.md` with a section «عمليات الاشتراك وطلبات الموافقة (2026-12-10)».
- [ ] Run the full PHP suite, plus `vitest`, `tsc`, `build` and `pint --test`, all green. Rerun alone any concurrency classes that hit «out of shared memory» while other sessions are testing.
- [ ] **Commit:** `docs(memberships): subscription operations and approval requests`
