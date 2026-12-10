# SDD ledger — plan: /Users/macbook/alopera-gym-1/docs/superpowers/plans/2026-12-10-membership-requests.md
Spec: docs/superpowers/specs/2026-12-10-membership-requests-design.md
Pre-flight:
- T2 startOnActivation ↔ T3 upgrade of a waiting membership: T3 copies the flag; T2's daily skip covers both — consistent.
- T3 upgradeTerms/paidValue ↔ T5 request dry-run and collect: T5 calls the same functions — consistent.
- T4 changeStart ↔ T5 start_date approval: T5 calls changeStart — consistent.
Task 1: complete (commits 00ac00d..d21f7ef, tests: php artisan test tests/Feature/MembershipRequestsSchemaTest.php → {"tool":"phpunit","result":"passed","tests":4,"passed":4,"assertions":7,"duration_ms":5408})
Task 2: Ruling: BuildsClubs::member() makes enrolled members by default ('enrolled' => false opts out) so unrelated tests keep their sold-and-active fixtures; the enrollment tests opt out — cost: none, the real rule is tested in MembershipStartsOnActivationTest.
Task 2: Ruling: a waiting membership's «membership_activated» WhatsApp waits for its real start (MemberNotifier skips waiting; startOnActivation dispatches MembershipActivated) — otherwise the message would carry provisional dates — cost: the welcome-at-payment for new customers now comes later; 8 old-rule test expectations updated.
Task 2: Ruling: a staff-chosen start equal to today still waits (the wizard always sends today) — only another day counts as chosen — cost: none.
Task 2: complete (commits d21f7ef..b2271da, tests: php artisan test tests/Feature/MembershipStartsOnActivationTest.php tests/Feature/MemberEnrollmentTest.php tests/Feature/InvoiceNewMemberNoticesTest.php → {"tool":"phpunit","result":"passed","tests":21,"passed":21,"assertions":103,"duration_ms":13402})
Task 3: Ruling: a dearer plan of the same length is allowed (end equal to the current end); only a plan ending before the current one is refused — the spec line was 'ends after', which would refuse e.g. monthly gym → monthly gym+classes; spec updated — cost: none.
Task 3: Ruling: 'higher' compares the new plan's price with the price recorded on her membership (the gift's price for a gift) — cost: after a price rise, a plan priced like her old one stays refused.
Task 3: Ruling: three old tests asserting the pro-rata credit (GiftMembershipTest, MembershipLifecycleTest ×2) rewritten to the price-difference rule; unusedValue() kept for its other readers — cost: none.
Task 3: complete (commits b2271da..27915fe, tests: php artisan test tests/Feature/MembershipUpgradeDifferenceTest.php tests/Feature/MembershipLifecycleTest.php → {"tool":"phpunit","result":"passed","tests":23,"passed":23,"assertions":81,"duration_ms":8502})
Task 4: complete (commits 27915fe..ed04415, tests: php artisan test tests/Feature/MembershipStartDateTest.php → {"tool":"phpunit","result":"passed","tests":5,"passed":5,"assertions":13,"duration_ms":3213})
Task 5: Ruling: start-date requests are dry-run by running changeStart inside a savepoint and rolling it back, so the request is refused by exactly the change's rules — cost: none.
Task 5: Ruling: a request's ids pass through route model binding (404 across clubs) and the service rechecks the difference on approve and on collect; SubmittedOnce + the APPROVED→DONE lock stop a second charge — cost: none.
Task 5: complete (commits ed04415..76b8278, tests: php artisan test tests/Feature/MembershipRequestsTest.php → {"tool":"phpunit","result":"passed","tests":9,"passed":9,"assertions":30,"duration_ms":8092})
Task 6: Ruling: the member file's KPI shows a waiting membership as «تنتظر أول حضور» instead of «لا عضوية سارية»; the upgrade kind is renamed «انتقال لباقة أعلى» (labels, PHP KIND_LABELS, owner alert, portal en/ur translations) — cost: none.
Task 6: Ruling: trainer (no memberships.sell) gets 403 on the list; a seller sees only her own requests (plan said cashier 403, but the cashier sells) — cost: none.
Task 6: complete (commits 76b8278..2a99b78, tests: php artisan test tests/Feature/MembershipRequestPagesTest.php → {"tool":"phpunit","result":"passed","tests":3,"passed":3,"assertions":45,"duration_ms":5913})
Final: fixed I1 renewal/overlap with a waiting period — test_a_renewal_sold_while_she_waits_follows_her_first_period RED→GREEN (heldByFreeze now also holds behind an earlier waiting period; renewalTerms follows it)
Final: fixed I2 sessions reset on a move up — test_a_move_up_keeps_the_sessions_already_used RED→GREEN
Final: fixed I3 demo/seed memberships all waiting — demo builder and seeder enrol their trained members (no test; demo data only)
Final: fixed I4 waiting shown as ordinary scheduled — test_the_shared_membership_row_says_waiting... RED→GREEN (+ wizard done screen, portal «يبدأ من أول زيارة»)
Final: fixed M1 (regraded Important: reception blocked) long-waiting same-length move up — test_a_long_waiting_membership_moves_up_to_a_plan_of_the_same_length RED→GREEN
Final: fixed M3 (regraded Important: activation message never sent) — test_a_new_start_date_for_a_waiting_membership_announces_it RED→GREEN
Final: fixed M4/M7 (VAT shown as due; money hidden without seesMoney) — same test RED→GREEN
Final: fixed M8 direct change beside an open request — test_a_direct_change_is_refused_while_a_request_is_open RED→GREEN
Final: fixed M6 member page shows request errors (UI, no test)
Final: minor (deferred): M2 startOnActivation uses the live plan length, not the snapshot
Final: minor (deferred): M5 lock order member/membership inverted in the request service (rare deadlock)
Final: minor (deferred): M9 a waiting class-only plan cannot book beyond its provisional end
Final: minor (deferred): M10 MembershipLifecycleTest «upgrade paid after its period ended» weaker assertion
Final: minor (deferred): M11 waiting rule untested on portal/Paymob/gift/invoice-editor paths
Final: Ruling: sessions_used carried at the upgrade's activation (previous used − its counted future bookings, which carryFuture re-counts) instead of at creation — the first fix double-counted carried bookings (8 MembershipBookingsAfterCommitTest failures) — cost: none.
Final: OfficialLogoTest A5 failed once in the full run and passes alone (order-dependent, not touched by this branch).
