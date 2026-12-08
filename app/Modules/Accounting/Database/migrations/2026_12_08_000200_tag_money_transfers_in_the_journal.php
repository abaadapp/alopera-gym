<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Transfers between two money accounts were posted with no source type, so they read as manual entries (QA ADM-01):
 * «قيد يدوي», reversible from the journal, missing from the transfer filter, counted as manual adjustments. The ones
 * already in the books are tagged `transfer`, as new ones are, where they are known to be transfers:
 *
 * - the audit trail's `money.transferred` names the entry (every transfer since the trail began, 2026-11-01), or
 * - an older one, without a trail: two lines, each on a money account, the credited one named first in the
 *   description the transfer screen writes — «تحويل من <from> إلى <to>», with « — <note>» after it or not.
 *
 * A reversal stays a reversal, and an entry anyone wrote by hand on other accounts stays manual. Running it again
 * changes nothing (only entries without a source type are looked at).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            UPDATE gym_journal_entries e SET source_type = 'transfer'
            WHERE e.source_type IS NULL AND e.reverses_id IS NULL
              AND (
                EXISTS (
                    SELECT 1 FROM audit_logs a
                    WHERE a.event = 'money.transferred' AND a.subject_type = 'JournalEntry' AND a.subject_id = e.id AND a.tenant_id = e.tenant_id
                )
                OR (
                    (SELECT count(*) FROM gym_journal_lines n WHERE n.journal_entry_id = e.id) = 2
                    AND EXISTS (
                        SELECT 1
                        FROM gym_journal_lines d
                        JOIN gym_accounts ta ON ta.id = d.account_id
                        JOIN gym_journal_lines c ON c.journal_entry_id = e.id AND c.credit > 0
                        JOIN gym_accounts fa ON fa.id = c.account_id
                        WHERE d.journal_entry_id = e.id AND d.debit > 0
                          AND ta.kind IS NOT NULL AND fa.kind IS NOT NULL
                          AND (e.description = 'تحويل من ' || fa.name || ' إلى ' || ta.name
                               OR starts_with(e.description, 'تحويل من ' || fa.name || ' إلى ' || ta.name || ' — '))
                    )
                )
              )
            SQL);
    }

    public function down(): void
    {
        // A label only; the entries' lines are untouched.
    }
};
