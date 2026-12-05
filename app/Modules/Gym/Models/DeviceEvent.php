<?php

namespace App\Modules\Gym\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What happened on a device's line, for the devices page: it connected again, a serial nobody listed knocked, its
 * address changed, it tried an upload the system does not take yet. Small facts only — never a request body, a
 * fingerprint template or a photo. Kept PRUNE_DAYS.
 */
class DeviceEvent extends Model
{
    use BelongsToTenant, MassPrunable;

    public const PRUNE_DAYS = 60;

    /** The owner's words for each kind, and how loud it is. */
    public const KINDS = [
        'connected' => ['info', 'اتصل الجهاز بالنظام'],
        'details' => ['info', 'وصلت معلومات الجهاز (الإصدار والسعة)'],
        'firmware_changed' => ['warning', 'تغيّر إصدار برنامج الجهاز'],
        'ip_changed' => ['info', 'تغيّر عنوان الإنترنت الذي يتصل منه الجهاز'],
        'unknown_device' => ['warning', 'جهاز غير مسجّل حاول الاتصال، ورُفض'],
        'device_disabled' => ['warning', 'جهاز موقوف حاول الاتصال، ورُفض'],
        'insecure' => ['error', 'رُفض اتصال غير مشفّر: يجب أن يتصل الجهاز عبر HTTPS'],
        'too_large' => ['error', 'رُفض طلب أكبر من المسموح'],
        'records_received' => ['info', 'وصلت سجلات دخول من الجهاز'],
        'records_skipped' => ['warning', 'أرسل الجهاز أسطرًا ليست سجلات دخول صحيحة، ولم تُحفظ'],
        'upload_deferred' => ['warning', 'حاول الجهاز إرسال سجلات لا يستقبلها النظام بعد؛ تبقى محفوظة في الجهاز'],
        'biometric_discarded' => ['info', 'أرسل الجهاز بيانات بصمة أو وجه، ولم تُحفظ'],
        'unexpected' => ['warning', 'طلب غير متوقع من الجهاز'],
        'command_sent' => ['info', 'أُرسل أمر إلى الجهاز'],
        'command_done' => ['info', 'نفّذ الجهاز الأمر'],
        'command_failed' => ['error', 'لم ينفّذ الجهاز الأمر'],
    ];

    protected $table = 'gym_device_events';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['context' => 'array', 'occurred_at' => 'datetime'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AccessDevice::class, 'access_device_id');
    }

    public function message(): string
    {
        return self::KINDS[$this->kind][1] ?? $this->kind;
    }

    public function prunable(): Builder
    {
        return static::withoutGlobalScopes()->where('occurred_at', '<', now()->subDays(self::PRUNE_DAYS));
    }
}
