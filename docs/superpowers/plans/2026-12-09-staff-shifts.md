# Staff Shifts and Attendance Management — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Management defines shifts and a repeating weekly roster. The system compares the fingerprint punches with it (on time, late, left early, absent, on leave). Staff send swap, emergency and punch-correction requests, and management approves or rejects them. Management works in a section of its own (today, roster, requests, records and sheets), and each employee has «دوامي».

**Architecture:**
- **New tables** in the Gym module: shifts, weekly pattern, materialized shift days with planned times snapshotted, closures, and requests.
- **Statuses are computed on read** from the existing `gym_staff_attendances` punches. Punching itself does not change.
- **Services:**
  - `RosterService` generates the days.
  - `ShiftStatus` computes statuses and coverage.
  - `RosterEditor` holds the admin's direct changes.
  - `ShiftRequestService` runs the request flow.
  - `AttendanceCorrections` holds the punch add and edit logic, extracted from `EmployeeController::attendance`.
- **Screens:** Inertia pages under `Gym/Shifts/*`. The monthly sheet is a report in `ReportCatalog`, so print and export come for free.

**Tech Stack:** Laravel 13 / PHP 8.4 / PostgreSQL 16 / Inertia 3 / React 19 / TypeScript / Tailwind 4, PHPUnit feature tests.

**Spec:** `docs/superpowers/specs/2026-12-09-staff-shifts-design.md`

## Global Constraints
- **Tenancy and data:**
  - Every new model uses `App\Core\Tenancy\BelongsToTenant`. Every new table goes into `App\Core\Backup\TenantTables`, and the existing test enforces it.
  - Ids from requests are validated with `TenantRule::exists()`, never plain `exists:`.
  - Tables are prefixed `gym_`, with migrations in `app/Modules/Gym/Database/migrations` and routes in `app/Modules/Gym/Http/routes.php`.
- **Permissions:**
  - Club routes are protected with `can:<permission>`. The new permissions go in `PermissionRegistry`: `staff_shifts.view` and `staff_shifts.manage`.
  - «دوامي» has no permission: it is any account linked to an employee file (`Employee::where('user_id', …)`), and requests are checked on the server to be on her own days.
- **No money, no deletions:**
  - No change to payroll calculation (`PayrollService::attendance`) or to how punches are recorded (`AccessControlService::staffPunch`).
  - No existing data is changed or deleted. Migrations only create tables, plus the manager role grant.
- **No defaults, no silent changes:**
  - No seeded shifts and no default hours.
  - The grace settings `payroll.late_grace_minutes` and `payroll.early_leave_grace_minutes` default to `0`.
  - Past days never change silently. Only an admin change with a required reason, or an approved same-day emergency request, touches a date before today.
- **Audit:** every change is audited through `AuditLogger::log()` / `logChanges()`. Event names: `shifts.shift_saved`, `shifts.shift_archived`, `shifts.pattern_changed`, `shifts.day_changed`, `shifts.days_swapped`, `shifts.closed`, `shifts.reopened`, `shifts.request_created`, `shifts.request_answered`, `shifts.request_approved`, `shifts.request_rejected`, `shifts.request_withdrawn`, `staff_attendance.edited`, plus the existing `staff_attendance.corrected`.
- **Notifications:** in the bell only, through `StaffNotifier::notify()`. No WhatsApp.
- **Interface:**
  - Arabic copy, right to left, works on a phone, built from the existing UI components (`resources/js/Components/ui/*`).
  - Times in the club's timezone (`TenantContext::get()->timezone`, falling back to `config('app.timezone')`).
  - Weekday numbers are Carbon's `dayOfWeek`: 0 = Sunday … 6 = Saturday.
- **Constants:**
  - `ShiftStatus::MARGIN_MINUTES = 120`.
  - The request window for punch corrections is `ShiftRequestService::CORRECTION_DAYS = 30`.
  - The generation horizon is the end of next month: `RosterService::horizonEnd($today) = $today->addMonthNoOverflow()->endOfMonth()`.

## Review Focus
1. **Generation is idempotent and leaves the past alone:**
   - running `gym:shift-days` twice creates nothing new;
   - a pattern or shift-time change never alters a row dated today or earlier;
   - manual or swap rows in the future survive regeneration.
2. **Coverage counts only real requirements:**
   - a shift with nobody on that weekday is not «غير مغطاة»;
   - a closure (one shift, or the whole club) suppresses it, and also suppresses absence for rows on that date;
   - a break shift is never a gap.
3. **Punch matching:**
   - with two back-to-back shifts covered by one punch, both read present;
   - a punch left open after the shift ends reads «لم تسجل انصرافًا»;
   - a punch 3 hours before the shift does not match it.
4. **Request races:**
   - approving a swap whose day was changed after the request (or the colleague now overlaps) is refused with a message and stays pending;
   - a colleague can answer only requests addressed to her;
   - an employee can act only on her own days.
5. **Server-side permissions:**
   - an employee without `staff_shifts.view` gets 403 on the admin pages and never sees colleagues' lateness in «دوامي» props;
   - a correction request can be approved by `staff_attendance.manage` alone, every other request needs `staff_shifts.manage`.

Each one has a named test in the task that owns the code (marked **RF**).

