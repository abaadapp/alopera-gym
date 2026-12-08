# Staff attendance and door device by employee file — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Every employee file can be put on the door device and have attendance, with or without a sign-in account.

**Architecture:** `employee_id` joins `user_id` on attendance rows and device commands, and is back-filled. A new
holder type `employee` is used for device numbers and punches. The staff device code and every attendance reader move
from the account to the employee file. An account with a file resolves to its file; an account without one keeps
user-only rows.

**Tech Stack:** Laravel 13, PostgreSQL 16, Inertia React TS.

**Spec:** docs/superpowers/specs/2026-12-08-staff-attendance-by-file-design.md

## Global Constraints
- **Tables and ids:** new tenant tables go in `TenantTables`, and ids from requests use `TenantRule`.
- **Migrations:** additive only. Back-fill in the migration. `down()` restores the old shape. Attendance rows with no
  account cannot go back under a not-null `user_id`, so `down()` deletes only those rows (documented).
- **Device numbers:** a new employee gets `800000 + employee id`. A number already linked (`employee` or the account's
  `user` credential) is kept.
- **Commands:** never a delete command.

## Review Focus
1. An account with a file punching from the panel, and the same person punching on the device. Both must land on one
   open row (one person, one toggle).
2. A pre-existing staff member enrolled by account (credential `user`, commands `user_id` only). After the migration
   their file shows on-device, a reset works, and termination suspends them.
3. A terminated employee's device punch is not recorded as attendance.
4. Payroll days and hours for an employee with no account.
5. The owner (account, no file) still punches from the panel.

---

### Task 1: Attendance by employee file (data, punch, resolve)
**Files:**
- Migration `app/Modules/Gym/Database/migrations/2026_12_08_000100_staff_attendance_by_employee.php`.
- `StaffAttendance` and `DevicePunch` models; `AccessControlService` (`resolve`, `staffPunch`).
- `ZkPushAttendance`; `Api/DeviceApiController`.
- Test: `tests/Feature/StaffAttendanceByEmployeeTest.php`.

**Produces:**
- `staffPunch(Employee|User $who, ...)`.
- `StaffAttendance::employee()` and `StaffAttendance::personName()`.
- `resolve()` may return `Employee`.
- Holder type `employee`.

**Tests:**
- Back-fill: an old row by account gets `employee_id`.
- Panel and device land on the same open row.
- An employee holder punch without an account.
- A terminated holder's punch is not recorded.
- An owner with no file punches.

### Task 2: Door device commands by employee file
**Files:**
- `ZkPushCommands`: the staff API moves to `Employee`. Commands carry `employee_id`.
- `DeviceCommand::employee()`.
- `StaffDeviceController`: no account required.
- `EmployeeController`: index device states, and termination through `setStaffAccess(Employee, …)`.
- Tests: update `ZkPushStaffEnrollmentTest` and `ZkPushReenrollTest`, add cases for no account and for pre-existing
  account enrollment.

**Interfaces:**
- `enrollStaff(AccessDevice, Employee, ?User)` and `reenrollStaff(AccessDevice, Employee, string, ?User)`.
- `staffDevicePin(Employee)`, `staffPinFor(Employee)`, `staffProgress(Employee)`, `staffOnDevice(Employee)`.
- `staffDeviceStates(list<int> $employeeIds)`.
- `setStaffAccess(Employee, bool, ?User)`, `staffAccessProgress(Employee)`, `staffSuspended(Employee)`.

### Task 3: Readers and screens
**Files:**
- `EmployeeController`: `show` attendance, and the manual `attendance` without an account.
- `PayrollService::attendance` by `employee_id`.
- `StaffAttendanceController` and `StaffAttendanceReport`: name from the file, `employee_id` filter.
- `DeviceController`: events and punches.
- `DemoClubBuilder`.
- `EmployeeShow.tsx`: the card and the manual button without an account.
- The `StaffAttendance/Index.tsx` and `Reports/People.tsx` filters.
- `docs/DEVICES.md`.

**Tests:**
- An employee file with no account shows attendance and accepts a manual entry.
- Payroll counts an employee with no account.
- The attendance page and the report filter by employee.
