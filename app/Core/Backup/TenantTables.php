<?php

namespace App\Core\Backup;

/**
 * Every table a club owns, in insert order (parents before children). Restore
 * deletes in reverse order. A guard test fails when a table with a tenant_id
 * column is added without being listed here or in EXCLUDED.
 */
final class TenantTables
{
    public const ORDER = [
        'roles', 'branches', 'users', 'number_sequences', 'tenant_integrations',
        'site_settings', 'site_posts', 'site_media', 'site_revisions', 'contact_messages',
        // Accounts first among the money tables: devices, sales and supplier payments point at them.
        'expense_categories', 'gym_accounts', 'product_categories', 'suppliers', 'products', 'product_stocks',
        'product_addons', 'product_addon_product', 'product_addon_category',
        'gym_programs', 'gym_membership_plans', 'gym_plan_program', 'gym_coupons',
        'gym_trainers', 'gym_trainer_availabilities',
        // Staff files before the attendance and door commands that point at them (2026-12-08).
        'gym_job_titles', 'gym_employees',
        'gym_members',
        // The drawer's shifts before the payments and expenses that carry them.
        'gym_cash_shifts', 'gym_cash_shift_movements',
        'invoices', 'invoice_items', 'invoice_attachments', 'credit_notes', 'payments', 'payment_allocations',
        'gym_memberships', 'gym_coupon_redemptions', 'gym_loyalty_entries', 'gym_membership_freezes', 'gym_membership_events',
        // A membership bought online waiting for its payment: after the member, the plan, its invoice and its membership.
        'gym_membership_checkouts',
        // Approval requests on memberships (2026-12-10): after the membership they change and the one they produced.
        'gym_membership_requests',
        'gym_member_documents', 'gym_member_notes',
        'gym_class_schedules', 'gym_class_sessions', 'gym_bookings',
        'gym_pt_packages', 'gym_pt_subscriptions', 'gym_pt_sessions',
        // The nutrition file (#290): after the member, and the follow-up sessions a visit closes.
        'gym_nutrition_profiles', 'gym_nutrition_measurements', 'gym_nutrition_plans', 'gym_nutrition_visits',
        // The training file (2026-12-10): the same order — the session log after its program and the session it closed.
        'gym_training_profiles', 'gym_training_measurements', 'gym_training_programs', 'gym_training_logs',
        'gym_access_devices', 'gym_device_events', 'gym_device_commands', 'gym_access_credentials', 'gym_check_ins', 'gym_staff_attendances', 'gym_device_punches',
        // Staff shifts (2026-12-09): the shifts, the weekly roster, the days, the closures, then the requests on the days.
        'gym_shifts', 'gym_shift_patterns', 'gym_shift_days', 'gym_shift_closures', 'gym_shift_requests',
        // «ملاحظات الفريق» (2026-12-12): after the users who wrote and decided them.
        'gym_notes',
        'expenses',
        // Recurring bills (2026-12-11): after the branch, category and user they name; their dues after the expense that paid them.
        'recurring_expenses', 'recurring_expense_dues',
        'purchase_orders', 'purchase_order_items',
        'goods_receipts', 'goods_receipt_lines', 'supplier_bills', 'supplier_payments',
        'stocktakes', 'stocktake_lines', 'stock_transfers', 'stock_transfer_lines', 'supply_requests', 'supply_request_lines',
        'pos_devices', 'pos_peripherals', 'pos_print_logs', 'pos_checkout_keys', 'submitted_once_keys',
        'sales', 'sale_items', 'sale_item_addons', 'stock_movements',
        'message_templates', 'conversations', 'campaigns', 'messages', 'auto_replies',
        // After the invoices, members, memberships and WhatsApp messages a gift points at (#192).
        'gym_gift_memberships',
        'whatsapp_attachments', 'conversation_events', 'whatsapp_contacts',
        'payment_intents',
        // Payment links refer to invoices and their creators.
        'payment_links',
        // Each earlier link of an invoice, after the link row and the invoice it names (payment links v2).
        'payment_link_history',
        'gym_journal_entries', 'gym_journal_lines', 'gym_accounting_periods',
        // After the intent and the invoice it names.
        'payment_reviews',
        'gym_payroll_runs', 'gym_payroll_payouts', 'gym_payroll_items', 'gym_payroll_commissions',
        'gym_document_types', 'gym_documents', 'gym_document_renewals', 'gym_document_alerts',
        // The fixed assets register (2026-12-11): after the branches, suppliers and users an asset names.
        'fixed_assets', 'fixed_asset_maintenances', 'fixed_asset_alerts',
        // The machines and what the bank paid in for each (2026-12-26).
        'revenue_devices', 'revenue_device_deposits',
    ];

    /** Tenant-related tables deliberately left out, with the reason. */
    public const EXCLUDED = [
        'audit_logs' => 'append-only trail; a restore must never rewrite history',
        'tenant_subscriptions' => 'owned by the platform, not by the club',
        'platform_invoices' => 'owned by the platform, not by the club',
        'payment_webhook_events' => 'platform-level gateway log',
        'staff_notifications' => 'the bell: transient, rebuilt from open items by notifications:sync',
        'whatsapp_webhook_events' => 'platform-level WhatsApp webhook log, written before the club is known',
        'whatsapp_status_backlog' => 'transient: delivery statuses waiting a few seconds for their message',
    ];

    /** Child tables without their own tenant_id: [table => [fk column, parent table]]. */
    public const PIVOTS = [
        'gym_plan_program' => ['membership_plan_id', 'gym_membership_plans'],
        'product_addon_product' => ['product_addon_id', 'product_addons'],
        'product_addon_category' => ['product_addon_id', 'product_addons'],
    ];

    /** Tables whose rows reference earlier rows of the same table (that column): inserted in id order, the column cleared before deleting. */
    public const SELF_REFERENCING = [
        'payments' => 'refund_of_id',
        'gym_memberships' => 'previous_membership_id',
        'gym_accounts' => 'parent_id',
        'gym_journal_entries' => 'reverses_id',
        'invoice_items' => 'parent_id',
    ];
}
