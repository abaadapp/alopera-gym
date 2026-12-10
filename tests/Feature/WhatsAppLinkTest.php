<?php

namespace Tests\Feature;

use App\Core\Support\WhatsAppLink;
use Tests\TestCase;

/** WhatsApp's own address (2026-12-10): wa.me does not resolve on the club's network, api.whatsapp.com does. */
class WhatsAppLinkTest extends TestCase
{
    public function test_a_chat_with_the_number_and_the_message(): void
    {
        $this->assertSame('https://api.whatsapp.com/send?phone=96891234567&text=%D9%85%D8%B1%D8%AD%D8%A8%D8%A7', WhatsAppLink::to('96891234567', 'مرحبا'));
    }

    public function test_without_a_number_the_sender_picks_the_chat(): void
    {
        $this->assertSame('https://api.whatsapp.com/send?text=hi', WhatsAppLink::to(null, 'hi'));
        $this->assertSame('https://api.whatsapp.com/send?phone=96891234567', WhatsAppLink::to('+968 9123 4567'));
    }
}
