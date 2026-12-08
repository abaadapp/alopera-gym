# Nutrition File Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Move the nutritionist's paper work into the system. Each member gets a nutrition file (assessment, measurements, versioned plan, visits). One "start the session" page records a visit and closes the follow-up. The plan prints with the club logo. The member sees her plan and progress in the portal.

**Architecture:** Four new tenant tables in the Gym module, keyed by `member_id` rather than the subscription. A `NutritionAccess` class decides write, read or nothing per member. A `NutritionService` does every write: one transaction per visit, closing the session through `PtService::close`, then booking the next appointment separately through `PtService::schedule`. The existing `/nutrition/{subscription}` page becomes the file with tabs. The portal gets one read-only page.

**Tech Stack:** Laravel 13 / PHP 8.4 / PostgreSQL 16 / Inertia 3 / React 19 / TypeScript / Tailwind 4; PHPUnit feature tests (`php artisan test`), vitest for JS.

**Spec:** `docs/superpowers/specs/2026-12-08-nutrition-file-design.md` (read it with this plan; Arabic copy for labels comes from it).

## Global Constraints

- Every new model uses `App\Core\Tenancy\BelongsToTenant`; every new table is prefixed `gym_`. Add them to `App\Core\Backup\TenantTables::ORDER` right after `'gym_pt_sessions'`, in this order: `gym_nutrition_profiles`, `gym_nutrition_measurements`, `gym_nutrition_plans`, `gym_nutrition_visits`. `DemoMirror` copies only setup tables, so leave it untouched.
- Migrations go in `app/Modules/Gym/Database/migrations/2026_12_08_000100_create_gym_nutrition_tables.php` (one file, four tables).
- Validate ids from requests with `TenantRule::exists()`, never plain `exists:`.
- No new permission. Routes sit behind `can:nutrition.access`; the finer check is `NutritionAccess`. A member with no access gets 404. A read-only file answers a write with 403.
- Encrypted free-text health fields (cast `encrypted`, column `text`):
  - profile: `goal_note`, `conditions_other`, `medications`, `supplements`, `allergies`, `avoided_foods`, `work_pattern`, `sugars`, `notes`;
  - measurement: `note`;
  - visit: `notes`.
- The new models do **not** use `Auditable`. The service writes events only, via `AuditLogger::log($event, $model)` with no health values:
  - `nutrition.profile_saved`
  - `nutrition.measurement_added`
  - `nutrition.plan_saved`, whose properties may carry `['version' => n]`
  - `nutrition.visit_recorded`
- Fixed lists, as PHP constants on the models (keys stored, Arabic labels in the UI):
  - `GOALS = ['lose', 'gain', 'muscle', 'health', 'medical', 'pregnancy']`
  - `CONDITIONS = ['diabetes', 'blood_pressure', 'thyroid', 'pcos', 'anemia', 'cholesterol', 'colon', 'other']`
  - `ACTIVITY = ['sedentary', 'light', 'moderate', 'high']`
  - `EATING_OUT = ['rarely', 'weekly', 'daily']`
