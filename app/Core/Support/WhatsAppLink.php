<?php

namespace App\Core\Support;

/**
 * A link that opens WhatsApp with a chat and a message ready; nothing is sent by the system. On WhatsApp's own address,
 * api.whatsapp.com (2026-12-10): wa.me does not resolve on the club's network, so its links opened an empty tab.
 * With no number the sender picks the chat.
 */
final class WhatsAppLink
{
    public static function to(?string $phone, string $text = ''): string
    {
        $query = array_filter(['phone' => preg_replace('/\D+/', '', (string) $phone), 'text' => $text], fn ($v) => $v !== '' && $v !== null);

        return 'https://api.whatsapp.com/send'.($query ? '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
    }
}