---

### Task 1: Tables, models, tenant registration and settings defaults

**Files:**
- Create: `app/Modules/Gym/Database/migrations/2026_12_09_000100_create_gym_shift_tables.php`
- Create: `app/Modules/Gym/Models/Shift.php`, `ShiftPattern.php`, `ShiftDay.php`, `ShiftClosure.php`, `ShiftRequest.php`
- Modify: `app/Core/Backup/TenantTables.php` (add the five tables next to `gym_staff_attendances`)
- Modify: `app/Modules/Payroll/Http/Controllers/PayrollSettingsController.php` (`DEFAULTS` + validation + save of `late_grace_minutes`, `early_leave_grace_minutes`: integer 0–120)
- Modify: `resources/js/Pages/Club/Settings/Payroll.tsx` (two number fields beside «مهلة البصمة المكررة»)
- Modify: `app/Modules/Payroll/Models/Employee.php` (relations `shiftDays()`, `shiftPatterns()`)
- Test: `tests/Feature/ShiftTablesTest.php`

**Interfaces — Produces:**

| Table / model | Columns and constants |
|---|---|
| `gym_shifts` / `Shift` | `tenant_id`, `branch_id?`, `name`(60), `kind` (`Shift::WORK='work'`, `Shift::BREAK='break'`), `starts_at` time, `ends_at` time (DB check `ends_at > starts_at`), `color?`(20), `sort` smallint, `archived_at?`. Scope `active()`; uses `OwnedByBranch`. |
| `gym_shift_patterns` / `ShiftPattern` | `tenant_id`, `shift_id`, `employee_id`, `weekday` smallint 0–6, `effective_from` date, `effective_to?` date, `created_by?`. Scope `onDate(CarbonImmutable $d)` = weekday match and `effective_from <= d` and (`effective_to` null or `>= d`). |
| `gym_shift_days` / `ShiftDay` | `tenant_id`, `branch_id?`, `date` date, `shift_id` (restrict), `employee_id`, `starts_at` time, `ends_at` time, `status` (`WORK='work'`, `LEAVE='leave'`, `CANCELLED='cancelled'`), `source` (`PATTERN='pattern'`, `MANUAL='manual'`, `SWAP='swap'`, `REQUEST='request'`), `note?`(255), `changed_by?`. **Unique** (`tenant_id`, `date`, `shift_id`, `employee_id`). Methods `plannedStart(): CarbonImmutable`, `plannedEnd(): CarbonImmutable` (date + time in the club zone). |
| `gym_shift_closures` / `ShiftClosure` | `tenant_id`, `date`, `shift_id?` (null = club closed all day), `reason`(255), `created_by?`. Partial unique indexes on (`tenant_id`, `date`, `shift_id`) and (`tenant_id`, `date`) where `shift_id` is null. |
| `gym_shift_requests` / `ShiftRequest` | `tenant_id`, `type` (`SWAP='swap'` mutual, `COVER='cover'` colleague takes hers, `EMERGENCY='emergency'`, `CORRECTION='correction'`), `status` (`AWAITING_COLLEAGUE`, `PENDING`, `APPROVED`, `REJECTED`, `DECLINED`, `WITHDRAWN`), `employee_id`, `shift_day_id?`, `colleague_id?`, `colleague_day_id?`, `colleague_answered_at?`, `change` json?, `reason`(255), `decided_by?`, `decided_at?`, `decision_note?`(255), `created_by?`. |

- **The `change` json:**
  - emergency: `{"kind":"absent"|"leave_at"|"arrive_at","time":"HH:MM"|null}`
  - correction: `{"date":"Y-m-d","in":"HH:MM","out":"HH:MM"|null,"staff_attendance_id":int|null}`
- **The settings:** `tenant->settings['payroll']['late_grace_minutes']` and `['early_leave_grace_minutes']`, both default 0.

- [ ] **Step 1: Write the failing tests**, all in `ShiftTablesTest`:
  - `test_shift_rows_are_scoped_to_their_club`: create a `Shift` in club A; in club B, `Shift::count() === 0`.
  - `test_a_shift_cannot_end_before_it_starts`: inserting `starts_at 12:00`, `ends_at 08:00` throws `QueryException`.
  - `test_one_row_per_day_shift_and_employee`: a duplicate `ShiftDay` throws `UniqueConstraintViolationException`.
  - `test_the_grace_settings_save_and_default_to_zero`:
    - GET the payroll settings page; the props hold `late_grace_minutes: 0`;
    - PUT `late_grace_minutes: 10`, `early_leave_grace_minutes: 5`; they are stored in `settings['payroll']`.
- [ ] **Step 2: Run them.** Run: `DB_DATABASE=alopera_gym_shifts_testing php artisan test tests/Feature/ShiftTablesTest.php`. Expected: FAIL (no table or class).
- [ ] **Step 3: Implement** the migration, the models (casts: `date` as `immutable_date`, `change` as `array`), the TenantTables entries and the settings fields.
- [ ] **Step 4: Run the tests and the tenant-tables guard.** Run: `DB_DATABASE=alopera_gym_shifts_testing php artisan test tests/Feature/ShiftTablesTest.php tests/Feature/StaffAttendanceSafetyTest.php tests/Feature/RestoreAllOrNothingTest.php`. Expected: PASS.
- [ ] **Step 5: Commit.** Message: `feat(shifts): shift tables, models and grace settings`.

