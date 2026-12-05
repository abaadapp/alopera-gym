<?php

namespace App\Modules\Payments\Paymob;

use App\Core\Support\BusinessRuleException;
use App\Core\Support\Money;
use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Payments\Models\PaymentIntent;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Paymob "Intention" API (unified checkout), Oman region by default.
 *
 * Per club: secret key, public key, HMAC secret, and the integration ids of its own Paymob account — one per method
 * (cards, OmanNet when Paymob gave it an integration of its own, Apple Pay), and any older list in «integration_ids».
 * Every id goes to the checkout in `payment_methods`, which «can be provided as integers» and whose ids' «status
 * (Live/Test) … should match the status of the secret key» (Paymob, Create Intention): Apple Pay has Live ids only, so
 * it is left out of a checkout opened with test keys rather than have Paymob refuse the whole page.
 */
final class PaymobClient
{
    /** The keys every checkout needs; and at least one integration id (checkoutIds). */
    public const REQUIRED = ['secret_key', 'public_key', 'hmac_secret'];

    /** Each method's integration id, kept with the keys (encrypted, write-only on the settings screen). */
    public const METHOD_KEYS = ['card' => 'method_card', 'omannet' => 'method_omannet', 'apple_pay' => 'method_apple_pay'];

    public static function ready(?TenantIntegration $integration): bool
    {
        if (! $integration || ! $integration->is_enabled) {
            return false;
        }

        foreach (self::REQUIRED as $key) {
            if ($integration->credential($key) === null) {
                return false;
            }
        }

        return self::checkoutIds($integration) !== [];
    }

    /**
     * A live account, as the club set it and as its keys show: live mode, a secret key that says live, and no key that
     * says test. Paymob's keys carry their environment (…_sk_live_…, …_sk_test_…, …_pk_test_…); a key that does not
     * say live is not taken for one.
     */
    public static function live(?TenantIntegration $integration): bool
    {
        if (! $integration || $integration->mode !== 'live') {
            return false;
        }
        $secret = (string) $integration->credential('secret_key');

        return str_contains($secret, '_live_') && ! str_contains($secret, '_test_')
            && ! str_contains((string) $integration->credential('public_key'), '_test_');
    }

    /**
     * Can this integration take money here? On the production server only a live one: a test checkout's money is not
     * real and must never pay a real invoice. Elsewhere (a developer's copy, the tests) a test one too.
     */
    public static function takesPayments(?TenantIntegration $integration): bool
    {
        return self::ready($integration) && self::currencyFits($integration) && (self::live($integration) || ! app()->isProduction());
    }

    /** Currencies counted in thousandths, as amounts are sent (Money::toMinor): a two-decimal one would be charged ×10. */
    public const THREE_DECIMAL_CURRENCIES = ['OMR', 'KWD', 'BHD'];

    public static function currencyFits(?TenantIntegration $integration): bool
    {
        return $integration !== null
            && in_array((string) (Tenant::whereKey($integration->tenant_id)->value('currency') ?? 'OMR'), self::THREE_DECIMAL_CURRENCIES, true);
    }

    /**
     * Why this integration takes no money here, in the staff's words, or null when it does (takesPayments): what is
     * missing first, as ready() and live() check it. Names nothing secret — never a key, only which one is missing.
     */
    public static function unavailableReason(?TenantIntegration $integration): ?string
    {
        if (self::takesPayments($integration)) {
            return null;
        }
        if (! $integration) {
            return 'لم يُربط Paymob بعد: أدخل مفاتيحه من التطبيقات التكاملية ← Paymob.';
        }
        if (! $integration->is_enabled) {
            return 'Paymob موقوف: فعّله من التطبيقات التكاملية ← Paymob.';
        }
        if (! self::currencyFits($integration)) {
            return 'الدفع الإلكتروني يعمل بالريال العُماني (عملة بثلاث منازل عشرية)؛ عملة النادي غير مدعومة فيه.';
        }
        $missing = array_values(array_filter(self::REQUIRED, fn (string $key) => $integration->credential($key) === null));
        if ($missing !== []) {
            $names = ['secret_key' => 'Secret key', 'public_key' => 'Public key', 'hmac_secret' => 'HMAC secret'];

            return 'مفاتيح Paymob غير مكتملة (ينقص: '.implode('، ', array_map(fn (string $k) => $names[$k], $missing)).'): أكملها من التطبيقات التكاملية ← Paymob.';
        }
        if (self::checkoutIds($integration) === []) {
            return 'لا رقم ربط لوسيلة دفع في Paymob (رقم البطاقات غالبًا): أضفه من التطبيقات التكاملية ← Paymob.';
        }

        return 'Paymob في وضع الاختبار، أو مفاتيحه لا تثبت أنها حقيقية، فلا يفتح صفحات دفع ولا يسجّل دفعات على نظام الإنتاج.';
    }

