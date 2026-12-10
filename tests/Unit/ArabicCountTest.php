<?php

namespace Tests\Unit;

use App\Core\Support\ArabicCount;
use PHPUnit\Framework\TestCase;

/** The server's arabicCount (resources/js/lib/format.ts): the counts WhatsApp texts carry, worded as Arabic says them. */
class ArabicCountTest extends TestCase
{
    public function test_days_are_worded_for_every_count(): void
    {
        $this->assertSame('يوم واحد', ArabicCount::days(1));
        $this->assertSame('يومين', ArabicCount::days(2));
        $this->assertSame('3 أيام', ArabicCount::days(3));
        $this->assertSame('10 أيام', ArabicCount::days(10));
        $this->assertSame('11 يومًا', ArabicCount::days(11));
        $this->assertSame('60 يومًا', ArabicCount::days(60));
        $this->assertSame('100 يوم', ArabicCount::days(100));
        $this->assertSame('103 أيام', ArabicCount::days(103));
        $this->assertSame('أقل من يوم', ArabicCount::days(0));
    }

    public function test_sessions_and_the_general_form_follow_the_same_rules(): void
    {
        $this->assertSame('جلسة واحدة', ArabicCount::sessions(1));
        $this->assertSame('جلستان', ArabicCount::sessions(2));
        $this->assertSame('8 جلسات', ArabicCount::sessions(8));
        $this->assertSame('12 جلسة', ArabicCount::sessions(12));
        $this->assertSame('1,000 حجز', ArabicCount::of(1000, ['one' => 'حجز واحد', 'two' => 'حجزان', 'few' => 'حجوزات', 'many' => 'حجزًا', 'hundred' => 'حجز']));
    }
}