### Task 2: Permissions and the manager grant

**Files:**
- Modify: `app/Core/Auth/PermissionRegistry.php`. Labels:
  - `staff_shifts.view` => 'عرض جدول الدوام وحالة الحضور والكشوف'
  - `staff_shifts.manage` => 'إدارة الفترات وجدول الدوام واعتماد طلبات الموظفات'
  - Descriptions in the same style as `staff_attendance.*`.
- Modify: `app/Core/Auth/SystemRoleSync.php`: append both to `NEW`.
- Create: `database/migrations/2026_12_09_000200_grant_staff_shifts_to_manager.php`. It applies `SystemRoleSync::plan()` to stored system `manager` roles only, with the `role.updated` and `roles.synced` audit, modelled on `2026_12_02_000100_…`. `down()` removes the two permissions from those roles.
- Modify: `app/Modules/Gym/Http/Controllers/StaffAttendanceController.php`: the punch-record page stays on `staff_attendance.view`.
- Test: `tests/Feature/ShiftPermissionsTest.php`

- [ ] **Step 1: Write the failing tests:**
  - `test_the_manager_role_gets_both_shift_permissions_and_reception_does_not`: run the migration's `up()` on a provisioned club, then check the stored manager role has both and reception has neither.
  - `test_a_new_club_manager_has_them`: `SystemRoles::definitions()['manager']` contains both.
  - `test_running_the_role_sync_again_changes_nothing`: `gym:sync-roles` twice; the second run adds nothing.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Run: `… php artisan test tests/Feature/ShiftPermissionsTest.php tests/Feature/StaffRolesTest.php tests/Feature/StaffPermissionsTest.php`. Expected: PASS.
- [ ] **Step 5: Commit.** Message: `feat(shifts): staff_shifts permissions, granted to the manager`.

### Task 3: Generating the days from the pattern (RosterService)

**Files:**
- Create: `app/Modules/Gym/Services/Shifts/RosterService.php`
- Create: `app/Console/Commands/GenerateShiftDays.php` (`gym:shift-days {--tenant=}`, extends `ForEachTenant`; generates from today to `horizonEnd`)
- Modify: `routes/console.php`: `Schedule::command('gym:shift-days')->dailyAt('00:20')->withoutOverlapping(60)->onOneServer();`
- Modify: `app/Modules/Payroll/Models/Employee.php`: a `saved` hook. When `status` changed, call `app(RosterService::class)->syncEmployeeStatus($this)`.
- Test: `tests/Feature/ShiftRosterTest.php`

**Interfaces — Produces:**
- `RosterService::horizonEnd(CarbonImmutable $today): CarbonImmutable`
- `RosterService::generate(CarbonImmutable $from, CarbonImmutable $to): int`
  - Creates the missing `ShiftDay` rows for each active work shift's pattern rows on each date, with `source=pattern` and the shift's current times.
  - `status=leave` when the employee is `on_leave`. Employees who are `terminated` are skipped.
  - `status=cancelled` when a closure exists for that date (whole club or that shift).
  - Uses `insertOrIgnore` on the unique key. Returns the count created.
- `RosterService::regenerate(CarbonImmutable $from): int`
  - Takes `max($from, tomorrow)`. Deletes rows dated on or after it with `source=pattern`, then calls `generate(that, horizonEnd(today))`.
  - Never touches rows dated today or earlier.
- `RosterService::setPattern(Shift $shift, int $weekday, list<int> $employeeIds, CarbonImmutable $from, User $by): void`
  - Pattern rows that started before `$from` get `effective_to = $from - 1 day`; rows starting on or after `$from` are deleted.
  - New rows from `$from`, then `regenerate($from)`, then the `shifts.pattern_changed` audit with before and after names.
- `RosterService::syncEmployeeStatus(Employee $employee): void`
  - Applies to rows dated after today:
    - `on_leave`: her `pattern` rows become `leave`;
    - `active`: her `pattern` rows with `leave` go back to `work`;
    - `terminated`: all her rows are deleted (audited as `shifts.day_changed` with `reason: 'انتهت الخدمة'`).
- `RosterService::manualRowsAffected(Shift $shift, int $weekday, CarbonImmutable $from): int`: the count of future non-pattern rows for that shift and weekday, for the «هذه الأيام عليها تغيير يدوي» notice.

- [ ] **Step 1: Write the failing tests:**
  - `test_generation_creates_one_row_per_pattern_day_until_the_end_of_next_month`
  - `test_generation_twice_creates_nothing_new` (**RF1**)
  - `test_changing_the_pattern_leaves_today_and_the_past_alone` (**RF1**): rows dated today and yesterday keep their employee and times.
  - `test_changing_a_shift_time_reaches_future_pattern_rows_only` (**RF1**): a past row keeps `08:00`; a future one becomes `08:30`.
  - `test_future_manual_and_swap_rows_survive_regeneration` (**RF1**)
  - `test_an_employee_on_leave_gets_leave_days_and_back_to_work_when_she_returns`
  - `test_a_terminated_employee_loses_her_future_days`
  - `test_a_closed_day_is_generated_cancelled`
  - `test_the_daily_command_runs_per_club`: `artisan gym:sync-roles`-style output `[slug] created=N`.