- Value limits (the builder's call per spec §8):
  - weight 20–300 kg, fat 2–75 %, muscle 5–150 kg, water 20–80 %, visceral fat 1–60, waist/hip/arm/thigh 10–250 cm;
  - height 100–230 cm, sleep 0–24 h, water 0–10 L, meals per day 1–10;
  - calories 500–6000, protein/carbs/fat 0–1000 g, adherence 1–5;
  - free text max 2000; at most 10 meals, a meal name max 60, a time `H:i`, at most 10 options per meal, an option max 300.
- Default meal names for a new plan, in order: «الفطور», «سناك», «الغداء», «سناك», «العشاء».
- BMI is computed for display only: `weight / (height_cm/100)²`, rounded to 1 decimal; `null` when there is no height or weight.
- Portal copy goes in `resources/js/i18n/portal.en.json` **and** `portal.ur.json`; `WebsiteUrduTest` fails when ur lacks an en key.
- Never commit to main. Merge only on the owner's explicit word, via `scripts/merge-pr.sh <N>`.

## Review Focus

1. **A read-only file gets a write.** A nutritionist whose only subscription with the member is completed or expired posts a measurement, a plan or a profile. Expect 403 with nothing saved. (Task 4 test `test_a_finished_subscription_leaves_her_the_file_read_only`.)
2. **Closing fails mid-visit.** The session was already closed by reception, or it hasn't started yet. "Save and finish" must leave no measurement, plan version or visit row behind. (Task 5 test `test_a_visit_is_all_or_nothing`.)
3. **The last session closes the subscription.** `PtService::close` then marks it completed, so the next-appointment booking is refused. The visit stays saved and the flash names the reason. (Task 5 test `test_a_refused_next_appointment_keeps_the_visit`.)
4. **A double save of a plan.** Versions run 1, 2, 3… per member with no duplicates. The member row lock plus `unique(tenant_id, member_id, version)` guarantee it. Old versions are never changed. (Task 3 test `test_plan_versions_are_numbered_per_member_and_immutable`.)
5. **What the member sees.** The portal shows her plan, her measurements and the next appointment. Never the assessment, notes, adherence or another member's data. Without a plan or measurement, the tab is hidden and the page returns 404. (Task 8 test `test_the_member_sees_her_plan_and_progress_only`.)

---

### Task 1: Tables and models

**Files:**
- Create: `app/Modules/Gym/Database/migrations/2026_12_08_000100_create_gym_nutrition_tables.php`
- Create: `app/Modules/Gym/Models/NutritionProfile.php`, `NutritionMeasurement.php`, `NutritionPlan.php`, `NutritionVisit.php`
- Modify: `app/Core/Backup/TenantTables.php` (ORDER, after `'gym_pt_sessions'`)
- Modify: `app/Modules/Gym/Models/Member.php`: add `nutritionProfile(): HasOne`, `nutritionMeasurements(): HasMany`, `nutritionPlans(): HasMany`
- Test: `tests/Feature/NutritionFileTest.php` (new; uses `BuildsClubs, RefreshDatabase`)

**Interfaces:**
- Produces (columns; every table has `id`, `tenant_id` (indexed, FK tenants), `member_id` (FK gym_members, cascade on delete), timestamps):
  - **`gym_nutrition_profiles`:**
    - keys: `unique(tenant_id, member_id)`;
    - `goal` string(20);
    - encrypted text: `goal_note`, `conditions_other`, `medications`, `supplements`, `allergies`, `avoided_foods`, `work_pattern`, `sugars`, `notes`;
    - `conditions` json (list of CONDITIONS keys);
    - numbers: `sleep_hours` decimal(3,1), `water_liters` decimal(3,1), `meals_per_day` smallint, `height_cm` decimal(4,1);
    - `activity_level` string(20) null, `eating_out` string(20) null;
    - `created_by` and `updated_by`, FK users, null on delete.
  - **`gym_nutrition_measurements`:**
    - `measured_on` date;
    - decimal(5,2): `weight_kg`, `muscle_kg`;
    - decimal(4,1): `body_fat_pct`, `water_pct`, `visceral_fat`, `waist_cm`, `hip_cm`, `arm_cm`, `thigh_cm`, all nullable;
    - `note` encrypted text;
    - `recorded_by` FK users;
    - index `(tenant_id, member_id, measured_on)`.
  - **`gym_nutrition_plans`:**
    - `version` unsignedInteger, with `unique(tenant_id, member_id, version)`;
    - `starts_on` date null;
    - nullable targets: `calories`, `protein_g`, `carbs_g`, `fat_g` (unsignedSmallInteger), `water_liters` decimal(3,1);
    - `meals` json (`[{name, time|null, options: string[]}]`), `instructions` text null;
    - `created_by` FK users.
  - **`gym_nutrition_visits`:**
    - `pt_session_id` unique FK gym_pt_sessions;
    - FKs: `pt_subscription_id` gym_pt_subscriptions; `measurement_id` null, gym_nutrition_measurements, null on delete; `plan_id` null, gym_nutrition_plans, null on delete;
    - `adherence` smallint null, `notes` encrypted text;
    - `recorded_by` FK users.
- Produces (models): `$guarded = ['id', 'tenant_id']`; the constants from Global Constraints live on `NutritionProfile`. `NutritionPlan` throws a `LogicException` from a `static::updating` hook (versions are immutable). `NutritionMeasurement::bmi(?float $heightCm): ?float`. `NutritionVisit` has relations `session()`, `measurement()`, `plan()`, `recorder()`.

- [ ] **Step 1: Write the failing tests** in `NutritionFileTest`:
  - `test_health_text_is_encrypted_at_rest`: create a profile with `medications = 'Metformin'`, then `DB::table('gym_nutrition_profiles')->value('medications')` is not `'Metformin'` while the model reads `'Metformin'`.
  - `test_bmi_is_computed_not_stored`: weight 70, height 165 gives 25.7; with height null, null.
  - `test_an_old_plan_version_cannot_be_changed`: updating a saved plan throws `LogicException`.
- [ ] **Step 2: Run** `php artisan test --filter=NutritionFileTest`. Expected: FAIL (table missing).
- [ ] **Step 3: Write the migration, the four models, the Member relations, and the TenantTables entries.**
- [ ] **Step 4: Run** `php artisan test --filter='NutritionFileTest|TenantTables|Backup'`. Expected: PASS, including the guard test that every `tenant_id` table is listed.
- [ ] **Step 5: Commit** `feat(nutrition): tables and models of the nutrition file (#290)`.

### Task 2: Who may read or write a file

**Files:**
- Create: `app/Modules/Gym/Services/NutritionAccess.php`
- Test: `tests/Feature/NutritionAccessTest.php`

**Interfaces:**
- Consumes: `NutritionController::visibleTo(User): Builder<PtSubscription>` (unchanged).
- Produces:
  - `final class NutritionAccess` with `public const WRITE = 'write'; public const READ = 'read';`
  - `public static function level(User $user, int $memberId): ?string`. It works over the member's subscriptions to a package with `service = 'nutrition'`:
    - with `nutrition.view_all`: WRITE if there is any such subscription, else null;
    - otherwise only the subscriptions whose `trainer_id` is the user's trainer record: WRITE if any is `active` or `pending`; else READ if any is `completed` or `expired`; else null (cancelled only, or none).
  - `public static function canRunSession(User $user, PtSession $session): bool`: the session's package is nutrition, its member's level is WRITE, and (`$user->can('pt.schedule')` or `$user->can('nutrition.view_all')` or the session's `trainer_id` is the user's trainer record).

- [ ] **Step 1: Write the failing test** `test_her_access_follows_her_subscription_with_the_member`, with a nutritionist (via the `trainerUser` helper copied from `TrainerFinishSessionsTest`) and one member per case:
  - active gives `'write'`; pending gives `'write'`; completed gives `'read'`; expired gives `'read'`; cancelled only gives `null`;
  - a colleague's active subscription gives `null`;
  - the owner (Gate::before) gives `'write'`; a training-service subscription gives `null`.
  Set statuses with `forceFill(['status' => …])->save()`.
- [ ] **Step 2: Run** `php artisan test --filter=NutritionAccessTest`. Expected: FAIL (class missing).
- [ ] **Step 3: Implement `NutritionAccess`** with one query per call: `PtSubscription::whereHas('package', service=nutrition)->where('member_id', …)` plus the trainer filter, then `pluck('status')`.
- [ ] **Step 4: Run** it again. Expected: PASS.
- [ ] **Step 5: Commit** `feat(nutrition): who reads and who writes a member's file (#290)`.

### Task 3: The service: assessment, measurements, plan versions

**Files:**
- Create: `app/Modules/Gym/Services/NutritionService.php`
- Create: `app/Modules/Gym/Http/Requests/NutritionRules.php`: static rule arrays, so the HTTP layer and the visit share one source
- Test: `tests/Feature/NutritionFileTest.php` (extend)

**Interfaces:**
- Produces:
  - `NutritionRules::profile(): array`, `::measurement(string $prefix = ''): array`, `::plan(string $prefix = ''): array` (Laravel rule arrays with the limits from Global Constraints; in `profile()` only `goal` is required, `in:` GOALS, and `conditions.*` is `in:` CONDITIONS; `$prefix` such as `'measurement.'` for the nested visit form).
  - `NutritionService::saveProfile(Member $member, array $data): NutritionProfile`: `updateOrCreate` on member_id; sets created_by and updated_by to `Auth::id()`; logs `nutrition.profile_saved`.
  - `NutritionService::addMeasurement(Member $member, array $data): NutritionMeasurement`: throws `BusinessRuleException('nutrition.empty_measurement', 'اكتبي قياسًا واحدًا على الأقل.', 'weight_kg')` when every numeric field is blank; `measured_on` defaults to today; logs `nutrition.measurement_added`.
  - `NutritionService::newPlan(Member $member, array $data): NutritionPlan`: in a transaction, `Member::whereKey()->lockForUpdate()`, then `version = max(version) + 1`; drops empty meals and empty option lines before saving; logs `nutrition.plan_saved` with `['version' => n]`.
  - `NutritionService::hasMeasurementValues(array $data): bool`, which Task 5 uses.

- [ ] **Step 1: Write the failing tests:**
  - `test_plan_versions_are_numbered_per_member_and_immutable`: three `newPlan` calls for member A give versions 1, 2, 3; member B's first is 1; version 1's `meals` is unchanged after version 2 is saved.
  - `test_an_empty_measurement_is_refused`: `addMeasurement($m, ['note' => 'x'])` throws `BusinessRuleException` and saves no row.
  - `test_the_audit_log_names_events_not_health_values`: after `saveProfile` with `medications = 'Metformin'` and `addMeasurement` with `weight_kg = 81`, `audit_logs` has the events `nutrition.profile_saved` and `nutrition.measurement_added`, and no `properties`, `old_values` or `new_values` column contains `Metformin` or `81`. Check the real column names in the `audit_logs` migration.
- [ ] **Step 2: Run** `php artisan test --filter=NutritionFileTest`. Expected: the new tests FAIL.
- [ ] **Step 3: Implement** `NutritionRules` and `NutritionService` with the signatures above.
- [ ] **Step 4: Run** it again. Expected: PASS.
- [ ] **Step 5: Commit** `feat(nutrition): assessment, measurements and plan versions (#290)`.

### Task 4: Routes for writing the file

**Files:**
- Create: `app/Modules/Gym/Http/Controllers/NutritionFileController.php`
- Modify: `app/Modules/Gym/Http/routes.php`: next to the existing `nutrition.*` routes (around line 139), every route with `->middleware('can:nutrition.access')`
- Test: `tests/Feature/NutritionFileTest.php` (extend)

**Interfaces:**
- Consumes: `NutritionAccess::level`, `NutritionService` (Task 3), `NutritionRules`.
- Produces, as route name, then method and path, then action:
  - `club.nutrition.profile`: `PUT /nutrition/members/{member}/profile`, `saveProfile`.
  - `club.nutrition.measurements.store`: `POST /nutrition/members/{member}/measurements`, `storeMeasurement`.
  - `club.nutrition.plans.store`: `POST /nutrition/members/{member}/plans`, `storePlan`.
  - `club.nutrition.plans.print`: `GET /nutrition/plans/{plan}/print`, renders `Gym/Nutrition/PlanPrint`. Its props are the plan, the member's name, the author's name, the date and `logo` (already shared).
- `{member}` and `{plan}` are numeric ids resolved inside the tenant scope. Each action calls `private function authorizeLevel(Request $r, int $memberId, bool $write): void`: a null level gives 404; READ on a write gives 403. Success redirects back with a `success` flash; a `BusinessRuleException` becomes a validation error, the way the app already handles it.

- [ ] **Step 1: Write the failing tests:**
  - `test_her_file_is_hers_to_write`: the nutritionist with an active subscription PUTs a profile (goal `lose`, conditions `['diabetes']`), POSTs a measurement (weight 80) and POSTs a plan with two meals. All redirect with no errors, and the rows exist.
  - `test_a_finished_subscription_leaves_her_the_file_read_only`: the subscription is completed. The print page answers 200; all three POSTs and the PUT answer 403; the row counts are unchanged.
  - `test_another_nutritionists_member_is_not_found`: a colleague's member returns 404 on every route, the print page included. Reception (`staff($club, 'reception')`) gets 403 from `can:nutrition.access`.
- [ ] **Step 2: Run** `php artisan test --filter=NutritionFileTest`. Expected: FAIL (route not defined).
- [ ] **Step 3: Implement the controller and routes.** The print page gets an empty React placeholder `resources/js/Pages/Gym/Nutrition/PlanPrint.tsx` here; it is filled in Task 7.
- [ ] **Step 4: Run** it again. Expected: PASS.
- [ ] **Step 5: Commit** `feat(nutrition): saving the file, for whoever may write it (#290)`.

### Task 5: The visit (start the session) and her own bookings

**Files:**
- Create: `app/Modules/Gym/Http/Controllers/NutritionVisitController.php`
- Modify: `app/Modules/Gym/Services/NutritionService.php`: add `finishVisit`
- Modify: `app/Modules/Gym/Http/routes.php`
- Test: `tests/Feature/NutritionVisitTest.php`

**Interfaces:**
- Consumes: `PtService::close(PtSession, string $status, ?string $notes, ?string $earlyReason)`, `PtService::schedule(PtSubscription, CarbonImmutable, ?int $trainerId, ?string $notes)`, `NutritionAccess::canRunSession`, `NutritionService::addMeasurement/newPlan/hasMeasurementValues`.
- Produces:
  - `NutritionService::finishVisit(PtSession $session, array $data): NutritionVisit`.
    - `$data` holds `measurement` (array, optional), `adherence` (?int), `notes` (?string), `plan` (array|null), `reason` (?string, for an early close).
    - Everything runs in one `DB::transaction`. It throws `BusinessRuleException('nutrition.visit_exists', …)` if the session already has a visit.
    - The measurement is saved only when `hasMeasurementValues`; the plan only when it is given.
    - It then creates the visit, calls `PtService::close($session, 'completed', null, $data['reason'] ?? null)` (pass `null` as notes, so the plaintext session `notes` get no health text), and logs `nutrition.visit_recorded`.
  - The routes, all with `can:nutrition.access`:
    - `club.nutrition.visit.create`: `GET /nutrition/sessions/{ptSession}`, `create`, renders `Gym/Nutrition/Visit`.
      - It returns 404 unless the session is in `NutritionController::visibleTo` and `canRunSession` holds.
      - It redirects back with an error when the session isn't `scheduled`.
      - Props: session (id, starts_at, started), subscription row, `last_measurement`, `current_plan`, `remaining` (sessions left after this one), `can_close_early` (`pt.close_early`).
    - `club.nutrition.visit.store`: `POST /nutrition/sessions/{ptSession}`, `store`.
      - Validation: `NutritionRules::measurement('measurement.')` and `NutritionRules::plan('plan.')` (`plan` nullable), `adherence` `nullable|integer|between:1,5`, `notes` `nullable|string|max:2000`, `next_at` `nullable|date`, `reason` `nullable|string|max:255`.
      - It calls `finishVisit`. Then, only if `next_at` is given, it calls `PtService::schedule($subscription, CarbonImmutable::parse($next_at))` in its own try/catch on `BusinessRuleException`.
      - On a refusal it redirects to the file with `success` «حُفظت الزيارة» plus `warning` «لم يُحجز الموعد القادم: {message}».
      - On success it redirects to `club.nutrition.show` (the subscription).
    - `club.nutrition.book`: `POST /nutrition/{subscription}/sessions`, `book`.
      - The subscription must be in `visibleTo`, and `NutritionAccess::level` must be WRITE.
      - The trainer is forced to the subscription's own (`PtService::schedule($sub, $startsAt)` with no trainer argument).
      - Validation: `starts_at` `required|date`.
  - Check how the panel layout renders a `warning` flash. If it doesn't, add `warning` beside `success` in `HandleInertiaRequests`' flash share and in the toast component.

- [ ] **Step 1: Write the failing tests** in `NutritionVisitTest`, reusing the helper pattern of `TrainerFinishSessionsTest`: `trainerUser`, `subscription(…, 'nutrition')`, `ptSession`. Give the nutritionist a `TrainerAvailability` for every weekday from 00:00 to 23:59 so `schedule` can book.
  - `test_she_records_a_visit_and_the_session_closes`: travel past the start, then POST measurement weight 79.5, adherence 4, notes «التزام جيد», a plan with one meal, and `next_at` a week ahead. Afterwards:
    - the session is completed and `sessions_used` is 1;
    - one visit exists, linked to the measurement and to plan version 1;
    - a new scheduled session exists a week ahead;
    - the PtSession `notes` column is null.
  - `test_a_visit_is_all_or_nothing`:
    - (a) the session was already closed by `PtService::close`: the POST has errors, and there is no visit, measurement or plan;
    - (b) the session hasn't started yet: the nutritionist without `pt.close_early` gets errors and nothing is saved.
  - `test_a_refused_next_appointment_keeps_the_visit`: a package with `sessions_count` 1. Closing completes the subscription. The POST with `next_at` redirects with the visit saved and `session('warning')` containing «لم يُحجز».
  - `test_she_books_only_her_own`: `club.nutrition.book` on her active subscription creates a session. On a colleague's it returns 404. On her completed one it returns 403. She has no `pt.sessions`.
  - `test_a_session_closed_without_a_visit_still_closes`: the existing `club.pt.close` still works for nutrition sessions (a regression guard).
- [ ] **Step 2: Run** `php artisan test --filter=NutritionVisitTest`. Expected: FAIL.
- [ ] **Step 3: Implement** `finishVisit`, the controller and the routes.
- [ ] **Step 4: Run** `php artisan test --filter='NutritionVisitTest|TrainerFinishSessionsTest|PtEarlyCloseTest'`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(nutrition): start the session: record the visit and close it in one step (#290)`.

### Task 6: The file page (tabs)

**Files:**
- Modify: `app/Modules/Gym/Http/Controllers/NutritionController.php` (`show`, plus an `index` row flag)
- Modify: `resources/js/Pages/Gym/Nutrition/Show.tsx` (it becomes the file)
- Create: `resources/js/Components/Gym/Nutrition/ProfileForm.tsx`, `MeasurementsTab.tsx`, `PlanEditor.tsx`, `PlanView.tsx`, `nutritionLabels.ts` (Arabic labels for GOALS, CONDITIONS, ACTIVITY and EATING_OUT, and the measurement field labels and units)
- Modify: `resources/js/Pages/Gym/Nutrition/Index.tsx`: a row whose status is `cancelled` is not a link
- Test: `tests/Feature/NutritionFileTest.php` (extend); `tests/js/nutrition.test.ts`

**Interfaces:**
- Consumes: Task 2 and Task 4 routes; `AreaChart` and `Delta` from `@/Components/ui/Charts`.
- Produces: the new `show` props. The existing `subscription` and `can_close` stay.
  - `access`: `'write' | 'read'`. `show` now returns 404 when `NutritionAccess::level` is null; today it only scopes the query.
  - `profile`: the profile's fields or null.
  - `measurements`: oldest first, each `{id, measured_on, weight_kg, body_fat_pct, muscle_kg, water_pct, visceral_fat, waist_cm, hip_cm, arm_cm, thigh_cm, note, bmi}`, at most 200.
  - `plan`: the current version, full, or null.
  - `versions`: `[{id, version, starts_on, created_at, author}]`, newest first.
  - `sessions`: each existing item gains `visit: {adherence, notes, measurement_id, plan_version} | null`.
  - `next_session`: `{id, starts_at} | null`.
  - `can_book`: bool, meaning WRITE and an active subscription with sessions left.
  - `can_run`: bool, meaning `NutritionAccess::canRunSession` holds for the sessions shown.
- Front-end pure helpers in `nutritionLabels.ts`, tested with vitest:
  - `bmiOf(weight: number | null, heightCm: number | null): number | null`
  - `changeSince(prev: number | null, cur: number | null): number | null`
  - `DEFAULT_MEALS: string[]`

- [ ] **Step 1: Write the failing tests.**
  - PHP `test_the_file_page_carries_the_file`: with a profile (height 165), two measurements (82, then 80), and plans v1 and v2:
    - `profile.height_cm` 165, `measurements` count 2 with `measurements.1.bmi` 29.4, `plan.version` 2, `versions` count 2, `access` `'write'`;
    - the nutritionist with only a cancelled subscription gets 404.
  - vitest `nutrition.test.ts`: `bmiOf(70, 165) === 25.7`, `bmiOf(70, null) === null`, `changeSince(82, 80) === -2`, and `DEFAULT_MEALS` equals the five names from Global Constraints.
- [ ] **Step 2: Run** `php artisan test --filter=NutritionFileTest && npm test -- nutrition`. Expected: FAIL.
- [ ] **Step 3: Implement the props and the page.**
  - Top summary: first vs latest weight, fat and waist, each with `Delta` (lower is good, so `inverted`); the next appointment; «ابدئي الجلسة» linking to `club.nutrition.visit.create` for a started scheduled session.
  - The tabs: «التشخيص · القياسات · الخطة الغذائية · الجلسات».
  - Read access hides every form and button.
  - The plan tab has «انسخي من الخطة الحالية» (pre-fills the editor from `plan`), the list of earlier versions (each linking to its print page), and «طباعة».
  - The measurement tab has a table with the change from the previous row, an `AreaChart` per series (weight, fat, waist) and «قياس جديد».
  - The sessions tab lists the sessions with their visit summary; a completed one without a visit reads «بلا تسجيل زيارة»; the booking form appears when `can_book`. The «غاب» button (`PtCloseActions`, status `no_show`) stays beside «ابدئي الجلسة».
- [ ] **Step 4: Run** the tests again, then `npx tsc --noEmit -p tsconfig.json`. Expected: PASS, no type errors.
- [ ] **Step 5: Commit** `feat(nutrition): the member's nutrition file: assessment, measurements, plan, sessions (#290)`.

### Task 7: The session page and the print page

**Files:**
- Create: `resources/js/Pages/Gym/Nutrition/Visit.tsx`
- Modify: `resources/js/Pages/Gym/Nutrition/PlanPrint.tsx` (the placeholder from Task 4)
- Test: `tests/Feature/NutritionVisitTest.php` (extend)

**Interfaces:**
- Consumes: Task 5 props and routes; `PlanEditor` and `PlanView` from Task 6; the shared `logo` prop. The logo is shown as an `<img>` at its own aspect ratio, never stretched.

- [ ] **Step 1: Write the failing test** `test_the_session_page_shows_what_she_needs`: GET `club.nutrition.visit.create` returns component `Gym/Nutrition/Visit` with `last_measurement.weight_kg` 80, `current_plan.version` 1, and `session.started` true.
- [ ] **Step 2: Run** `php artisan test --filter=NutritionVisitTest`. Expected: FAIL, if Task 5 left the page unrendered or the props incomplete. Otherwise it passes already; move on.
- [ ] **Step 3: Build `Visit.tsx`** as one form, in the spec's order:
  - today's measurements, with the last one beside each field;
  - adherence as five buttons 1–5, then the notes;
  - «تعديل الخطة», a toggle that opens `PlanEditor` pre-filled from `current_plan` or `DEFAULT_MEALS`;
  - the next appointment (a datetime input, hidden when `remaining` is 0);
  - an early-close reason, shown only when the session hasn't started and `can_close_early`;
  - «حفظ وإنهاء الجلسة».
  Then build `PlanPrint.tsx`: a clean A4 page with the logo, the member, the nutritionist, the date, the targets, the meals and the instructions; the controls are marked `no-print`, and «طباعة» calls `window.print()`.
- [ ] **Step 4: Run** `npx tsc --noEmit -p tsconfig.json && npm run build`. Expected: no errors. Then check the pages in a browser with `scripts/serve-isolated.sh alopera_gym_nutrition_testing`: open a nutrition subscription, start a session, save it, and print the plan at 390px and at desktop width.
- [ ] **Step 5: Commit** `feat(nutrition): the session page and the printable plan (#290)`.

### Task 8: «تغذيتي» in the member portal

**Files:**
- Modify: `app/Modules/Website/Http/Controllers/PortalController.php`: add `nutrition(Request $request): Response`
- Modify: `app/Modules/Website/Http/site-routes.php`: inside the authenticated portal group, `Route::get('/nutrition', [PortalController::class, 'nutrition'])->name('nutrition');`
- Modify: `app/Http/Middleware/HandleInertiaRequests.php`, `member()`: add `'nutrition' => bool`, true when the member has a plan or a measurement
- Modify: `resources/js/Layouts/PortalLayout.tsx`: a tab `{ label: t('تغذيتي'), route: 'portal.nutrition', icon: Apple }`, shown only when `member.nutrition`
- Modify: the shared types (`member` type): add `nutrition: boolean`
- Create: `resources/js/Pages/Portal/Nutrition.tsx`
- Modify: `resources/js/i18n/portal.en.json`, `resources/js/i18n/portal.ur.json` (every new phrase in both)
- Test: `tests/Feature/NutritionPortalTest.php`

**Interfaces:**
- Produces: props
  - `plan`: `{version, starts_on, calories, protein_g, carbs_g, fat_g, water_liters, meals, instructions} | null`;
  - `measurements`: `[{measured_on, weight_kg, body_fat_pct, muscle_kg, waist_cm, hip_cm, bmi}]` with **no `note`**;
  - `next_session`: `{starts_at, nutritionist} | null`, the earliest future scheduled `PtSession` of this member whose package service is nutrition.
  The page returns 404 when there is neither a plan nor a measurement.

- [ ] **Step 1: Write the failing test** `test_the_member_sees_her_plan_and_progress_only`:
  - A member with a profile (`medications = 'Metformin'`), a measurement with note «سري», a plan, and a visit with notes «ملاحظة» logs in to the portal (see how `SiteAndPortalTest` signs a member in).
  - GET `portal.nutrition` gives 200 and component `Portal/Nutrition`, with `plan.version` 1 and `measurements` count 1.
  - The response content contains neither `Metformin`, nor «سري», nor «ملاحظة», nor `adherence`.
  - A second member with nothing gets 404, and her shared `member.nutrition` is false.
  - `/ur/portal/nutrition` answers 200 with locale `ur`.
- [ ] **Step 2: Run** `php artisan test --filter=NutritionPortalTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the route, the action, the shared flag, the tab and the page. The page has three cards: the plan, the progress (an `AreaChart` of weight plus the table) and the next appointment, with every static phrase through `t()`. Add the Arabic phrase as the key and its English and Urdu values in the two JSON files.
- [ ] **Step 4: Run** `php artisan test --filter='NutritionPortalTest|WebsiteUrduTest|SiteAndPortalTest'`. Expected: PASS. `WebsiteUrduTest` proves the ur file has every new en key.
- [ ] **Step 5: Commit** `feat(nutrition): «تغذيتي» in the member portal, in Arabic, English and Urdu (#290)`.

### Task 9: Wording, docs, full check, pull request

**Files:**
- Modify: `app/Core/Auth/PermissionRegistry.php`: the descriptions of `nutrition.view` and `nutrition.view_all` (around line 228) now say the holder also keeps the member's nutrition file (assessment, measurements, plan, visits): writing while her subscription is current, reading once it has ended.
- Modify: `docs/ARCHITECTURE.md`: a short «ملف التغذية» section covering the tables, `NutritionAccess`, the visit transaction, the encrypted fields and the audit events.

- [ ] **Step 1: Update the two files.**
- [ ] **Step 2: Run** the full suite on its own database: `createdb alopera_gym_nutrition_testing` (once), then `DB_DATABASE=alopera_gym_nutrition_testing php artisan test`, `npm test`, `npx tsc --noEmit -p tsconfig.json`, `npm run build`, `vendor/bin/pint --test`. Expected: all green. If a flaky test fails (for example `GiftWhatsAppTest`'s random token), run it alone to confirm before saying so.
- [ ] **Step 3: Commit** `docs(nutrition): permissions and architecture for the nutrition file (#290)`. Then push the branch `claude/feat/nutrition-file` and open the PR («Closes #290»), with a summary in Arabic for the owner. **Do not merge**: wait for the owner's explicit word, then use `scripts/merge-pr.sh <N>`.
