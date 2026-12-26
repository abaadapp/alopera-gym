<?php

namespace App\Modules\Finance\Services;

use App\Core\Support\BusinessRuleException;
use App\Core\Support\Money;
use Carbon\CarbonImmutable;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Reads the account history PDF of the National Bank of Oman, on this server only. Every line's balance must follow
 * from the one before it and every dated line must have been read, so a statement is taken whole and exact or refused.
 */
class BankStatement
{
    private const DATE = '\d{2}-[A-Z][a-z]{2}-\d{4}';

    public function text(string $path): string
    {
        try {
            $config = new Config;
            $config->setRetainImageContent(false);
            $config->setDecodeMemoryLimit(20_000_000);

            return (new Parser([], $config))->parseFile($path)->getText();
        } catch (Throwable $e) {
            throw new BusinessRuleException('statement.unreadable', str_contains($e->getMessage(), 'Secured')
                ? 'الملف محمي بكلمة سر. احفظ نسخة بدون كلمة سر ثم ارفعها.'
                : 'تعذّرت قراءة الملف. ارفع كشف الحساب PDF كما نزّلته من موقع البنك.', 'file');
        }
    }

    /**
     * What was paid in. The balance and what was paid out serve the check and go no further.
     *
     * @return list<array{posted_on: string, amount: string, description: string, merchant_account: string|null, fingerprint: string}>
     */
    public function credits(string $text): array
    {
        preg_match_all('/(?<!\S)\d+\s+('.self::DATE.')\s+'.self::DATE.'\s+(.*?)\s(-?[\d,]+\.\d{3})\s+(-?[\d,]+\.\d{3})(?=\s|$)/su', $text, $rows, PREG_SET_ORDER);
        if ($rows === []) {
            throw new BusinessRuleException('statement.empty', 'لا حركات مقروءة في الملف. المدعوم الآن كشف «Account Transaction History» من البنك الوطني العماني.', 'file');
        }

        $credits = [];
        $balance = null;
        foreach ($rows as [, $date, $description, $amount, $after]) {
            [$amount, $after] = [str_replace(',', '', $amount), str_replace(',', '', $after)];
            if ($balance !== null && Money::cmp(Money::add($balance, $amount), $after) !== 0) {
                $this->incomplete();
            }
            $balance = $after;
            if (Money::cmp($amount, 0) <= 0) {
                continue;
            }
            $description = trim(preg_replace('/\s+/u', ' ', $description), ' ,');
            $on = CarbonImmutable::createFromFormat('!d-M-Y', $date)->toDateString();
            $credits[] = [
                'posted_on' => $on,
                'amount' => Money::normalize($amount),
                'description' => mb_substr($description, 0, 255),
                'merchant_account' => str_contains($description, 'MERCHANT PAYMENT') && preg_match('/^(\d{6,30}),/', $description, $m) ? $m[1] : null,
                'fingerprint' => hash('sha256', $on.'|'.Money::normalize($amount).'|'.$description),
            ];
        }
        // A line whose amounts could not be read would leave its two dates behind.
        if (preg_match_all('/'.self::DATE.'\s+'.self::DATE.'/', $text) !== count($rows)) {
            $this->incomplete();
        }

        return $credits;
    }

    private function incomplete(): never
    {
        throw new BusinessRuleException('statement.incomplete', 'الأرصدة في الكشف لا تتسلسل كما قُرئت، فلم يُحفظ منه شيء. نزّل الكشف من البنك مرة أخرى وارفعه.', 'file');
    }
}