- [ ] **Step 2: Run them.** Run: `… php artisan test tests/Feature/ShiftRosterTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement** `RosterService`, the command, the schedule entry and the employee hook.
- [ ] **Step 4: Run.** Expected: PASS. Also run `tests/Feature/StaffAttendanceByEmployeeTest.php` and `PayrollTest.php`, and check they still pass.
- [ ] **Step 5: Commit.** Message: `feat(shifts): roster generation from the weekly pattern`.

### Task 4: Statuses from the punches and coverage (ShiftStatus)

**Files:**
- Create: `app/Modules/Gym/Services/Shifts/ShiftStatus.php`
- Test: `tests/Feature/ShiftStatusTest.php`

**Interfaces — Produces:**
- `ShiftStatus::MARGIN_MINUTES = 120`
- `ShiftStatus::for(Collection<ShiftDay> $days, ?CarbonImmutable $now = null): array<int, array{state: string, late: int, early: int, in: ?string, out: ?string, worked_minutes: int}>`, keyed by `ShiftDay` id.
- **States:**

  | State | Meaning |
  |---|---|
  | `cancelled` | row cancelled, or a closure for its date |
  | `leave` | row on leave |
  | `upcoming` | `now < plannedStart` and no punch yet |
  | `not_in_yet` | started, not ended, no punch |
  | `on_shift` | in, not ended |
  | `done` | ended, with a punch out |
  | `no_checkout` | ended, a matching punch still open |
  | `absent` | ended, no matching punch |

- **Matching punches:** her `StaffAttendance` rows with `clock_in_at < plannedEnd + margin` and `coalesce(clock_out_at, now) > plannedStart − margin`.
  - `in` is the earliest `clock_in_at`. `out` is the latest `clock_out_at`, or null if any matching row is open.
  - Times are `H:i` in the club zone.
- **Lateness and early leave:**
  - `late` = whole minutes from `plannedStart` to `in` when that number is greater than `late_grace_minutes`, else 0.
  - `early` = whole minutes from `out` to `plannedEnd` when that number is greater than `early_leave_grace_minutes`, else 0.
- `worked_minutes` = the sum of the matching rows' closed durations.
- `ShiftStatus::coverage(CarbonImmutable $date, Collection<ShiftDay> $days): array{required: list<int>, uncovered: list<int>, gaps: list<array{from: string, to: string}>, breaks: list<int>, closed: bool}`
  - `required`: active work shifts with a pattern row `onDate($date)` and no closure for that shift or date.
  - `uncovered`: required minus the shifts with a `work` row that day.
  - `breaks`: break shifts lying inside the span of the running shifts.
  - `gaps`: within [the earliest start, the latest end] of the running shifts (required, or holding work rows), the intervals covered by neither a running shift nor a break.
  - `closed`: a whole-day closure exists.

- [ ] **Step 1: Write the failing tests** (punches created as `StaffAttendance` rows, `travelTo` a fixed time in Asia/Muscat):
  - `test_on_time_late_and_left_early`: shift 13:00–16:00; in 13:12, out 15:50; grace 0 → `late 12`, `early 10`, `done`.
  - `test_lateness_within_the_grace_is_zero_and_beyond_it_counts_in_full`: grace 10 → 13:08 gives 0; 13:12 gives 12.
  - `test_absent_only_after_the_shift_ends`: at 14:00, no punch → `not_in_yet`; at 16:01 → `absent`.
  - `test_leave_and_cancelled_are_never_absent`
  - `test_one_punch_covers_two_back_to_back_shifts` (**RF3**)
  - `test_an_open_punch_after_the_end_is_no_checkout` (**RF3**)
  - `test_a_punch_three_hours_early_does_not_match` (**RF3**)
  - `test_coverage_ignores_a_shift_nobody_is_on_that_weekday` (**RF2**)
  - `test_coverage_closure_suppresses_uncovered` (**RF2**)
  - `test_coverage_reports_the_half_hour_gap_and_a_break_fills_it` (**RF2**): shifts 08:00–12:30 and 13:00–16:00 give gap `12:30–13:00`. Add a break shift 12:30–13:00: no gap, `breaks` holds it.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** One query loads every punch for the employees and date range (no N+1).
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit.** Message: `feat(shifts): statuses from punches and coverage`.

### Task 5: Punch add and edit with a reason (AttendanceCorrections)

**Files:**
- Create: `app/Modules/Gym/Services/Shifts/AttendanceCorrections.php`
- Modify: `app/Modules/Payroll/Http/Controllers/EmployeeController.php`: `attendance()` calls `AttendanceCorrections::record()`. Behaviour and messages stay unchanged.
- Modify: `app/Modules/Gym/Http/Controllers/StaffAttendanceController.php`: new `update(Request, StaffAttendance)`.
- Modify: `app/Modules/Gym/Http/routes.php`: `PUT /staff-attendance/{attendance}` → `club.staff-attendance.update`, `can:staff_attendance.manage`.
- Modify: `resources/js/Pages/Gym/StaffAttendance/Index.tsx`: an «تعديل» button per row opens a dialog with in, out and a required reason. Shown when `can.manage`.
- Test: `tests/Feature/StaffAttendanceEditTest.php`

**Interfaces — Produces:**
- `AttendanceCorrections::record(Employee $employee, CarbonImmutable $in, ?CarbonImmutable $out, string $reason): StaffAttendance`
  - Exactly today's `EmployeeController::attendance` logic: closes an open day, refuses overlaps, method `correction`, audit `staff_attendance.corrected`.
- `AttendanceCorrections::edit(StaffAttendance $row, CarbonImmutable $in, ?CarbonImmutable $out, string $reason): StaffAttendance`
  - Refuses a future time, `out <= in`, or overlap with her other rows (`ValidationException`, Arabic messages as in `record`).
  - Appends the reason to `notes`. Audit `staff_attendance.edited` with old and new `clock_in_at` / `clock_out_at`.

- [ ] **Step 1: Write the failing tests:**
  - `test_a_manager_edits_a_punch_with_a_reason_and_the_old_times_are_in_the_audit`
  - `test_edit_without_reason_or_overlapping_is_refused`
  - `test_reception_cannot_edit_a_punch` (403)
  - The existing `StaffAttendanceSafetyTest` and `StaffIntegrityTest` keep passing: the extraction is behaviour-preserving.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the new tests plus `StaffAttendance*Test.php` and `StaffIntegrityTest.php`. Expected: PASS.
- [ ] **Step 5: Commit.** Message: `feat(attendance): edit a recorded punch with a reason`.

### Task 6: The admin's direct changes (RosterEditor + routes)

**Files:**
- Create: `app/Modules/Gym/Services/Shifts/RosterEditor.php`
- Modify: `app/Core/Notifications/StaffNotifier.php` (`notifyUser`)
- Create: `app/Modules/Gym/Http/Controllers/ShiftController.php` (define, update and archive shifts)
- Create: `app/Modules/Gym/Http/Controllers/RosterController.php` (pattern, days, swap, closures)
- Modify: `app/Modules/Gym/Http/routes.php`. All under `can:staff_shifts.manage`:
  - `POST /shifts/definitions` (`club.shifts.definitions.store`)
  - `PUT /shifts/definitions/{shift}` (`.update`)
  - `POST /shifts/definitions/{shift}/archive` (`.archive`)
  - `PUT /shifts/pattern` (`club.shifts.pattern`)
  - `POST /shifts/days` (`club.shifts.days.assign`)
  - `PATCH /shifts/days/{day}` (`club.shifts.days.update`)
  - `DELETE /shifts/days/{day}` (`club.shifts.days.remove`)
  - `POST /shifts/days/swap` (`club.shifts.days.swap`)
  - `POST /shifts/closures` (`club.shifts.closures.store`)
  - `DELETE /shifts/closures/{closure}` (`club.shifts.closures.destroy`)
- Test: `tests/Feature/ShiftRosterEditingTest.php`

**Interfaces — Produces** (each method audits its event and notifies the affected employees' accounts):
- New `StaffNotifier::notifyUser(int $userId, string $key, string $kind, string $text, ?string $url = null): int`.
  - It inserts one bell row for that active user of the current club, with `insertOrIgnore`, and reaches no one else.
  - It exists because `notify()` needs a permission that the recipient holds.
  - Test `test_notify_user_reaches_only_that_user`, added in this task.
- Each method then calls `notifyUser($employee->user_id, 'shift-day:{id}', 'shift', text, route('club.my-shifts'))` when the employee has an account.
- `RosterEditor::assign(Shift $shift, CarbonImmutable $date, int $employeeId, ?string $reason, User $by): array{day: ShiftDay, warnings: list<string>}`
  - Creates the row (`source=manual`, the shift's current times) or restores a cancelled one.
  - Warning `'لها فترة أخرى في الوقت نفسه'` when she overlaps another of her work rows that date.
- `RosterEditor::update(ShiftDay $day, array{status?: string, starts_at?: string, ends_at?: string, note?: string} $change, ?string $reason, User $by): ShiftDay`. Sets `source=manual` unless it is already `swap` or `request`.
- `RosterEditor::remove(ShiftDay $day, ?string $reason, User $by): void`
- `RosterEditor::swap(ShiftDay $a, ShiftDay $b, ?string $reason, User $by): void`
  - Exchanges `employee_id` between the two rows, `source=swap`, in one transaction with both rows locked.
  - Refuses two rows of the same employee.
- `RosterEditor::close(CarbonImmutable $date, ?Shift $shift, string $reason, User $by): ShiftClosure`. Sets that date's matching work rows to `cancelled`.
- `RosterEditor::reopen(ShiftClosure $closure, User $by): void`. Restores those rows to `work`, and to `leave` for an employee now `on_leave`.
- **Every method** throws `ValidationException(['reason' => 'اكتبي سبب تغيير يوم مضى.'])` when the date is before today and the reason is empty.
- **The controllers** validate ids with `TenantRule::exists('gym_shifts')`, `('gym_employees')` and `('gym_shift_days')`, and return `back()` with `success` and any `warning` flash.
- **The pattern endpoint:** `{shift_id, weekday, employee_ids[], from}` (from ≥ today) calls `RosterService::setPattern`. The flash says how many future manual days were left untouched (`manualRowsAffected`).

- [ ] **Step 1: Write the failing tests:**
  - `test_define_a_shift_and_archive_it_but_never_delete_one_with_days`
  - `test_set_the_weekly_pattern_from_a_date`
  - `test_assign_a_second_employee_and_warn_on_overlap`
  - `test_swap_two_cells_in_one_step`
  - `test_change_a_past_day_requires_a_reason_and_is_audited`
  - `test_close_the_club_for_a_day_cancels_its_rows_and_reopen_restores_them`
  - `test_the_employee_is_notified_when_her_day_changes`
  - `test_without_staff_shifts_manage_every_change_is_403`
  - `test_ids_from_another_club_are_refused` (TenantRule)
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit.** Message: `feat(shifts): the admin's roster changes`.

