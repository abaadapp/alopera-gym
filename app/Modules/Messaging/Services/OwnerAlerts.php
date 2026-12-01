<?php

namespace App\Modules\Messaging\Services;

use App\Core\Support\Phone;
use App\Core\Tenancy\TenantContext;
use App\Models\Tenant;
use App\Modules\Messaging\Models\Message;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The owner's own WhatsApp (owner's decision, 2026-12-01): what the system tells its staff — in the bell, and the
 * sales, subscriptions and money it records — also goes to the number she set, by kind, each kind on or off. Sent
 * with the approved template alopera_owner_alert (a title and a line), once per event (its dedupe key). Never breaks
 * what triggered it.
 */
final class OwnerAlerts
{
    /** Kinds of alert, the label shown, and whether new clubs have it on. */
    public const CATEGORIES = [
        'subscriptions' => ['label' => 'الاشتراكات', 'hint' => 'اشتراك جديد، تجديد، إلغاء، اشتراكات تقترب من الانتهاء'],
        'sales' => ['label' => 'المبيعات والمدفوعات', 'hint' => 'كل دفعة مستلمة، طلبات المتجر، الدفع الفاشل والمراجعات'],
        'finance' => ['label' => 'الرواتب والموردون والحسابات', 'hint' => 'صرف بانتظار الاعتماد، قيود لم تُرحّل'],
        'reminders' => ['label' => 'التذكيرات والمستندات', 'hint' => 'مستندات تقترب من الانتهاء، رسائل التواصل، الهدايا'],
        'system' => ['label' => 'تنبيهات النظام', 'hint' => 'تعطل الربط مع واتساب أو بوابة الدفع'],
    ];

    /** The bell's kinds of notification, by alert kind. Kinds not listed (the chat inbox) are not forwarded. */
    private const BELL = [
        'membership' => 'subscriptions',
        'order' => 'sales', 'payment' => 'sales',
        'ledger' => 'finance', 'payroll' => 'finance', 'supplier' => 'finance',
        'document' => 'reminders', 'contact' => 'reminders', 'gift' => 'reminders',
        'integration' => 'system',
    ];

    public function __construct(private readonly TenantContext $tenants, private readonly WhatsAppService $whatsapp) {}

    /** @return array{enabled: bool, phone: string, categories: array<string, bool>} */
    public static function settings(Tenant $tenant): array
    {
        $saved = (array) ($tenant->settings['owner_alerts'] ?? []);

        return [
            'enabled' => (bool) ($saved['enabled'] ?? false),
            'phone' => (string) ($saved['phone'] ?? ''),
            'categories' => collect(self::CATEGORIES)->mapWithKeys(fn ($c, $key) => [$key => (bool) ($saved['categories'][$key] ?? true)])->all(),
        ];
    }

    /** A notification of the bell, of this kind: sent on if its alert kind is on. */
    public function fromBell(string $kind, string $key, string $text): void
    {
        if (isset(self::BELL[$kind])) {
            $this->send(self::BELL[$kind], 'bell:'.$key, self::title($kind), $text);
        }
    }

    public function send(string $category, string $key, string $title, string $detail): ?Message
    {
        try {
            $tenant = $this->tenants->get();
            if (! $tenant) {
                return null;
            }
            // Read now, not from the club as this process first loaded it (a worker runs for hours).
            $settings = self::settings(Tenant::query()->whereKey($tenant->id)->first() ?? $tenant);
            $phone = Phone::normalize($settings['phone']);
            if (! $settings['enabled'] || $phone === '' || ! ($settings['categories'][$category] ?? false)) {
                return null;
            }

            return $this->whatsapp->queueInternalTemplate($phone, 'owner_alert', [
                'alert_title' => mb_substr($title, 0, 60),
                'alert_detail' => mb_substr(preg_replace('/\s+/u', ' ', $detail), 0, 500),
            ], 'owner:'.mb_substr($key, 0, 150));
        } catch (Throwable $e) {
            Log::warning('owner alert failed', ['key' => $key, 'error' => $e->getMessage()]);

            return null;
        }
    }

    private static function title(string $kind): string
    {
        return [
            'membership' => 'الاشتراكات', 'order' => 'طلب جديد', 'payment' => 'الدفع', 'ledger' => 'الحسابات', 'payroll' => 'الرواتب',
            'supplier' => 'الموردون', 'document' => 'مستند', 'contact' => 'رسالة تواصل', 'gift' => 'هدية', 'integration' => 'الربط',
        ][$kind] ?? 'تنبيه';
    }
}
