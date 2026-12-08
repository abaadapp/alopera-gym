# Remove a person from the door device («حذف من الجهاز») — design

Approved by the owner on 2026-12-08 («ايوه»), after choosing to remove the whole person from the device, from both
the employee file and the member file.

## Why
The owner needs to clear people off the door device: a staff member who left, a member who ended, or a wrong record.
Until now the system never sent a delete (suspend kept the person and their prints on the device).

## What
- A «حذف من الجهاز» button on the «جهاز البوابة» card of the employee file and of the member file, shown only for
  someone on the device. It asks for confirmation first.
- It queues a `remove` command (`DATA DELETE USERINFO PIN=<pin>`) to every active PUSH door device the person is on.
  These are the devices where the system enrolled them, or where their punches came from. If none is known, the
  devices the person could be enrolled on.
- Any of the person's commands still waiting to be sent (enrollment, reset, suspend, resume) are cancelled.
- Once every device has reported its latest `remove` done, the system forgets the device number. Their fingerprint
  credentials with a number the system gave are deleted, and a member's device suspension is cleared.
  - The card goes back to «not on the device», so they can be enrolled again with the same number.
  - Past punches and attendance are kept.
  - If a device fails or times out, the person stays «on the device» with that result shown, and the button can be
    pressed again.
- It works for a terminated employee and for a member without a paid membership.
- The card's enrollment, reset and access lists show only what came after the latest removal.

## Guards
- Only a number the system itself gave can be removed:
  - a member: 100000 + member number;
  - a staff member: 800000 + employee id, or 900000 + account id.
  - A number linked by hand on the devices page is refused, with a message to delete it on the device itself.
- At the protocol level, `remove` is built only for a valid PIN of 100000 or more. The device's own admin users
  (PIN 1 etc.) can never be deleted, and nothing other than one user by number can be built (no clear-all).
- One removal at a time per person. While a removal is open, enroll, reset and suspend are refused.
- After a removal, ending or restoring an employee's service sends no suspend or resume. A resume
  (`DATA UPDATE USERINFO`) would put her back on the device.

## To check on the real device
The PUSH documents found do not say clearly whether `DATA DELETE USERINFO` also deletes the face and finger templates.
The first try is on a test person. The device's user, fingerprint and face counts should each drop by one. If the
templates stay, add per-PIN template deletes.

## Approaches considered
- Delete only the face and finger and keep the user: rejected by the owner.
- Delete the user (chosen): one command, the cleanest state, re-enrollment works as for a new person.
