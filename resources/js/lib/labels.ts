/** Arabic labels and tones for statuses used across screens. */

type Tone = 'green' | 'amber' | 'red' | 'gray' | 'blue' | 'brand' | 'violet';

/** A member with no membership whose paid training package counts as one (owner's decision, 2027-01-02). */
export const trainingStatus: [string, Tone] = ['تدريب شخصي', 'green'];

export const membershipStatus: Record<string, [string, Tone]> = {
    pending: ['بانتظار الدفع', 'amber'],
    scheduled: ['مجدولة', 'blue'],
    active: ['نشطة', 'green'],
    frozen: ['مجمّدة', 'violet'],
    expired: ['منتهية', 'gray'],
    cancelled: ['ملغاة', 'red'],
};

/** «هدايا الاشتراكات» (#192): the server's display status (a paid gift past its date reads as expired). */
export const giftStatus: Record<string, [string, Tone]> = {
    pending: ['بانتظار الدفع', 'amber'],
    paid: ['مدفوعة — لم تُستخدم', 'green'],
    redeemed: ['مستخدمة', 'blue'],
    expired: ['منتهية الصلاحية', 'gray'],
    cancelled: ['ملغاة', 'red'],
    refunded: ['أُلغيت بإشعار دائن', 'violet'],
};

export const membershipKind: Record<string, string> = { new: 'جديد', renewal: 'تجديد', upgrade: 'انتقال لباقة أعلى' };

export const invoiceStatus: Record<string, [string, Tone]> = {
    draft: ['مسودة', 'gray'],
    issued: ['غير مدفوعة', 'amber'],
    partially_paid: ['مدفوعة جزئيًا', 'blue'],
    paid: ['مدفوعة', 'green'],
    void: ['ملغاة', 'red'],
    credited: ['ملغاة بإشعار دائن', 'gray'],
};

export const invoiceType: Record<string, string> = { membership: 'اشتراك', pt: 'تدريب شخصي', pos: 'مبيعات المنتجات', gift: 'هدية اشتراك', other: 'أخرى' };

/** What a sale sold, by its invoice's lines (InvoiceController::CATEGORY_LABELS). */
export const SALE_KIND_LABELS: Record<string, string> = { membership: 'اشتراكات', pt: 'تدريب شخصي', program: 'برامج', products: 'منتجات', gift: 'هدايا', other: 'أخرى' };

export const paymentStatus: Record<string, [string, Tone]> = {
    pending: ['بانتظار التأكيد', 'amber'],
    completed: ['مكتملة', 'green'],
    failed: ['فاشلة', 'red'],
    rejected: ['مرفوضة', 'red'],
    cancelled: ['ملغاة', 'gray'],
};

/** A refund waiting to be made (a bank transfer out, a refund through Paymob) reads differently from a transfer awaiting confirmation. */
export const refundStatus: Record<string, [string, Tone]> = {
    pending: ['بانتظار التنفيذ', 'amber'],
    completed: ['منفّذ', 'green'],
    rejected: ['أُلغي', 'gray'],
};

export const paymentMethod: Record<string, string> = {
    cash: 'نقدًا',
    bank_transfer: 'تحويل بنكي',
    card: 'بطاقة (جهاز الشبكة)',
    paymob: 'دفع إلكتروني',
    other: 'أخرى',
};

export const bookingStatus: Record<string, [string, Tone]> = {
    booked: ['محجوز', 'blue'],
    attended: ['حضر', 'green'],
    no_show: ['غاب', 'red'],
    cancelled: ['ملغى', 'gray'],
};

export const sessionStatus: Record<string, [string, Tone]> = {
    scheduled: ['مجدولة', 'blue'],
    completed: ['منتهية', 'gray'],
    cancelled: ['ملغاة', 'red'],
};

export const memberStatus: Record<string, [string, Tone]> = {
    active: ['نشط', 'green'],
    inactive: ['غير نشط', 'gray'],
    blocked: ['موقوف', 'red'],
};

export const messageStatus: Record<string, [string, Tone]> = {
    scheduled: ['مجدولة', 'blue'],
    queued: ['في الانتظار', 'gray'],
    sending: ['قيد الإرسال', 'gray'],
    // #203: the request may have reached WhatsApp and nothing confirmed it either way; never «فشلت».
    uncertain: ['نتيجة الإرسال غير مؤكدة', 'amber'],
    sent: ['أُرسلت', 'blue'],
    delivered: ['وصلت', 'green'],
    read: ['قُرئت', 'green'],
    failed: ['فشلت', 'red'],
    received: ['واردة', 'brand'],
    skipped: ['لم تُرسل', 'amber'],
};

export const tenantStatus: Record<string, [string, Tone]> = {
    trial: ['تجريبي', 'blue'],
    active: ['نشط', 'green'],
    past_due: ['متأخر السداد', 'amber'],
    suspended: ['موقوف', 'red'],
    cancelled: ['ملغى', 'gray'],
};

export const durationUnit: Record<string, string> = { hour: 'ساعة', day: 'يوم', week: 'أسبوع', month: 'شهر', year: 'سنة' };

export const checkinReason: Record<string, string> = {
    ok: 'مسموح',
    duplicate_scan: 'مكرر — لم يُحتسب',
    unknown_credential: 'غير معروفة',
    member_blocked: 'الحساب موقوف',
    member_inactive: 'الحساب غير نشط',
    no_membership: 'لا يوجد اشتراك',
    membership_expired: 'انتهى الاشتراك',
    membership_frozen: 'الاشتراك مجمّد',
    membership_not_started: 'لم تبدأ بعد',
    classes_without_booking: 'باقة حصص بلا حجز اليوم',
    hour_pass_over: 'انتهت ساعات الباقة',
    pending_payment: 'بانتظار الدفع',
    dues_outstanding: 'مستحقات متأخرة',
    device_not_for_members: 'جهاز غير مخصص',
};

export function label(map: Record<string, [string, Tone]>, key: string | null | undefined): [string, Tone] {
    return (key && map[key]) || [key ?? '—', 'gray'];
}
