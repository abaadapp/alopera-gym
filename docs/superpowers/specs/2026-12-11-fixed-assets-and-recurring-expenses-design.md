# Fixed assets and recurring monthly expenses — design

The owner asked for this on 2026-12-11. Her choices:
- recurring expenses get an alert and a «دُفع» button;
- fixed assets get a register with alerts and no depreciation.

## Why
The club pays the same bills every month (rent, electricity, water, internet, …) and wants to be reminded before each
one is due, then record the actual payment in one press. It also wants one list of its equipment and furniture, with a
reminder before a warranty ends or a maintenance is due.

## Part A — «المصاريف الثابتة» (Finance menu, permission `expenses.manage`)

### Recurring item
A recurring item has these fields:
- name (الإيجار) and an optional payee;
- expense category and branch;
- expected amount, decimal(12,3);
- «المبلغ يتغير كل شهر» (`amount_varies`): electricity and water;
- day of the month, 1–28, or «آخر يوم»;
- every N months: 1, 2, 3, 6 or 12;
- starts on, and an optional ends on;
- default payment method;
- how many days before to remind, 3 by default;
- active, notes.

Table: `recurring_expenses` in the Finance module, added to `TenantTables`.

### Dues
One row per item per due date: `recurring_expense_dues`.
- Columns: `due_on`, `expected_amount`, `status` (pending, paid or skipped), `expense_id`, `paid_at`, `paid_by`,
  `skipped_reason`, `reminded_at`, `due_alerted_at`.
- Unique on (item, due_on).

A daily job, `finance:recurring-expenses` at 07:40, does three things:
1. It creates the dues that fall within the reminder window.
2. It alerts the people with `expenses.manage` (StaffAlerts, kind `expense`, branch-aware) at three points:
   - «الإيجار يستحق بعد 3 أيام — 450.000»
   - «يستحق اليوم»
   - «متأخر» (once).
3. It never records anything by itself.

### «دُفع»
A dialog opens with these fields:
- the amount, prefilled with the expected amount;
- the date, today;
- the payment method;
- a reference;
- an optional receipt.

Saving creates a normal expense through the same code path as «المصروفات»: its number, money account, spending check,
cash shift and ledger. The expense is linked to the due, which becomes paid.

The expense controller's saving is moved into a small service so the two paths stay identical.

«تخطي هذا الموعد» marks a due as skipped, with a reason.

### Page
- At the top: the dues that are overdue, due today and coming soon, each with «دُفع» and «تخطي».
- Below: the recurring items, with each one's next due date, and add, edit and stop.
- Paid dues link to their expense.

## Part B — «الأصول الثابتة» (Finance menu, new permissions `assets.view` and `assets.manage`)

### Asset
An asset has these fields:
- number AST-0001 (NumberSequence), name, category (free text with suggestions);
- branch and location in the club;
- serial number;
- purchase date and cost, decimal(12,3);
- supplier (optional link, or a name);
- warranty until;
- maintenance every N months, and next maintenance on;
- status: in service, under maintenance, or retired (retired on, with a reason);
- notes and an optional photo or document.

Table: `fixed_assets`, added to `TenantTables`.

### Maintenance log
Table: `fixed_asset_maintenances`.
- Columns: `done_on`, a description, an optional cost, and who did it.
- Recording a maintenance moves the next maintenance date forward by the asset's interval.
- «سجّل التكلفة كمصروف» optionally records the cost as an expense through the same service as Part A.

### Alerts
These run from the same daily job, to the people with `assets.manage`:
- the warranty ends in 30 days and in 7 days;
- maintenance is due in 7 days, due today, or overdue.

### Accounting
No depreciation, and no journal entry for the asset itself. It was paid where it was bought: an expense or a supplier
bill.

### Page
- A list with filters: branch, category, status, warranty ending, maintenance due.
- Each asset opens with its details and maintenance log.
- Totals: the number of assets and their total cost.

## Permissions
- `assets.view` and `assets.manage` go in `PermissionRegistry`. A migration grants them to the manager and finance
  roles, as `2026_12_09_000200` did for shifts. The owner has every permission.
- Recurring expenses use `expenses.manage`.

## Not in scope
- Depreciation.
- Recording a bill by itself.
- WhatsApp alerts. In-panel notifications only, which is a later choice.

## Delivery
Two pull requests: A (recurring expenses), then B (fixed assets).