    /** @return array<string, int|null> each method's own integration id, as saved */
    public static function methodIds(?TenantIntegration $integration): array
    {
        return array_map(function (string $key) use ($integration) {
            $raw = trim((string) $integration?->credential($key));

            return ctype_digit($raw) && (int) $raw > 0 ? (int) $raw : null;
        }, self::METHOD_KEYS);
    }

    /**
     * Every integration of the club a callback may come through: the older list and each method's id. A callback
     * naming none of them is not the club's money (OnlinePaymentService).
     *
     * @return list<int>
     */
    public static function integrationIds(TenantIntegration $integration): array
    {
        $listed = array_filter(array_map('intval', preg_split('/[\s,]+/', (string) $integration->credential('integration_ids'))));

        return array_values(array_unique(array_merge($listed, array_values(array_filter(self::methodIds($integration))))));
    }

    /**
     * What a checkout offers: every id, but Apple Pay's only under live keys (it has no test ids; sent with test keys
     * it would not match their environment).
     *
     * @return list<int>
     */
    public static function checkoutIds(TenantIntegration $integration): array
    {
        $applePay = self::methodIds($integration)['apple_pay'];

        return array_values(array_filter(self::integrationIds($integration), fn (int $id) => $id !== $applePay || $integration->mode === 'live'));
    }

    /**
     * Open a checkout and return its URL.
     *
     * @return array{url: string, order_id: string|null}
     */
    public function createIntention(TenantIntegration $integration, PaymentIntent $intent, Invoice $invoice, string $returnUrl, string $notificationUrl): array
    {
        $base = rtrim((string) config('services.paymob.base_url'), '/');
        $nameParts = preg_split('/\s+/', trim($invoice->customer_name)) ?: ['Member'];

        try {
            $response = Http::withHeaders(['Authorization' => 'Token '.$integration->credential('secret_key')])
                ->acceptJson()
                ->timeout(20)
                ->post($base.'/v1/intention/', [
                    'amount' => Money::toMinor($intent->amount),
                    'currency' => $intent->currency,
                    'payment_methods' => self::checkoutIds($integration),
                    'items' => [[
                        // A membership bought online is paid before it is sold: its draft has no number yet (MembershipCheckouts).
                        'name' => Str::limit($invoice->number ? 'Invoice '.$invoice->number : 'Membership', 50, ''),
                        'amount' => Money::toMinor($intent->amount),
                        'quantity' => 1,
                    ]],
                    'billing_data' => [
                        'first_name' => Str::limit($nameParts[0] ?: 'Member', 50, ''),
                        'last_name' => Str::limit($nameParts[count($nameParts) - 1] ?: 'Member', 50, ''),
                        'phone_number' => '+'.ltrim((string) ($invoice->customer_phone ?: '96800000000'), '+'),
                        // Paymob rejects an empty/invalid email; example.com is reserved and never delivers (RFC 2606).
                        'email' => $invoice->customer_email ?: 'no-email@example.com',
                        'country' => 'OM',
                    ],
                    'special_reference' => $intent->reference,
                    // Never longer than the intent (bounded by a website order's stock hold).
                    'expiration' => max(60, (int) ceil(now()->diffInSeconds($intent->expires_at))),
                    'notification_url' => $notificationUrl,
                    'redirection_url' => $returnUrl,
                ]);
        } catch (ConnectionException $e) {
            $integration->markFailed('تعذّر الاتصال بخادم Paymob عند فتح صفحة دفع.');
            throw new BusinessRuleException('paymob.connection', 'تعذّر الاتصال ببوابة الدفع. حاول مرة أخرى.');
        }

        $clientSecret = (string) $response->json('client_secret', '');
        if (! $response->successful() || $clientSecret === '') {
            $integration->markFailed('رفضت Paymob فتح صفحة دفع: '.self::reason($response));
            throw new BusinessRuleException('paymob.rejected', 'رفضت بوابة الدفع فتح عملية الدفع. تواصل مع النادي.');
        }
        $integration->markVerified();

        return [
            'url' => $base.'/unifiedcheckout/?publicKey='.urlencode((string) $integration->credential('public_key')).'&clientSecret='.urlencode($clientSecret),
            'order_id' => $response->json('intention_order_id') !== null ? (string) $response->json('intention_order_id') : null,
        ];
    }

