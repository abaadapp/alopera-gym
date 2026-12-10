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

