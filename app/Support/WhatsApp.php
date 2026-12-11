<?php

namespace App\Support;

/**
 * Links that open a WhatsApp conversation in the team's own WhatsApp, with the message already written. The platform
 * sends nothing.
 */
final class WhatsApp
{
    /**
     * https://wa.me/55DDNNNNNNNNN?text=..., or null without a usable Brazilian number (10 or 11 digits, with or without 55).
     */
    public static function url(?string $number, string $text): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $number) ?? '';

        if (strlen($digits) === 10 || strlen($digits) === 11) {
            $digits = '55'.$digits;
        }

        if (! str_starts_with($digits, '55') || strlen($digits) < 12 || strlen($digits) > 13) {
            return null;
        }

        return 'https://wa.me/'.$digits.'?text='.rawurlencode($text);
    }
}
