/**
 * The audit log in words (QA ADM-08). Every event the server writes by name (AuditLogger::log/logChanges), and every
 * record type it names (the morph map's aliases, else the model's class name). An Auditable model's
 * <model>.created|updated|deleted is read from its parts («تعديل اشتراك»); anything else unknown shows its key.
 */
export const AUDIT_EVENTS: Record<string, string> = {
    // Sign-in
    'auth.login': 'تسجيل دخول', 'auth.logout': 'تسجيل خروج', 'auth.failed': 'محاولة دخول فاشلة', 'auth.demo_blocked': 'دخول مرفوض لحساب تجريبي',
    'auth.quick_login': 'دخول سريع', 'auth.quick_login_locked': 'إيقاف الدخول السريع', 'auth.quick_login_unlocked': 'تشغيل الدخول السريع',
    // Club and settings
    'settings.club_updated': 'تعديل إعدادات النادي', 'settings.notifications_updated': 'تعديل قواعد الإشعارات', 'settings.finance_updated': 'تعديل الإعدادات المالية',
    'settings.club_contact_from_site': 'تعديل بيانات التواصل من الموقع', 'club.client_setup': 'إعداد النادي', 'tenant.provisioned': 'إنشاء النادي',
    'platform.demo_deactivated': 'إيقاف حسابات تجريبية', 'papers.updated': 'تعديل قالب مستند', 'papers.reset': 'إعادة قالب مستند للأصل', 'paper.printed': 'طباعة مستند أو تنزيله PDF',
    'report.exported': 'تصدير تقرير', 'members.exported': 'تصدير المشتركين', 'memberships.exported': 'تصدير الاشتراكات', 'sales.exported': 'تصدير المبيعات', 'payroll.exported': 'تصدير الرواتب',
    'branch.created': 'إضافة فرع', 'branch.updated': 'تعديل فرع', 'branch.deleted': 'حذف فرع',
    'site_setting.created': 'إنشاء إعدادات الموقع', 'site_setting.updated': 'تعديل إعدادات الموقع', 'site_setting.deleted': 'حذف إعدادات الموقع',
    'tenant_integration.created': 'إضافة تكامل', 'tenant_integration.updated': 'تعديل تكامل', 'tenant_integration.deleted': 'حذف تكامل',
    // Users and roles
    'user.created': 'إضافة مستخدم', 'user.updated': 'تعديل مستخدم', 'user.deactivated': 'إيقاف مستخدم', 'user.access_updated': 'تعديل صلاحيات الدخول',
    'user.password_reset': 'إعادة تعيين كلمة مرور', 'user.password_changed': 'تغيير كلمة المرور', 'user.profile_updated': 'تعديل الملف الشخصي',
    'role.created': 'إضافة دور', 'role.updated': 'تعديل دور', 'role.deleted': 'حذف دور', 'roles.synced': 'تحديث صلاحيات دور النظام',
    // Backups
    'backup.created': 'نسخة احتياطية', 'backup.daily': 'النسخ الاحتياطي اليومي', 'backup.downloaded': 'تنزيل نسخة احتياطية', 'backup.failed': 'فشل النسخ الاحتياطي',
    'backup.incomplete': 'نسخة احتياطية ناقصة', 'backup.reused': 'استعمال نسخة احتياطية موجودة', 'backup.restored': 'استرجاع نسخة احتياطية',
    'backup.restore_committed': 'اعتماد الاسترجاع', 'backup.restore_failed': 'فشل الاسترجاع', 'backup.restore_interrupted': 'انقطاع الاسترجاع',
    'backup.restore_recovered': 'إكمال استرجاع منقطع', 'backup.restore_refused': 'رفض الاسترجاع',
    // Accounting
    'accounting.period_closed': 'إقفال فترة محاسبية', 'accounting.period_reopened': 'إعادة فتح فترة محاسبية', 'accounting.year_closed': 'إقفال سنة مالية', 'accounting.year_reopened': 'إعادة فتح سنة مالية',
    'accounting.account_created': 'إضافة حساب بنكي أو صندوق', 'accounting.account_updated': 'تعديل حساب بنكي أو صندوق', 'accounting.opening_balance_set': 'رصيد افتتاحي',
    'accounting.chart_account_created': 'إضافة حساب في الشجرة', 'accounting.chart_account_updated': 'تعديل حساب في الشجرة',
    'journal.posted': 'قيد يدوي', 'journal.reversed': 'عكس قيد', 'money.transferred': 'تحويل بين الحسابات',
    'cash_shift.opened': 'فتح وردية صندوق', 'cash_shift.moved': 'نقل نقد من الدرج أو إليه', 'cash_shift.closed': 'إقفال وردية صندوق',
    // Invoices and payments
    'invoice.credited': 'إشعار دائن', 'invoice.voided': 'إلغاء فاتورة', 'invoice.draft_saved': 'حفظ مسودة فاتورة', 'invoice.draft_issued': 'إصدار فاتورة من مسودة', 'invoice.draft_discarded': 'حذف مسودة فاتورة',
    'payment.refunded': 'رد مبلغ', 'payment.refund_requested': 'طلب رد بانتظار التنفيذ', 'payment.cancelled': 'إلغاء دفعة', 'payment.credit_applied': 'تخصيص رصيد عميل',
    'payment.gateway_overpayment': 'دفعة إلكترونية زائدة', 'payment.gateway_held': 'دفعة إلكترونية محجوزة للمراجعة', 'payment.transfer_overpayment': 'تحويل بنكي زائد',
    'payment.review_opened': 'دفعة Paymob للمراجعة', 'payment.review_closed': 'إغلاق مراجعة دفعة Paymob',
    'payment.webhook_rejected': 'إشعار Paymob مرفوض', 'payment.webhook_amount_mismatch': 'إشعار Paymob بمبلغ لا يطابق',
    'payment_link.created': 'إنشاء رابط دفع', 'payment_link.replaced': 'استبدال رابط دفع', 'payment_link.cancelled': 'إلغاء رابط دفع',
    'payment_link.quicklink_created': 'إنشاء رابط Paymob سريع', 'payment_link.quicklink_cancelled': 'إلغاء رابط Paymob سريع', 'payment_link.quicklink_checked': 'التحقق من رابط Paymob سريع',
    'payment_link.quicklink_failed': 'تعذّر رابط Paymob سريع', 'payment_link.quicklink_unconfirmed': 'رابط Paymob سريع غير مؤكد',
    'member.registered_on_invoice': 'تسجيل مشتركة من فاتورة',
    // Payroll and staff
    'employee.created': 'إضافة موظف', 'employee.updated': 'تعديل موظف', 'employee.trainers_imported': 'استيراد المدربين كموظفين',
    'payroll.opened': 'تجهيز مسيرة رواتب', 'payroll.commissions_refreshed': 'تحديث العمولات', 'payroll.discarded': 'حذف مسيرة رواتب', 'payroll.approved': 'اعتماد مسيرة رواتب',
    'payroll.paid': 'صرف رواتب', 'payroll.payout_requested': 'طلب صرف بتحويل بنكي', 'payroll.receipt_attached': 'رفع إيصال تحويل الرواتب', 'payroll.payout_voided': 'إلغاء صرف رواتب',
    'staff_attendance.corrected': 'تصحيح حضور موظف', 'staff_attendance.edited': 'تعديل حضور موظف',
    'shifts.shift_saved': 'حفظ دوام', 'shifts.shift_archived': 'أرشفة دوام', 'shifts.pattern_changed': 'تعديل جدول الدوام', 'shifts.day_changed': 'تعديل يوم دوام', 'shifts.days_swapped': 'تبديل أيام دوام',
    'shifts.closed': 'إغلاق يوم أو دوام', 'shifts.reopened': 'إعادة فتح يوم أو دوام',
    'shifts.request_created': 'طلب على الدوام', 'shifts.request_answered': 'رد الزميلة على طلب دوام', 'shifts.request_approved': 'اعتماد طلب دوام', 'shifts.request_rejected': 'رفض طلب دوام', 'shifts.request_withdrawn': 'سحب طلب دوام',
    // Members, memberships, training
    'membership.created': 'بيع اشتراك', 'membership.activated': 'تفعيل اشتراك', 'membership.started': 'بدء اشتراك', 'membership.expired': 'انتهاء اشتراك', 'membership.cancelled': 'إلغاء اشتراك',
    'membership.frozen': 'تجميد اشتراك', 'membership.resumed': 'استئناف اشتراك', 'membership.freeze_scheduled': 'جدولة تجميد', 'membership.freeze_cancelled': 'إلغاء تجميد مجدول',
    'membership.upgraded': 'ترقية اشتراك', 'membership.moved': 'نقل فترة اشتراك',
    'membership.checkout_opened': 'فتح دفع إلكتروني لاشتراك', 'membership.checkout_completed': 'اكتمال دفع إلكتروني لاشتراك', 'membership.checkout_cancelled': 'إلغاء دفع إلكتروني لاشتراك',
    'member.marketing_opt_out': 'إيقاف الرسائل التسويقية', 'member.portal_password_set': 'تعيين كلمة مرور البوابة', 'member.qr_rotated': 'تغيير رمز دخول المشتركة',
    'pt_subscription.activated': 'تفعيل باقة تدريب شخصي', 'pt.closed_early': 'إقفال جلسة تدريب مبكرًا',
    'class_session.cancelled': 'إلغاء حصة', 'class_session.completed': 'إقفال حصة',
    'nutrition.profile_saved': 'حفظ ملف التغذية', 'nutrition.plan_saved': 'حفظ خطة غذائية', 'nutrition.visit_recorded': 'تسجيل زيارة تغذية', 'nutrition.measurement_added': 'إضافة قياس',
    'training.profile_saved': 'حفظ ملف التدريب', 'training.measurement_added': 'إضافة قياس تدريب', 'training.program_saved': 'حفظ برنامج تدريبي', 'training.log_recorded': 'تسجيل جلسة تدريب',
    'notes.created': 'إضافة ملاحظة للفريق', 'notes.updated': 'تعديل ملاحظة للفريق', 'notes.status': 'تغيير حالة ملاحظة للفريق', 'notes.deleted': 'حذف ملاحظة للفريق',
    'loyalty.adjusted': 'تعديل نقاط الولاء', 'loyalty.redeemed': 'استبدال نقاط الولاء', 'loyalty.settings_changed': 'تعديل إعدادات الولاء',
    'gift.created': 'إنشاء هدية', 'gift.paid': 'دفع هدية', 'gift.unpaid': 'إعادة هدية لانتظار الدفع', 'gift.redeemed': 'استلام هدية', 'gift.cancelled': 'إلغاء هدية', 'gift.expired': 'انتهاء هدية',
    'gift.refunded': 'رد مبلغ هدية', 'gift.link_rotated': 'تغيير رابط هدية', 'gift.recipient_changed': 'تغيير مستلمة الهدية', 'gift.recipient_consent': 'تسجيل موافقة مستلمة الهدية', 'gift.phone_verified': 'تأكيد هاتف مستلمة الهدية',
    'gift.phone_verify_refused': 'رفض تأكيد هاتف الهدية', 'gift.whatsapp_queued': 'إرسال الهدية بواتساب', 'gift.whatsapp_resent': 'إعادة إرسال الهدية بواتساب',
    'gift.whatsapp_failed': 'فشل إرسال الهدية بواتساب', 'gift.whatsapp_uncertain': 'إرسال الهدية بواتساب غير مؤكد',
    'document.renewed': 'تجديد مستند', 'document.deleted': 'حذف مستند',
    // Sales, stock and purchases
    'sale.order_placed': 'طلب جديد من الموقع', 'sale.order_preparing': 'تجهيز طلب', 'sale.order_ready': 'طلب جاهز للاستلام', 'sale.order_paid': 'دفع طلب',
    'sale.order_delivered': 'تسليم طلب', 'sale.order_cancelled': 'إلغاء طلب',
    'pos_device.created': 'إضافة جهاز نقطة بيع', 'pos_device.updated': 'تعديل جهاز نقطة بيع', 'pos_device.moved': 'نقل جهاز نقطة بيع لفرع آخر', 'pos_device.code_issued': 'رمز ربط جهاز نقطة بيع',
    'pos_device.paired': 'ربط جهاز نقطة بيع', 'pos_device.activated': 'تفعيل جهاز نقطة بيع', 'pos_device.pair_failed': 'محاولة ربط جهاز فاشلة', 'pos_device.revoked': 'إيقاف جهاز نقطة بيع',
    'stock.adjusted': 'تعديل مخزون', 'stocktake.approved': 'اعتماد جرد',
    'transfer.approved': 'اعتماد نقل مخزون', 'transfer.dispatched': 'إرسال نقل مخزون', 'transfer.received': 'استلام نقل مخزون', 'transfer.rejected': 'رفض نقل مخزون', 'transfer.cancelled': 'إلغاء نقل مخزون',
    'supply.approved': 'اعتماد طلب توريد', 'supply.rejected': 'رفض طلب توريد', 'supply.cancelled': 'إلغاء طلب توريد',
    'purchase.created': 'إنشاء أمر شراء', 'purchase.approved': 'اعتماد أمر شراء', 'purchase.cancelled': 'إلغاء أمر شراء', 'purchase.closed': 'إقفال أمر شراء',
    'receipt.recorded': 'تسجيل استلام بضاعة', 'receipt.approved': 'اعتماد استلام بضاعة', 'receipt.rejected': 'رفض استلام بضاعة',
    'supplier_bill.created': 'تسجيل سند مورد', 'supplier_bill.approved': 'اعتماد سند مورد', 'supplier_bill.rejected': 'رفض سند مورد', 'supplier_bill.voided': 'إلغاء سند مورد',
    'supplier_payment.made': 'دفعة لمورد', 'supplier_payment.requested': 'طلب دفعة لمورد بتحويل بنكي', 'supplier_payment.receipt_attached': 'رفع إيصال دفعة مورد', 'supplier_payment.reversed': 'إلغاء دفعة مورد',
    // Website and WhatsApp
    'website.draft_saved': 'حفظ مسودة الموقع', 'website.draft_discarded': 'تجاهل مسودة الموقع', 'website.published': 'نشر الموقع', 'website.revision_restored': 'استرجاع نسخة سابقة من الموقع',
    'website.branding_updated': 'تعديل هوية الموقع', 'website.media_uploaded': 'رفع صورة للموقع', 'website.media_deleted': 'حذف صورة من الموقع', 'website.price_changed': 'تعديل سعر من الموقع',
    'whatsapp.disconnected': 'فصل واتساب', 'whatsapp.reconnected': 'إعادة ربط واتساب', 'whatsapp.webhook_token_rotated': 'تغيير رمز إشعارات واتساب', 'whatsapp.sync_requested': 'مزامنة واتساب',
    'whatsapp.imports_changed': 'تعديل استيراد واتساب', 'whatsapp.automation_changed': 'تعديل الرسائل التلقائية', 'whatsapp.template_submitted': 'إرسال قالب للاعتماد', 'whatsapp.template_reviewed': 'نتيجة مراجعة قالب',
    'whatsapp.conversation_assigned': 'إسناد محادثة', 'whatsapp.conversation_transferred': 'تحويل محادثة', 'whatsapp.conversation_status': 'تغيير حالة محادثة',
    'whatsapp.conversation_linked': 'ربط محادثة بمشتركة', 'whatsapp.conversation_unlinked': 'فك ربط محادثة', 'whatsapp.note_added': 'ملاحظة على محادثة',
};

