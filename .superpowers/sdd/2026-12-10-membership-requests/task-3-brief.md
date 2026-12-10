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

