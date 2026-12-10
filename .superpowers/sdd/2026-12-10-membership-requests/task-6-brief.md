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

