# Remove a person from the door device — implementation plan

> For agentic workers: executed inline (superpowers:executing-plans), TDD per task.

**Goal:** the «حذف من الجهاز» button for members and staff.

**Spec:** `docs/superpowers/specs/2026-12-08-device-remove-person-design.md`

**Architecture:**
- A new `DeviceCommand` kind `remove`, built by `ZkPushProtocol::command` as `DATA DELETE USERINFO PIN=<pin>`.
- `ZkPushCommands::remove(Member)` and `removeStaff(Employee)` queue the command.
- `report()` forgets the device number once every device's latest `remove` is done.
- The controllers get `device-remove` routes. The cards get a shared `DeviceRemove` component.

## Global constraints
- Use `TenantRule` for ids from requests. Routes use `can:members.manage` and `can:staff_attendance.manage`, with
  `throttle:20,1`.
- Arabic UI copy: button «حذف من الجهاز»; confirmation «سيُحذف … من جهاز البوابة مع بصمة الوجه والإصبع، ولن يستطيع
  الدخول ولا تسجيل الحضور».

## Review focus
1. A hand-linked number (or PIN 1) must never get a remove command.
2. After a removal, the termination hook must not send `resume`, because it would re-add the user.
3. A partial failure (one device done, another failed) keeps the credential.
4. Re-enrolling after a removal starts a fresh round. The card does not show the old steps.
5. A removal while an enrollment is `sent` (screen open) waits its turn, and the queued rest is cancelled.

### Task 1: protocol
- **Test (`ZkPushCommandsTest`):**
  - `remove` builds exactly `C:<id>:DATA DELETE USERINFO PIN=100001`.
  - `remove` for `1`, `99999`, `''` and `"100001\tX"` throws.
  - Kinds `delete`, `DATA DELETE USERINFO` and `clear` are still refused.
- **Code:**
  - Add `remove` to `ZkPushProtocol::command`, with `REMOVABLE_FROM = 100000`.
  - In `DeviceCommand`: KINDS label «حذف من الجهاز», STAFF wording, and `WAIT_SECONDS['remove'] = 60`.

### Task 2: service and routes, members
- **Tests (`ZkPushRemoveTest`):**
  - A member on the device is removed: the command is sent and reported done. Then the credential is gone,
    `on_device` is false, `device_suspended_at` is null, and the steps are empty.
  - Queued commands are cancelled.
  - A hand-linked number is refused (422) and nothing is queued.
  - Not on the device: 422.
  - A second press while open: 422.
  - One device failed: the credential is kept and `removal` shows `failed`.
  - Re-enrolling afterwards works with the same number, and the steps show only the new round.
  - A cashier gets 403.
- **Code:**
  - `remove()` and `removeStaff()` in `ZkPushCommands`.
  - `forgetWhenRemoved()` called from `report()`.
  - `removal` progress, and the `after` filter in `progress`, `staffProgress`, `accessProgress` and
    `staffAccessProgress`.
  - Enroll, reset and suspend are refused while a removal is open.
  - `MemberDeviceController::remove` and its route.

### Task 3: staff
- **Tests:**
  - Staff with an account and without one are removed. Both the `employee` and old `user` system credentials are
    forgotten.
  - A terminated employee can be removed.
  - After a removal, restoring her service sends nothing.
  - A hand-linked staff number is refused.
- **Code:**
  - `StaffDeviceController::remove` and its route.
  - `setStaffAccess` returns nothing after a done removal.

### Task 4: UI
- `resources/js/Components/Devices/DeviceRemove.tsx`: a button, a confirmation modal, POST, and the progress list.
- Used in the `EmployeeShow.tsx` `StaffDeviceCard` and the `Members/Show.tsx` `DeviceAccessCard`. Both poll while a
  removal is open.
- Update `docs/DEVICES.md`.
- Checks: `npx tsc --noEmit -p tsconfig.json` and `npm test -- --run`.
