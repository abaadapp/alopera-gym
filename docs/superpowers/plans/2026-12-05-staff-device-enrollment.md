# Staff face and finger on the door device — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** From an employee's file, put a staff member (one with a sign-in account) on the ZKTeco door device with her face and finger, so her punches become attendance; show who is on the device; stop the door for her when her service ends and let her in again if it is reversed.

**Architecture:** `gym_device_commands` gets a nullable `user_id` beside `member_id`; `ZkPushCommands` queues the same five kinds for a staff holder (`staff*` methods) through a shared private core. A new `StaffDeviceController` (Payroll module) serves the employee page's card. `EmployeeController::update` queues suspend/resume when the status crosses `terminated`. Punches already resolve a `user` credential to attendance (`ZkPushAttendance`), untouched.

**Tech Stack:** Laravel 13 / PHP 8.4 / PostgreSQL 16 / Inertia 3 / React 19 / TypeScript.

**Spec:** `docs/superpowers/specs/2026-12-05-staff-device-enrollment-design.md`

## Global Constraints

- Branch `claude/feat/staff-device-enrollment` in worktree `.claude/worktrees/staff-device-enrollment`, from origin/main `3375dbf`. Never commit to main; merging is the owner's decision.
- Staff device number: `ZkPushCommands::STAFF_PIN_BASE = 900000`, plus the account's id; a `fingerprint` credential already linking the account wins.
- Devices for staff: `driver = zkteco_push`, `is_active`, `purpose` in `staff|both`, branch null or the employee's `branch_id`.
- Never a delete command; the wire text stays built by `ZkPushProtocol::command` from the kind.
- Permission: `staff_attendance.manage` for the card's routes (existing permission; no new one).
- Migration only adds a nullable column with an index; `gym_device_commands` is already in `TenantTables`.
- Checks: `php artisan test --filter=<task tests>`; at the end full `php artisan test`, `npx tsc --noEmit -p tsconfig.json`, `npm test`, `npm run build`, `vendor/bin/pint`. Use your own DB: `createdb staff_device_testing` (+ `staff_device_testing_concurrency`), `DB_DATABASE=staff_device_testing`.

## Review Focus

1. **A member's enrollment and suspend/resume keep working exactly as before** after the shared core refactor → the existing `ZkPushCommandsTest` stays green untouched.
2. **The staff number belongs to a member or another account** → refused with the existing `device.pin_taken` message. Test in Task 2.
3. **Terminating an employee with no device number, or no account** → saves normally, no command. Test in Task 3.
4. **The member's progress list never shows a staff command, nor the reverse** (both filter by their own column). Test in Task 2.
5. **An account deactivated by hand while on the device** → not in scope (only the status change drives the door); the attendance resolver already ignores inactive accounts.

---

### Task 1: Commands for a staff holder

**Files:**
- Create: `app/Modules/Gym/Database/migrations/2026_12_05_000400_add_user_to_gym_device_commands.php` — `foreignId('user_id')->nullable()->after('member_id')->constrained('users')->nullOnDelete()`, index `['tenant_id', 'user_id']`; `down()` drops both.
- Modify: `app/Modules/Gym/Models/DeviceCommand.php` — `user(): BelongsTo` (User); `STAFF_KINDS = ['user' => 'إضافة الموظف إلى الجهاز']` used by labels for staff rows.
- Modify: `app/Modules/Gym/Access/ZkPush/ZkPushCommands.php`
- Test: `tests/Feature/ZkPushStaffEnrollmentTest.php` (new; copy `pushDevice/device/poll/report/idOf` from `ZkPushCommandsTest`, device `purpose` parameter default `'both'`)

