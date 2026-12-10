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