    /**
     * Check the club's keys with Paymob itself: open a checkout of 1.000 that nobody is sent to. Paymob answers with
     * a client secret only when the secret key and the integration ids are valid. No money moves and the checkout
     * expires on its own; were it ever paid, the callback would find no invoice and be logged as unknown.
     * The HMAC secret cannot be checked this way: the first signed callback proves it.
     *
     * @return array{ok: bool, message: string}
     */
    public function probe(TenantIntegration $integration, string $currency): array
    {
        if (self::checkoutIds($integration) === [] || $integration->credential('secret_key') === null) {
            return ['ok' => false, 'message' => 'أدخل Secret key ورقم ربط واحدًا على الأقل (البطاقات غالبًا) أولًا.'];
        }

        $base = rtrim((string) config('services.paymob.base_url'), '/');
        try {
            $response = Http::withHeaders(['Authorization' => 'Token '.$integration->credential('secret_key')])
                ->acceptJson()
                ->timeout(20)
                ->post($base.'/v1/intention/', [
                    'amount' => Money::toMinor('1.000'),
                    'currency' => $currency,
                    'payment_methods' => self::checkoutIds($integration),
                    'items' => [['name' => 'Connection check', 'amount' => Money::toMinor('1.000'), 'quantity' => 1]],
                    'billing_data' => [
                        'first_name' => 'Connection', 'last_name' => 'Check', 'phone_number' => '+96800000000',
                        'email' => 'no-email@example.com', 'country' => 'OM',
                    ],
                    'special_reference' => 'CHECK-'.Str::upper(Str::random(16)),
                    'expiration' => 600,
                    'notification_url' => route('webhooks.paymob'),
                ]);
        } catch (ConnectionException) {
            $integration->markFailed('تعذّر الاتصال بخادم Paymob ('.$base.').');

            return ['ok' => false, 'message' => 'تعذّر الاتصال بخادم Paymob. تحقق من الاتصال بالإنترنت وحاول مرة أخرى.'];
        }

        if (! $response->successful() || (string) $response->json('client_secret', '') === '') {
            $message = 'رفضت Paymob المفاتيح: '.self::reason($response);
            $integration->markFailed($message);

            return ['ok' => false, 'message' => $message];
        }

        // Saving any key, id or the mode drops this (IntegrationController): a method saved later is not taken for checked.
        $integration->markVerified(['paymob_checked_mode' => $integration->mode]);

        return ['ok' => true, 'message' => 'قبلت Paymob المفاتيح وفتحت صفحة دفع تجريبية لم تُرسل لأحد.'];
    }

    /** Paymob's own words for a refusal (HTTP status and detail), never the request or its keys. */
    private static function reason(Response $response): string
    {
        $body = $response->json();
        $detail = is_array($body) ? ($body['detail'] ?? $body['message'] ?? null) : null;
        if ($detail === null && is_array($body) && $body !== []) {
            $first = reset($body);
            $detail = key($body).': '.(is_array($first) ? implode(' ', array_map('strval', array_filter($first, 'is_scalar'))) : (string) $first);
        }

        return 'HTTP '.$response->status().($detail ? ' — '.Str::limit((string) $detail, 160) : '');
    }