**Interfaces (produced, used by Tasks 2 and 3):**
- `public const STAFF_PIN_BASE = 900000;`
- `public static function staffDevicesFor(Employee $employee): Collection`
- `public static function staffDevicePin(User $user): ?string` — the account's `fingerprint` credential (`holder_type = 'user'`) matching `ZkPushProtocol::PIN`, else null.
- `public static function staffPinFor(User $user): string` — known pin or `STAFF_PIN_BASE + $user->id`.
- `public function enrollStaff(AccessDevice $device, User $user, ?User $by): Collection` — same refusals as `enroll()` (`device.no_commands`, `device.enrollment_running`, `device.pin_taken`); creates the credential `['holder_type' => 'user', 'holder_id' => $user->id, 'type' => 'fingerprint', 'identifier' => $pin, 'label' => 'جهاز البصمة']`; queues `ENROLLMENT` with `user_id`.
- `public static function staffProgress(User $user): array` — like `progress()` by `user_id`, rows labelled with `STAFF_KINDS` for `user`.
- `public static function staffOnDevice(User $user): bool` — a round (from a `user` command) with `enroll_face` and `enroll_finger` both `done`, or a pin with no enrollment command for the account at all (linked by hand).
- `public function setStaffAccess(Employee $employee, User $user, bool $suspend, ?User $by): Collection` — empty collection when `staffDevicePin` is null or no device; else cancels her queued access commands and queues `suspend|resume` on each of `staffDevicesFor($employee)`.
- `public static function staffSuspended(User $user): bool` — her latest non-cancelled access command is `suspend`.
- `next()` sends the name from `member` or `user` (eager-load both); `cancelRest()` filters by whichever of `member_id`/`user_id` the command has; `enrollWhenComplete()` unchanged (member only).

- [ ] **Step 1: Write the failing tests**
  - `test_a_staff_enrollment_runs_add_face_finger_with_her_staff_number`: account `$this->staff($club, 'reception', ['name' => 'منى'])`, employee with `user_id`; `app(ZkPushCommands::class)->enrollStaff($device, $account, null)` in tenant → poll gives `DATA UPDATE USERINFO PIN=` + (900000+id) + `\tName=منى\tPri=0…`; report 0, face, report 0, finger, report 0 → `staffOnDevice($account)` true; credential exists `holder_type user`.
  - `test_a_staff_number_held_by_someone_else_is_refused`: credential `fingerprint` `900000+id` for a member → `enrollStaff` throws `BusinessRuleException` with rule `device.pin_taken`.
  - `test_staff_and_member_progress_stay_apart`: enroll a member and a staff account on the same device → `ZkPushCommands::progress($member)` has 3 rows, all `member_id`; `staffProgress($account)` 3 rows, first label `إضافة الموظف إلى الجهاز`.
  - `test_a_number_linked_by_hand_counts_as_on_the_device`: credential `fingerprint` `'555'` for the account, no commands → `staffOnDevice` true, `staffPinFor` `'555'`.
  - `test_suspend_and_resume_go_to_every_staff_device`: two staff devices (`both`, `staff`) and one `members` device; account on device by hand → `setStaffAccess(..., true)` queues 2 `suspend`, `staffSuspended` true; then `false` queues `resume`, the queued suspends left are `cancelled`.
  - `test_suspending_staff_not_on_the_device_does_nothing`: no credential → empty collection, no command.

- [ ] **Step 2: Run** `DB_DATABASE=staff_device_testing php artisan test --filter=ZkPushStaffEnrollmentTest` → FAIL (`enrollStaff` undefined / column missing).

- [ ] **Step 3: Implement** the migration, model, and `ZkPushCommands` methods above. Refactor `enroll()` and `setAccess()` onto private helpers taking `(string $column, int $id)` so the member path keeps its exact behaviour and messages.

- [ ] **Step 4: Run** `--filter='ZkPushStaffEnrollmentTest|ZkPushCommandsTest|ZkPushAttendanceTest'` → PASS.

- [ ] **Step 5: Commit** `feat(devices): device commands for staff — enroll, suspend and resume by account`.

---

### Task 2: The employee page's device card