/**
 * The records an entry is about, by snake_case name: the morph map's aliases, and the class names of the other models
 * (PayrollRun → payroll_run). The Auditable models are all here, so their created/updated/deleted read in words.
 */
export const AUDIT_SUBJECTS: Record<string, string> = {
    tenant: 'النادي', user: 'مستخدم', member: 'مشتركة', membership: 'اشتراك', gift_membership: 'هدية', pt_subscription: 'باقة تدريب شخصي', membership_plan: 'باقة اشتراك',
    pt_package: 'باقة تدريب', program: 'برنامج', pt_session: 'جلسة تدريب', booking: 'حجز', class_session: 'حصة', invoice: 'فاتورة', payment: 'دفعة', credit_note: 'إشعار دائن',
    product: 'منتج', product_addon: 'إضافة منتج', sale: 'عملية بيع', purchase_order: 'أمر شراء', goods_receipt: 'استلام بضاعة', supplier_bill: 'سند مورد', supplier_payment: 'دفعة مورد',
    supplier: 'مورد', stocktake: 'جرد', stock_transfer: 'نقل مخزون', supply_request: 'طلب توريد', pos_device: 'جهاز نقطة بيع', business_document: 'مستند',
    access_credential: 'وسيلة دخول', access_device: 'جهاز دخول', account: 'حساب', accounting_period: 'فترة محاسبية', branch: 'فرع', campaign: 'حملة', cash_shift: 'وردية صندوق',
    class_schedule: 'موعد حصة أسبوعي', conversation: 'محادثة', coupon: 'قسيمة', employee: 'موظف', expense: 'مصروف', journal_entry: 'قيد', loyalty_entry: 'نقاط ولاء',
    member_document: 'مستند مشتركة', message_template: 'قالب رسالة', nutrition_measurement: 'قياس', nutrition_plan: 'خطة غذائية', nutrition_profile: 'ملف تغذية',
    nutrition_visit: 'زيارة تغذية', payment_intent: 'عملية دفع إلكتروني', payment_link: 'رابط دفع', payment_review: 'مراجعة دفعة', payroll_payout: 'صرف رواتب',
    payroll_run: 'مسيرة رواتب', pos_peripheral: 'ملحق نقطة بيع', product_category: 'تصنيف منتجات', role: 'دور', shift: 'دوام', shift_closure: 'إغلاق دوام', shift_day: 'يوم دوام',
    shift_pattern: 'جدول دوام', shift_request: 'طلب دوام', site_media: 'صورة الموقع', site_post: 'منشور الموقع', site_revision: 'نسخة الموقع', site_setting: 'إعدادات الموقع',
    staff_attendance: 'حضور موظف', team_note: 'ملاحظة للفريق', tenant_integration: 'تكامل', trainer: 'مدربة',
    fixed_asset: 'أصل ثابت', fixed_asset_maintenance: 'صيانة أصل',
};

const ACTIONS: Record<string, string> = { created: 'إضافة', updated: 'تعديل', deleted: 'حذف' };

/** The event in words; one not listed from its record and action (role.deleted → «حذف دور»), else null (shown as its key). */
export function auditEvent(event: string): string | null {
    if (AUDIT_EVENTS[event]) return AUDIT_EVENTS[event];
    const [subject, action] = event.split('.');
    const what = AUDIT_SUBJECTS[subject];

    return what && action && ACTIONS[action] ? `${ACTIONS[action]} ${what}` : null;
}

/** The record type in words (an alias, or a class name such as PayrollRun), else as written. */
export function auditSubject(type: string): string {
    return AUDIT_SUBJECTS[type] ?? AUDIT_SUBJECTS[type.replace(/(?<!^)([A-Z])/g, '_$1').toLowerCase()] ?? type;
}