    /**
     * The settings read here, without a word to Paymob (owner, 2026-11-21: a check that opens no payment intention):
     * the three keys saved, a method's integration id, both keys from one environment and that environment the mode,
     * Apple Pay left out of a test checkout, the online payment switched on, and — on the production server — real keys.
     * Names which key or id is missing, never its value.
     *
     * @return list<array{label: string, ok: bool, detail: string|null}>
     */
    public static function settingsReview(?TenantIntegration $integration): array
    {
        $names = ['secret_key' => 'Secret key', 'public_key' => 'Public key', 'hmac_secret' => 'HMAC secret'];
        $missing = array_values(array_filter(self::REQUIRED, fn (string $key) => $integration?->credential($key) === null));
        $env = function (string $key) use ($integration): ?string {
            $value = (string) $integration?->credential($key);

            return str_contains($value, '_live_') ? 'live' : (str_contains($value, '_test_') ? 'test' : null);
        };
        [$secret, $public] = [$env('secret_key'), $env('public_key')];
        $mode = $integration?->mode ?? 'test';
        $ids = $integration ? self::methodIds($integration) : array_fill_keys(array_keys(self::METHOD_KEYS), null);
        $words = ['live' => 'حقيقي', 'test' => 'اختبار'];

        $review = [
            ['label' => 'المفاتيح الثلاثة محفوظة', 'ok' => $missing === [],
                'detail' => $missing === [] ? null : 'ينقص: '.implode('، ', array_map(fn (string $k) => $names[$k], $missing)).'.'],
            ['label' => 'رقم تكامل لوسيلة دفع واحدة على الأقل', 'ok' => $integration !== null && self::checkoutIds($integration) !== [],
                'detail' => $integration !== null && self::checkoutIds($integration) !== [] ? null : 'أدخل رقم تكامل البطاقات كما يظهر في لوحة Paymob.'],
            ['label' => 'المفتاحان السري والعام من بيئة واحدة', 'ok' => $secret === null || $public === null || $secret === $public,
                'detail' => $secret !== null && $public !== null && $secret !== $public ? 'المفتاح السري '.$words[$secret].' والعام '.$words[$public].'.' : null],
            ['label' => 'الوضع يطابق المفاتيح', 'ok' => $secret === null || $secret === $mode,
                'detail' => $secret !== null && $secret !== $mode ? 'الوضع «'.$words[$mode].'» والمفتاح السري '.$words[$secret].'.' : null],
        ];
        if ($ids['apple_pay'] !== null) {
            $review[] = ['label' => 'Apple Pay', 'ok' => true,
                'detail' => $mode === 'live' ? 'يُعرض في صفحة الدفع.' : 'لا يُعرض في وضع الاختبار: لـ Apple Pay أرقام حقيقية فقط.'];
        }
        $review[] = ['label' => 'روابط الدفع', 'ok' => true,
            'detail' => PaymobQuickLink::configured($integration)
                ? 'تُنشأ داخل Paymob بمفتاح API (QuickLink)، ويُرسل رابط Paymob نفسه.'
                : 'تفتح صفحة الدفع من موقع النادي. أدخل API key لإنشائها داخل Paymob.'];
        $review[] = ['label' => 'الدفع الإلكتروني مفعّل', 'ok' => (bool) $integration?->is_enabled,
            'detail' => $integration?->is_enabled ? null : 'فعّله بعد اكتمال المفاتيح.'];
        if (app()->isProduction()) {
            $review[] = ['label' => 'يقبل مدفوعات حقيقية على الإنتاج', 'ok' => self::takesPayments($integration),
                'detail' => self::unavailableReason($integration)];
        }

        return $review;
    }

    /** A test key under live mode (or the reverse) is a common mistake; the key's own prefix tells. */
    public static function modeMismatch(TenantIntegration $integration): ?string
    {
        $key = (string) $integration->credential('secret_key');
        if (str_contains($key, '_test_') && $integration->mode === 'live') {
            return 'المفتاح السري مفتاح اختبار بينما الوضع «حقيقي».';
        }
        if (str_contains($key, '_live_') && $integration->mode === 'test') {
            return 'المفتاح السري مفتاح حقيقي بينما الوضع «اختبار».';
        }
        if (app()->isProduction() && ! self::live($integration)) {
            return 'وضع الاختبار (أو مفاتيح لا تثبت أنها حقيقية) لا يفتح صفحات دفع ولا يسجّل دفعات على نظام الإنتاج.';
        }

        return null;
    }
}