**Files:**
- Create: `app/Modules/Payroll/Http/Controllers/StaffDeviceController.php` — `show(Employee $employee): JsonResponse`, `store(Request $request, Employee $employee, ZkPushCommands $commands): JsonResponse` (validates `device_id` with `TenantRule::exists('gym_access_devices')`, must be in `staffDevicesFor`, else 422 `هذا الجهاز لا يسجّل الموظفين.`). Refuses (422) an employee with no account (`لا يوجد حساب دخول لهذا الموظف.`) or `status === 'terminated'` (`خدمة هذا الموظف منتهية.`). State JSON: `{on_device, suspended, pin, devices: [{id,name,online}], steps}`.
- Modify: `app/Modules/Payroll/Http/routes.php` — under `can:staff_attendance.manage`: `GET /employees/{employee}/device-enrollment` → `employees.device-enrollment`; `POST` same → `employees.device-enrollment.store` with `throttle:20,1`; `whereNumber('employee')`.
- Modify: `app/Modules/Payroll/Http/Controllers/EmployeeController.php` — `index()` rows get `on_device` (one query: account ids with a staff pin, then `staffOnDevice` only for those); `show()` unchanged.
- Modify: `resources/js/Pages/Payroll/EmployeeShow.tsx` — `StaffDeviceCard` (when `account && can.attendance_manage`): status line (`على الجهاز — رقمها <pin>` / `موقوفة على الجهاز` / `غير مسجّلة على الجهاز بعد`), device select when >1, «ابدأ على الجهاز» / «إعادة المحاولة», steps with badges, polling every 2 s while a step is queued/sent — same behaviour as `EnrollModal` in `resources/js/Pages/Gym/Members/Index.tsx:144`. No devices for staff → a line telling to set the device to «الكل» or «موظفون» in the devices page.
- Modify: `resources/js/Pages/Payroll/Employees.tsx` — a `Fingerprint` badge `على الجهاز` on rows with `on_device`.
- Test: `tests/Feature/ZkPushStaffEnrollmentTest.php`

- [ ] **Step 1: Failing tests**
  - `test_the_owner_starts_it_from_the_employee_file`: owner `actingAs`, `postJson(route('club.employees.device-enrollment.store', $employee), ['device_id' => $device->id])` → 200, `pin` = 900000+account id, 3 steps queued.
  - `test_reception_without_the_permission_cannot`: reception → 403.
  - `test_no_account_or_ended_service_or_a_members_only_device_is_refused`: employee without `user_id` → 422; `status terminated` → 422; device `purpose members` → 422.
  - `test_the_employees_list_marks_who_is_on_the_device`: one on device by hand, one not → Inertia `employees` rows `on_device` true/false (check the prop name in `index()`).

- [ ] **Step 2: Run** `--filter=ZkPushStaffEnrollmentTest` → the 4 new FAIL (route not defined).
- [ ] **Step 3: Implement** the controller, routes, list prop, and the two pages.
- [ ] **Step 4: Run** `--filter='ZkPushStaffEnrollmentTest|PayrollTest|EmployeesTest'` (use the employee test files that exist) + `npx tsc --noEmit -p tsconfig.json` + `npm test` → PASS.
- [ ] **Step 5: Commit** `feat(payroll): put a staff member on the door device from her file`.

---

### Task 3: The door follows the end of service

**Files:**
- Modify: `app/Modules/Payroll/Http/Controllers/EmployeeController.php::update()` — after the transaction: status changed to `terminated` → `setStaffAccess($employee, $account, true, $request->user())`; changed from `terminated` to anything else → `false`. `$account` = the employee's account in this club, whether active or not. A `BusinessRuleException` from it is not thrown to the page: the save stands; add `with('warning', …)` only if commands could not be queued.
- Modify: `resources/js/Pages/Payroll/EmployeeShow.tsx` — card shows `موقوفة على الجهاز (انتهت الخدمة)` when `suspended`.
- Test: `tests/Feature/ZkPushStaffEnrollmentTest.php`

- [ ] **Step 1: Failing tests**
  - `test_ending_service_stops_her_at_the_door_and_return_lets_her_in`: on device by hand; owner `put(route('club.employees.update', $employee), <valid data> + ['status' => 'terminated'])` → a queued `suspend` with her `user_id`; then status `active` → a queued `resume`. Build `<valid data>` the way `PayrollTest`/employee tests post updates.
  - `test_ending_service_for_someone_not_on_the_device_sends_nothing`: no credential → saved, `DeviceCommand::count() === 0`.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** `--filter='ZkPushStaffEnrollmentTest|PayrollTest'` → PASS.
- [ ] **Step 5: Commit** `feat(payroll): ending an employee's service stops her at the door device`.

---

### Task 4: Whole-branch checks

- [ ] Full `php artisan test`, `vendor/bin/pint --test`, `npx tsc --noEmit -p tsconfig.json`, `npm test`, `npm run build` → clean.
- [ ] Add a short section to `docs/DEVICES.md`: staff enrollment, staff numbers 900000+, device purpose «الكل», end of service → suspend.
- [ ] Commit; stop. Push/PR/merge are the owner's call.