### Task 7: Staff requests and approvals (ShiftRequestService)

**Files:**
- Create: `app/Modules/Gym/Services/Shifts/ShiftRequestService.php`
- Create: `app/Modules/Gym/Http/Controllers/MyShiftsController.php` (the employee's endpoints)
- Create: `app/Modules/Gym/Http/Controllers/ShiftRequestController.php` (the admin's endpoints)
- Modify: `app/Modules/Gym/Http/routes.php`:
  - **Employee** (no permission; the controller resolves `Employee::where('user_id', auth()->id())` or aborts 404):
    - `POST /my-shifts/requests` (`club.my-shifts.requests.store`)
    - `POST /my-shifts/requests/{shiftRequest}/answer` (`.answer`)
    - `POST /my-shifts/requests/{shiftRequest}/withdraw` (`.withdraw`)
  - **Admin:**
    - `POST /shifts/requests/{shiftRequest}/approve` (`club.shifts.requests.approve`)
    - `POST /shifts/requests/{shiftRequest}/reject` (`.reject`)
    - Both under `can:staff_shifts.manage` or `can:staff_attendance.manage`. The service checks the type: correction needs `staff_attendance.manage`, every other type `staff_shifts.manage`.
- Test: `tests/Feature/ShiftRequestsTest.php`

**Interfaces — Produces:**
- `ShiftRequestService::CORRECTION_DAYS = 30`
- `ShiftRequestService::create(Employee $me, array $data, User $by): ShiftRequest`
  - **swap:** `{type:'swap', shift_day_id (hers), colleague_day_id (the colleague's)}`
  - **cover:** `{type:'cover', shift_day_id, colleague_id}`
  - **emergency:** `{type:'emergency', shift_day_id, change:{kind,time}}`
  - **correction:** `{type:'correction', change:{date,in,out,staff_attendance_id?}}`
  - **Rules, each a Arabic `ValidationException`:**
    - `shift_day_id` must be hers and dated today or later.
    - The colleague must have an employee file with an account, and must not be herself.
    - For swap, `colleague_day_id` must belong to the colleague and be dated today or later.
    - A correction date must be within `CORRECTION_DAYS` days back, and not in the future.
    - `reason` is required (max 255).
  - The status starts at `awaiting_colleague` for swap and cover, `pending` otherwise.
  - **Notifies:** the colleague (swap and cover), or management (`staff_shifts.manage`; for correction `staff_attendance.manage`).
- `ShiftRequestService::answer(ShiftRequest $r, Employee $colleague, bool $accept): ShiftRequest`
  - Only the addressed colleague, only while `awaiting_colleague`.
  - Accept goes to `pending` and notifies management. Decline goes to `declined` and notifies the requester.
- `ShiftRequestService::approve(ShiftRequest $r, User $by, ?string $note): ShiftRequest`
  - Locks the request and the rows involved, and **re-checks** that the rows still hold the same employees and statuses and that the colleague would not overlap. Otherwise it throws `ValidationException(['request' => 'تغيّر الجدول بعد إرسال الطلب؛ ارفضيه أو اطلبي إعادة إرساله.'])` and the request stays `pending` (**RF4**).
  - **Effects:**
    - swap: exchange the employees on both rows, `source=swap`;
    - cover: her row's employee becomes the colleague, `source=swap`;
    - emergency `absent`: the row becomes `status=leave`;
    - emergency `leave_at`: the row's `ends_at = time`;
    - emergency `arrive_at`: the row's `starts_at = time`;
    - all emergencies get `source=request`, and **apply even if the row's date is now past**;
    - correction: `AttendanceCorrections::record()` or `edit()`.
  - Notifies the requester and the colleague.
- `ShiftRequestService::reject(ShiftRequest $r, User $by, ?string $note): ShiftRequest`. Only while pending. Notifies.
- `ShiftRequestService::withdraw(ShiftRequest $r, Employee $me): ShiftRequest`. Only her own, only before a decision.
- **Bell:** each request's notifications use the key `shift-request:{id}`, resolved by `StaffNotifier::resolve()` on decision or withdrawal.

- [ ] **Step 1: Write the failing tests:**
  - `test_a_swap_goes_colleague_then_management_and_changes_both_days`
  - `test_a_declined_swap_never_reaches_management`
  - `test_a_cover_request_moves_her_day_to_the_colleague`
  - `test_an_emergency_leave_at_shortens_the_day_and_is_not_early_leave`: combined with `ShiftStatus`, early = 0.
  - `test_an_emergency_sent_today_and_approved_tomorrow_still_applies`
  - `test_a_correction_request_within_30_days_creates_the_punch_on_approval`
  - `test_a_correction_older_than_30_days_is_refused`
  - `test_approval_is_refused_when_the_day_changed_after_the_request` (**RF4**)
  - `test_only_the_addressed_colleague_can_answer` (**RF4**)
  - `test_an_employee_cannot_request_on_another_employees_day` (**RF4**)
  - `test_staff_attendance_manage_alone_approves_a_correction_but_not_a_swap` (**RF5**)
  - `test_an_account_without_an_employee_file_gets_404`
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit.** Message: `feat(shifts): staff requests, colleague answer, approval`.

### Task 8: The admin pages — Today, Roster, Requests — and the menu

**Files:**
- Create: `app/Modules/Gym/Http/ShiftPresenter.php` (rows for pages: a day with its status, a shift, a request)
- Modify: `ShiftController`, `RosterController`, `ShiftRequestController` (index actions)
- Modify: `app/Modules/Gym/Http/routes.php`, under `can:staff_shifts.view`:
  - `GET /shifts` → `club.shifts.today` (`?date=`)
  - `GET /shifts/roster` → `club.shifts.roster` (`?view=week|month&date=`)
  - `GET /shifts/requests` → `club.shifts.requests`
- Create: `resources/js/Pages/Gym/Shifts/Today.tsx`, `Roster.tsx`, `Requests.tsx`
- Create: `resources/js/Components/Gym/Shifts/` (`ShiftStatusBadge.tsx`, `DayCellPanel.tsx`, `PatternEditor.tsx`, `ShiftDefinitions.tsx`, `SwapPicker.tsx`)
- Create: `resources/js/lib/shifts.ts` (state labels and colors, pure functions)
- Modify: `resources/js/lib/nav.ts`:
  - A new section «الحضور والموظفات» (icon `Clock`) with tabs:
    - «اليوم» (`club.shifts.today`, `staff_shifts.view`)
    - «الجدول» (`club.shifts.roster`)
    - «الطلبات» (`club.shifts.requests`)
    - «السجل والكشوف» (`club.staff-attendance.index`, `staff_attendance.view`, match `club.staff-attendance.*`)
  - Drop `club.staff-attendance.*` from the «الموظفون» tab's `match`.
- Test: `tests/Feature/ShiftPagesTest.php`, `tests/js/shifts.test.ts`

**Interfaces — Consumes:**
- `ShiftStatus::for` / `coverage` (Task 4)
- `RosterEditor` and `RosterService` routes (Tasks 3 and 6)
- `ShiftRequestService` routes (Task 7)

**Page props:**
- **Today:**
  - `date`, `shifts[]` (`{id, name, kind, starts_at, ends_at, color, people: [{day_id, employee, state, late, early, in, out}]}`)
  - `coverage`, `pending_requests` (count), `can.manage`
- **Roster:**
  - `view`, `dates[]`, `shifts[]`, `cells` (keyed `date:shift_id` → `[{day_id, employee_id, employee, status, source, changed}]`)
  - `closures[]`, `employees[]` (active and on-leave files: `id`, `name`, `status`)
  - `pattern` (`shift_id:weekday` → `employee_ids`), `can.manage`
- **Requests:**
  - `pending[]` (awaiting management), `awaiting_colleague[]`, `done[]` (last 50)
  - `can.approve_shifts`, `can.approve_corrections`

**UI** (the spec's §8 sketch):
- **Today:** lists shifts in time order, with gaps as a warning row «فجوة غير مغطاة» and breaks muted.
- **Roster:**
  - A week grid of shifts × days.
  - A cell tap opens `DayCellPanel` (change employee, add one, leave, cancel this day, times for this day, reason shown when the date is past).
  - «تبديل» mode picks two cells.
  - «الشهر» shows a compact calendar.
  - «الجدول الثابت» opens `PatternEditor` (weekday × shift, from date). «الفترات» opens `ShiftDefinitions`. «إغلاق يوم» opens the closure dialog.
- **Empty state:** «لا توجد فترات بعد» with «أضف أول فترة».

- [ ] **Step 1: Write the failing tests:**
  - `test_today_shows_each_shift_with_people_states_and_the_gap` (assert Inertia props)
  - `test_roster_week_and_month_props`
  - `test_requests_page_lists_pending_first`
  - `test_reception_gets_403_on_all_three` (**RF5**)
  - `tests/js/shifts.test.ts`: `stateLabel('absent') === 'غائبة'`; `stateLabel` with `late 12` gives `'متأخرة 12 دقيقة'`; the gap and break formatting.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement** the controllers, the presenter and the pages.
- [ ] **Step 4: Run.** Run: `… php artisan test tests/Feature/ShiftPagesTest.php && npx vitest run tests/js/shifts.test.ts && npx tsc --noEmit -p tsconfig.json`. Expected: PASS, no type errors.
- [ ] **Step 5: Browser check.**
  - Run `scripts/serve-isolated.sh alopera_gym_shifts_testing 8091`.
  - As the owner: define three shifts and set the pattern, then open Today, swap two cells, and close a day.
  - Take screenshots at desktop and 390px width. Check RTL, no overflow and readable states.
- [ ] **Step 6: Commit.** Message: `feat(shifts): today board, roster and requests pages`.

### Task 9: «دوامي» for the employee

**Files:**
- Modify: `app/Modules/Gym/Http/Controllers/MyShiftsController.php`: `index()`.
- Modify: `app/Modules/Gym/Http/routes.php`: `GET /my-shifts` → `club.my-shifts` (no `can:`; 404 without a linked employee file).
- Modify: `app/Http/Middleware/HandleInertiaRequests.php`: `auth.user.employee_id` (the linked file's id or null).
- Create: `resources/js/Pages/Gym/Shifts/Mine.tsx`
- Modify: `resources/js/lib/nav.ts`:
  - `PHONE_TABS.mine = { label: 'دوامي', icon: Clock, route: 'club.my-shifts', permission: [], employeeOnly: true }`. Visible when `auth.user.employee_id`; extend `PhoneTab` and `visible()`.
  - `PHONE_TABS_BY_ROLE`:
    - reception `['reception','members','pos','mine']`
    - trainer `['trainer','schedule','pt','mine']`
    - nutritionist `['nutrition','mine']`
    - cashier `['pos','members','memberships','mine']`
  - A side-menu section «دوامي» for users with `employee_id`.
- Test: `tests/Feature/MyShiftsTest.php`

**Props:**
- `today` (her rows with state)
- `weeks` (this week and next, with her rows and **only the names** of who is on each shift; no colleague states)
- `requests` (hers), `to_answer` (swap and cover requests addressed to her)
- `month` (`{planned_days, present_days, absent_days, leave_days, late_count, late_minutes, early_count, early_minutes, planned_hours, worked_hours, outside_hours}`, hers only)
  - `outside_hours` = her total punched hours in the month minus the hours matched to her shifts, shown as «خارج الدوام» (a number only, spec §5).
- `colleagues` (`id`, `name` of active files with an account, for the request form)

**The page:**
- The day card with the existing punch button.
- The week list.
- Three buttons that open the request forms: «طلب تبديل», «تغيير طارئ», «تصحيح بصمة».
- Her requests with status chips; incoming requests with «موافقة» / «رفض».
- The month summary.

- [ ] **Step 1: Write the failing tests:**
  - `test_my_shifts_shows_only_her_numbers_and_colleague_names_without_states` (**RF5**): assert no `state`, `late` or `in` keys on colleague entries.
  - `test_without_an_employee_file_my_shifts_is_404`
  - `test_the_month_summary_counts_late_absent_and_hours`
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Run: `… php artisan test tests/Feature/MyShiftsTest.php tests/Feature/StaffAppTest.php && npx tsc --noEmit -p tsconfig.json`. Expected: PASS.
- [ ] **Step 5: Browser check** at 390px as a reception account linked to an employee file: send a swap, answer it as the colleague, approve it as the owner. Screenshots.
- [ ] **Step 6: Commit.** Message: `feat(shifts): «دوامي» for each employee`.

### Task 10: The monthly sheet report, docs and full verification

**Files:**
- Create: `app/Modules/Reports/Reports/StaffShiftsReport.php`
  - Key `staff-shifts`, title «الالتزام بالدوام», category `attendance`, permission `staff_shifts.view`.
  - **`page()`:** a summary per employee (the Task 9 `month` fields) over the filter period. With `employee_id`, also her days one by one (date, shift, planned, in, out, state, late, early).
  - **`export()`:** sheets «ملخص الموظفات» and «الأيام».
  - Uses `ShiftStatus::for`.
- Modify: `app/Modules/Reports/Services/ReportCatalog.php` (register it beside `staff-attendance`)
- Modify: `resources/js/Pages/Reports/Show.tsx` (employee filter like staff-attendance, plus a body component)
- Modify: `resources/js/Pages/Gym/StaffAttendance/Index.tsx` (a «كشف الالتزام الشهري» button to the report)
- Modify: `docs/ARCHITECTURE.md` (a section «مواعيد الدوام (2026-12-09)»: tables, services, statuses, the past-days rule, permissions)
- Modify: `CLAUDE.md`? **No.** The rules are unchanged.
- Test: `tests/Feature/StaffShiftsReportTest.php`

- [ ] **Step 1: Write the failing tests:**
  - `test_the_sheet_summarises_each_employee_and_lists_her_days`
  - `test_the_sheet_exports_two_sheets`
  - `test_reception_cannot_open_it`
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement** the report and the docs.
- [ ] **Step 4: Full verification.** Run:
  - `createdb alopera_gym_shifts_testing` (if missing), then `DB_DATABASE=alopera_gym_shifts_testing php artisan test > .superpowers/sdd/staff-shifts/suite.log`
  - `npx vitest run`, `npx tsc --noEmit -p tsconfig.json`, `npm run build`, `vendor/bin/pint --test`

  Expected: all green. Rerun any concurrency classes alone if PostgreSQL reports «out of shared memory» while other sessions test.
- [ ] **Step 5: Commit.** Message: `feat(shifts): monthly attendance sheet report and docs`.
