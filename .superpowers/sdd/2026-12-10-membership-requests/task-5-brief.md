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

