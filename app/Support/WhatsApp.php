<?php

namespace App\Support;

/**
 * Links that open a WhatsApp conversation in the team's own WhatsApp, with the message already written. The platform
 * sends nothing.
 */
final class WhatsApp
{
    /**
     * Message the public site suggests to a visitor: the visit for the quote is arranged in the conversation.
     */
    public const string SITE_VISIT_MESSAGE = 'Olá! Gostaria de agendar uma visita para orçamento. Quais horários estão disponíveis?';

    /**
     * https://wa.me/<international digits>?text=..., or null without a usable number (see number()).
     */
    public static function url(?string $number, string $text): ?string
    {
        $digits = self::number($number);

        return $digits === null ? null : 'https://wa.me/'.$digits.'?text='.rawurlencode($text);
    }

    /**
     * The number in international form, digits only, as wa.me expects it; null when it cannot be used.
     *
     * - Written with an international prefix ("+" or "00"): kept as it is when it has 8 to 15 digits, the E.164 limits.
     *   A Brazilian one (+55) must still have a DDD and the number (12 or 13 digits).
     * - Written without a prefix: a Brazilian number with DDD (10 or 11 digits, a leading trunk 0 ignored) gets 55; one
     *   that already starts with 55 and has 12 or 13 digits is kept. Anything else is refused: without the prefix a
     *   foreign number cannot be told apart from a Brazilian one.
     */
    public static function number(?string $number): ?string
    {
        $raw = trim((string) $number);
        $international = str_starts_with($raw, '+') || str_starts_with($raw, '00');
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        if ($international) {
            $digits = str_starts_with($raw, '00') ? substr($digits, 2) : $digits;

            if (str_starts_with($digits, '55')) {
                return self::brazilian($digits);
            }

            return strlen($digits) >= 8 && strlen($digits) <= 15 && $digits[0] !== '0' ? $digits : null;
        }

        if (str_starts_with($digits, '0') && in_array(strlen($digits), [11, 12], true)) {
            $digits = substr($digits, 1);
        }

        if (strlen($digits) === 10 || strlen($digits) === 11) {
            $digits = '55'.$digits;
        }

        return self::brazilian($digits);
    }

    private static function brazilian(string $digits): ?string
    {
        return str_starts_with($digits, '55') && strlen($digits) >= 12 && strlen($digits) <= 13 ? $digits : null;
    }
}
